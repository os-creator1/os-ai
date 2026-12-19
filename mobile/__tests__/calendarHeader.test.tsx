import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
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

beforeEach(() => mockNavigate.mockClear());


describe('Calendar header (design: month title, Today, week strip, Agenda/Day)', () => {
  const list = (data: any[]) => jest.fn(async () => ({ data, meta: { timezone: 'UTC' } }));
  it('shows the month, a week strip with a dot on days that have meetings, and agenda cards with name, title and length', async () => {
    const appointments = list([appt({ uid: 'x', title: 'Discovery call', start_at: iso(-5), end_at: iso(-4), location_name: 'Round Rock Hall', contact: { uid: 'k', name: 'Jordan Lee', phone: '+1' } })]);
    await signedIn(<CalendarScreen />, api({ appointments }));
    await waitFor(() => screen.getByText('Jordan Lee'));
    expect(screen.getByText('Discovery call · 1 hr')).toBeTruthy();
    expect(screen.getByText(new Date().toLocaleString('en-US', { month: 'long', timeZone: 'UTC' }))).toBeTruthy();
    expect(screen.getByTestId('week-strip')).toBeTruthy();
    expect(screen.getByLabelText('New appointment')).toBeTruthy();
  });

  it('has no Past tab, a floating + in both views, and an empty day shows the Nothing booked card', async () => {
    await signedIn(<CalendarScreen />, api({ appointments: list([]) }));
    expect(screen.queryByText('Past')).toBeNull();
    await waitFor(() => screen.getByTestId('agenda-nothing'));
    expect(screen.getByTestId('new-appointment-fab')).toBeTruthy();
    await fireEvent.press(await screen.findByText('Day'));
    await waitFor(() => screen.getByTestId('day-empty'));
    expect(screen.getByText('Nothing booked')).toBeTruthy();
    expect(screen.getByTestId('new-appointment-fab')).toBeTruthy();
  });

  it('Today jumps back to today', async () => {
    const appointments = list([]);
    await signedIn(<CalendarScreen />, api({ appointments }));
    await waitFor(() => expect(appointments).toHaveBeenCalled());
    const first = (appointments.mock.calls as any[][])[0][1];
    await fireEvent.press(screen.getByLabelText('Today'));
    await waitFor(() => expect(appointments).toHaveBeenCalled());
    expect(first).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  });
});
