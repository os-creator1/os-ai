export type AppointmentStatus = 'scheduled' | 'cancelled' | 'completed' | 'no_show';
/** Where the meeting is. For Zoom, `join_url` is set only when the server says the link is ready and the appointment is still scheduled. */
export type Meeting = { type: 'zoom' | 'in_person' | 'phone' | 'custom'; label: string; zoom_state?: 'ready' | 'pending' | 'failed' | 'none'; join_url?: string | null };
export type Appointment = {
  uid: string; location_uid: string; location_name: string | null; status: AppointmentStatus; title: string; color: string | null;
  start_at: string; end_at: string; duration_minutes: number; staff_name: string | null;
  contact: { uid: string; name: string | null; phone: string } | null; cancellation_reason: string | null; timezone?: string; service?: string; notes?: string | null; address?: string | null; meeting?: Meeting | null;
};
export type CalendarLocation = { uid: string; name: string; primary: boolean };
export type BookingType = { uid: string; name: string; color: string | null; duration_minutes: number };
export type Slot = { time: string; label: string; end_label: string };
export type SlotDay = { date: string; timezone: string; minutes: number; has_staff: boolean; slots: Slot[] };
