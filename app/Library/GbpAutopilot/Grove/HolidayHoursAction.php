<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Models\Business;
use Illuminate\Support\Carbon;

/** "Prepare holiday opening hours." */
final class HolidayHoursAction extends ProfileChangeAction
{
    protected const KEY = 'gbp_holiday_hours';

    protected const TITLE = 'Set Google holiday hours';

    protected const FIELD = 'special_hours';

    public function description(): string
    {
        return 'Prepare holiday or special opening hours for given dates on the Google profile. Ask for the dates and times if not given. args: client (business name, optional), dates (list of {date YYYY-MM-DD, closed true/false, open HH:MM, close HH:MM}).';
    }

    public function rules(): array
    {
        return ['client' => ['nullable', 'string', 'max:120'], 'dates' => ['nullable', 'array', 'max:20'],
            'dates.*.date' => ['required_with:dates', 'date_format:Y-m-d', 'after_or_equal:today'],
            'dates.*.closed' => ['nullable', 'boolean'], 'dates.*.open' => ['nullable', 'date_format:H:i'], 'dates.*.close' => ['nullable', 'date_format:H:i']];
    }

    protected function input(AssistantContext $context, Business $business, array $args): array
    {
        $audit = ProfileAudit::latest((int) $business->id);
        if ($audit !== null && empty($audit['profile']['regularHours']['periods'])) {
            throw new AssistantActionRefused('no_regular_hours', 'Google only accepts special hours once regular opening hours are set. Set those first.');
        }
        $value = [];
        $shown = [];
        foreach ($args['dates'] ?? [] as $d) {
            $closed = (bool) ($d['closed'] ?? false);
            if (! $closed && (! isset($d['open']) || ! isset($d['close']))) {
                throw new AssistantMissingInformation(['What opening and closing time on '.$d['date'].', or is it closed?']);
            }
            $value[] = ['date' => $d['date'], 'closed' => $closed] + ($closed ? [] : ['open' => $d['open'], 'close' => $d['close']]);
            $shown[] = Carbon::parse($d['date'])->format('D j M').': '.($closed ? 'closed' : $d['open'].' to '.$d['close']);
        }
        if ($value === []) {
            throw new AssistantMissingInformation(['Which dates need holiday hours, and are you closed or what times are you open on each?']);
        }

        return [$value, implode('; ', $shown)];
    }
}
