<?php

namespace App\Library\OwnerApp\Health;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\Website\WebsiteDomainStatus;
use App\Library\PlatformOwner\PlatformProviderReadiness;
use App\Models\AgencyClientSubscriptionEvent;
use App\Models\AiUsageLedgerEntry;
use App\Models\AutomationExecution;
use App\Models\AutomationStepRun;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessMessagingProvisioningIncident;
use App\Models\BusinessPaymentEvent;
use App\Models\BusinessVoiceCall;
use App\Models\ChatBoxMessage;
use App\Models\PaymentProviderEvent;
use App\Models\PlatformSubscriptionEvent;
use App\Models\WebsiteDomain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Actionable platform health, from the platform's own records. No provider is called, so "provider problems" are
 * configuration gaps and recorded failures, not a provider status feed. Every check is isolated: one that cannot run
 * reports `unknown` instead of looking healthy.
 */
class OwnerHealth
{
    private const ITEMS = 8;

    public function __construct(private readonly PlatformProviderReadiness $readiness)
    {
    }

    public function report(): array
    {
        $since = now()->subDay();
        $checks = [
            $this->check('scheduler', 'Scheduler', fn () => $this->scheduler()),
            $this->check('queue', 'Queue', fn () => $this->queue()),
            $this->check('failed_jobs', 'Failed jobs', fn () => $this->failedJobs()),
            $this->check('automations', 'Failed automations (24h)', fn () => $this->simple(
                AutomationExecution::query()->where('status', 'failed')->where('updated_at', '>=', $since)->count()
                + AutomationStepRun::query()->where('status', 'failed')->where('updated_at', '>=', $since)->count(), [])),
            $this->check('google', 'Google connections', fn () => $this->google()),
            $this->check('messaging', 'SMS and calling (24h)', fn () => $this->messaging($since)),
            $this->check('domains', 'Website domains', fn () => $this->domains()),
            $this->check('ssl', 'SSL certificates', fn () => $this->certificates()),
            $this->check('providers', 'Provider configuration', fn () => $this->providers()),
            $this->check('spending', 'AI spending', fn () => $this->spending()),
            $this->check('webhooks', 'Failed webhooks (7 days)', fn () => $this->webhooks()),
            $this->check('errors', 'Recent application errors', fn () => $this->errors()),
            $this->check('grants', 'Temporary access overdue', fn () => $this->overdueGrants()),
        ];

        return [
            'generated_at' => now()->toIso8601String(),
            'problems' => count(array_filter($checks, fn ($c) => in_array($c['status'], ['warning', 'critical'], true))),
            'checks' => $checks,
        ];
    }

    private function check(string $key, string $label, callable $run): array
    {
        try {
            return ['key' => $key, 'label' => $label] + $run();
        } catch (Throwable $e) {
            report($e);

            return ['key' => $key, 'label' => $label, 'status' => 'unknown', 'summary' => 'This check could not run.', 'count' => null, 'items' => []];
        }
    }

    private function result(string $status, string $summary, ?int $count = null, array $items = []): array
    {
        return compact('status', 'summary', 'count', 'items');
    }

    private function simple(int $count, array $items, string $status = 'warning'): array
    {
        return $this->result($count === 0 ? 'ok' : $status, $count === 0 ? 'None' : $count . ' need attention', $count, $items);
    }

    private function item(string $title, ?string $detail = null, $at = null, ?array $retry = null): array
    {
        return ['title' => $title, 'detail' => $detail, 'at' => $at === null ? null : CarbonImmutable::parse($at)->toIso8601String(), 'retry' => $retry];
    }

    private function scheduler(): array
    {
        $beat = DB::table('owner_heartbeats')->where('name', 'scheduler')->value('beat_at');

        if ($beat === null) {
            return $this->result('unknown', 'No heartbeat recorded yet. Check that the Forge scheduler runs.');
        }

        $age = (int) CarbonImmutable::parse($beat)->diffInMinutes(now(), true);

        return $this->result($age > 5 ? 'critical' : 'ok', $age > 5 ? 'Last ran ' . $age . ' minutes ago.' : 'Running.');
    }

    private function queue(): array
    {
        if (config('queue.default') !== 'database') {
            return $this->result('unknown', 'The queue is not database-backed, so its depth is not visible here.');
        }

        $count = DB::table('jobs')->count();
        $oldest = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', time())->min('available_at');
        $age = $oldest === null ? 0 : (int) floor((time() - (int) $oldest) / 60);

        return $this->result($age > 15 ? 'critical' : 'ok', $count . ' waiting' . ($age > 0 ? ', oldest ' . $age . ' min' : ''), $count);
    }

    private function failedJobs(): array
    {
        $count = DB::table('failed_jobs')->count();
        $items = DB::table('failed_jobs')->orderByDesc('id')->limit(self::ITEMS)->get(['payload', 'exception', 'failed_at', 'queue'])
            ->map(fn ($j) => $this->item(
                class_basename((string) (json_decode($j->payload, true)['displayName'] ?? 'Job')),
                SensitiveText::clean(strtok((string) $j->exception, "\n") ?: ''),
                $j->failed_at,
            ))->all();

        return $this->simple($count, $items);
    }

    private function google(): array
    {
        $broken = BusinessGoogleConnection::query()->whereIn('product', array_column(GoogleConnectionProduct::cases(), 'value'))
            ->whereNotNull('failure_classification');

        return $this->simple((clone $broken)->count(), (clone $broken)->with('business:id,name')->orderByDesc('updated_at')->limit(self::ITEMS)->get()
            ->map(fn ($c) => $this->item((string) ($c->business?->name ?? 'Business'), (string) ($c->failure_classification instanceof \BackedEnum ? $c->failure_classification->value : $c->failure_classification), $c->updated_at))->all());
    }

    private function messaging($since): array
    {
        $sms = ChatBoxMessage::query()->whereIn('send_status', ['failed', 'delivery_failed'])->where('created_at', '>=', $since)->count();
        $calls = BusinessVoiceCall::query()->where('status', BusinessVoiceCall::STATUS_FAILED)->where('created_at', '>=', $since)->count();
        $incidents = BusinessMessagingProvisioningIncident::query()->unresolved()->count();
        $total = $sms + $calls + $incidents;

        return $this->result($total === 0 ? 'ok' : 'warning', $sms . ' failed messages, ' . $calls . ' failed calls, ' . $incidents . ' provisioning incidents', $total);
    }

    private function domains(): array
    {
        $failed = WebsiteDomain::query()->where('status', WebsiteDomainStatus::Failed->value);

        return $this->simple((clone $failed)->count(), (clone $failed)->orderByDesc('updated_at')->limit(self::ITEMS)->get()
            ->map(fn ($d) => $this->item((string) $d->domain, SensitiveText::clean((string) $d->failure_reason), $d->updated_at, ['kind' => 'website_domain', 'id' => $d->id]))->all());
    }

    private function certificates(): array
    {
        if (! config('owner.ssl_probe_enabled')) {
            return $this->result('unknown', 'Certificate checks are turned off (OWNER_APP_SSL_PROBE_ENABLED).');
        }

        if (DB::table('owner_domain_certificates')->doesntExist()) {
            return $this->result('unknown', 'No domain has been checked yet.');
        }

        $rows = DB::table('owner_domain_certificates as c')->join((new WebsiteDomain)->getTable() . ' as d', 'd.id', '=', 'c.website_domain_id')
            ->where('d.status', WebsiteDomainStatus::Active->value)
            ->where(fn ($q) => $q->whereNull('c.expires_at')->orWhere('c.expires_at', '<=', now()->addDays(14)));
        $count = (clone $rows)->count();
        $expired = (clone $rows)->where('c.expires_at', '<=', now())->exists();

        return $this->simple($count, (clone $rows)->orderBy('c.expires_at')->limit(self::ITEMS)->get(['d.domain', 'c.expires_at', 'c.error'])
            ->map(fn ($r) => $this->item((string) $r->domain, $r->expires_at === null ? 'No valid certificate could be read' : 'Expires', $r->expires_at))->all(),
            $expired ? 'critical' : 'warning');
    }

    private function providers(): array
    {
        $bad = array_values(array_filter($this->readiness->all(), fn ($p) => $p['state'] !== PlatformProviderReadiness::CONNECTED));
        $attention = count(array_filter($bad, fn ($p) => $p['state'] === PlatformProviderReadiness::ATTENTION));

        return $this->result($attention > 0 ? 'warning' : 'ok', $attention > 0 ? $attention . ' need attention' : 'No inconsistencies', $attention,
            array_map(fn ($p) => $this->item($p['name'], $p['label'] . ($p['detail'] ? ': ' . $p['detail'] : '')), $bad));
    }

    private function spending(): array
    {
        $cost = fn ($a, $b) => (int) AiUsageLedgerEntry::query()->where('created_at', '>=', $a)->where('created_at', '<', $b)->sum('actual_cost_microusd');
        $today = $cost(now()->subDay(), now()->addMinute());
        $average = $cost(now()->subDays(15), now()->subDay()) / 14;
        $spike = $today > (int) config('owner.spend_spike_floor_microusd') && $today > $average * (float) config('owner.spend_spike_multiple');

        return $this->result($spike ? 'warning' : 'ok', sprintf('Last 24h $%.2f, 14-day daily average $%.2f', $today / 1e6, $average / 1e6));
    }

    private function webhooks(): array
    {
        $since = now()->subDays(7);
        $platform = PlatformSubscriptionEvent::query()->where('state', 'failed')->where('created_at', '>=', $since);
        $count = (clone $platform)->count()
            + PaymentProviderEvent::query()->where('state', 'failed')->where('created_at', '>=', $since)->count()
            + AgencyClientSubscriptionEvent::query()->where('state', 'failed')->where('created_at', '>=', $since)->count()
            + BusinessPaymentEvent::query()->where('state', 'failed')->where('created_at', '>=', $since)->count();

        return $this->simple($count, (clone $platform)->orderByDesc('id')->limit(self::ITEMS)->get()
            ->map(fn ($e) => $this->item((string) $e->event_type, SensitiveText::clean((string) $e->last_error), $e->created_at, ['kind' => 'billing_event', 'id' => $e->id]))->all());
    }

    /** Message lines only (no stack traces or context), from the tail of the newest application log. */
    private function errors(): array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        if ($files === []) {
            return $this->result('unknown', 'No application log file is available.');
        }

        $handle = fopen($files[0], 'rb');
        $size = filesize($files[0]);
        fseek($handle, max(0, $size - 262_144));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);
        preg_match_all('/^\[(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $tail, $matches, PREG_SET_ORDER);
        $recent = array_filter($matches, fn ($m) => CarbonImmutable::parse($m[1], config('app.timezone'))->gt(now()->subDay()));
        $items = array_map(fn ($m) => $this->item(SensitiveText::clean((string) preg_replace('/ \{".*$/', '', $m[3])), $m[2], CarbonImmutable::parse($m[1], config('app.timezone'))),
            array_slice(array_reverse($recent), 0, self::ITEMS));

        return $this->simple(count($recent), $items);
    }

    private function overdueGrants(): array
    {
        return $this->simple(DB::table('owner_temporary_grants')->where('status', 'active')->where('expires_at', '<', now()->subMinutes(10))->count(), [], 'critical');
    }
}
