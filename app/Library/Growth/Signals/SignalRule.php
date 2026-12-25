<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Library\Growth\GrowthFactSnapshot;
use App\Library\Growth\GrowthRuleDefinition;
use App\Library\Growth\Rules\AbstractGrowthRule;
use Closure;

/**
 * A rule whose detection already happened in its reader: it turns one signal's
 * evidence into findings with fixed ranks. These rules never feed the Growth
 * Score (definition->scored = false), so existing scores keep their meaning.
 */
final class SignalRule extends AbstractGrowthRule
{
    /**
     * @param  Closure(array<string, mixed>): string  $headline
     */
    public function __construct(
        private readonly GrowthRuleDefinition $definition,
        public readonly string $signal,
        private readonly int $impact,
        private readonly int $urgency,
        private readonly int $effort,
        private readonly float $confidence,
        private readonly Closure $headline,
    ) {
    }

    public function definition(): GrowthRuleDefinition
    {
        return $this->definition;
    }

    protected function detect(GrowthFactSnapshot $facts): array
    {
        $out = [];

        foreach ($facts->set($this->definition->domain)->get('signals', [])[$this->signal] ?? [] as $locationKey => $evidence) {
            if ((int) ($evidence['count'] ?? 0) < 1) {
                continue;
            }

            $out[(int) $locationKey] = [
                'impact' => $this->impact,
                'urgency' => $this->urgency,
                'effort' => $this->effort,
                'confidence' => $this->confidence,
                'evidence' => $evidence,
            ];
        }

        return $out;
    }

    protected function population(GrowthFactSnapshot $facts): int
    {
        return (int) ($facts->set($this->definition->domain)->get('population', [])[$this->signal] ?? 0);
    }

    public function headline(array $evidence): string
    {
        return ($this->headline)($evidence);
    }
}
