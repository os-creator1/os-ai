<?php

namespace App\Library\SiteLeads;

use App\Enums\Business\BusinessStatus;
use App\Models\Business;
use App\Models\BusinessLocation;

/**
 * Finds the ONE active MotionGrove Business a registered site's leads belong to, and the Location they land at.
 *
 * - `business_uid` set: that Business, and nothing else.
 * - otherwise the phone from the site's Google Business Profile: every active Business whose stored phone is the same
 *   number (digits compared; a leading country code on one side only is allowed), narrowed by an exact,
 *   case-insensitive `business_name` when more than one matches.
 *
 * Zero or several candidates is a refusal, never a guess: a lead is never filed into the wrong account.
 * The Location is the Business's primary Location when active, otherwise its oldest active one.
 */
final class SiteLeadBusinessResolver
{
    /**
     * @return array{0: Business, 1: BusinessLocation}
     *
     * @throws SiteLeadUnavailableException
     */
    public function resolve(SiteLeadSite $site): array
    {
        $business = $site->businessUid !== null ? $this->byUid($site->businessUid) : $this->byPhone($site);

        $locations = BusinessLocation::query()->where('business_id', $business->id)->orderByDesc('is_primary')->orderBy('id')->get();
        $location = $locations->first(fn (BusinessLocation $location) => $location->isActive())
            ?? throw new SiteLeadUnavailableException('no_active_location');

        return [$business, $location];
    }

    private function byUid(string $uid): Business
    {
        $business = Business::query()->where('uid', $uid)->first();

        if ($business === null || $business->status !== BusinessStatus::Active) {
            throw new SiteLeadUnavailableException('business_not_found');
        }

        return $business;
    }

    private function byPhone(SiteLeadSite $site): Business
    {
        // Narrow in SQL by the last four digits (contiguous in every usual formatting), then compare exactly in PHP.
        $candidates = Business::query()
            ->where('status', BusinessStatus::Active->value)
            ->where('phone', 'like', '%'.substr($site->phoneDigits, -4))
            ->get()
            ->filter(fn (Business $business) => self::samePhone($site->phoneDigits, (string) $business->phone))
            ->values();

        if ($candidates->count() > 1 && $site->businessName !== '') {
            $candidates = $candidates
                ->filter(fn (Business $business) => mb_strtolower(trim((string) $business->name)) === mb_strtolower($site->businessName))
                ->values();
        }

        if ($candidates->count() !== 1) {
            throw new SiteLeadUnavailableException($candidates->isEmpty() ? 'business_not_found' : 'business_ambiguous');
        }

        return $candidates->first();
    }

    public static function samePhone(string $siteDigits, string $storedPhone): bool
    {
        $stored = preg_replace('/\D+/', '', $storedPhone) ?? '';

        if (strlen($stored) < 10 || strlen($siteDigits) < 10) {
            return false;
        }

        if ($stored === $siteDigits) {
            return true;
        }

        // One side carries a country code the other omits, e.g. 16302334716 and 6302334716.
        [$short, $long] = strlen($stored) < strlen($siteDigits) ? [$stored, $siteDigits] : [$siteDigits, $stored];

        return strlen($long) - strlen($short) <= 3 && str_ends_with($long, $short);
    }
}
