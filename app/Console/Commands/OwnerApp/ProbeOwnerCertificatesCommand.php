<?php

namespace App\Console\Commands\OwnerApp;

use App\Enums\Website\WebsiteDomainStatus;
use App\Library\OwnerApp\Health\CertificateProbe;
use App\Models\WebsiteDomain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProbeOwnerCertificatesCommand extends Command
{
    protected $signature = 'owner-app:probe-certificates';

    protected $description = 'Record the TLS certificate expiry of active customer domains';

    public function handle(CertificateProbe $probe): int
    {
        if (! config('owner.ssl_probe_enabled')) {
            $this->info('Certificate probe is disabled (OWNER_APP_SSL_PROBE_ENABLED).');

            return self::SUCCESS;
        }

        $checked = 0;

        WebsiteDomain::query()->where('status', WebsiteDomainStatus::Active->value)->orderBy('id')
            ->each(function (WebsiteDomain $domain) use ($probe, &$checked): void {
                $expiry = $probe->expiry((string) $domain->domain);
                // A lapsed certificate fails the handshake, so keep the past date: it must stay "expired", not "unknown".
                $known = DB::table('owner_domain_certificates')->where('website_domain_id', $domain->id)->value('expires_at');
                $lapsed = $expiry === null && $known !== null && \Illuminate\Support\Carbon::parse($known)->isPast();
                DB::table('owner_domain_certificates')->updateOrInsert(['website_domain_id' => $domain->id],
                    ['expires_at' => $lapsed ? $known : $expiry, 'checked_at' => now(), 'error' => $expiry === null ? 'unreachable_or_invalid' : null]);
                $checked++;
            });

        $this->info('Checked ' . $checked . ' domain(s).');

        return self::SUCCESS;
    }
}
