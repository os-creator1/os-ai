import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { DayHoursScreen } from '../src/screens/DayHoursScreen';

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

beforeEach(() => jest.clearAllMocks());
const weekly = [0, 1, 2, 3, 4, 5, 6].map((day) => ({ day, windows: day === 3 ? [{ start: '18:00', end: '21:00' }] : day === 6 ? [{ start: '17:00', end: '23:00' }] : [] }));
const nav = { goBack: jest.fn(), navigate: jest.fn() } as any;
const av = () => ({ availability: jest.fn(async () => ({ timezone: 'UTC', location_uid: 'l1', weekly, changes: [] })), availabilityDays: jest.fn(async () => [{ date: '2027-03-03', windows: [{ start: '18:00', end: '21:00' }], changed: false, blocks: [], override_note: null }]), appointments: jest.fn(async () => ({ data: [], meta: { timezone: 'UTC' } })) });

describe('Change hours: pick another day', () => {
  it('lets you move from a date to a different date', async () => {
    const a = av();
    await signedIn(<DayHoursScreen navigation={nav} route={{ key: 'k', name: 'DayHours', params: { date: '2027-03-03' } } as any} />, api(a));
    await waitFor(() => screen.getByTestId('change-day'));
    await fireEvent.press(screen.getByTestId('change-day'));
    expect(screen.getByTestId('month-grid')).toBeTruthy();
  });
  it('lets you switch weekday when editing the usual weekly hours', async () => {
    const a = av();
    await signedIn(<DayHoursScreen navigation={nav} route={{ key: 'k', name: 'DayHours', params: { weekday: 3 } } as any} />, api(a));
    await waitFor(() => screen.getByText('Usually 6 PM – 9 PM'));
    await fireEvent.press(screen.getByTestId('weekday-6'));
    await waitFor(() => screen.getByText('Usually 5 PM – 11 PM'));
  });
});
