<?php

namespace App\Library\SiteLeads;

use App\Library\Forms\Embed\ExternalOrigin;

/**
 * Reads the committed static-site registry (config('site_leads.sites'), from sites/site-leads.json). An entry is
 * usable only when its key is a plain folder name, it names a business (a well-formed uid, or a phone of at least 10 digits) and
 * it lists at least one exact https origin. Anything else is treated as not registered: a post to it is a 404.
 */
final class SiteLeadRegistry
{
    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,63}$/';

    private const UID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{7,63}$/';

    public function find(string $key): ?SiteLeadSite
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return null;
        }

        $raw = config('site_leads.sites.'.$key);

        if (! is_array($raw)) {
            return null;
        }

        // Business uids are HasUid's uniqid() (13 hex characters); accept any plain identifier of that kind. A uid that
        // is set but malformed makes the entry unusable: an explicit pin never silently becomes a phone lookup.
        $uid = trim((string) ($raw['business_uid'] ?? ''));

        if ($uid !== '' && preg_match(self::UID_PATTERN, $uid) !== 1) {
            return null;
        }

        $uid = $uid === '' ? null : $uid;
        $digits = preg_replace('/\D+/', '', (string) ($raw['phone'] ?? '')) ?? '';

        if ($uid === null && strlen($digits) < 10) {
            return null;
        }

        $origins = collect(is_array($raw['origins'] ?? null) ? $raw['origins'] : [])
            ->map(fn ($origin) => is_string($origin) ? ExternalOrigin::normalize($origin) : null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($origins === []) {
            return null;
        }

        return new SiteLeadSite($key, trim((string) ($raw['business_name'] ?? '')), $digits, $uid, $origins);
    }
}
