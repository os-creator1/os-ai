import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { AppointmentDetailScreen } from '../src/screens/AppointmentDetailScreen';
import { CalendarScreen } from '../src/screens/CalendarScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
const mockNavigate = jest.fn();
jest.mock('@react-navigation/native', () => ({ ...jest.requireActual('@react-navigation/native'), useNavigation: () => ({ navigate: mockNavigate }), useFocusEffect: (cb: () => void) => { require('react').useEffect(cb, [cb]); } }));
jest.mock('../src/format/zone', () => ({ ...jest.requireActual('../src/format/zone'), deviceZone: () => 'UTC' }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, calendar: true } }] };
const iso = (hoursAgo: number) => new Date(Date.now() - hoursAgo * 3600e3).toISOString();
const appt = (over: Record<string, unknown> = {}) => ({
  uid: 'a1', location_uid: 'l1', location_name: 'Main', status: 'scheduled', title: 'Consult', color: null, start_at: iso(3), end_at: iso(2),
  duration_minutes: 60, staff_name: 'Sam', contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }, cancellation_reason: null, timezone: 'UTC', meeting: null, ...over,
});
function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    calendarLocations: jest.fn(async () => ({ timezone: 'UTC', locations: [{ uid: 'l1', name: 'Main', primary: true }] })), ...over,
  };
}
async function signedIn(ui: React.ReactElement, a: any) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}>{ui}</Login></AuthProvider>);
  await waitFor(() => expect(screen.queryByText('ready')).toBeTruthy());
}
const detail = (a: any) => signedIn(<AppointmentDetailScreen navigation={{ goBack: jest.fn(), navigate: mockNavigate } as any} route={{ key: 'k', name: 'AppointmentDetail', params: { uid: 'a1', locationUid: 'l1' } } as any} />, a);

beforeEach(() => mockNavigate.mockClear());

describe('Past meetings tab', () => {
  it('lists ended meetings newest first, asks for the last 30 days, and flags ones with no outcome', async () => {
    const appointments = jest.fn(async () => ({ data: [
      appt({ uid: 'old', title: 'Older', start_at: iso(50), end_at: iso(49), status: 'completed' }),
      appt({ uid: 'new', title: 'Newer', start_at: iso(3), end_at: iso(2) }),
      appt({ uid: 'soon', title: 'Upcoming', start_at: iso(-5), end_at: iso(-4) }),
      appt({ uid: 'gone', title: 'Cancelled one', start_at: iso(10), end_at: iso(9), status: 'cancelled' }),
    ], meta: { timezone: 'UTC' } }));
    await signedIn(<CalendarScreen />, api({ appointments }));
    await fireEvent.press(await screen.findByText('Past'));
    await waitFor(() => screen.getByText('Newer'));
    expect(screen.queryByText('Upcoming')).toBeNull();
    expect(screen.queryByText('Cancelled one')).toBeNull();
    expect(screen.getByText('Set outcome')).toBeTruthy();
    expect(screen.getByText('Completed')).toBeTruthy();
    const titles = screen.getAllByText(/^(Newer|Older)$/).map((n) => n.props.children);
    expect(titles).toEqual(['Newer', 'Older']);
    const [, from, to] = (appointments.mock.calls as any[][]).at(-1)!;
    expect(new Date(to).getTime() - new Date(from).getTime()).toBe(30 * 86400e3);
  });

  it('shows an empty state with nothing in the last 30 days', async () => {
    await signedIn(<CalendarScreen />, api({ appointments: jest.fn(async () => ({ data: [], meta: { timezone: 'UTC' } })) }));
    await fireEvent.press(await screen.findByText('Past'));
    await waitFor(() => screen.getByText('No past meetings'));
  });
});

describe('Outcome and follow-up from a past appointment', () => {
  it('marks it no-show through the API', async () => {
    const noShowAppointment = jest.fn(async () => appt({ status: 'no_show' }));
    await detail(api({ appointment: jest.fn(async () => appt()), noShowAppointment }));
    await fireEvent.press(await screen.findByText('Mark as no-show'));
    await waitFor(() => expect(noShowAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', 'a1'));
    await waitFor(() => expect(screen.getByText('No-show')).toBeTruthy());
    expect(screen.queryByText('Mark as no-show')).toBeNull();
    expect(screen.getByText('Book a follow-up')).toBeTruthy();
  });

  it('marks it completed through the API', async () => {
    const completeAppointment = jest.fn(async () => appt({ status: 'completed' }));
    await detail(api({ appointment: jest.fn(async () => appt()), completeAppointment }));
    await fireEvent.press(await screen.findByText('Mark as completed'));
    await waitFor(() => expect(completeAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', 'a1'));
    await waitFor(() => expect(screen.getByText('Completed')).toBeTruthy());
  });

  it('opens a new appointment for the same contact and service', async () => {
    await detail(api({ appointment: jest.fn(async () => appt({ status: 'completed' })) }));
    await fireEvent.press(await screen.findByText('Book a follow-up'));
    expect(mockNavigate).toHaveBeenCalledWith('NewAppointment', { locationUid: 'l1', bookingTypeName: 'Consult', contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' } });
  });

  it('offers no outcome or follow-up for an upcoming or cancelled appointment', async () => {
    await detail(api({ appointment: jest.fn(async () => appt({ start_at: iso(-5), end_at: iso(-4) })) }));
    await screen.findByText('Reschedule');
    expect(screen.queryByText('Mark as no-show')).toBeNull();
    expect(screen.queryByText('Book a follow-up')).toBeNull();
  });

  it('keeps reschedule and cancel for a meeting that started but has no outcome yet', async () => {
    await detail(api({ appointment: jest.fn(async () => appt()) }));
    expect(await screen.findByText('Reschedule')).toBeTruthy();
    expect(screen.getByText('Cancel appointment')).toBeTruthy();
  });
});
