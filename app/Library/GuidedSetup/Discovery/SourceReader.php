<?php

namespace App\Library\GuidedSetup\Discovery;

use App\Models\BusinessGoogleLocation;
use App\Models\GuidedSetupSession;
use App\Models\GuidedSetupSource;

/** Turns one stored source into facts. */
final class SourceReader
{
    public function __construct(
        private readonly WebsiteDiscovery $website,
        private readonly TextFactExtractor $text,
        private readonly CsvPriceListReader $csv,
        private readonly GroundedAiExtractor $ai,
    ) {
    }

    /** @return array{facts: list<Fact>, body: ?string, meta: array<string, mixed>} */
    public function read(GuidedSetupSession $session, GuidedSetupSource $source): array
    {
        if ($source->type === 'website') {
            $result = $this->website->discover((string) $source->url);

            return [
                'facts' => [...$result['facts'], ...$this->ai->extract($session, $source, $result['text'])],
                'body' => mb_substr($result['text'], 0, (int) config('guided_setup.uploads.max_text_chars', 60000)),
                'meta' => ['pages' => $result['pages'], 'url' => $result['url']],
            ];
        }

        if ($source->type === 'google_profile') {
            return ['facts' => $this->googleProfile($session), 'body' => null, 'meta' => []];
        }

        $body = (string) $source->body;

        if ($source->type === 'csv') {
            $result = $this->csv->read($body);

            return ['facts' => $result['facts'], 'body' => $body, 'meta' => ['kind' => $result['kind'], 'rows' => $result['rows']]];
        }

        $context = match ($source->type) {
            'price_list' => 'pricing',
            'description' => 'other',
            default => 'document',
        };

        return [
            'facts' => [...$this->text->extract(Block::fromText($body), $context), ...$this->ai->extract($session, $source, $body)],
            'body' => $body,
            'meta' => [],
        ];
    }

    /** What the owner's own authorized Google Business Profile connection has already mirrored. */
    private function googleProfile(GuidedSetupSession $session): array
    {
        if ($session->business_id === null) {
            return [];
        }

        $binding = BusinessGoogleLocation::query()->where('business_id', $session->business_id)->orderBy('id')->first();

        if ($binding === null || ! $binding->mirrorIsFresh(now())) {
            return [];
        }

        $mirror = (array) $binding->profile_mirror;
        $evidence = 'Your connected Google Business Profile';
        $facts = [];

        foreach (['title' => 'business.name', 'phone_primary' => 'business.phone', 'locality' => 'location.city'] as $key => $field) {
            if (is_string($mirror[$key] ?? null) && trim($mirror[$key]) !== '') {
                $facts[] = Fact::single($field, trim($mirror[$key]), Fact::HIGH, $evidence);
            }
        }

        return $facts;
    }
}
