<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Enums\Seo\SeoBacklinkType;
use App\Models\Business;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkPage;
use App\Models\SeoBacklinkVenue;
use Illuminate\Support\Facades\DB;

/**
 * The scheduled, bounded public-page check for ONE Business. It is the only writer of discovered evidence.
 *
 * ORDER: sync venues from stored data -> make sure each known venue site has a home-page row -> follow a few
 * vendor / recap links from it -> check due pages (oldest first, capped) -> apply each snapshot.
 *
 * TRUST RULES (each is tested):
 *  - An opportunity is created ONLY from a page that was actually read, and it stores the quote and URL it came from.
 *  - A venue name or a completed event alone never creates one; it is relationship evidence for a vendor-list page.
 *  - A temporary failure (timeout, DNS, 403, 429, 5xx) only sets "Check pending": the stored evidence, the request
 *    state and the LAST VERIFIED result are left exactly as they were.
 *  - "Verified" is written only by a successful page read that finds an actual link to the business (and, for a broken
 *    link, whose destination now opens).
 *  - A previously verified link that a later successful read no longer finds is "lost"; a source link to a missing
 *    destination is "broken". They are different problems with different fixes.
 */
final class BacklinkScanner
{
    private const VENDOR_HINT = '/\b(vendors?|preferred|partners?|recommended|suppliers?|trusted|marketplace)\b/i';
    private const RECAP_HINT = '/\b(recap|real[- ]?wedding|weddings?|events?|gallery|galleries|blog|stories|story|spotlight|featured|testimonials?|reviews?)\b/i';

    public function __construct(
        private readonly BacklinkSourceCollector $collector,
        private readonly BacklinkPageChecker $checker,
        private readonly BacklinkSelf $self,
        private readonly BacklinkRecipient $recipients,
        private readonly BacklinkConfig $config,
    ) {
    }

    /** @return array{venues: int, pages_checked: int} */
    public function run(Business $business): array
    {
        $venues = $this->collector->sync($business);
        $checked = 0;

        $this->seedHomePages($business);

        $budget = $this->config->maxPagesPerBusinessPerRun();
        $dueVenues = SeoBacklinkVenue::query()
            ->where('business_id', $business->id)
            ->whereNull('suppressed_at')
            ->whereNotNull('website_url')
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')
            ->get();

        foreach ($dueVenues as $venue) {
            if ($budget <= 0) {
                break;
            }

            $home = SeoBacklinkPage::query()->where('venue_id', $venue->id)->where('url_hash', SeoBacklinkPage::hashUrl((string) $venue->website_url))->first();

            if ($home !== null) {
                $budget -= $this->checkPage($business, $venue, $home, discover: true) ? 1 : 0;
                $checked++;
            }

            $venue->forceFill(['last_checked_at' => now(), 'next_check_at' => now()->addDays($this->config->recheckDays())])->save();
        }

        $pages = SeoBacklinkPage::query()
            ->where('business_id', $business->id)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->whereHas('venue', fn ($q) => $q->whereNull('suppressed_at'))
            ->orderBy('next_check_at')
            ->limit($budget)
            ->get();

        foreach ($pages as $page) {
            $this->checkPage($business, $page->venue, $page, discover: false);
            $checked++;
        }

        return ['venues' => $venues, 'pages_checked' => $checked];
    }

    /** Re-check one page now (used right after an owner adds a source URL, and by tests). */
    public function checkNow(Business $business, SeoBacklinkPage $page, bool $discover = false): void
    {
        $this->checkPage($business, $page->venue, $page, $discover);
    }

    private function seedHomePages(Business $business): void
    {
        SeoBacklinkVenue::query()->where('business_id', $business->id)->whereNull('suppressed_at')->whereNotNull('website_url')->get()
            ->each(function (SeoBacklinkVenue $venue): void {
                $this->ensurePage($venue, (string) $venue->website_url, $venue->url_origin === 'owner' ? 'owner' : 'discovered', 'home');
            });
    }

    public function ensurePage(SeoBacklinkVenue $venue, string $url, string $origin, ?string $kind = null): ?SeoBacklinkPage
    {
        $url = BacklinkUrl::normalize($url);
        $host = $url === null ? null : BacklinkUrl::hostOf($url);

        if ($url === null || $host === null) {
            return null;
        }

        return SeoBacklinkPage::query()->firstOrCreate(
            ['business_id' => $venue->business_id, 'url_hash' => SeoBacklinkPage::hashUrl($url)],
            ['venue_id' => $venue->id, 'url' => $url, 'host' => $host, 'origin' => $origin, 'page_kind' => $kind, 'fetch_state' => SeoBacklinkPage::STATE_PENDING],
        );
    }

    /** @return bool whether a network read was made */
    private function checkPage(Business $business, SeoBacklinkVenue $venue, SeoBacklinkPage $page, bool $discover): bool
    {
        $snapshot = $this->checker->check($page->url);

        $page->forceFill([
            'last_checked_at' => now(),
            'last_http_status' => $snapshot->httpStatus ?: null,
        ]);

        if (! $snapshot->ok()) {
            $this->recordFailure($page, $snapshot);

            return true;
        }

        $page->forceFill([
            'fetch_state' => SeoBacklinkPage::STATE_OK,
            'last_error' => null,
            'consecutive_failures' => 0,
            'last_ok_at' => now(),
            'title' => $snapshot->title !== '' ? $snapshot->title : $page->title,
            'next_check_at' => now()->addDays($this->nextDays($page)),
        ])->save();

        SeoBacklinkOpportunity::query()->where('page_id', $page->id)->where('check_pending', true)->update(['check_pending' => false]);

        if ($discover) {
            $this->discover($venue, $page, $snapshot);
        }

        $this->evaluate($business, $venue, $page, $snapshot);

        return true;
    }

    /** Pages with an open request are checked daily until the link shows up; everything else weekly. */
    private function nextDays(SeoBacklinkPage $page): int
    {
        $waiting = SeoBacklinkOpportunity::query()->where('page_id', $page->id)
            ->whereIn('status', [SeoBacklinkStatus::Sent->value, SeoBacklinkStatus::Verified->value])->whereNull('lost_at')->exists();

        return $waiting ? $this->config->verifyRecheckDays() : $this->config->recheckDays();
    }

    private function recordFailure(SeoBacklinkPage $page, PageSnapshot $snapshot): void
    {
        $state = match ($snapshot->state) {
            PageSnapshot::MISSING => SeoBacklinkPage::STATE_MISSING,
            PageSnapshot::BLOCKED => SeoBacklinkPage::STATE_BLOCKED,
            default => SeoBacklinkPage::STATE_TRANSIENT,
        };

        $page->forceFill([
            'fetch_state' => $state,
            'last_error' => $snapshot->error ?? ('http_' . $snapshot->httpStatus),
            'consecutive_failures' => min(60000, (int) $page->consecutive_failures + 1),
            'next_check_at' => now()->addHours($this->config->retryHours()),
        ])->save();

        // "Check pending": the evidence, the request state and the last verified result stay exactly as they were. A page that
        // is gone, blocked or unreachable proves nothing about whether a link exists, so no opportunity changes state here.
        SeoBacklinkOpportunity::query()->where('page_id', $page->id)
            ->whereIn('status', [SeoBacklinkStatus::Open->value, SeoBacklinkStatus::Sending->value, SeoBacklinkStatus::Sent->value, SeoBacklinkStatus::SendFailed->value, SeoBacklinkStatus::Verified->value])
            ->update(['check_pending' => true]);
    }

    private function discover(SeoBacklinkVenue $venue, SeoBacklinkPage $home, PageSnapshot $snapshot): void
    {
        $limit = $this->config->maxDiscoveredPagesPerVenue();

        if ($limit === 0) {
            return;
        }

        $known = SeoBacklinkPage::query()->where('venue_id', $venue->id)->count();
        $added = 0;

        foreach ($this->rankCandidates($home, $snapshot) as $url) {
            if ($added >= $limit || $known + $added >= $limit + $this->config->maxOwnerPagesPerVenue() + 1) {
                break;
            }

            if (SeoBacklinkPage::query()->where('business_id', $venue->business_id)->where('url_hash', SeoBacklinkPage::hashUrl($url))->exists()) {
                continue;
            }

            $this->ensurePage($venue, $url, 'discovered', 'candidate');
            $added++;
        }
    }

    /** @return list<string> same-host pages whose link text or address looks like a vendor list or an event recap */
    private function rankCandidates(SeoBacklinkPage $home, PageSnapshot $snapshot): array
    {
        $scored = [];
        $self = BacklinkUrl::hostOf($home->url);

        foreach ($snapshot->links as $link) {
            $normalized = BacklinkUrl::normalize($link['url']);

            if ($normalized === null || BacklinkUrl::hostOf($normalized) !== $self || $normalized === $home->url) {
                continue;
            }

            $path = (string) parse_url($normalized, PHP_URL_PATH);

            if (preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|mp4|css|js)$/i', $path) === 1) {
                continue;
            }

            $haystack = $link['text'] . ' ' . str_replace(['-', '_', '/'], ' ', $path);
            $score = (preg_match(self::VENDOR_HINT, $haystack) === 1 ? 2 : 0) + (preg_match(self::RECAP_HINT, $haystack) === 1 ? 1 : 0);

            if ($score > 0) {
                $scored[$normalized] = max($scored[$normalized] ?? 0, $score);
            }
        }

        arsort($scored);

        return array_keys($scored);
    }

    private function evaluate(Business $business, SeoBacklinkVenue $venue, SeoBacklinkPage $page, PageSnapshot $snapshot): void
    {
        $ownHosts = $this->self->hosts($business);
        $destination = $this->self->homeUrl($business);
        $ownLinks = array_values(array_filter($snapshot->links, fn (array $l): bool => ($h = BacklinkUrl::hostOf($l['url'])) !== null && BacklinkUrl::isOwnHost($h, $ownHosts)));
        $now = now();

        // 1. Requests waiting for a link, and links already verified.
        $this->verifyAndDetectLoss($business, $page, $snapshot, $ownLinks);

        // 2. Links the venue already has to the business, whose target is gone: "broken".
        if ($ownLinks !== []) {
            $this->detectBroken($business, $venue, $page, $snapshot, $ownLinks, $destination);

            return;
        }

        if ($destination === null) {
            return; // no stored website address: there is nothing honest to ask the venue to link to
        }

        $page->forceFill(['page_kind' => $this->kindOf($page, $snapshot)])->save();
        $mention = $this->findMention($business, $snapshot);
        $vendorPage = $page->page_kind === 'vendor_list';
        $relationship = array_values(array_map(fn ($e) => (string) ($e['label'] ?? ''), array_filter((array) $venue->relationship_evidence, 'is_array')));

        if ($mention !== null) {
            $this->create($business, $venue, $page, SeoBacklinkType::UnlinkedMention, null, $destination, [
                'quote' => $mention,
                'page_signal' => $vendorPage ? 'This is a vendor list.' : null,
            ], $relationship);
        } elseif ($vendorPage && $relationship !== []) {
            $this->create($business, $venue, $page, SeoBacklinkType::PreferredVendor, null, $destination, [
                'page_signal' => $snapshot->headings[0] ?? $snapshot->title,
                'quote' => null,
            ], $relationship);
        }
    }

    /** @param list<array{url: string, text: string, rel: string}> $ownLinks */
    private function verifyAndDetectLoss(Business $business, SeoBacklinkPage $page, PageSnapshot $snapshot, array $ownLinks): void
    {
        $opportunities = SeoBacklinkOpportunity::query()->where('page_id', $page->id)->where('business_id', $business->id)
            ->whereIn('status', [SeoBacklinkStatus::Sent->value, SeoBacklinkStatus::Verified->value, SeoBacklinkStatus::Open->value, SeoBacklinkStatus::SendFailed->value])
            ->whereNull('lost_at')
            ->get();

        foreach ($opportunities as $opportunity) {
            if ($opportunity->status === SeoBacklinkStatus::Verified) {
                if ($ownLinks === []) {
                    $this->markLost($business, $page, $opportunity);
                } else {
                    $opportunity->forceFill(['last_checked_at' => now()])->save();
                }

                continue;
            }

            if ($ownLinks === []) {
                $opportunity->forceFill(['last_checked_at' => now()])->save();

                continue;
            }

            // A request is waiting (or an open item was fixed some other way): the link is only "verified" when the page now
            // really links to the business, and for a broken link only when that link's destination opens.
            if ($opportunity->type === SeoBacklinkType::BrokenLink || $opportunity->type === SeoBacklinkType::LostLink) {
                $target = $this->workingLink($ownLinks);

                if ($target === null) {
                    $opportunity->forceFill(['last_checked_at' => now()])->save();

                    continue;
                }
            } elseif ($opportunity->status === SeoBacklinkStatus::Open || $opportunity->status === SeoBacklinkStatus::SendFailed) {
                // An unlinked mention / vendor request nobody sent: the venue added a link on its own. Still a real link.
                $target = $ownLinks[0]['url'];
            } else {
                $target = $ownLinks[0]['url'];
            }

            $opportunity->forceFill([
                'status' => SeoBacklinkStatus::Verified->value,
                'verified_at' => now(),
                'verified_link_url' => $target,
                'last_checked_at' => now(),
                'check_pending' => false,
                'last_verified_snapshot' => [
                    'checked_at' => now()->toIso8601String(),
                    'page_url' => $page->url,
                    'link_url' => $target,
                    'link_text' => collect($ownLinks)->firstWhere('url', $target)['text'] ?? '',
                ],
            ])->save();
        }
    }

    /** @param list<array{url: string, text: string, rel: string}> $ownLinks the first link whose own-site target opens, or null */
    private function workingLink(array $ownLinks): ?string
    {
        $probed = 0;

        foreach ($ownLinks as $link) {
            if ($probed++ >= max(1, $this->config->maxDestinationChecksPerPage())) {
                break;
            }

            $probe = $this->checker->probeDestination($link['url']);

            if ($probe->ok()) {
                return $link['url'];
            }
        }

        return null;
    }

    private function markLost(Business $business, SeoBacklinkPage $page, SeoBacklinkOpportunity $verified): void
    {
        $verified->forceFill(['lost_at' => now(), 'last_checked_at' => now()])->save();

        $venue = $page->venue;
        $destination = $this->self->homeUrl($business) ?? (string) $verified->destination_url;
        $previous = (string) ($verified->verified_link_url ?? $verified->destination_url);

        $this->create($business, $venue, $page, SeoBacklinkType::LostLink, SeoBacklinkType::VARIANT_LINK_REMOVED, $destination, [
            'previous_link' => $previous,
            'previous_verified_at' => $verified->verified_at?->toIso8601String(),
            'previous_opportunity_uid' => $verified->uid,
            'quote' => null,
        ], array_values(array_map(fn ($e) => (string) ($e['label'] ?? ''), array_filter((array) $venue->relationship_evidence, 'is_array'))), $verified->last_verified_snapshot);
    }

    /** @param list<array{url: string, text: string, rel: string}> $ownLinks */
    private function detectBroken(Business $business, SeoBacklinkVenue $venue, SeoBacklinkPage $page, PageSnapshot $snapshot, array $ownLinks, ?string $destination): void
    {
        $probed = 0;

        foreach ($ownLinks as $link) {
            if ($probed >= $this->config->maxDestinationChecksPerPage()) {
                break;
            }

            $probed++;
            $probe = $this->checker->probeDestination($link['url']);

            // Only a definite "the destination does not exist" counts. A timeout or a 5xx on the business's own site is not
            // proof the link is broken: it is simply not recorded.
            if ($probe->state !== PageSnapshot::MISSING) {
                continue;
            }

            $fix = $destination ?? (string) $link['url'];

            $this->create($business, $venue, $page, SeoBacklinkType::BrokenLink, SeoBacklinkType::VARIANT_DESTINATION_MISSING, $fix, [
                'broken_target' => $link['url'],
                'broken_status' => $probe->httpStatus,
                'quote' => $link['text'] !== '' ? $link['text'] : null,
            ], array_values(array_map(fn ($e) => (string) ($e['label'] ?? ''), array_filter((array) $venue->relationship_evidence, 'is_array'))));
        }
    }

    private function kindOf(SeoBacklinkPage $page, PageSnapshot $snapshot): string
    {
        $text = implode(' ', array_merge([$snapshot->title, (string) parse_url($page->url, PHP_URL_PATH)], array_slice($snapshot->headings, 0, 6)));

        return preg_match(self::VENDOR_HINT, str_replace(['-', '_', '/'], ' ', $text)) === 1 ? 'vendor_list' : ((string) $page->page_kind === 'home' ? 'home' : 'page');
    }

    /** The sentence around the first whole-word mention of the business name, or null when the page does not name it. */
    private function findMention(Business $business, PageSnapshot $snapshot): ?string
    {
        $name = trim((string) $business->name);

        if (mb_strlen($name) < 3) {
            return null;
        }

        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $snapshot->text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $offset = (int) $m[0][1];
        $before = substr($snapshot->text, 0, $offset);
        $sentenceStart = strrpos($before, '. ');
        $start = $sentenceStart === false ? max(0, $offset - 120) : $sentenceStart + 2;
        $end = strpos($snapshot->text, '. ', $offset);
        $end = $end === false ? min(strlen($snapshot->text), $offset + 160) : $end + 1;
        $quote = trim(mb_strcut($snapshot->text, $start, min(300, $end - $start), 'UTF-8'));

        return mb_convert_encoding($quote, 'UTF-8', 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  list<string>  $relationship
     * @param  array<string, mixed>|null  $lastVerified
     */
    private function create(Business $business, SeoBacklinkVenue $venue, SeoBacklinkPage $page, SeoBacklinkType $type, ?string $variant, string $destination, array $extra, array $relationship, ?array $lastVerified = null): void
    {
        $fingerprint = hash('sha256', implode('|', [$business->id, $type->value, $variant, $page->url_hash, $extra['broken_target'] ?? '']));

        if (SeoBacklinkOpportunity::query()->where('business_id', $business->id)->where('fingerprint', $fingerprint)->exists()) {
            SeoBacklinkOpportunity::query()->where('business_id', $business->id)->where('fingerprint', $fingerprint)->update(['last_checked_at' => now()]);

            return;
        }

        $recipient = $this->recipients->forVenue($business, $venue);
        $evidence = array_filter([
            'page_url' => $page->url,
            'page_title' => $page->title,
            'checked_at' => now()->toIso8601String(),
            'relationship' => $relationship,
            'fix' => $this->fixFor($type, $variant, $venue->name, $destination, $extra),
        ] + $extra, fn ($v) => $v !== null && $v !== [] && $v !== '');

        $draft = BacklinkDraft::compose($type, $variant, (string) $business->name, $venue->name, $evidence, $destination, $recipient['first_name']);

        $priority = $type->basePriority() + ($recipient['email'] !== null ? 5 : 0) + min(6, 3 * count($relationship));

        try {
            DB::table('seo_backlink_opportunities')->insert([
                'uid' => (string) \Illuminate\Support\Str::uuid(),
                'business_id' => $business->id,
                'location_id' => $venue->location_id,
                'venue_id' => $venue->id,
                'page_id' => $page->id,
                'type' => $type->value,
                'variant' => $variant,
                'status' => SeoBacklinkStatus::Open->value,
                'check_pending' => false,
                'fingerprint' => $fingerprint,
                'priority' => $priority,
                'evidence' => json_encode($evidence),
                'destination_url' => mb_substr($destination, 0, 2048),
                'recipient_email' => $recipient['email'],
                'recipient_contact_id' => $recipient['contact_id'],
                'recipient_source' => $recipient['source'],
                'recipient_label' => $recipient['label'],
                'draft_subject' => $draft['subject'],
                'draft_body' => $draft['body'],
                'first_seen_at' => now(),
                'last_checked_at' => now(),
                'last_verified_snapshot' => $lastVerified === null ? null : json_encode($lastVerified),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // A concurrent scan created the same fingerprint first: that is the record.
        }
    }

    /** The specific thing the owner can do. Never a vague "improve your links". @param array<string, mixed> $extra */
    private function fixFor(SeoBacklinkType $type, ?string $variant, string $venue, string $destination, array $extra): string
    {
        return match (true) {
            $type === SeoBacklinkType::UnlinkedMention => "Ask {$venue} to link the mention to {$destination}.",
            $type === SeoBacklinkType::PreferredVendor => "Ask {$venue} to add you to the vendor list with a link to {$destination}.",
            $type === SeoBacklinkType::BrokenLink => 'Either make ' . ($extra['broken_target'] ?? 'that address') . " open again (restore the page or add a redirect to {$destination} on your website), or ask {$venue} to change the link to {$destination}.",
            default => "Ask {$venue} to put the link to {$destination} back on the page.",
        };
    }
}
