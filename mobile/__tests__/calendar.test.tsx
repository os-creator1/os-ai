import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { ApiError } from '../src/api/client';
import { NewAppointmentScreen } from '../src/screens/NewAppointmentScreen';
jest.mock('../src/format/zone', () => ({ ...jest.requireActual('../src/format/zone'), deviceZone: () => 'America/Chicago' }));
import { AppointmentDetailScreen } from '../src/screens/AppointmentDetailScreen';
import { addDays, minutesIntoDay, timeInZone, weekDays, ymdInZone } from '../src/format/zone';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, calendar: true } }] };
const day = (times: string[]) => ({ date: '2027-03-01', timezone: 'America/Chicago', minutes: 60, has_staff: true, slots: times.map((t) => ({ time: t, label: t, end_label: '' })) });
const appt = { uid: 'a1', location_uid: 'l1', location_name: 'Main', status: 'scheduled', title: 'Consult', color: null, start_at: '2027-03-01T16:00:00Z', end_at: '2027-03-01T17:00:00Z', duration_minutes: 60, staff_name: 'Sam', contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }, cancellation_reason: null, timezone: 'America/Chicago' };

function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    calendarLocations: jest.fn(async () => ({ timezone: 'America/Chicago', locations: [{ uid: 'l1', name: 'Main', primary: true }] })),
    bookingTypes: jest.fn(async () => [{ uid: 't1', name: 'Consult', color: null, duration_minutes: 60 }]),
    bookableContacts: jest.fn(async () => [{ uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }]),
    slots: jest.fn(async () => day(['09:00', '10:00'])),
    appointment: jest.fn(async () => appt),
    ...over,
  };
}
async function signedIn(ui: React.ReactElement, a: any) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}>{ui}</Login></AuthProvider>);
  await waitFor(() => expect(screen.queryByText('ready')).toBeTruthy());
}

describe('business-zone date maths', () => {
  it('reads wall-clock time in the business zone, not the phone zone', () => {
    expect(timeInZone('2027-03-01T16:00:00Z', 'America/Chicago')).toBe('10:00 AM');
    expect(minutesIntoDay('2027-03-01T16:00:00Z', 'America/Chicago')).toBe(600);
    // 23:30 Chicago on the 1st is already the 2nd in UTC: the day grouping must follow the business.
    expect(ymdInZone('2027-03-02T05:30:00Z', 'America/Chicago')).toBe('2027-03-01');
  });
  it('builds Monday-first weeks and adds days across a month end', () => {
    expect(weekDays('2027-03-03')[0]).toBe('2027-03-01');
    expect(addDays('2027-02-28', 1)).toBe('2027-03-01');
  });
});

describe('NewAppointmentScreen', () => {
  const nav: any = { goBack: jest.fn(), replace: jest.fn(), navigate: jest.fn() };
  it('books the chosen real slot and opens the saved appointment', async () => {
    const a = api({ bookAppointment: jest.fn(async () => appt) });
    await signedIn(<NewAppointmentScreen navigation={nav} route={{ key: 'k', name: 'NewAppointment', params: { date: '2027-03-01' } } as any} />, a);
    await waitFor(() => screen.getByText('Consult · 60 min'));
    await fireEvent.changeText(screen.getByLabelText('Search contacts'), 'Ann');
    await fireEvent.press(await screen.findByText('Ann Lee'));
    await fireEvent.press(await screen.findByText('10:00'));
    await fireEvent.press(screen.getByText('Book appointment'));
    await waitFor(() => expect(a.bookAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', { booking_type_uid: 't1', contact_uid: 'k1', date: '2027-03-01', time: '10:00' }));
    await waitFor(() => expect(nav.replace).toHaveBeenCalledWith('AppointmentDetail', { uid: 'a1', locationUid: 'l1' }));
  });

  it('starts with the contact already chosen when booking a follow-up', async () => {
    const a = api({ bookAppointment: jest.fn(async () => appt) });
    await signedIn(<NewAppointmentScreen navigation={nav} route={{ key: 'k', name: 'NewAppointment', params: { date: '2027-03-01', contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' } } } as any} />, a);
    await fireEvent.press(await screen.findByText('10:00'));
    await fireEvent.press(screen.getByText('Book appointment'));
    await waitFor(() => expect(a.bookAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', { booking_type_uid: 't1', contact_uid: 'k1', date: '2027-03-01', time: '10:00' }));
  });

  it('keeps the form and offers fresh times when the slot was just taken', async () => {
    const a = api({ bookAppointment: jest.fn(async () => { throw new ApiError(409, 'slot_unavailable', 'taken', false, null, day(['11:00'])); }) });
    await signedIn(<NewAppointmentScreen navigation={nav} route={{ key: 'k', name: 'NewAppointment', params: { date: '2027-03-01' } } as any} />, a);
    await fireEvent.changeText(await screen.findByLabelText('Search contacts'), 'Ann');
    await fireEvent.press(await screen.findByText('Ann Lee'));
    await fireEvent.press(await screen.findByText('10:00'));
    await fireEvent.press(screen.getByText('Book appointment'));
    await waitFor(() => expect(screen.getByTestId('appt-notice')).toHaveTextContent(/just taken/));
    expect(screen.queryByText('10:00')).toBeNull();
    expect(screen.getByText('11:00')).toBeTruthy();
    expect(screen.getByText('Ann Lee')).toBeTruthy(); // the chosen contact survives
  });
});

describe('AppointmentDetailScreen', () => {
  it('shows the appointment in the phone zone and cancels through the API', async () => {
    const cancel = jest.fn(async () => ({ ...appt, status: 'cancelled' }));
    const a = api({ cancelAppointment: cancel });
    const alert = jest.spyOn(require('react-native').Alert, 'alert').mockImplementation((_t, _m, btns: any) => { void btns?.find((b: any) => b.style === 'destructive')?.onPress?.(); });
    await signedIn(<AppointmentDetailScreen navigation={{ goBack: jest.fn(), navigate: jest.fn() } as any} route={{ key: 'k', name: 'AppointmentDetail', params: { uid: 'a1', locationUid: 'l1' } } as any} />, a);
    await waitFor(() => screen.getByText('10:00 AM – 11:00 AM · 60 min'));
    await fireEvent.press(screen.getByText('Cancel appointment'));
    await waitFor(() => expect(cancel).toHaveBeenCalledWith(expect.anything(), 'l1', 'a1'));
    await waitFor(() => expect(screen.getByText('Cancelled')).toBeTruthy());
    alert.mockRestore();
  });
});
