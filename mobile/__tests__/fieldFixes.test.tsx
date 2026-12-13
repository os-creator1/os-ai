import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { AppointmentDetailScreen } from '../src/screens/AppointmentDetailScreen';
import { NewAppointmentScreen } from '../src/screens/NewAppointmentScreen';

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


const future = (over: Record<string, unknown> = {}) => appt({ start_at: new Date(Date.now() + 86400e3).toISOString(), end_at: new Date(Date.now() + 90000e3).toISOString(), ...over });
const co = { uid: 'k1', name: 'Ricardo Faulkner', phone: '+13525739572', company: 'Sunrise Photo Booths', directions_url: 'https://www.google.com/maps/place/Sunrise/@28.5,-81.3,17z' };
const openUrl = jest.spyOn(require('react-native').Linking, 'openURL').mockResolvedValue(undefined as never);

beforeEach(() => { mockNavigate.mockClear(); openUrl.mockClear(); });

describe('Appointment: customer business, directions, message, contact', () => {
  it('shows the customer\'s business name (then contact name, then phone) and opens their saved Maps link only', async () => {
    await detail(api({ appointment: jest.fn(async () => future({ contact: co, location_name: 'Motion Grove Photo Booth' })) }));
    expect((await screen.findAllByText('Sunrise Photo Booths')).length).toBe(2); // directions row + contact row
    expect(screen.getByText('Ricardo Faulkner · +13525739572')).toBeTruthy();
    await fireEvent.press(screen.getByLabelText('Directions'));
    expect(openUrl).toHaveBeenCalledWith('https://www.google.com/maps/place/Sunrise/@28.5,-81.3,17z');
  });

  it('falls back to the contact name, then the phone, and never searches Maps for our own location name', async () => {
    await detail(api({ appointment: jest.fn(async () => future({ contact: { ...co, company: null, directions_url: null }, location_name: 'Motion Grove Photo Booth' })) }));
    await screen.findByText('Ricardo Faulkner');
    expect(screen.getByText('Motion Grove Photo Booth')).toBeTruthy();
    expect(screen.queryByLabelText('Directions')).toBeNull();
    expect(openUrl).not.toHaveBeenCalled();
  });

  it('Message opens the exact conversation with that number; the name opens the contact', async () => {
    const conversations = jest.fn(async () => ({ data: [
      { uid: 'c-other', display_name: 'Someone', phone: '+13525739579', channel: 'sms' },
      { uid: 'c-exact', display_name: 'Sunrise Photo Booths', phone: '+13525739572', channel: 'sms' },
    ], meta: { page: 1, next_page: null } }));
    await detail(api({ appointment: jest.fn(async () => future({ contact: co })), conversations }));
    await fireEvent.press(await screen.findByTestId('appt-message'));
    await waitFor(() => expect(conversations).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ search: '13525739572' })));
    await waitFor(() => expect(mockNavigate).toHaveBeenCalledWith('ConversationDetail', { uid: 'c-exact', title: 'Sunrise Photo Booths' }));
    mockNavigate.mockClear();
    await fireEvent.press(screen.getByTestId('appt-contact'));
    expect(mockNavigate).toHaveBeenCalledWith('ContactProfile', { uid: 'k1' });
  });

  it('Message finds the customer\'s thread even when it is closed', async () => {
    const closed = { uid: 'c-closed', display_name: 'Sunrise Photo Booths', phone: '+13525739572', channel: 'sms' };
    const conversations = jest.fn(async (_s: unknown, q: { filter?: string }) => ({ data: q.filter === 'closed' ? [closed] : [], meta: { page: 1, next_page: null } }));
    await detail(api({ appointment: jest.fn(async () => future({ contact: co })), conversations }));
    await fireEvent.press(await screen.findByTestId('appt-message'));
    await waitFor(() => expect(mockNavigate).toHaveBeenCalledWith('ConversationDetail', { uid: 'c-closed', title: 'Sunrise Photo Booths' }));
  });

  it('Message starts a new text to that number when there is no conversation yet', async () => {
    const conversations = jest.fn(async () => ({ data: [], meta: { page: 1, next_page: null } }));
    await detail(api({ appointment: jest.fn(async () => future({ contact: co })), conversations }));
    await fireEvent.press(await screen.findByTestId('appt-message'));
    await waitFor(() => expect(mockNavigate).toHaveBeenCalledWith('NewConversation', { phone: '+13525739572' }));
  });
});

describe('New appointment: default time is never in the past', () => {
  beforeEach(() => { jest.useFakeTimers({ now: new Date('2026-12-13T17:17:00Z'), doNotFake: ['setTimeout', 'setInterval', 'clearTimeout', 'clearInterval', 'setImmediate', 'clearImmediate', 'nextTick', 'queueMicrotask', 'performance', 'requestAnimationFrame', 'cancelAnimationFrame'] }); });
  afterEach(() => jest.useRealTimers());
  const form = async (params: Record<string, unknown>) => {
    const a = api({ calendarLocations: jest.fn(async () => ({ timezone: 'UTC', locations: [{ uid: 'l1', name: 'Main', primary: true }] })), bookableContacts: jest.fn(async () => []) });
    const { Login } = require('./helpers');
    await render(<AuthProvider apiOverride={a}><Login api={a}><NewAppointmentScreen navigation={{ goBack: jest.fn(), navigate: jest.fn(), replace: jest.fn() } as any} route={{ key: 'k', name: 'NewAppointment', params } as any} /></Login></AuthProvider>);
    await waitFor(() => screen.getByText('When'));
  };

  it('today (its 10:00 AM already behind us) opens on the next half hour, with no "already passed" warning', async () => {
    await form({ date: '2026-12-13' });
    await waitFor(() => expect(screen.getByText('Sun, Dec 13')).toBeTruthy());
    expect(screen.getByText('5:30 PM')).toBeTruthy();
    expect(screen.queryByText(/already passed/)).toBeNull();
  });

  it('a future date keeps the normal 10:00 AM', async () => {
    await form({ date: '2026-12-14' });
    await waitFor(() => expect(screen.getByText('Mon, Dec 14')).toBeTruthy());
    expect(screen.getByText('10:00 AM')).toBeTruthy();
    expect(screen.queryByText(/already passed/)).toBeNull();
  });
});
