<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ExecutionRefused;
use App\Models\User;
use App\Models\Workspace;

/** The Google Business Profile actions, and the one door they are run through. Off unless GBP_AI_ACTIONS_ENABLED. */
final class Catalog
{
    private const ACTIONS = [PreparePosts::class, ChangeOpeningHours::class, UnansweredReviews::class, CompetitorGaps::class, DraftServiceDescriptions::class,
        ScheduleMonth::class, SetHolidayHours::class, ImproveDescription::class];

    public function __construct(private readonly AgencySeoContext $context) {}

    public static function enabled(): bool
    {
        return (bool) config('gbp_autopilot.ai_actions.enabled');
    }

    /** @return list<array{name: string, description: string, parameters: array<string, mixed>, confirm: bool}> */
    public function describe(): array
    {
        return self::enabled() ? array_map(fn (GbpAction $a): array => ['name' => $a->name(), 'description' => $a->description(),
            'parameters' => $a->parameters(), 'confirm' => $a->prepares()], $this->actions()) : [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws ExecutionRefused
     */
    public function run(User $actor, Workspace $agency, string $name, array $arguments = []): array
    {
        if (! self::enabled()) {
            throw new ExecutionRefused('Google Business Profile actions are not switched on.');
        }
        if (! $this->context->eligible($agency) || ! $this->context->hasAuthority((int) $actor->id, $agency)) {
            throw new ExecutionRefused('You do not manage this agency\'s clients.');
        }
        foreach ($this->actions() as $action) {
            if ($action->name() === $name) {
                return $action->run($actor, $agency, $arguments);
            }
        }

        throw new ExecutionRefused('There is no such action.');
    }

    /** @return list<GbpAction> */
    private function actions(): array
    {
        return array_map(fn (string $class): GbpAction => app($class), self::ACTIONS);
    }
}
