<?php

namespace App\Library\AgencySeo;

use App\Mail\AgencySeoReportMail;
use App\Models\AgencySeoAuthorization;
use App\Models\AgencySeoReportRecord;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Emails each authorized client its latest monthly report once. Needs the server switch, the agency owner's
 * authorization for that client with named recipients, an active relationship and no pause.
 */
final class ReportDelivery
{
    public function __construct(private readonly MonthlyReports $reports, private readonly AgencySeoContext $context, private readonly SpendGate $gate) {}

    public static function enabled(): bool
    {
        return (bool) config('agency_seo.report_email.enabled');
    }

    /** @param  list<string>  $recipients */
    public function authorize(User $owner, Workspace $agency, Business $business, array $recipients, bool $clientRecipients = false): AgencySeoAuthorization
    {
        $recipients = array_values(array_unique(array_filter(array_map('trim', $recipients), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)));
        if ($recipients === [] || count($recipients) > 5) {
            throw new ExecutionRefused('Enter between one and five email addresses.');
        }

        return $this->gate->authorize($owner, $agency, $business, SpendGate::REPORT_EMAIL, ['recipients' => $recipients, 'client_recipients' => $clientRecipients], 0);
    }

    /** @return int reports sent */
    public function deliver(): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $sent = 0;
        $month = now()->subMonthNoOverflow()->format('Y-m');
        foreach (AgencySeoAuthorization::query()->where('kind', SpendGate::REPORT_EMAIL)->whereNull('revoked_at')->orderBy('id')->get() as $auth) {
            $agency = Workspace::query()->find($auth->agency_workspace_id);
            $business = Business::query()->find($auth->business_id);
            if ($agency === null || $business === null || (int) $agency->owner_user_id !== (int) $auth->approved_by_user_id
                || ! $this->context->eligible($agency) || $this->context->relationship((int) $agency->id, $business) === null
                || $this->context->paused((int) $agency->id, (int) $business->id)
                || \App\Library\PlatformOwner\ServiceSwitches::blocked((int) $agency->id, \App\Library\PlatformOwner\ServiceSwitches::EMAIL)
                || $this->context->decision((int) $agency->id, (int) $business->id, 'reports') === Permissions::DISABLED) {
                continue;
            }
            $report = AgencySeoReportRecord::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('month', $month)->first();
            // Claim first: a second run, or a retry after a half-sent batch, never sends the same month twice.
            if ($report === null || AgencySeoReportRecord::query()->whereKey($report->id)->whereNull('delivered_at')->update(['delivered_at' => now()]) !== 1) {
                continue;
            }
            try {
                $url = route('agency-seo.shared-report', [$this->reports->share($report)]);
                Mail::to($auth->terms['recipients'])->send(new AgencySeoReportMail($report->data, $url, ReportPdf::render($report->data + ['gbp' => ($auth->terms['client_recipients'] ?? false) ? \App\Library\GbpAutopilot\Performance::forReport($report) : null])));
                $sent++;
                $auth->update(['last_run_at' => now(), 'last_error' => null]);
                ActivityLog::record((int) $agency->id, (int) $business->id, 'report_sent', 'Emailed the '.$month.' report for '.$business->name.'.', ['actor_user_id' => $auth->approved_by_user_id]);
            } catch (\Throwable $e) {
                Log::warning('Agency SEO report email failed.', ['business_id' => $business->id, 'exception' => $e::class]);
                $auth->update(['last_error' => 'The '.$month.' report could not be sent.']);
            }
        }

        return $sent;
    }
}
