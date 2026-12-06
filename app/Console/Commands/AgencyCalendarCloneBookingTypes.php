<?php

namespace App\Console\Commands;

use App\Library\AgencySite\AgencySiteBookingService;
use App\Library\AgencySite\AgencySiteManager;
use App\Library\AgencySite\OfficialDomainPaths;
use App\Library\Calendar\BookingTypeManager;
use App\Models\BookingType;
use App\Models\BusinessLocation;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the booking types that the public sites use today into the agency's OWN calendar, so the photo booth landing
 * page, motiongrovebooth.com/website and getmotiongrove.com all book into the agency account's calendar.
 *
 * Sources (all optional to name; defaults are the ones in use now):
 *   - the booking type selected on the agency's /photobooth site (x.booking_type_uid), and
 *   - the /book-demo type designated by DEMO_BOOKING_TYPE_UUID (getmotiongrove.com).
 *
 * Narrow by construction: only the workspace that owns the official `photobooth` path may be named. Each copy is a NEW
 * booking type (new uid and public address) at the agency's primary location with the source's duration, window, notice,
 * buffers, slot interval, meeting settings, notifications, reminders and wording. Staff is the agency owner only (the
 * source's staff belongs to another business), and no availability is invented: the owner's existing weekly hours apply.
 * Nothing is ever deleted or edited on the source. Idempotent: a copy with the same name at that location is reused.
 *
 * The only write besides the copies is the /photobooth DRAFT's `x.booking_type_uid` (never published here). The
 * getmotiongrove.com destination is an environment value, so the command prints what to set instead of writing it.
 * Read-only unless --apply is given.
 */
class AgencyCalendarCloneBookingTypes extends Command
{
    protected $signature = 'agency-calendar:clone-booking-types
        {workspace_uid : Immutable uid of the workspace that owns /photobooth}
        {--source=* : public_booking_uuid of a type to copy (default: the types the sites use now)}
        {--suffix=(website) : Appended to each copy\'s name so it is told apart from its source}
        {--apply : Create the copies and repoint the photobooth draft (default is a read-only report)}';

    protected $description = 'Copy the booking types the public sites use into the agency calendar and connect the sites to the copies (dry run unless --apply).';

    private const COPIED = [
        'description', 'duration_minutes', 'color', 'is_active', 'booking_window_days', 'minimum_notice_minutes',
        'buffer_before_minutes', 'buffer_after_minutes', 'slot_interval_minutes', 'meeting_instructions',
        'meeting_location_type', 'meeting_location_custom', 'notify_email', 'notify_sms', 'reminder_offsets',
        'reminder_steps', 'confirmation_email_subject', 'confirmation_email_body', 'confirmation_sms_body',
    ];

    public function handle(AgencySiteManager $sites, AgencySiteBookingService $booking, BookingTypeManager $types): int
    {
        $uid = (string) $this->argument('workspace_uid');

        if (! OfficialDomainPaths::permits('photobooth', $uid)) {
            $this->error('That workspace does not own the official /photobooth path. Nothing was changed.');

            return self::FAILURE;
        }

        $agency = Workspace::query()->where('uid', $uid)->first();
        if ($agency === null) {
            $this->error('No workspace has that uid.');

            return self::FAILURE;
        }

        $business = $booking->business($agency);
        $location = $business === null ? null : BusinessLocation::query()->where('business_id', $business->id)->orderByDesc('is_primary')->orderBy('id')->first();
        if ($business === null || $location === null) {
            $this->error('The agency has no business location yet, so there is no calendar to copy into. Nothing was changed.');

            return self::FAILURE;
        }

        if (! $booking->calendarEntitled($agency)) {
            $this->error('Calendar is not included in the agency plan. Nothing was changed.');

            return self::FAILURE;
        }

        $site = $sites->find($agency);
        $selected = $site === null ? null : (AgencySiteManager::values($site)['x.booking_type_uid'] ?? null);
        $demo = config('demo_booking.booking_type_uuid');

        $explicit = array_values(array_filter((array) $this->option('source'), 'is_string'));
        // One entry per distinct type, carrying EVERY site that uses it (both sites may share one type).
        $labelsFor = function (string $uuid) use ($selected, $demo): array {
            $found = [];
            if (strtolower($uuid) === strtolower((string) $selected)) {
                $found[] = 'photobooth';
            }
            if (strtolower($uuid) === strtolower((string) $demo)) {
                $found[] = 'getmotiongrove';
            }

            return $found ?: ['other'];
        };
        $labels = [];
        foreach ($explicit !== [] ? $explicit : array_filter([$selected, $demo]) as $uuid) {
            $labels[strtolower((string) $uuid)] = $labelsFor((string) $uuid);
        }

        if ($labels === []) {
            $this->error('No booking type is in use and none was named with --source. Nothing was changed.');

            return self::FAILURE;
        }

        $suffix = trim((string) $this->option('suffix'));
        if ($suffix === '') {
            $this->error('A non-empty --suffix is required so a copy never shares its source\'s name. Nothing was changed.');

            return self::FAILURE;
        }
        if (mb_strlen($suffix) > 40) {
            $this->error('The --suffix may be at most 40 characters. Nothing was changed.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');

        // Resolve and validate EVERY source before anything is written.
        $plan = [];
        foreach ($labels as $uuid => $label) {
            $source = BookingType::query()->where('public_booking_uuid', $uuid)->first();
            if ($source === null) {
                $this->error("No booking type has the public address {$uuid}. Nothing was changed.");

                return self::FAILURE;
            }

            // A source that is already one of this command's copies (a rerun after the draft was repointed) is kept as is.
            $alreadyCopy = (int) $source->business_location_id === (int) $location->id && str_ends_with((string) $source->name, ' '.$suffix);
            // Shorten the SOURCE part so the full suffix always survives (the name column holds 120 characters).
            $name = mb_substr(trim((string) $source->name), 0, 120 - mb_strlen(' '.$suffix)).' '.$suffix;
            $existing = $alreadyCopy ? $source : BookingType::query()->where('business_location_id', $location->id)->where('name', $name)->first();

            // A display name is not an identity: refuse anything ambiguous instead of guessing.
            if (! $alreadyCopy && $existing !== null && (int) $existing->duration_minutes !== (int) $source->duration_minutes) {
                $this->error("An agency booking type named \"{$name}\" already exists with a different duration, so it cannot be treated as the copy of {$uuid}. Rename it or use a different --suffix. Nothing was changed.");

                return self::FAILURE;
            }
            foreach ($plan as $other) {
                if ($other['name'] === $name && $other['uuid'] !== $uuid) {
                    $this->error("Two different sources would both be copied as \"{$name}\". Use --source for one at a time or a different --suffix. Nothing was changed.");

                    return self::FAILURE;
                }
            }

            $plan[] = ['labels' => $label, 'uuid' => $uuid, 'source' => $source, 'name' => $name, 'copy' => $existing, 'already' => $alreadyCopy];
        }

        $rows = [];
        $mapping = [];
        $ownerId = (int) $agency->owner_user_id;
        $photoboothPending = false;

        // Copies, staff and the draft change succeed or fail together.
        DB::transaction(function () use ($plan, $apply, $location, $types, $ownerId, $site, $selected, $sites, $agency, &$rows, &$mapping, &$photoboothPending): void {
            foreach ($plan as $item) {
                $copy = $item['copy'];

                if ($copy === null && $apply) {
                    $copy = $types->create($location, ['name' => $item['name']] + $item['source']->only(self::COPIED), $ownerId);
                    $types->syncStaff($copy, [$ownerId]);
                }

                $status = $item['already'] ? 'already an agency copy' : ($copy === null ? 'will be created' : ($apply ? 'copy ready' : 'copy exists'));
                $rows[] = [implode(', ', $item['labels']), $item['source']->name, $item['uuid'], $status, $copy?->public_booking_uuid ?? '(new)'];
                foreach ($item['labels'] as $usedBy) {
                    $mapping[$usedBy] = $copy?->public_booking_uuid;
                }
            }

            $photobooth = $mapping['photobooth'] ?? null;
            $photoboothPending = $site !== null && $selected !== null && $photobooth !== null && $photobooth !== $selected;

            if ($apply && $photoboothPending) {
                $sites->save($ownerId, $agency, ['x.booking_type_uid' => $photobooth]);
            }
        });

        $this->table(['Used by', 'Source type', 'Source address', 'Status', 'Agency copy'], $rows);

        if ($photoboothPending) {
            $this->line('The /photobooth draft '.($apply ? 'now points' : 'will point').' at the copy: '.$selected.' → '.$mapping['photobooth']);
        }

        if (! $apply) {
            $this->info('Dry run: nothing written. Re-run with --apply to create the copies and update the DRAFT (it is never published).');

            return self::SUCCESS;
        }

        if ($photoboothPending) {
            $this->info('Draft updated. Check availability in the agency calendar, then publish /photobooth deliberately (landing page and /website follow the published site).');
        }

        if (isset($mapping['getmotiongrove'])) {
            $this->warn('getmotiongrove.com: set DEMO_BOOKING_TYPE_UUID='.$mapping['getmotiongrove'].' in the environment and clear the config cache. Not changed by this command.');
        }

        $this->line('Untouched: the source types, their staff and appointments, the published revision and White Label branding.');

        return self::SUCCESS;
    }
}
