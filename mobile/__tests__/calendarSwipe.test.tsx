import React from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { CalendarScreen } from '../src/screens/CalendarScreen';

const mockFocus = new Set<() => void>();
jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
jest.mock('@react-navigation/native', () => ({ ...jest.requireActual('@react-navigation/native'), useNavigation: () => ({ navigate: jest.fn() }), useFocusEffect: (cb: () => void) => { mockFocus.add(cb); require('react').useEffect(cb, [cb]); } }));
jest.mock('../src/format/zone', () => ({ ...jest.requireActual('../src/format/zone'), deviceZone: () => 'UTC' }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, calendar: true } }] };
const meeting = { uid: 'm1', location_uid: 'l1', location_name: 'Main', status: 'scheduled', title: 'Planning meeting', color: null, start_at: '2026-12-14T15:00:00Z', end_at: '2026-12-14T16:00:00Z', duration_minutes: 60, staff_name: 'Sam', contact: null, cancellation_reason: null, timezone: 'UTC', meeting: null };
const old = { ...meeting, uid: 'm2', title: 'Old visit', start_at: '2026-11-10T15:00:00Z', end_at: '2026-11-10T16:00:00Z' };

/** Like the real endpoint: only what falls inside [from, to]. */
function api(all: any[]): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    calendarLocations: jest.fn(async () => ({ timezone: 'UTC', locations: [{ uid: 'l1', name: 'Main', primary: true }] })),
    appointments: jest.fn(async (_s: unknown, from: string, to: string) => ({ data: all.filter((a) => a.start_at.slice(0, 10) >= from && a.start_at.slice(0, 10) <= to), meta: { timezone: 'UTC' } })),
  };
}
async function open(a: any) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}><CalendarScreen /></Login></AuthProvider>);
  await waitFor(() => screen.getByTestId('calendar-screen'));
}
/** One swipe: +1 = next week (finger moves left), -1 = previous week. Uses the strip's accessibility action, the same path a swipe ends in. */
async function swipe(dir: 1 | -1) {
  await act(async () => { screen.getByTestId('week-strip').props.onAccessibilityAction({ nativeEvent: { actionName: dir === 1 ? 'increment' : 'decrement' } }); });
}
const current = () => within(screen.getByTestId('week-current'));
const dayNums = () => current().getAllByRole('button').map((b) => b.props.accessibilityLabel as string);

beforeEach(() => { jest.useFakeTimers({ now: new Date('2026-12-11T15:00:00Z'), doNotFake: ['setTimeout', 'setInterval', 'clearTimeout', 'clearInterval', 'setImmediate', 'clearImmediate', 'nextTick', 'queueMicrotask', 'performance', 'requestAnimationFrame', 'cancelAnimationFrame'] }); });
afterEach(() => jest.useRealTimers());

describe('Calendar week strip dots', () => {
  it('draws one dot per booking on a day, at most three, and none for cancelled ones', async () => {
    const mk = (uid: string, over: Record<string, unknown> = {}) => ({ ...meeting, uid, ...over });
    await open(api([mk('a'), mk('b'), mk('c'), mk('d'), mk('x', { status: 'cancelled' }), mk('e', { start_at: '2026-12-15T15:00:00Z', end_at: '2026-12-15T16:00:00Z' })]));
    await swipe(1);
    await waitFor(() => screen.getByTestId('dot-2026-12-14'));
    expect(screen.getByTestId('dot-2026-12-14').children).toHaveLength(3);
    expect(screen.getByTestId('dot-2026-12-15').children).toHaveLength(1);
  });
});

describe('Calendar week strip swipe', () => {
  it('Friday Dec 11 → one swipe left shows Dec 14–20 with a dot on Monday; tapping Monday selects it and Day stays on Monday', async () => {
    await open(api([meeting]));
    await waitFor(() => screen.getByText('Planning meeting'));          // visible in Agenda while Monday is outside the strip
    expect(dayNums()[0]).toMatch(/Monday, Dec 7|Mon.*Dec.*7/);
    expect(screen.getByText('December')).toBeTruthy();

    await swipe(1);
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*14/));
    expect(dayNums()[6]).toMatch(/Dec.*20/);
    expect(dayNums()).toHaveLength(7);
    await waitFor(() => expect(screen.getByTestId('dot-2026-12-14')).toBeTruthy());   // the Monday dot

    // Browsing alone does not change the selection: Friday is still selected.
    expect(current().getAllByRole('button')[0].props.accessibilityState.selected).toBe(false);

    await fireEvent.press(current().getAllByRole('button')[0]);
    await waitFor(() => expect(current().getAllByRole('button')[0].props.accessibilityState.selected).toBe(true));
    expect(screen.getByText('Planning meeting')).toBeTruthy();

    await fireEvent.press(screen.getByText('Day'));
    await waitFor(() => expect(screen.getByText('Planning meeting')).toBeTruthy());
    expect(current().getAllByRole('button')[0].props.accessibilityState.selected).toBe(true);
    expect(screen.getByText(/Monday, Dec 14/)).toBeTruthy();
  });

  it('shows the appointment dot only on the day that has a meeting', async () => {
    await open(api([meeting]));
    await swipe(1);
    await waitFor(() => screen.getByTestId('dot-2026-12-14'));
    expect(current().queryAllByTestId(/^dot-/)).toHaveLength(1);
  });

  it('keeps going into the past, loading dots only for the weeks reached', async () => {
    const a = api([old]);
    await open(a);
    for (let i = 0; i < 5; i++) await swipe(-1);                         // Dec 7 → Nov 2
    await waitFor(() => expect(dayNums()[0]).toMatch(/Nov.*2\b/));
    expect(screen.getByText('November')).toBeTruthy();
    await waitFor(() => expect(a.appointments.mock.calls.some((c: any[]) => c[1] <= '2026-11-10' && c[2] >= '2026-11-10')).toBe(true));
    await swipe(1);                                                      // Nov 9–15 holds Nov 10
    await waitFor(() => expect(dayNums()[0]).toMatch(/Nov.*9/));
    // It never fetched a giant range: every request spans at most a few weeks.
    const spans = a.appointments.mock.calls.map((c: any[]) => (Date.parse(c[2]) - Date.parse(c[1])) / 864e5);
    expect(Math.max(...spans.filter((d: number) => d < 100))).toBeLessThan(100);
  });

  it('crosses December into January (and shows the year), then back', async () => {
    await open(api([]));
    await swipe(1); await swipe(1); await swipe(1);                      // Dec 14, 21, 28
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*28/));
    expect(dayNums()[6]).toMatch(/Jan.*3/);
    expect(screen.getByText('December')).toBeTruthy();                   // Friday Dec 11 not in this week → heading follows the week's Thursday (Dec 31)
    await swipe(1);                                                      // Jan 4–10 2027
    await waitFor(() => expect(dayNums()[0]).toMatch(/Jan.*4/));
    expect(screen.getByText('January 2027')).toBeTruthy();
    await swipe(-1);
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*28/));
  });

  it('Today returns to the current week and selects today, however far you scrolled', async () => {
    await open(api([]));
    for (let i = 0; i < 30; i++) await swipe(1);
    await waitFor(() => expect(screen.getByText(/\d{4}$/)).toBeTruthy());
    await fireEvent.press(screen.getByLabelText('Today'));
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*7/));
    expect(screen.getByText('December')).toBeTruthy();
    const sel = current().getAllByRole('button').filter((b) => b.props.accessibilityState.selected);
    expect(sel).toHaveLength(1);
    expect(sel[0].props.accessibilityLabel).toMatch(/Dec.*11/);
  });

  it('a real finger drag left moves to the next week, and a small nudge does not', async () => {
    await open(api([]));
    const strip = () => screen.getByTestId('week-strip');
    let clock = 0;
    const ev = (x: number, t: number) => ({ touchHistory: { indexOfSingleActiveTouch: 0, mostRecentTimeStamp: t, numberActiveTouches: 1, touchBank: [{ touchActive: true, startPageX: 300, startPageY: 100, startTimeStamp: clock, currentPageX: x, currentPageY: 100, currentTimeStamp: t, previousPageX: 300, previousPageY: 100, previousTimeStamp: t }] }, nativeEvent: {} });
    const drag = async (toX: number) => {
      clock += 1000;
      await act(async () => { strip().props.onResponderGrant(ev(toX, clock + 50)); strip().props.onResponderMove(ev(toX, clock + 60)); strip().props.onResponderRelease(ev(toX, clock + 400)); });
      for (let i = 0; i < 6; i++) await act(async () => { jest.advanceTimersByTime(60); await new Promise((r) => setTimeout(r, 20)); });   // let the 160 ms slide finish (Date is faked here)
    };
    await drag(290);                                                      // 10 px: a nudge
    expect(dayNums()[0]).toMatch(/Dec.*7/);
    await drag(60);                                                       // 240 px to the left
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*14/));
    await drag(560);                                                      // 260 px to the right
    await waitFor(() => expect(dayNums()[0]).toMatch(/Dec.*7/));
  });

  it('asks the server for a day more on each side, because it reads dates in the business zone and the screen shows the phone\'s day', async () => {
    const a = api([]);
    await open(a);
    await waitFor(() => expect(a.appointments).toHaveBeenCalled());
    // Friday Dec 11 → its week starts Mon Dec 7; the main query starts Dec 6 and the dot query reaches Nov 29 .. Dec 21
    expect(a.appointments.mock.calls.some((c: any[]) => c[1] === '2026-12-06')).toBe(true);
    expect(a.appointments.mock.calls.some((c: any[]) => c[1] === '2026-11-29' && c[2] === '2026-12-21')).toBe(true);
  });

  it('forgets the dot of a cancelled/moved booking when you come back to the tab', async () => {
    const all = [meeting];
    const a = api(all);
    await open(a);
    await swipe(1);
    await waitFor(() => screen.getByTestId('dot-2026-12-14'));
    all.length = 0;                                           // the booking was cancelled elsewhere
    await act(async () => { mockFocus.forEach((cb) => cb()); });
    await waitFor(() => expect(screen.queryByTestId('dot-2026-12-14')).toBeNull());
  });
});
