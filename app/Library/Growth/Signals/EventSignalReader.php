<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Insights\Events\EventIntelligence;
use App\Library\Insights\Events\EventRecords;
use App\Library\Insights\InsightThresholds;
use App\Models\Business;
use Carbon\CarbonImmutable;

/** Booked events in the next 30 days that are not ready. Silent for businesses that do not record event dates. */
final class EventSignalReader extends SignalReader
{
    /** Signals that read payments and signatures, which belong to Payments & Contracts. */
    public const PAYMENT_TYPES = ['events.without_payment:v1', 'events.unsigned_contract:v1'];

    public function __construct(InsightThresholds $limits, private readonly EventIntelligence $events, private readonly EventRecords $records)
    {
        parent::__construct($limits);
    }

    public function domain(): string
    {
        return 'events';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::Crm;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        if (! $this->events->applies($business)) {
            return;
        }

        if ($this->featureAllowed($business, PlatformFeature::Calendar)) {
            $this->openWeekends($business, $now, $facts);
        }
        $this->rebooking($business, $now, $facts);

        $upcoming = $this->records->upcoming($business, $now, 30);

        if ($upcoming->isEmpty()) {
            return;
        }

        $payments = $this->featureAllowed($business, PlatformFeature::PaymentsContracts);

        foreach ([
            'missing_venue' => $this->records->missingVenue($business, $upcoming),
            'without_payment' => $payments ? $this->records->withoutPayment($business, $upcoming) : null,
            'unsigned_contract' => $payments ? $this->records->unsignedContract($business, $upcoming) : null,
        ] as $signal => $found) {
            if ($found === null) {
                continue;
            }

            $facts->population($signal, $upcoming->count());

            foreach ($found as $event) {
                $facts->hit($signal, $event->location_id, $event->uid);
            }
        }
    }

    /** Event days in the next 30 that someone can work and nothing is booked on. */
    private function openWeekends(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $open = $this->events->openDates($business, $now, 30);
        $facts->population('open_saturdays', $open['of']);

        if ($open['open'] > 0) {
            $facts->put('open_saturdays', 0, ['count' => $open['open'], 'working_days' => $open['of'], 'dates' => $open['dates'], 'window_days' => 30, 'uids' => []]);
        }
    }

    private function rebooking(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $deals = $this->events->rebookCandidates($business, $now);
        $facts->population('rebook_last_year', $deals->count());

        foreach ($deals as $deal) {
            $facts->hit('rebook_last_year', $deal->location_id, $deal->uid);
        }
    }
}
