<?php

namespace App\Library\Assistant\Tools\Calendar;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Calendar\BookingTypeManager;
use App\Library\Calendar\CalendarScheduleService;
use App\Library\Calendar\PublicSlotFinder;

/** Free times on one day, computed by the same slot finder the public booking page uses. */
final class AvailabilityTool extends BaseRead
{
    protected const KEY = 'find_availability';

    protected const TITLE = 'Find availability';

    protected const MODULE = 'calendar';

    protected const PERMISSIONS = ['access_backend'];

    protected const FEATURES = ['calendar'];

    public function __construct(
        private readonly CalendarScheduleService $schedule,
        private readonly BookingTypeManager $types,
        private readonly PublicSlotFinder $slots,
    ) {
    }

    public function description(): string
    {
        return 'Free appointment times on one day. args: date (YYYY-MM-DD), service (booking type name, optional).';
    }

    public function rules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d'], 'service' => ['nullable', 'string', 'max:120']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $tz = $context->timezone();
        $out = [];
        $facts = [];

        foreach ($this->schedule->accessibleLocations($context->business, (int) $context->user->id) as $location) {
            foreach ($this->types->forLocation($location)->filter(fn ($t) => $t->isActive()) as $type) {
                if (isset($args['service']) && ! str_contains(mb_strtolower((string) $type->name), mb_strtolower((string) $args['service']))) {
                    continue;
                }

                $staff = $type->staff()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
                $free = $staff === [] ? [] : $this->slots->slotsForDay($location, $type, $staff, (string) $args['date'], $tz, $tz);
                $labels = array_slice(array_values(array_unique(array_column($free, 'label'))), 0, 12);
                $out[] = ['service' => (string) $type->name, 'location' => (string) $location->name, 'free_times' => $labels];
                $facts[] = ['label' => $type->name . ' (' . ($location->name ?: 'Main') . ')', 'value' => $labels === [] ? 'No free times' : implode(', ', array_slice($labels, 0, 6))];

                if (count($out) >= 4) {
                    break 2;
                }
            }
        }

        $url = $this->url($context, 'customer.workspaces.businesses.calendar.index');

        return new ToolResult(
            $this->key(),
            ['date' => $args['date'], 'time_zone' => $tz, 'services' => $out],
            $facts,
            $url === null ? [] : [['label' => 'Open calendar', 'url' => $url]],
            $out === [] ? ['There is no active booking type to check availability for.'] : [],
            blocks: Blocks::list(Blocks::table(['Service', 'Location', 'Free times'], array_map(fn (array $o): array => [$o['service'], $o['location'], $o['free_times'] === [] ? 'None' : implode(', ', $o['free_times'])], $out), (string) $args['date'])),
        );
    }
}
