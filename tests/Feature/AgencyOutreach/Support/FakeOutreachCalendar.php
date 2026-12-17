<?php

namespace Tests\Feature\AgencyOutreach\Support;

use App\Library\AgencyOutreach\OutreachBookedAppointment;
use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachCalendarTarget;
use App\Library\AgencyOutreach\OutreachSlotUnavailableException;
use App\Models\AgencyProspect;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * The calendar boundary for Outreach scheduling tests: a list of open UTC starts, no database, no
 * invitation, no calendar write. `booked` records every appointment the scheduler asked for.
 */
final class FakeOutreachCalendar extends OutreachCalendar
{
    /** @var list<Carbon> */
    public array $open = [];

    /** @var list<array{start: string, email: string, phone: string, uid: string, type: int}> */
    public array $booked = [];

    public bool $configured = true;

    public bool $ready = true;

    public bool $throwOnSlots = false;

    public bool $hasManualBooking = false;

    /** Starts that vanish from the engine at write time (someone booked them after the last look). */
    public array $takenAtWrite = [];

    public int $slotQueries = 0;

    /** The configured booking type and the calendar's own (host) timezone: tests change them to model a re-pointed calendar. */
    public int $typeId = 7;

    public string $timezone = 'America/Chicago';

    /** The booking URL the engine last asked to resolve (to prove WHICH page scheduling reads, not which link a message shows). */
    public ?string $lastResolveUrl = null;

    /** Run once, then cleared: a deterministic "another worker finished meanwhile" at the moment of the availability check / the write. */
    public ?\Closure $onSlots = null;

    public ?\Closure $onBook = null;

    /** Runs after the appointment would exist, like the real engine's after-commit AppointmentScheduled event (uid, start). */
    public ?\Closure $afterBook = null;

    public function __construct()
    {
    }

    /** @param  list<string>  $utcStarts */
    public function open(array $utcStarts): self
    {
        $this->open = array_map(static fn (string $start): Carbon => Carbon::parse($start, 'UTC')->utc(), $utcStarts);

        return $this;
    }

    public function configured(Workspace $workspace, ?string $bookingUrl): bool
    {
        return $this->configured;
    }

    public function resolve(Workspace $workspace, ?string $bookingUrl): ?OutreachCalendarTarget
    {
        $this->lastResolveUrl = $bookingUrl;

        return $this->configured && $this->ready
            ? new OutreachCalendarTarget($this->typeId, 'Intro call', $this->timezone, 30, 'Zoom', null)
            : null;
    }

    public function diagnose(Workspace $workspace, ?string $bookingUrl): string
    {
        return $this->configured ? ($this->ready ? 'ok' : 'booking_type_not_ready') : 'booking_url_not_an_app_calendar';
    }

    public function hasUpcomingAppointment(OutreachCalendarTarget $target, AgencyProspect $prospect): bool
    {
        return $this->hasManualBooking;
    }

    public function slotsForDay(Workspace $workspace, OutreachCalendarTarget $target, string $date, string $prospectTimezone): array
    {
        $this->slotQueries++;

        if ($this->onSlots !== null) {
            $hook = $this->onSlots;
            $this->onSlots = null;
            $hook();
        }

        if ($this->throwOnSlots) {
            throw new \RuntimeException('calendar down');
        }

        return array_values(array_filter(
            $this->open,
            static fn (Carbon $slot): bool => $slot->copy()->setTimezone($prospectTimezone)->toDateString() === $date,
        ));
    }

    public function book(Workspace $workspace, OutreachCalendarTarget $target, Carbon $start, AgencyProspect $prospect, string $email, ?callable $afterInsert = null): OutreachBookedAppointment
    {
        if ($this->onBook !== null) {
            $hook = $this->onBook;
            $this->onBook = null;
            $hook();
        }

        foreach ($this->takenAtWrite as $taken) {
            if (Carbon::parse($taken)->equalTo($start)) {
                throw new OutreachSlotUnavailableException('taken');
            }
        }

        foreach ($this->booked as $existing) {
            if ($existing['start'] === $start->toIso8601ZuluString()) {
                throw new OutreachSlotUnavailableException('taken');
            }
        }

        $uid = 'appt-' . (count($this->booked) + 1);
        // The real engine runs this inside its transaction: a throw here rolls the appointment back.
        $afterInsert?->__invoke($uid);
        $this->booked[] = ['start' => $start->toIso8601ZuluString(), 'email' => $email, 'phone' => (string) $prospect->phone, 'uid' => $uid, 'type' => $target->bookingTypeId];
        $this->open = array_values(array_filter($this->open, static fn (Carbon $slot): bool => ! $slot->equalTo($start)));

        if ($this->afterBook !== null) {
            ($this->afterBook)($uid, $start);
        }

        return new OutreachBookedAppointment($uid, $start);
    }
}
