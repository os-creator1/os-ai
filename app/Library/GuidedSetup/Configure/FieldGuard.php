<?php

namespace App\Library\GuidedSetup\Configure;

use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\GuidedSetupSuggestion;
use App\Models\Website;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Who last set each Business detail setup can write. Every change made anywhere else (an ordinary screen, the app,
 * another feature) marks the field as the owner's, including a change to blank, and setup then leaves it alone.
 * Only the owner's own later decision in setup can change it again; an agency never can.
 */
final class FieldGuard
{
    private const TABLE = 'guided_setup_field_states';

    /** model => [prefix, columns] */
    private const TRACKED = [
        Business::class => ['business', ['name', 'email', 'phone', 'description', 'website_url', 'facebook_url', 'instagram_url', 'google_business_profile_url', 'country_code', 'timezone', 'currency_code']],
        BusinessLocation::class => ['location', ['service_mode', 'address_line_1', 'city', 'region', 'postal_code', 'country_code', 'service_area_cities', 'hours']],
    ];

    /** Website theme keys that are branding. */
    private const BRAND = ['logo_asset_uid', 'brand_color', 'secondary_brand_color'];

    /** True while setup itself is writing. */
    private static bool $writing = false;

    private bool $onBehalf = false;

    /** @var array<string, true> changed after the agency looked */
    private array $frozen = [];

    /** @param  Closure(): mixed  $write */
    public function writing(Closure $write): mixed
    {
        $before = self::$writing;
        self::$writing = true;

        try {
            return $write();
        } finally {
            self::$writing = $before;
        }
    }

    /**
     * Run a build an agency started: nothing the client touched can be written, and neither can anything that
     * differs from what the agency was shown.
     *
     * @param  array<string, string>  $seen
     * @param  Closure(): mixed  $build
     */
    public function onBehalfOfClient(Business $business, array $seen, Closure $build): mixed
    {
        if ($this->onBehalf) {
            return $build();
        }

        $this->onBehalf = true;
        $this->frozen = array_fill_keys($this->changedSince($business, $seen), true);

        try {
            return $build();
        } finally {
            $this->onBehalf = false;
            $this->frozen = [];
        }
    }

    /** May setup put a value in this field? */
    public function allows(Business $business, string $field, mixed $current, ?GuidedSetupSuggestion $decision = null): bool
    {
        if (isset($this->frozen[$field])) {
            return false;
        }

        $state = DB::table(self::TABLE)->where('business_id', $business->id)->where('field', $field)->first();

        // For a client, only a gap or a value setup put there itself: never something of theirs.
        if ($this->onBehalf && ! $this->isBlank($current) && $this->hash($current) !== $state?->written_hash) {
            return false;
        }

        // Never touched by anyone but setup. A field setup filled that is now empty was cleared, however it was done.
        if ($state === null || ($state->edited_at === null && ! ($state->written_hash !== null && $this->isBlank($current)))) {
            return true;
        }

        // The owner's own decision, made after the change, is fresh permission.
        return ! $this->onBehalf && $decision?->client_decided_at !== null && $state->edited_at !== null
            && ($decision->replace_existing || $decision->status === 'edited')
            && $decision->client_decided_at->getTimestamp() > \Illuminate\Support\Carbon::parse($state->edited_at)->getTimestamp();
    }

    /** A signed record of what the agency was shown. */
    public function preview(Business $business): string
    {
        return Crypt::encryptString(json_encode(['business' => (int) $business->id, 'fields' => $this->snapshot($business)]));
    }

    /** @return array<string, string>|null null when there is no preview of this Business */
    public function readPreview(Business $business, ?string $token): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $token), true);
        } catch (Throwable) {
            return null;
        }

        return (int) ($data['business'] ?? 0) === (int) $business->id ? (array) $data['fields'] : null;
    }

    /** @return list<string> */
    public function changedSince(Business $business, array $seen): array
    {
        $now = $this->snapshot($business);

        return array_values(array_filter(array_keys($now + $seen), fn (string $f) => ($now[$f] ?? null) !== ($seen[$f] ?? null)));
    }

    /** @return array<string, string> */
    public function snapshot(Business $business): array
    {
        $business = Business::query()->findOrFail($business->id);
        $location = BusinessLocation::query()->where('business_id', $business->id)->where('is_primary', true)->first();
        $theme = (array) (Website::query()->where('business_id', $business->id)->first()?->theme ?? []);
        $all = [];

        foreach ([$business, $location] as $model) {
            if ($model !== null) {
                [$prefix, $columns] = self::TRACKED[$model::class];
                foreach ($columns as $column) {
                    $all[$prefix.'.'.$column] = $this->hash($model->getAttribute($column));
                }
            }
        }

        foreach (self::BRAND as $key) {
            $all['brand.'.$key] = $this->hash($theme[$key] ?? null);
        }

        return $all;
    }

    /** Model events. Marked before the write, so a build running at the same moment cannot miss it. */
    public static function register(): void
    {
        foreach ([Business::class, BusinessLocation::class, Website::class] as $model) {
            $model::updating(fn (Model $m) => self::$writing ?: self::record($m, $m->getDirty(), false));
            $model::updated(fn (Model $m) => ! self::$writing ?: self::record($m, $m->getChanges(), true));
            $model::created(fn (Model $m) => ! self::$writing ?: self::record($m, $m->getAttributes(), true));
        }
    }

    private static function record(Model $model, array $changed, bool $bySetup): void
    {
        $businessId = (int) ($model instanceof Business ? $model->getKey() : $model->getAttribute('business_id'));
        $rows = [];
        $now = now();
        $guard = new self();

        if ($model instanceof Website) {
            if (! array_key_exists('theme', $changed)) {
                return;
            }

            $old = json_decode((string) $model->getRawOriginal('theme'), true) ?: [];
            $new = (array) $model->theme;
            $values = [];
            foreach (self::BRAND as $key) {
                if ($guard->hash($old[$key] ?? null) !== $guard->hash($new[$key] ?? null)) {
                    $values['brand.'.$key] = $new[$key] ?? null;
                }
            }
        } else {
            [$prefix, $columns] = self::TRACKED[$model::class];
            $values = [];
            foreach (array_intersect($columns, array_keys($changed)) as $column) {
                $values[$prefix.'.'.$column] = $model->getAttribute($column);
            }
        }

        foreach ($values as $field => $value) {
            if ($bySetup && $guard->isBlank($value)) {
                continue;
            }

            $rows[] = [
                'business_id' => $businessId, 'field' => $field, 'created_at' => $now, 'updated_at' => $now,
                'written_hash' => $bySetup ? $guard->hash($value) : null, 'edited_at' => $bySetup ? null : $now,
            ];
        }

        if ($rows === [] || $businessId === 0) {
            return;
        }

        try {
            DB::table(self::TABLE)->upsert($rows, ['business_id', 'field'], $bySetup ? ['written_hash', 'edited_at', 'updated_at'] : ['edited_at', 'updated_at']);
        } catch (Throwable $e) {
            // Never break an ordinary save over this (for example before the migration has run).
            Log::warning('Guided setup could not note a change.', ['business' => $businessId, 'exception' => $e::class]);
        }
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    private function hash(mixed $value): string
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;

        if ($this->isBlank($value)) {
            return '';
        }

        $sort = function (mixed $v) use (&$sort): mixed {
            if (is_array($v)) {
                array_is_list($v) ?: ksort($v);

                return array_map($sort, $v);
            }

            return $v;
        };

        return hash('sha256', (string) json_encode($sort($value)));
    }
}
