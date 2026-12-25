<?php

namespace App\Library\GuidedSetup;

use App\Library\GuidedSetup\Discovery\Fact;
use App\Models\GuidedSetupSession;
use App\Models\GuidedSetupSource;
use App\Models\GuidedSetupSuggestion;
use Illuminate\Support\Collection;

/**
 * What discovery found, as suggestions with their source and confidence. Whatever the owner has confirmed,
 * edited or rejected is never changed by a later discovery.
 */
final class SuggestionStore
{
    public const SUGGESTED = 'suggested';

    public const CONFIRMED = 'confirmed';

    public const EDITED = 'edited';

    public const REJECTED = 'rejected';

    /** Fields that have exactly one value; everything else is a list identified by item_key. */
    private const SINGLE = [
        'business.name', 'business.email', 'business.phone', 'business.description',
        'location.address', 'location.city', 'location.region', 'location.postal', 'location.country',
        'social.facebook', 'social.instagram', 'social.google', 'brand.logo',
        'policy.cancellation', 'policy.deposit', 'booking.process',
    ];

    private const MAX_PER_SESSION = 400;

    /** @param list<Fact> $facts */
    public function merge(GuidedSetupSession $session, GuidedSetupSource $source, array $facts): int
    {
        return \Illuminate\Support\Facades\Cache::lock('guided-setup-merge:'.$session->id, 30)
            ->block(10, fn () => $this->mergeLocked($session, $source, $facts));
    }

    /** @param list<Fact> $facts */
    private function mergeLocked(GuidedSetupSession $session, GuidedSetupSource $source, array $facts): int
    {
        $best = [];

        foreach ($facts as $fact) {
            $key = $fact->field.'|'.(in_array($fact->field, self::SINGLE, true) ? '' : $fact->item);

            if (! isset($best[$key]) || Fact::rank($fact->confidence) > Fact::rank($best[$key]->confidence)) {
                $best[$key] = $fact;
            }
        }

        $existing = $session->suggestions()->get()->keyBy(fn (GuidedSetupSuggestion $s) => $s->field_key.'|'.$s->item_key);
        $count = $existing->count();
        $added = 0;

        foreach ($best as $key => $fact) {
            $row = $existing->get($key);

            if ($row === null) {
                if ($count >= self::MAX_PER_SESSION) {
                    continue;
                }

                GuidedSetupSuggestion::create([
                    'session_id' => $session->id,
                    'source_id' => $source->id,
                    'field_key' => $fact->field,
                    'item_key' => substr($key, strlen($fact->field) + 1),
                    'value' => $fact->value,
                    'confidence' => $fact->confidence,
                    'evidence' => mb_substr($fact->evidence, 0, 500),
                    'status' => self::SUGGESTED,
                ]);
                $count++;
                $added++;

                continue;
            }

            if ($row->status !== self::SUGGESTED) {
                continue;
            }

            if (Fact::rank($fact->confidence) > Fact::rank($row->confidence)) {
                $row->update(['value' => $fact->value, 'confidence' => $fact->confidence, 'evidence' => mb_substr($fact->evidence, 0, 500), 'source_id' => $source->id]);
            } elseif ($fact->confidence === $row->confidence && (int) $row->source_id !== (int) $source->id && $this->differs($row->value, $fact->value)) {
                // Two sources disagree: neither is trustworthy on its own, so the owner is asked.
                $row->update(['confidence' => Fact::LOW, 'evidence' => mb_substr($row->evidence.' | Another source says otherwise: '.$fact->evidence, 0, 500)]);
            }
        }

        return $added;
    }

    /** @return Collection<int, GuidedSetupSuggestion> everything not rejected */
    public function live(GuidedSetupSession $session, ?string $field = null): Collection
    {
        return $session->suggestions()->where('status', '!=', self::REJECTED)->when($field !== null, fn ($q) => $q->where('field_key', $field))->get();
    }

    /** @return Collection<int, GuidedSetupSuggestion> what the owner has accepted: the only thing setup uses */
    public function accepted(GuidedSetupSession $session, string $field): Collection
    {
        return $session->suggestions()->where('field_key', $field)->whereIn('status', [self::CONFIRMED, self::EDITED])->get();
    }

    /** The owner's own statement: stored as confirmed, replacing whatever was suggested. */
    public function state(GuidedSetupSession $session, string $field, string $item, array $value): GuidedSetupSuggestion
    {
        return GuidedSetupSuggestion::updateOrCreate(
            ['session_id' => $session->id, 'field_key' => $field, 'item_key' => in_array($field, self::SINGLE, true) ? '' : $item],
            ['value' => $value, 'status' => self::EDITED, 'confidence' => Fact::HIGH, 'source_id' => null, 'evidence' => 'You told us'],
        );
    }

    /** Something a third party proposed. LOW, so it is decided one by one and never accepted in bulk. */
    public function propose(GuidedSetupSession $session, string $field, array $value, string $evidence): GuidedSetupSuggestion
    {
        return GuidedSetupSuggestion::updateOrCreate(
            ['session_id' => $session->id, 'field_key' => $field, 'item_key' => ''],
            ['value' => $value, 'status' => self::SUGGESTED, 'confidence' => Fact::LOW, 'source_id' => null, 'evidence' => mb_substr($evidence, 0, 500)],
        );
    }

    /** Confirm everything we were reasonably sure about; guesses stay for the owner to decide one by one. */
    public function confirmConfident(GuidedSetupSession $session, ?string $field = null, array $except = []): int
    {
        return GuidedSetupSuggestion::query()
            ->where('session_id', $session->id)
            ->where('status', self::SUGGESTED)
            ->where('confidence', '!=', Fact::LOW)
            ->when($field !== null, fn ($q) => $q->where('field_key', $field))
            ->whereNotIn('field_key', $except)
            ->update(['status' => self::CONFIRMED, 'updated_at' => now()]);
    }

    private function differs(array $a, array $b): bool
    {
        $normalize = fn (array $v) => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) json_encode($v, JSON_UNESCAPED_UNICODE)));

        return $normalize($a) !== $normalize($b);
    }
}
