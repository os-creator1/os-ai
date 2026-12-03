<?php

namespace App\Library\FreeTools;

use App\Library\AgencySite\AgencySiteBookingService;
use App\Library\AgencySite\OfficialDomainPaths;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Library\Branding\AgencyWhiteLabelManager;
use App\Models\AgencySite;
use App\Models\Workspace;

/**
 * The real booking calendar behind the photo booth landing page: the calendar of the agency that owns the official
 * `photobooth` path (identified only by the immutable workspace uid in config, never by anything a request carries).
 *
 * It applies the same eligibility the agency's own live page applies (live site, active agency, management eligibility,
 * white label entitlement, a published revision) and then asks AgencySiteBookingService::embed() for the selected
 * booking type, which is null unless that type is genuinely bookable right now. Any failure returns null so the landing
 * page falls back to its ordinary booking buttons; nothing here computes availability.
 */
final class AgencyCalendar
{
    public const PATH = 'photobooth';

    public function __construct(
        private readonly AgencySiteBookingService $booking,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencyWhiteLabelManager $whiteLabel,
    ) {}

    /** @return array{site: AgencySite, embed: array<string, mixed>}|null */
    public function resolve(): ?array
    {
        $site = OfficialDomainPaths::siteFor(self::PATH);
        if ($site === null || ! $site->isLive()) {
            return null;
        }

        $agency = Workspace::query()->find($site->agency_workspace_id);
        if ($agency === null || ! $agency->is_active
            || ! OfficialDomainPaths::permits(self::PATH, (string) $agency->uid)
            || ! $this->relationships->agencyWorkspaceHasManagementEligibility($agency)
            || ! $this->whiteLabel->isEntitled($agency)) {
            return null;
        }

        $values = (array) ($site->publishedRevision?->config['values'] ?? []);
        $uid = $values['x.booking_type_uid'] ?? null;
        $embed = is_string($uid) ? $this->booking->embed($agency, $uid) : null;

        return $embed === null ? null : ['site' => $site, 'embed' => $embed];
    }
}
