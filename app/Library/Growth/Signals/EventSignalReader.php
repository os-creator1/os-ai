<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Entitlement\EntitlementManager;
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

    public function __construct(
        InsightThresholds $limits,
        private readonly EventIntelligence $events,
        private readonly EventRecords $records,
        private readonly EntitlementManager $entitlements,
    ) {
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

        $upcoming = $this->records->upcoming($business, $now, 30);

        if ($upcoming->isEmpty()) {
            return;
        }

        $payments = $business->workspace !== null && ($this->entitlements->snapshotBusinessFeatureDecisions(
            $business->workspace, $business, [PlatformFeature::PaymentsContracts->value], 0,
        )[PlatformFeature::PaymentsContracts->value]->allowed ?? false);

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
}
