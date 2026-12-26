<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\AgencySeoContext;
use App\Models\Business;
use App\Models\GbpChangeNotice;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Google's API policy: give the end client notice, separate from Google's own, within 48 hours of any change a tool
 * makes to their account. This collects what was published or changed and emails it to the business. The wording says
 * what kind of change was made and carries no Google content.
 */
final class ChangeNotices
{
    public const DEADLINE_HOURS = 48;

    private const KINDS = [GbpPublishItem::KIND_POST => 'A post was published', GbpPublishItem::KIND_PHOTO => 'A photo was added',
        GbpPublishItem::KIND_REVIEW_REPLY => 'A reply to a review was published'];

    public static function enabled(): bool
    {
        return (bool) config('gbp_autopilot.notices.enabled');
    }

    /** Where the business is told: the address recorded for it, else the owner of a business that runs itself. */
    public static function address(int $agencyId, Business $business): ?string
    {
        $email = trim((string) (GbpSettings::options($agencyId, (int) $business->id)['notice_email'] ?? ''));
        if ($email === '' && (int) $business->workspace_id === $agencyId) {
            $email = trim((string) User::query()->whereKey($business->customer_id)->value('email'));
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public static function canNotify(int $agencyId, Business $business): bool
    {
        return self::enabled() && self::address($agencyId, $business) !== null;
    }

    /** Called at the moment a profile write succeeds, so only real changes are reported and none is overwritten. */
    public static function record(int $agencyId, int $businessId, string $ref, string $summary): void
    {
        app(AgencySeoContext::class)->whileServing($businessId, $agencyId, function () use ($agencyId, $businessId, $ref, $summary): void {
            GbpChangeNotice::query()->insertOrIgnore(['agency_workspace_id' => $agencyId, 'business_id' => $businessId, 'ref' => $ref,
                'summary' => mb_substr($summary, 0, 190), 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    /** @return int newly published posts, photos and replies recorded. Safe to run any number of times. */
    public function collect(): int
    {
        $since = now()->subDays(7);
        $rows = [];
        foreach (GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_PUBLISHED)->where('published_at', '>=', $since)->get(['uid', 'business_id', 'kind', 'published_at']) as $item) {
            $rows[] = ['business_id' => $item->business_id, 'ref' => 'item:'.$item->uid, 'summary' => self::KINDS[$item->kind] ?? 'The profile was changed', 'occurred_at' => $item->published_at];
        }
        $added = 0;
        foreach ($rows as $row) {
            app(AgencySeoContext::class)->whileServing((int) $row['business_id'], null, function () use ($row, &$added): void {
                $added += GbpChangeNotice::query()->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
            });
        }

        return $added;
    }

    /** @return int emails sent */
    public function send(): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $sent = 0;
        $context = app(AgencySeoContext::class);
        foreach (GbpChangeNotice::query()->whereNull('sent_at')->orderBy('occurred_at')->get()
            ->groupBy(fn (GbpChangeNotice $n): string => $n->business_id.':'.$n->agency_workspace_id) as $notices) {
            $businessId = (int) $notices->first()->business_id;
            $business = Business::query()->find($businessId);
            // The agency that made the change still owes the notice after the link ends.
            $made = $notices->first()->agency_workspace_id;
            $manager = $business === null ? null : ($made !== null ? Workspace::query()->find($made) : $context->managerFor($business));
            $to = $manager === null ? null : self::address((int) $manager->id, $business);
            if ($to === null) {
                continue; // stays unsent, and shows as overdue on the profile screen
            }
            $ids = $notices->pluck('id')->all();
            // Claim first, so a second run cannot send the same list again.
            if (GbpChangeNotice::query()->whereIn('id', $ids)->whereNull('sent_at')->update(['sent_at' => now()]) !== count($ids)) {
                continue;
            }
            try {
                $lines = $notices->map(fn (GbpChangeNotice $n): string => $n->occurred_at->format('M j').': '.$n->summary)->implode("\n");
                Mail::raw('Changes made to the Google Business Profile of '.$business->name.' by '.$manager->name." using MotionGrove:\n\n".$lines
                    ."\n\nIf any of this was not agreed, reply to ".$manager->name.' to have automatic changes stopped.',
                    fn ($m) => $m->to($to)->subject('Changes to your Google Business Profile: '.$business->name));
                $sent++;
            } catch (\Throwable $e) {
                GbpChangeNotice::query()->whereIn('id', $ids)->update(['sent_at' => null]);
                Log::warning('Google change notice could not be sent.', ['business_id' => $businessId, 'exception' => $e::class]);
            }
        }

        return $sent;
    }

    /** @return int changes past the 48 hour deadline that the business has not been told about */
    public static function overdue(int $businessId): int
    {
        return GbpChangeNotice::query()->where('business_id', $businessId)->whereNull('sent_at')
            ->where('occurred_at', '<', now()->subHours(self::DEADLINE_HOURS))->count();
    }
}
