<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Growth\GrowthFactReader;
use App\Library\Growth\GrowthFactSet;
use App\Library\Growth\GrowthThresholds;
use App\Library\Insights\InsightThresholds;
use App\Models\Business;
use Carbon\CarbonImmutable;

/** Base for the intelligence readers: bounded queries, one SignalFacts, no provider or AI call. */
abstract class SignalReader implements GrowthFactReader
{
    /** Most rows any single query loads. */
    protected const ROW_CAP = 2000;

    public function __construct(protected readonly InsightThresholds $limits)
    {
    }

    /** Signals that read payments and signatures also need the module that owns them. */
    protected function paymentsAllowed(Business $business): bool
    {
        $key = PlatformFeature::PaymentsContracts->value;

        return $business->workspace !== null
            && (app(EntitlementManager::class)->snapshotBusinessFeatureDecisions($business->workspace, $business, [$key], 0)[$key]->allowed ?? false);
    }

    abstract protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void;

    public function read(Business $business, CarbonImmutable $now, GrowthThresholds $thresholds): GrowthFactSet
    {
        $facts = new SignalFacts();
        $this->collect($business, $now, $facts);

        return GrowthFactSet::available($this->domain(), $facts->toArray());
    }
}
