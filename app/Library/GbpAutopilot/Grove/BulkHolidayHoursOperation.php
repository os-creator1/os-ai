<?php

namespace App\Library\GbpAutopilot\Grove;

/** "All my clients are closed on 25 December." */
final class BulkHolidayHoursOperation extends BulkOperation
{
    protected const OPERATION = 'holiday_hours';

    public function description(): string
    {
        return 'Prepare holiday hours on one date for every eligible client. args: date (YYYY-MM-DD), closed, or open and close (HH:MM).';
    }

    public function rules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d'], 'closed' => ['nullable', 'boolean'],
            'open' => ['nullable', 'date_format:H:i', 'required_with:close'], 'close' => ['nullable', 'date_format:H:i', 'required_with:open']];
    }

    protected function arguments(array $args): array
    {
        // Never assumed: without "closed" or both times the client is refused.
        $closed = (bool) ($args['closed'] ?? false);

        return ['dates' => [['date' => $args['date'] ?? '', 'closed' => $closed] + ($closed ? [] : ['open' => $args['open'] ?? null, 'close' => $args['close'] ?? null])]];
    }
}
