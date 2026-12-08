import React from 'react';
import { Linking } from 'react-native';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { AppointmentDetailScreen } from '../src/screens/AppointmentDetailScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));

jest.mock('../src/format/zone', () => ({ ...jest.requireActual('../src/format/zone'), deviceZone: jest.fn(() => 'America/Chicago') }));
const zone = require('../src/format/zone') as { deviceZone: jest.Mock };

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, calendar: true } }] };
const URL_OK = 'https://us02web.zoom.us/j/84012345678';
const appt = (over: Record<string, unknown> = {}) => ({
  uid: 'a1', location_uid: 'l1', location_name: 'Main', status: 'scheduled', title: 'Consult', color: null, start_at: '2027-03-01T16:00:00Z', end_at: '2027-03-01T17:00:00Z',
  duration_minutes: 60, staff_name: 'Sam', contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }, cancellation_reason: null, timezone: 'America/Chicago',
  meeting: { type: 'zoom', label: 'Zoom meeting', zoom_state: 'ready', join_url: URL_OK }, ...over,
});

async function open(a: Record<string, unknown>) {
  const { Login } = require('./helpers');
  const api: any = {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    calendarLocations: jest.fn(async () => ({ timezone: 'America/Chicago', locations: [{ uid: 'l1', name: 'Main', primary: true }] })),
    appointment: jest.fn(async () => a),
  };
  await render(<AuthProvider apiOverride={api}><Login api={api}><AppointmentDetailScreen navigation={{ goBack: jest.fn(), navigate: jest.fn() } as any} route={{ key: 'k', name: 'AppointmentDetail', params: { uid: 'a1', locationUid: 'l1' } } as any} /></Login></AuthProvider>);
  await waitFor(() => screen.getByText('Consult'));
}

describe('Appointment time zone', () => {
  it("shows the time in the phone's zone, not the location's", async () => {
    zone.deviceZone.mockReturnValue('America/New_York');
    await open(appt({ timezone: 'Europe/Vilnius' })); // 16:00Z
    expect(screen.getByText('11:00 AM – 12:00 PM · 60 min')).toBeTruthy();
    expect(screen.getByText('Times shown in your time zone')).toBeTruthy();
  });
});

describe('Join Zoom on the appointment', () => {
  let open$: jest.SpyInstance;
  beforeEach(() => { open$ = jest.spyOn(Linking, 'openURL').mockResolvedValue(true as never); });
  afterEach(() => open$.mockRestore());

  it('shows a Join button for a ready Zoom meeting and opens the join link', async () => {
    await open(appt());
    expect(screen.getByText('Zoom meeting')).toBeTruthy();
    await fireEvent.press(screen.getByText('Join Zoom meeting'));
    expect(open$).toHaveBeenCalledWith(URL_OK);
  });

  it('says the meeting is being created while Zoom is not ready, with no button', async () => {
    await open(appt({ meeting: { type: 'zoom', label: 'Zoom meeting', zoom_state: 'pending', join_url: null } }));
    expect(screen.getByText(/Creating the Zoom meeting/)).toBeTruthy();
    expect(screen.queryByText('Join Zoom meeting')).toBeNull();
  });

  it('says so when the Zoom meeting could not be created', async () => {
    await open(appt({ meeting: { type: 'zoom', label: 'Zoom meeting', zoom_state: 'failed', join_url: null } }));
    expect(screen.getByText(/could not be created/)).toBeTruthy();
    expect(screen.queryByText('Join Zoom meeting')).toBeNull();
  });

  it('offers no join for a cancelled appointment even if a link is present', async () => {
    await open(appt({ status: 'cancelled' }));
    expect(screen.queryByText('Join Zoom meeting')).toBeNull();
  });

  it.each(['https://evil.example/j/84012345678', 'http://us02web.zoom.us/j/84012345678', 'https://us02web.zoom.us/s/84012345678?zak=x', 'javascript:alert(1)'])('never offers a link that is not a Zoom participant link: %s', async (bad) => {
    await open(appt({ meeting: { type: 'zoom', label: 'Zoom meeting', zoom_state: 'ready', join_url: bad } }));
    expect(screen.queryByText('Join Zoom meeting')).toBeNull();
    expect(open$).not.toHaveBeenCalled();
  });

  it('shows an in-person meeting as text only', async () => {
    await open(appt({ meeting: { type: 'in_person', label: 'In person' } }));
    expect(screen.getByText('In person')).toBeTruthy();
    expect(screen.queryByText('Join Zoom meeting')).toBeNull();
  });
});
