<?php

namespace App\Library\Website\Domains;

use App\Enums\Business\BusinessStatus;
use App\Enums\Website\WebsiteDomainStatus;
use App\Helpers\Helper;
use App\Http\Middleware\TrustHosts;
use App\Library\Domains\DomainReservations;
use App\Library\Domains\DomainUnavailableException;
use App\Library\FreeTools\Context;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Library\SiteLeads\StaticSiteHosts;
use App\Library\Website\WebsitePublicEntitlementGate;
use App\Models\Business;
use App\Models\PlatformAdminAction;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteDomain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Activates a domain that a SERVER OPERATOR has already set up on this server (added to the site, certificate issued,
 * DNS pointing here), for the moments the customer flow cannot prove: its `www` still carries an older CNAME, and the
 * DNS must not change.
 *
 * This is NOT a second customer verification method. "DNS points at our server" says nothing about which tenant owns a
 * name, so the authority here is a named Platform Owner on the command line, with a reason, written to the audit trail.
 * The customer flow (WebsiteDomainService) is unchanged and still demands its unique CNAME.
 *
 * What is checked for real before anything is written: the business/website pairing and publication, no other claim on
 * the hostname, apex and www resolving only to this server, and both answering over VERIFIED TLS from THIS
 * application's own web root (a one-time random file). No verification result is invented: dns_cname_ok stays false
 * and verified_at stays null.
 *
 * Forge is never called. The domain and certificate already there are left alone, and an adopted row holds no Forge
 * id, so removing or rolling back the domain can never delete them. An adopted row is Active, a status the background
 * processor never touches.
 */
final class ServerDomainAdoption
{
    private const SUBJECT = 'website_domain';

    private const ADOPTED = 'website_domain.adopted';

    private const ROLLED_BACK = 'website_domain.adoption_rolled_back';

    private const CHALLENGE_DIR = '.well-known/motiongrove-adopt';

    /** The columns adoption writes, and therefore the ones rollback puts back. */
    private const RESTORABLE = [
        'status', 'is_primary', 'verified_at', 'activated_at', 'last_checked_at', 'failure_reason',
        'dns_a_ok', 'dns_cname_ok', 'attempts', 'next_attempt_at', 'processing_until',
        'forge_domain_id', 'www_forge_domain_id', 'certificate_reference', 'www_certificate_reference',
    ];

    public function __construct(
        private readonly DnsVerifier $dns,
        private readonly HttpsProbe $https,
        private readonly DomainReservations $reservations,
        private readonly StaticSiteHosts $staticSites,
        private readonly WebsitePublicEntitlementGate $gate,
        private readonly PlatformAdminAuditLog $audit,
    ) {}

    /** The Platform Owner behind this email, or null. */
    public function platformOwner(string $email): ?User
    {
        $user = $email === '' ? null : User::where('email', $email)->first();

        return $user !== null && $user->status && Helper::isPlatformOwnerHome($user) ? $user : null;
    }

    /**
     * Every check, with nothing written to the database. `ok` only when all of them pass.
     *
     * @return array{ok: bool, already_active: bool, domain: string, website: ?Website, row: ?WebsiteDomain, checks: list<array{0: string, 1: bool, 2: string}>}
     */
    public function inspect(string $rawDomain, string $businessUid, string $websiteUid): array
    {
        $checks = [];
        $check = function (string $name, bool $passed, string $detail) use (&$checks): bool {
            $checks[] = [$name, $passed, $detail];

            return $passed;
        };
        $domain = WebsiteDomainService::normalize($rawDomain);
        $website = null;
        $row = null;
        $result = function (bool $alreadyActive = false) use (&$checks, &$website, &$row, $domain): array {
            return [
                'ok' => collect($checks)->every(fn ($c) => $c[1]),
                'already_active' => $alreadyActive,
                'domain' => $domain,
                'website' => $website,
                'row' => $row,
                'checks' => $checks,
            ];
        };

        try {
            WebsiteDomainService::validateFormat($domain);
            $valid = WebsiteDomain::isRootDomain($domain);
        } catch (ValidationException) {
            $valid = false;
        }

        if (! $check('Root domain name', $valid, $domain)) {
            return $result();
        }

        $business = Business::where('uid', $businessUid)->first();
        $website = $business === null ? null : Website::where('business_id', $business->id)
            ->where(fn ($q) => $q->where('uid', $websiteUid)->orWhere('public_id', $websiteUid))
            ->first();

        if (! $check('Website belongs to the business', $website !== null, $website !== null ? $business->name.' / '.$website->name : 'No website with that uid belongs to that business.')) {
            return $result();
        }

        $check(
            'Website is published and publicly served',
            $business->status === BusinessStatus::Active && $this->gate->allows($website),
            'revision '.($website->published_revision_id ?? 'none'),
        );

        $platform = $this->platformClaim($domain);
        $check('Not a platform or static-site hostname', $platform === null, $platform ?? 'free');

        $row = WebsiteDomain::where('domain', $domain)->first();
        $conflict = $this->conflict($domain, $website, $row);

        if (! $check('No other claim on the domain or its www', $conflict === null, $conflict ?? 'free')) {
            return $result();
        }

        if ($row !== null && $row->isActive()) {
            return $result(true);
        }

        if ($row !== null) {
            $check(
                'Existing record can be adopted',
                in_array($row->status, [WebsiteDomainStatus::PendingVerification, WebsiteDomainStatus::Failed], true)
                    && ($row->processing_until === null || $row->processing_until->isPast()),
                $row->status->value.($row->processing_until?->isFuture() ? ' (being processed right now, try again in a few minutes)' : ''),
            );
        }

        $this->inspectServer($domain, $check);

        return $result();
    }

    /**
     * Activates the inspected domain. The claim checks run again under a row lock.
     *
     * @param  array<string, mixed>  $plan  a passing inspect() result
     */
    public function adopt(array $plan, User $actor, string $reason): WebsiteDomain
    {
        if (! $plan['ok'] || $plan['already_active']) {
            throw new RuntimeException('Only a passing inspection of a not-yet-active domain can be adopted.');
        }

        $domain = $plan['domain'];
        $website = $plan['website'];

        $adopted = DB::transaction(function () use ($plan, $domain, $website, $actor, $reason) {
            Website::whereKey($website->id)->lockForUpdate()->first();
            $row = WebsiteDomain::where('domain', $domain)->lockForUpdate()->first();

            // The lease is checked again here: a worker that claimed the row during the inspection still holds a copy of
            // it, and would save its own result over the adoption.
            if ($row?->id !== $plan['row']?->id || $row?->status !== $plan['row']?->status || $row?->processing_until?->isFuture()
                || $this->conflict($domain, $website, $row) !== null) {
                throw new RuntimeException('The domain changed while it was being inspected. Nothing was changed; run the command again.');
            }

            $created = $row === null;
            $before = $created ? null : array_intersect_key($row->getAttributes(), array_flip(self::RESTORABLE));

            if ($created) {
                $row = $website->domains()->create([
                    'domain' => $domain,
                    'is_primary' => false,
                    'status' => WebsiteDomainStatus::PendingVerification,
                    'verification_token' => strtolower(Str::random(32)),
                ]);
            }

            // Existing reservations are kept; only a missing one is claimed (and remembered, for rollback).
            $claimed = [];

            foreach ([DomainReservations::WEBSITE => $row->domain, DomainReservations::WEBSITE_WWW => $row->wwwHost()] as $type => $host) {
                if ($this->reservations->holder($host) === null) {
                    try {
                        $this->reservations->claim($host, $type, (int) $row->id);
                    } catch (DomainUnavailableException $e) {
                        throw new RuntimeException($e->getMessage(), previous: $e);
                    }

                    $claimed[] = $type;
                }
            }

            // Same primary rule as a normal activation: take over only when no other domain is already live and primary.
            $others = $website->domains()->where('id', '!=', $row->id);
            $demoted = [];
            $primary = ! (clone $others)->where('is_primary', true)->where('status', WebsiteDomainStatus::Active->value)->exists();

            if ($primary) {
                $demoted = (clone $others)->where('is_primary', true)->pluck('id')->all();
                (clone $others)->update(['is_primary' => false]);
            }

            $row->forceFill([
                'status' => WebsiteDomainStatus::Active,
                'is_primary' => $primary,
                'activated_at' => now(),
                'last_checked_at' => now(),
                'failure_reason' => null,
                'dns_a_ok' => true,
                'dns_cname_ok' => false,
                'attempts' => 0,
                'next_attempt_at' => null,
                'processing_until' => null,
                // A record that failed partway can carry Forge ids, and removing a domain deletes whatever they name.
                // Adopted server resources are never ours to delete; rollback puts the ids back from the audit trail.
                'forge_domain_id' => null,
                'www_forge_domain_id' => null,
                'certificate_reference' => null,
                'www_certificate_reference' => null,
            ])->save();

            $this->audit->record(
                (int) $actor->id,
                self::ADOPTED,
                self::SUBJECT,
                $row->uid,
                "Adopted the existing server domain {$row->domain} for website {$website->uid}",
                $reason,
                [
                    'domain' => $row->domain,
                    'business_uid' => $website->business->uid,
                    'website_uid' => $website->uid,
                    'created' => $created,
                    'before' => $before,
                    'claimed' => $claimed,
                    'demoted' => $demoted,
                    'checks' => $plan['checks'],
                ],
            );

            return $row;
        });

        Cache::forget(TrustHosts::ACTIVE_DOMAINS_CACHE_KEY);

        return $adopted;
    }

    /**
     * Puts the record back exactly as it was before adoption. Forge, DNS and the website are not touched.
     *
     * @return string what was (or, without $apply, would be) done
     */
    public function rollback(string $rawDomain, User $actor, string $reason, bool $apply): string
    {
        $domain = WebsiteDomainService::normalize($rawDomain);

        $done = DB::transaction(function () use ($domain, $actor, $reason, $apply) {
            $row = WebsiteDomain::where('domain', $domain)->lockForUpdate()->first();
            $last = $row === null ? null : PlatformAdminAction::where('subject_type', self::SUBJECT)
                ->where('subject_ref', $row->uid)
                ->whereIn('action', [self::ADOPTED, self::ROLLED_BACK])
                ->orderByDesc('id')
                ->first();

            if ($last === null || $last->action !== self::ADOPTED || ! $row->isActive()) {
                throw new RuntimeException('There is no adoption of this domain to roll back.');
            }

            $payload = $last->payload;
            $summary = $payload['created']
                ? "Delete the record adoption created for {$domain} and release its hostnames"
                : "Restore {$domain} to its previous status ({$payload['before']['status']})";

            if (! $apply) {
                return $summary;
            }

            // Noted before anything is restored: a primary chosen since the adoption outranks the saved flags.
            $keeper = WebsiteDomain::where('website_id', $row->website_id)->where('id', '!=', $row->id)
                ->where('is_primary', true)->where('status', WebsiteDomainStatus::Active->value)->value('id');

            if ($payload['created']) {
                $row->delete();
            } else {
                // Raw column values, exactly as they were stored.
                WebsiteDomain::whereKey($row->id)->update($payload['before']);

                foreach ($payload['claimed'] as $type) {
                    $this->reservations->release($type, (int) $row->id);
                }
            }

            if ($payload['demoted'] !== []) {
                WebsiteDomain::whereIn('id', $payload['demoted'])->where('website_id', $row->website_id)->update(['is_primary' => true]);
            }

            $this->keepALivePrimary((int) $row->website_id, $keeper);

            $this->audit->record((int) $actor->id, self::ROLLED_BACK, self::SUBJECT, $row->uid, "Rolled back the adoption of {$domain}", $reason, ['domain' => $domain]);

            return $summary;
        });

        if ($apply) {
            Cache::forget(TrustHosts::ACTIVE_DOMAINS_CACHE_KEY);
        }

        return $done;
    }

    /**
     * Exactly one primary among the live domains: the one that already was, else a restored or the oldest one. A live
     * alias only redirects while there is a live primary (without one it answers 404), and two would both serve pages.
     * With no live domain the restored flags stand.
     */
    private function keepALivePrimary(int $websiteId, ?int $keeper): void
    {
        $next = WebsiteDomain::where('website_id', $websiteId)->where('status', WebsiteDomainStatus::Active->value)
            ->orderByRaw('id = ? desc', [(int) $keeper])->orderByDesc('is_primary')->orderBy('id')->first();

        if ($next !== null) {
            WebsiteDomain::where('website_id', $websiteId)->where('id', '!=', $next->id)->update(['is_primary' => false]);
            $next->update(['is_primary' => true]);
        }
    }

    /** Why the hostname belongs to the platform itself, or null. */
    private function platformClaim(string $domain): ?string
    {
        foreach ([$domain, 'www.'.$domain] as $host) {
            try {
                $this->reservations->assertNotPlatformHost($host);
            } catch (DomainUnavailableException) {
                return "{$host} is a platform hostname.";
            }

            if ($this->staticSites->resolve($host) !== null) {
                return "{$host} serves a registered static site.";
            }

            if (in_array($host, Context::landingHosts(), true)) {
                return "{$host} is a platform landing domain.";
            }
        }

        return null;
    }

    /** Why someone else already holds the hostname, or null. */
    private function conflict(string $domain, Website $website, ?WebsiteDomain $row): ?string
    {
        if ($row !== null && $row->website_id !== $website->id) {
            return 'The domain is connected to another website.';
        }

        if (WebsiteDomain::where('domain', 'www.'.$domain)->exists()) {
            return 'The www version is connected as its own domain.';
        }

        if (DB::table('agency_white_label_settings')->whereIn('app_domain', [$domain, 'www.'.$domain])->exists()) {
            return 'The domain is used as an agency app domain.';
        }

        foreach ([DomainReservations::WEBSITE => $domain, DomainReservations::WEBSITE_WWW => 'www.'.$domain] as $type => $host) {
            $holder = $this->reservations->holder($host);

            if ($holder !== null && ($row === null || $holder !== ['owner_type' => $type, 'owner_id' => (int) $row->id])) {
                return "{$host} is reserved by someone else.";
            }
        }

        return null;
    }

    /** DNS routes here, and both names answer over verified TLS from this application's web root. */
    private function inspectServer(string $domain, \Closure $check): void
    {
        $ip = trim((string) config('services.forge.a_record_ip'));

        if (! $check('Server address is configured', $ip !== '', $ip !== '' ? $ip : 'FORGE_A_RECORD_IP is empty.')) {
            return;
        }

        $www = 'www.'.$domain;
        $apexV4 = $this->dns->ipv4Addresses($domain);
        $apexOk = $check('Apex resolves only to this server', $apexV4 === [$ip], implode(', ', $apexV4) ?: 'no A record');

        $viaApex = $this->dns->hasCnameTo($www, $domain);
        $wwwV4 = $viaApex ? [] : $this->dns->ipv4Addresses($www);
        $wwwOk = $check('www resolves only to this server', $viaApex || $wwwV4 === [$ip], $viaApex ? "CNAME {$domain}" : (implode(', ', $wwwV4) ?: 'no record'));

        $v6 = array_merge($this->dns->ipv6Addresses($domain), $this->dns->ipv6Addresses($www));
        $v6Ok = $check('No IPv6 address sends visitors elsewhere', $v6 === [], implode(', ', $v6) ?: 'none');

        if (! ($apexOk && $wwwOk && $v6Ok)) {
            return;
        }

        $token = Str::random(40);
        $path = '/'.self::CHALLENGE_DIR.'/'.$token.'.txt';
        $file = public_path(ltrim($path, '/'));

        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0755, true)) {
            $check('One-time file written to the web root', false, dirname($file).' is not writable.');

            return;
        }

        if (@file_put_contents($file, $token) === false) {
            $check('One-time file written to the web root', false, $file.' is not writable.');

            return;
        }

        try {
            @chmod($file, 0644);

            $apex = $this->https->fetch('https://'.$domain.$path);
            $check(
                'Apex serves this application over trusted HTTPS',
                $apex !== null && $apex['status'] === 200 && trim($apex['body']) === $token,
                $apex === null ? 'No trusted HTTPS response (certificate or connection).' : 'HTTP '.$apex['status'],
            );

            $answer = $this->https->fetch('https://'.$www.$path);
            $check(
                'www has trusted HTTPS and redirects to the apex',
                $answer !== null && in_array($answer['status'], [301, 308], true) && $answer['location'] === 'https://'.$domain.$path,
                $answer === null ? 'No trusted HTTPS response (certificate or connection).' : trim('HTTP '.$answer['status'].' '.$answer['location']),
            );
        } finally {
            @unlink($file);
        }
    }
}
