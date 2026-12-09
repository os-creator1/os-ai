import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { ApiError } from '../src/api/client';
import { NewAppointmentScreen } from '../src/screens/NewAppointmentScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
// The phone is in Vilnius; the business is on Chicago time.
jest.mock('../src/format/zone', () => ({ ...jest.requireActual('../src/format/zone'), deviceZone: () => 'Europe/Vilnius' }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha Booth', features: { conversations: true, contacts: true, calendar: true } }] };
const ann = { uid: 'k1', name: 'Ann Lee', phone: '+14155550182' }; // 415 = Pacific
const saved = { uid: 'a1', location_uid: 'l1', status: 'scheduled' };

function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    calendarLocations: jest.fn(async () => ({ timezone: 'America/Chicago', locations: [{ uid: 'l1', name: 'Main', primary: true }] })),
    bookableContacts: jest.fn(async () => [ann]),
    bookAppointment: jest.fn(async () => saved),
    rescheduleAppointment: jest.fn(async () => saved),
    senders: jest.fn(async () => [{ number: '+15125550100', label: 'Main', primary: true }]),
    startConversation: jest.fn(async () => ({ conversation_uid: 'c1', send_uid: 's', status: 'sent' })),
    createBookableContact: jest.fn(async () => ({ uid: 'k9', name: 'Zed Park', phone: '+12125550199' })),
    ...over,
  };
}
const nav = () => ({ goBack: jest.fn(), replace: jest.fn(), navigate: jest.fn() }) as any;
async function open(a: any, params: Record<string, unknown> = { date: '2030-03-01' }, n = nav()) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}><NewAppointmentScreen navigation={n} route={{ key: 'k', name: 'NewAppointment', params } as any} /></Login></AuthProvider>);
  await waitFor(() => screen.getByText('When'));
  return n;
}
async function pickAnn() {
  await fireEvent.changeText(await screen.findByLabelText('Search contacts'), 'Ann');
  await fireEvent.press(await screen.findByText('Ann Lee'));
}

describe('New appointment (design: customer time zone, two clocks, review)', () => {
  it("guesses the customer's zone from the area code and shows both clocks", async () => {
    await open(api());
    await pickAnn();
    expect(screen.getByText('Ann is in Pacific Time')).toBeTruthy();
    expect(screen.getByText('From the 415 area code')).toBeTruthy();
    // 10:00 AM Vilnius (UTC+2) = 08:00Z = midnight in Pacific.
    expect(screen.getByText('YOUR TIME')).toBeTruthy();
    expect(screen.getByText("ANN'S TIME")).toBeTruthy();
    expect(screen.getAllByText('10:00 AM').length).toBe(2); // the Time field and your clock
    expect(screen.getAllByText('12:00 AM').length).toBe(1); // their clock
  });

  it('lets you change their zone from the sheet', async () => {
    await open(api());
    await pickAnn();
    await fireEvent.press(screen.getByLabelText('Change their time zone'));
    await fireEvent.press(await screen.findByText('Eastern'));
    expect(screen.getByText('Ann is in Eastern Time')).toBeTruthy();
    expect(screen.getByText('3:00 AM')).toBeTruthy(); // 08:00Z in New York
  });

  it('asks for the zone when the number gives no hint', async () => {
    await open(api({ bookableContacts: jest.fn(async () => [{ uid: 'k2', name: 'Lina', phone: '+37060000000' }]) }));
    await fireEvent.changeText(await screen.findByLabelText('Search contacts'), 'Lin');
    await fireEvent.press(await screen.findByText('Lina'));
    expect(await screen.findByText("Lina's time zone")).toBeTruthy();
  });

  it('needs a customer and a title before it can be reviewed', async () => {
    await open(api());
    expect(screen.getByText('Review appointment')).toBeTruthy();
    await pickAnn();
    await fireEvent.press(screen.getByText('Review appointment'));
    expect(screen.queryByText('Confirm appointment')).toBeNull(); // no title yet
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Booth setup call');
    await fireEvent.press(screen.getByText('Review appointment'));
    expect(await screen.findByText('Confirm appointment')).toBeTruthy();
  });

  it('warns about an awkward hour or a different day before sending', async () => {
    await open(api());
    await pickAnn();
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Booth setup call');
    await fireEvent.press(screen.getByText('Review appointment'));
    const w = await screen.findByTestId('different-day-warning');
    expect(w).toHaveTextContent(/12:00 AM is early for them/);
    expect(w).toHaveTextContent(/Double-check before sending/);
  });

  it('books in the business zone with title and length, then texts the customer the exact preview', async () => {
    const a = api();
    const n = await open(a);
    await pickAnn();
    await fireEvent.changeText(screen.getByLabelText('Title'), '  Booth setup call ');
    await fireEvent.press(screen.getByText('1 hr'));
    await fireEvent.press(screen.getByText('Review appointment'));
    await screen.findByText('Confirm appointment');
    expect(screen.getByText(/Hi Ann, you're booked for Fri, Mar 1 at 12:00 AM Pacific with Alpha Booth\./)).toBeTruthy();
    await fireEvent.press(screen.getByText('Confirm & send'));
    // 08:00Z on 2030-03-01 is 02:00 in Chicago (UTC-6).
    await waitFor(() => expect(a.bookAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', { contact_uid: 'k1', date: '2030-03-01', time: '02:00', title: 'Booth setup call', duration_minutes: 60 }));
    await waitFor(() => expect(a.startConversation).toHaveBeenCalledWith(expect.anything(), { contact_uid: 'k1', from: '+15125550100', body: "Hi Ann, you're booked for Fri, Mar 1 at 12:00 AM Pacific with Alpha Booth." }, expect.any(String)));
    await waitFor(() => expect(n.replace).toHaveBeenCalledWith('AppointmentDetail', { uid: 'a1', locationUid: 'l1' }));
  });

  it('still opens the appointment, and says the text failed, when the confirmation could not be sent', async () => {
    const a = api({ startConversation: jest.fn(async () => { throw new Error('no balance'); }) });
    const n = await open(a);
    await pickAnn();
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Call');
    await fireEvent.press(screen.getByText('Review appointment'));
    await fireEvent.press(await screen.findByText('Confirm & send'));
    await waitFor(() => expect(n.replace).toHaveBeenCalledWith('AppointmentDetail', { uid: 'a1', locationUid: 'l1', textFailed: true }));
  });

  it('keeps the form and explains when the time is not available', async () => {
    const a = api({ bookAppointment: jest.fn(async () => { throw new ApiError(409, 'slot_unavailable', 'taken', false, null, null); }) });
    const n = await open(a);
    await pickAnn();
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Call');
    await fireEvent.press(screen.getByText('Review appointment'));
    await fireEvent.press(await screen.findByText('Confirm & send'));
    await waitFor(() => expect(screen.getByTestId('appt-notice')).toHaveTextContent(/not free/));
    expect(n.replace).not.toHaveBeenCalled();
    expect(a.startConversation).not.toHaveBeenCalled();
    expect(screen.getByLabelText('Title').props.value).toBe('Call');
  });

  it('starts with the customer already chosen when booking a follow-up', async () => {
    await open(api(), { date: '2030-03-01', contact: ann });
    expect(await screen.findByTestId('customer-card')).toBeTruthy();
    expect(screen.getByText('Ann is in Pacific Time')).toBeTruthy();
  });

  it('can create a contact just for this meeting and use it', async () => {
    const a = api();
    await open(a);
    await fireEvent.press(await screen.findByText('New contact for this meeting'));
    await fireEvent.changeText(screen.getByLabelText('New contact name'), 'Zed Park');
    await fireEvent.changeText(screen.getByLabelText('New contact phone'), '+12125550199');
    await fireEvent.press(screen.getByText('Add customer'));
    await waitFor(() => expect(a.createBookableContact).toHaveBeenCalledWith(expect.anything(), 'l1', { name: 'Zed Park', phone: '+12125550199' }));
    expect(await screen.findByText('Zed is in Eastern Time')).toBeTruthy();
  });

  it('shows only When for a reschedule and moves the appointment', async () => {
    const a = api();
    const n = await open(a, { date: '2030-03-01', rescheduleUid: 'a1', locationUid: 'l1' });
    expect(screen.queryByText('Title')).toBeNull();
    await fireEvent.press(screen.getByText('Move appointment'));
    await waitFor(() => expect(a.rescheduleAppointment).toHaveBeenCalledWith(expect.anything(), 'l1', 'a1', { date: '2030-03-01', time: '02:00' }));
    await waitFor(() => expect(n.replace).toHaveBeenCalled());
  });

  it('switches the When fields to the customer’s time zone', async () => {
    await open(api());
    await pickAnn();
    await fireEvent.press(screen.getByText("Ann's time"));
    expect(screen.getAllByText('12:00 AM').length).toBe(2); // the Time field now reads in their zone, plus their clock
    expect(screen.getAllByText('10:00 AM').length).toBe(1); // only your clock
  });
});
