<?php

namespace App\Library\Assistant\Tools\Business;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Business\BusinessKnowledgeProfileManager;
use App\Library\Business\BusinessLocationManager;

/** Opening hours for one Location, merged over what is already saved so an unmentioned day never changes. */
final class UpdateOpeningHoursTool extends BaseAction
{
    use SelectsLocations;

    protected const KEY = 'update_opening_hours';

    protected const TITLE = 'Change opening hours';

    protected const MODULE = 'business';

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function __construct(private readonly BusinessKnowledgeProfileManager $profiles, private readonly BusinessLocationManager $locations)
    {
    }

    public function available(AssistantContext $context): bool
    {
        return $this->locations->canManage((int) $context->user->id, $context->business);
    }

    public function description(): string
    {
        return 'Change opening hours. args: days (list of weekday names or "weekdays","weekend","every day"), open (HH:MM), close (HH:MM), closed (true to mark those days closed), location (name, only if more than one).';
    }

    public function rules(): array
    {
        return [
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['required', 'string', 'max:12'],
            'open' => ['nullable', 'date_format:H:i'],
            'close' => ['nullable', 'date_format:H:i'],
            'closed' => ['nullable', 'boolean'],
            'location' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $closed = (bool) ($args['closed'] ?? false);

        if (! $closed && (! isset($args['open']) || ! isset($args['close']))) {
            throw new AssistantMissingInformation(['What are the opening and closing times?']);
        }

        if (! $closed && $args['close'] <= $args['open']) {
            throw new AssistantMissingInformation(['The closing time has to be after the opening time. What should they be?']);
        }

        $days = [];

        foreach ($args['days'] as $day) {
            $day = mb_strtolower(trim($day));
            $expanded = match (true) {
                $day === 'weekdays' => array_slice(self::DAYS, 0, 5),
                $day === 'weekend' || $day === 'weekends' => ['saturday', 'sunday'],
                in_array($day, ['every day', 'everyday', 'all', 'daily'], true) => self::DAYS,
                in_array($day, self::DAYS, true) => [$day],
                default => throw new AssistantMissingInformation(["I didn't understand the day \"{$day}\". Which days?"]),
            };
            $days = array_merge($days, $expanded);
        }

        $days = array_values(array_intersect(self::DAYS, $days));
        $location = $this->oneLocation($context, $args['location'] ?? null);
        $current = is_array($location->hours) ? $location->hours : [];
        $hours = [];
        $lines = [$this->line('Location', (string) $location->name)];

        foreach (self::DAYS as $day) {
            $periods = array_values(array_map(fn (array $p): array => ['open' => $p['open'], 'close' => $p['close']], (array) ($current[$day] ?? [])));

            if (in_array($day, $days, true)) {
                $next = $closed ? [] : [['open' => $args['open'], 'close' => $args['close']]];
                $lines[] = $this->line(ucfirst($day), $this->describe($periods) . ' → ' . $this->describe($next));
                $periods = $next;
            }

            $hours[$day] = $periods;
        }

        if (isset($current['notes'])) {
            $hours['notes'] = (string) $current['notes'];
        }

        return new ActionPreview(
            title: 'Change opening hours',
            lines: $lines,
            effects: ['Your saved hours change. Google Business Profile is not updated by this.'],
            recipients: [],
            cost: null,
            resolved: ['location_uid' => (string) $location->uid, 'hours' => $hours],
            confirmLabel: 'Save hours',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return (array) $this->locationByUid($context, (string) $resolved['location_uid'])->hours;
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $location = $this->locationByUid($context, (string) $resolved['location_uid']);

        try {
            $this->profiles->updateLocationHours($context->business, $location, $resolved['hours'], 'manual_edit', (int) $context->user->id, true);
        } catch (\Illuminate\Validation\ValidationException|\InvalidArgumentException $e) {
            throw new AssistantActionRefused('hours_refused', 'Those hours could not be saved.');
        }

        return new ActionOutcome('Opening hours were updated.');
    }

    private function describe(array $periods): string
    {
        return $periods === [] ? 'closed' : implode(', ', array_map(fn (array $p): string => $p['open'] . '–' . $p['close'], $periods));
    }
}
