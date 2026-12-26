<?php

namespace App\Library\Assistant\Agency\Operations;

/** "Change Snap Booth Co's Google hours on Saturday to 10:00–14:00." */
final class GoogleOpeningHours extends GoogleForOneClient
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function key(): string
    {
        return 'agency_change_google_hours';
    }

    public function title(): string
    {
        return 'Change Google opening hours';
    }

    public function description(): string
    {
        return 'Prepare new Google opening hours for one client. args: days (weekday names), open and close (24-hour HH:MM; leave both out for closed).';
    }

    public function rules(): array
    {
        return parent::rules() + [
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['required', 'string', 'in:' . implode(',', self::DAYS)],
            'open' => ['nullable', 'date_format:H:i', 'required_with:close'],
            'close' => ['nullable', 'date_format:H:i', 'required_with:open'],
        ];
    }

    protected function action(): string
    {
        return 'gbp_change_hours';
    }

    protected function catalogueArguments(array $args): array
    {
        $periods = empty($args['open']) ? [] : [['open' => $args['open'], 'close' => $args['close']]];

        return ['days' => array_fill_keys(array_values(array_unique($args['days'])), $periods)];
    }

    protected function line(array $args): string
    {
        return ucfirst(implode(', ', array_unique($args['days']))) . ': ' . (empty($args['open']) ? 'Closed' : $args['open'] . '–' . $args['close']);
    }
}
