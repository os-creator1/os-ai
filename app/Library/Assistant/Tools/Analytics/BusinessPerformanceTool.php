<?php

namespace App\Library\Assistant\Tools\Analytics;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\CrmMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "How did we do this month compared with last?" Counted from recorded rows, narrowed to the Locations the actor
 * reaches, and only the measures their role lets them see.
 */
final class BusinessPerformanceTool extends BaseRead
{
    use SelectsLocations;
    use SelectsOpportunities;

    protected const KEY = 'business_performance';

    protected const TITLE = 'Compare performance with the period before';

    protected const MODULE = 'analytics';

    // The same right Home's performance figures need; each measure is narrowed further below.
    protected const PERMISSIONS = ['view_reports'];

    public function description(): string
    {
        return 'New contacts, appointments, deals won and money received for the last N days against the N days before. args: days (default 30).';
    }

    public function rules(): array
    {
        return ['days' => ['nullable', 'integer', 'min:1', 'max:365']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $days = (int) ($args['days'] ?? 30);
        $now = CarbonImmutable::now();
        $periods = [[$now->subDays($days), $now->addSecond()], [$now->subDays($days * 2), $now->subDays($days)]];
        $count = fn (callable $query): array => array_map(fn (array $p): int => (int) $query($p[0], $p[1]), $periods);
        $rows = [];
        $locations = $this->reachableLocations($context)->pluck('id')->all();

        if ($context->can('view_contact')) {
            $ids = app(ContactDirectory::class)->matchingContactIds($context->business, '', (int) $context->user->id);
            $rows[] = ['New contacts', ...$count(fn ($a, $b) => DB::table('contacts')->whereIn('id', clone $ids)->where('created_at', '>=', $a)->where('created_at', '<', $b)->count())];
            $rows[] = ['Appointments booked', ...$count(fn ($a, $b) => DB::table('appointments')->whereIn('business_location_id', $locations)->where('created_at', '>=', $a)->where('created_at', '<', $b)->count())];
        }

        if ($context->entitled('crm') && $context->can('view_contact')) {
            $won = fn ($a, $b) => $this->opportunities($context)->where('status', 'won')->where('won_at', '>=', $a)->where('won_at', '<', $b);
            $rows[] = ['Deals won', ...$count(fn ($a, $b) => $won($a, $b)->count())];
            $money = array_map(fn (array $p): string => (string) CrmMoney::format((int) $won($p[0], $p[1])->sum('value_minor'), (string) $context->business->currency_code), $periods);
            $rows[] = ['Value won', ...$money];
        }

        $facts = array_map(fn (array $r): array => ['label' => $r[0], 'value' => $r[1] . ' (before: ' . $r[2] . ')'], $rows);

        return new ToolResult(
            $this->key(),
            ['days' => $days, 'measures' => array_map(fn (array $r): array => ['measure' => $r[0], 'now' => $r[1], 'before' => $r[2]], $rows)],
            $facts,
            [],
            $rows === [] ? ['Your role does not include these figures.'] : ['Counts are what MotionGrove recorded.'],
            true,
            [],
            Blocks::list(Blocks::table(['Measure', 'Last ' . $days . ' days', 'The ' . $days . ' before'], $rows, 'Performance')),
        );
    }
}
