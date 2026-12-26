<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Models\Business;

/** "Change our Saturday opening hours." (Google profile; the recorded hours follow once Google confirms.) */
final class ChangeHoursAction extends ProfileChangeAction
{
    protected const KEY = 'gbp_change_hours';

    protected const TITLE = 'Change Google opening hours';

    protected const FIELD = 'hours';

    public function description(): string
    {
        return 'Prepare new Google Business Profile opening hours for named weekdays. args: client (business name, optional), days (list of weekdays), open and close (24h HH:MM), closed (true if closed).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120'], 'days' => ['nullable', 'array', 'max:7'],
            'days.*' => ['string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'open' => ['nullable', 'date_format:H:i'], 'close' => ['nullable', 'date_format:H:i'], 'closed' => ['nullable', 'boolean']];
    }

    protected function input(AssistantContext $context, Business $business, array $args): array
    {
        $closed = (bool) ($args['closed'] ?? false);
        if (($args['days'] ?? []) === [] || (! $closed && (! isset($args['open']) || ! isset($args['close'])))) {
            throw new AssistantMissingInformation(['Which days, and what opening and closing times (or closed)?']);
        }
        $value = [];
        foreach ($args['days'] as $day) {
            $value[$day] = $closed ? [] : [['open' => $args['open'], 'close' => $args['close']]];
        }

        return [$value, implode(', ', array_map('ucfirst', $args['days'])).': '.($closed ? 'Closed' : $args['open'].' to '.$args['close'])];
    }
}
