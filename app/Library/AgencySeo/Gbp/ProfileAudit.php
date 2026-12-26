<?php

namespace App\Library\AgencySeo\Gbp;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleOperationType;
use App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException;
use App\Library\GbpPublishing\GbpPublishDrafter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpResourceName;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileConnectionManager;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileOperationLedger;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads the verified, connected Google profile and keeps the result for the planner. Read-only: nothing on Google is
 * changed here. A part Google will not return is recorded as unavailable, never as empty.
 */
final class ProfileAudit
{
    public const FRESH_DAYS = 14;

    public function __construct(
        private readonly GbpProfileClient $client,
        private readonly GoogleBusinessProfileConnectionManager $connections,
        private readonly GbpPublisher $publisher,
        private readonly GbpPublishDrafter $drafter,
        private readonly GoogleBusinessProfileOperationLedger $ledger,
        private readonly GoogleBusinessProfileCallBudget $budget,
    ) {}

    /** @return array{0: BusinessGoogleConnection, 1: BusinessGoogleLocation}|null the connected, verified location */
    public function writable(Business $business): ?array
    {
        $binding = BusinessGoogleLocation::query()->where('business_id', $business->id)->where('has_voice_of_merchant', true)->orderBy('id')->first();
        $connection = $binding ? BusinessGoogleConnection::query()->where('product', GoogleConnectionProduct::BusinessProfile->value)->find($binding->business_google_connection_id) : null;

        return $connection !== null && $connection->isActive() && (int) $connection->business_id === (int) $business->id ? [$connection, $binding] : null;
    }

    /**
     * Runs Google calls as one recorded operation, so they count against the Business's hourly call budget like every
     * other Google call.
     *
     * @template T
     *
     * @param  Closure(string):T  $work  receives an access token
     * @return T
     */
    public function operate(BusinessGoogleConnection $connection, BusinessGoogleLocation $binding, GoogleOperationType $type, string $summary, Closure $work): mixed
    {
        $operation = $this->ledger->open((int) $binding->business_id, $type, null, (int) $binding->id, $summary);
        try {
            $result = $this->budget->withinOperation($connection, $operation, fn () => $work($this->connections->accessTokenFor($connection)));
        } catch (GoogleBusinessProfileProviderException $e) {
            $this->ledger->fail($operation, $e, $summary);

            throw $e;
        } catch (\Throwable $e) {
            $this->ledger->failLocally($operation, 'not_completed', $summary);

            throw $e;
        }
        $this->ledger->succeed($operation, $summary);

        return $result;
    }

    /** Whether MotionGrove has written to the profile since it was last read, so the stored copy is out of date. */
    public static function outdated(int $businessId): bool
    {
        $read = DB::table('agency_seo_gbp_audits')->where('business_id', $businessId)->value('fetched_at');
        $written = DB::table('gbp_change_notices')->where('business_id', $businessId)->where('ref', 'not like', 'item:%')->max('occurred_at');

        return $read !== null && $written !== null && $written >= $read;
    }

    /** @return bool whether an audit was stored */
    public function run(Business $business): bool
    {
        if (($pair = $this->writable($business)) === null) {
            return false;
        }
        [$connection, $binding] = $pair;
        $location = (string) $binding->provider_location_resource_name;
        $parent = GbpResourceName::location((string) $binding->provider_account_resource_name, $location);
        try {
            $data = $this->operate($connection, $binding, GoogleOperationType::GbpProfileRead, 'Reading the profile for an audit', function (string $token) use ($location, $parent): array {
                $data = ['profile' => $this->client->profile($token, $location)];
                $title = trim((string) ($data['profile']['title'] ?? ''));
                $city = (string) ($data['profile']['storefrontAddress']['locality'] ?? '');
                foreach ([
                    'action_links' => fn () => $this->client->actionLinks($token, $location),
                    'attributes' => fn () => $this->client->attributes($token, $location),
                    'media' => fn () => $parent === null ? null : $this->client->media($token, $parent),
                    'similar' => fn () => $title === '' ? [] : array_map(fn (array $g): array => [
                        'title' => (string) ($g['location']['title'] ?? ''), 'place_id' => (string) ($g['location']['metadata']['placeId'] ?? ''),
                        'address' => implode(', ', array_filter(array_merge((array) ($g['location']['storefrontAddress']['addressLines'] ?? []), [$g['location']['storefrontAddress']['locality'] ?? null]))),
                    ], $this->client->similar($token, trim($title.' '.$city))),
                ] as $key => $read) {
                    try {
                        $data[$key] = $read();
                    } catch (\Throwable) {
                        $data[$key] = null;
                    }
                }

                return $data;
            });
        } catch (\Throwable $e) {
            Log::warning('Agency SEO profile audit failed.', ['business_id' => $business->id, 'exception' => $e::class]);

            return false;
        }
        // Review text stays in the existing publishing queue; only counts are kept here.
        try {
            $reviews = $this->publisher->recentReviews($binding);
            $data['reviews'] = ['count' => count($reviews), 'unanswered' => count(array_filter($reviews, fn ($r) => ! $r->hasReply)),
                'low' => count(array_filter($reviews, fn ($r) => $r->rating > 0 && $r->rating <= 3))];
        } catch (\Throwable) {
            $reviews = [];
            $data['reviews'] = null;
        }
        $written = app(\App\Library\AgencySeo\AgencySeoContext::class)->whileServing((int) $business->id, null, function () use ($business, $binding, $data): void {
            app(\App\Library\GbpAutopilot\ProfileHistory::class)->record($business, $binding, (array) $data['profile']);
            DB::table('agency_seo_gbp_audits')->updateOrInsert(['business_id' => $business->id],
                ['business_google_location_id' => $binding->id, 'data' => json_encode($data), 'fetched_at' => now()]);
        });
        if (! $written) {
            return false;
        }

        // Unanswered reviews become drafts in the existing publishing queue (one per review, ever).
        $this->drafter->draftReplies($business, $binding, $reviews);

        return true;
    }

    /** @return array<string, mixed>|null the last audit, when recent enough to act on */
    public static function latest(int $businessId): ?array
    {
        $row = DB::table('agency_seo_gbp_audits')->where('business_id', $businessId)->where('fetched_at', '>=', now()->subDays(self::FRESH_DAYS))->first();

        return $row === null ? null : (array) json_decode($row->data, true) + ['location_id' => (int) $row->business_google_location_id, 'fetched_at' => $row->fetched_at];
    }
}
