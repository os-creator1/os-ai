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

    /** A signal that reads a second module (payments, calendar, a sending channel) needs that module too. */
    protected function featureAllowed(Business $business, PlatformFeature $feature): bool
    {
        return $business->workspace !== null
            && (app(EntitlementManager::class)->snapshotBusinessFeatureDecisions($business->workspace, $business, [$feature->value], 0)[$feature->value]->allowed ?? false);
    }

    abstract protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void;

    public function read(Business $business, CarbonImmutable $now, GrowthThresholds $thresholds): GrowthFactSet
    {
        $facts = new SignalFacts();
        $this->collect($business, $now, $facts);

        return GrowthFactSet::available($this->domain(), $facts->toArray());
    }
}
