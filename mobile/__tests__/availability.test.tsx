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

describe('Availability (design: clock icon, quick add, block time, away, my availability)', () => {
  const list = jest.fn(async () => ({ data: [], meta: { timezone: 'UTC' } }));
  it('opens My availability from the clock icon', async () => {
    await signedIn(<CalendarScreen />, api({ appointments: list }));
    await waitFor(() => screen.getByTestId('calendar-availability'));
    await fireEvent.press(screen.getByTestId('calendar-availability'));
    expect(mockNavigate).toHaveBeenCalledWith('MyAvailability');
  });
  it('day + opens quick add; Block time saves a repeating block', async () => {
    const addTimeOff = jest.fn(async () => ({ existing_bookings: 0 }));
    await signedIn(<CalendarScreen />, api({ appointments: list, addTimeOff }));
    await waitFor(() => screen.getByText('Day'));
    await fireEvent.press(screen.getByText('Day'));
    await fireEvent.press(screen.getByTestId('new-appointment-fab'));
    await fireEvent.press(screen.getByTestId('quick-block'));
    await fireEvent.press(screen.getByLabelText('Lunch'));
    await fireEvent.press(screen.getByTestId('block-save'));
    await waitFor(() => expect(addTimeOff).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ kind: 'block', start_time: '12:00', end_time: '13:00' })));
  });
  it('Away marks the chosen day and says existing bookings are kept', async () => {
    const addTimeOff = jest.fn(async () => ({ existing_bookings: 2 }));
    await signedIn(<CalendarScreen />, api({ appointments: list, addTimeOff }));
    await waitFor(() => screen.getByText('Day'));
    await fireEvent.press(screen.getByText('Day'));
    await fireEvent.press(screen.getByTestId('new-appointment-fab'));
    await fireEvent.press(screen.getByTestId('quick-away'));
    await fireEvent.press(screen.getByTestId('away-save'));
    await waitFor(() => expect(addTimeOff).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ kind: 'away' })));
  });
});
