<?php

namespace App\Library\SiteLeads;

use App\Library\Forms\Embed\ExternalOrigin;

/**
 * Reads the committed static-site registry (config('site_leads.sites'), from sites/site-leads.json). An entry is
 * usable only when its key is a plain folder name, it takes leads (not `"leads": false`), it names a business (a
 * well-formed uid, or a phone of at least 10 digits) and it lists at least one exact https origin. Anything else is
 * treated as not registered: a post to it is a 404.
 */
final class SiteLeadRegistry
{
    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,63}$/';

    private const UID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{7,63}$/';

    /** @return list<string> every key the registry file lists (usable or not; find() decides) */
    public function keys(): array
    {
        $sites = config('site_leads.sites');

        return is_array($sites) ? array_values(array_map('strval', array_keys($sites))) : [];
    }

    public function find(string $key): ?SiteLeadSite
    {
        return $this->inspect($key)['site'];
    }

    /**
     * An entry that only serves a site's pages from its own domain (`"leads": false`, e.g. a page with no form): it
     * takes no leads, by design, and that is not a broken connection.
     */
    public function hostingOnly(string $key): bool
    {
        $raw = preg_match(self::KEY_PATTERN, $key) === 1 ? config('site_leads.sites.'.$key) : null;

        return is_array($raw) && ($raw['leads'] ?? true) === false;
    }

    /**
     * The usable site, or why the entry cannot take leads (site-leads:check reports it).
     *
     * @return array{site: ?SiteLeadSite, problem: ?string}
     */
    public function inspect(string $key): array
    {
        $refuse = fn (string $problem): array => ['site' => null, 'problem' => $problem];

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return $refuse('the key is not a plain folder name');
        }

        $raw = config('site_leads.sites.'.$key);

        if (! is_array($raw)) {
            return $refuse('not listed in sites/site-leads.json');
        }

        if (($raw['leads'] ?? true) === false) {
            return $refuse('hosting only ("leads": false): this site takes no leads');
        }

        // Business uids are HasUid's uniqid() (13 hex characters); accept any plain identifier of that kind. A uid that
        // is set but malformed makes the entry unusable: an explicit pin never silently becomes a phone lookup.
        $uid = trim((string) ($raw['business_uid'] ?? ''));

        if ($uid !== '' && preg_match(self::UID_PATTERN, $uid) !== 1) {
            return $refuse('business_uid is malformed');
        }

        $uid = $uid === '' ? null : $uid;
        $digits = preg_replace('/\D+/', '', (string) ($raw['phone'] ?? '')) ?? '';

        if ($uid === null && strlen($digits) < 10) {
            return $refuse('no business_uid and no phone of at least 10 digits: the business cannot be found');
        }

        $origins = collect(is_array($raw['origins'] ?? null) ? $raw['origins'] : [])
            ->map(fn ($origin) => is_string($origin) ? ExternalOrigin::normalize($origin) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($origins === []) {
            return $refuse('no https origin listed');
        }

        // field_aliases: {"posted name": "standard key"}. Only a standard key may be a target, and a name may not alias
        // itself; anything else is ignored rather than guessed.
        $aliases = [];
        foreach (is_array($raw['field_aliases'] ?? null) ? $raw['field_aliases'] : [] as $from => $to) {
            if (is_string($from) && is_string($to) && $from !== $to && in_array($to, SiteLeadFieldCatalog::keys(), true)
                && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $from) === 1) {
                $aliases[$from] = $to;
            }
        }

        return ['site' => new SiteLeadSite($key, trim((string) ($raw['business_name'] ?? '')), $digits, $uid, $origins, $aliases), 'problem' => null];
    }
}
