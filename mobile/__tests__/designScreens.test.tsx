import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { PipelineScreen, boardSummary, money, timeHere } from '../src/screens/PipelineScreen';
import { CallsScreen, dialFormat } from '../src/screens/CallsScreen';
import { durationLabel, hoursLabel } from '../src/screens/CalendarScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
const mockNavigate = jest.fn();
jest.mock('@react-navigation/native', () => ({ ...jest.requireActual('@react-navigation/native'), useNavigation: () => ({ navigate: mockNavigate }), useFocusEffect: (cb: () => void) => { require('react').useEffect(cb, [cb]); } }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, opportunities: true, calls: true } }] };
const NOW = Date.parse('2026-03-20T12:00:00Z');
const card = (uid: string, over: Record<string, unknown> = {}) => ({ uid, title: 'Wedding photographer', value: '$2,450.00', value_minor: 245000, status: 'open', contact_status: null, stage_entered_at: new Date(Date.now() - 2 * 86_400_000 - 3600e3).toISOString(), contact: { uid: 'k1', name: 'Mila Wilson', phone: '+15551110001' }, ...over });
const board = (over: Record<string, unknown> = {}) => ({
  pipeline: { uid: 'p1', name: 'Clients' }, currency: 'USD', total: 3,
  columns: [{ key: 's1', name: 'New', count: 1, label: '$2,450', cards: [card('d1')] }, { key: 's2', name: 'Meeting', count: 2, label: '$1,000', cards: [card('d2', { value_minor: 50000, value: '$500.00' }), card('d3', { value_minor: 50000, value: '$500.00', stage_entered_at: null })] }],
  ...over,
});
function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    pipelines: jest.fn(async () => [{ uid: 'p1', name: 'Clients', stages: [{ uid: 's1', name: 'New' }, { uid: 's2', name: 'Meeting' }] }, { uid: 'p2', name: 'Inquiries', stages: [{ uid: 's9', name: 'Lead' }] }]),
    board: jest.fn(async () => board()),
    moveDeal: jest.fn(async () => ({})), dealAction: jest.fn(async () => ({})),
    ...over,
  };
}
async function signedIn(ui: React.ReactElement, a: any) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}>{ui}</Login></AuthProvider>);
  await waitFor(() => expect(screen.queryByText('ready')).toBeTruthy());
}
beforeEach(() => mockNavigate.mockClear());

describe('design helpers', () => {
  it('says how long a deal has been in its stage, amber from five days', () => {
    expect(timeHere('2026-03-18T12:00:00Z', NOW)).toEqual({ text: '2 days here', stale: false });
    expect(timeHere('2026-03-13T12:00:00Z', NOW)).toEqual({ text: '1 week here', stale: true });
    expect(timeHere('2026-03-19T12:00:00Z', NOW)?.text).toBe('1 day here');
    expect(timeHere(null, NOW)).toBeNull();
  });
  it('sums a board only when every card is on hand', () => {
    expect(boardSummary(board() as any)).toEqual({ count: 3, value: '$3,450' });
    const cut = board({ columns: [{ key: 's1', name: 'New', count: 9, label: '', cards: [card('d1')] }] });
    expect(boardSummary(cut as any).value).toBeNull();
    expect(money(984000, 'USD')).toBe('$9,840');
  });
  it('formats the dialled number as it is typed', () => {
    expect(dialFormat('512')).toBe('512');
    expect(dialFormat('512555')).toBe('(512) 555');
    expect(dialFormat('51255501')).toBe('(512) 555-01');
    expect(dialFormat('5125550177')).toBe('(512) 555-0177');
    expect(dialFormat('+447700900123')).toBe('+447700900123');
  });
  it('labels appointment length and opening hours', () => {
    expect([30, 60, 90].map(durationLabel)).toEqual(['30 min', '1 hr', '1 hr 30 min']);
    expect(hoursLabel([{ start: '10:00', end: '18:00' }])).toBe('10 AM – 6 PM');
    expect(hoursLabel([])).toBeNull();
  });
});

describe('Pipeline (design: switcher, stage chips, deal cards, move sheet)', () => {
  it('shows the summary, stage counts and a card with its quick actions', async () => {
    await signedIn(<PipelineScreen />, api());
    await waitFor(() => screen.getByText('Mila Wilson'));
    expect(screen.getByTestId('pipeline-summary')).toHaveTextContent('3 open · $3,450');
    expect(screen.getByText('Meeting')).toBeTruthy();
    expect(screen.getByText('2 days here')).toBeTruthy();
    expect(screen.getByLabelText('Call')).toBeTruthy();
    await fireEvent.press(screen.getByLabelText('Text'));
    expect(mockNavigate).toHaveBeenCalledWith('NewConversation', { phone: '+15551110001' });
  });

  it('flags open leads nobody has been in touch with, and nothing else', async () => {
    const b = board({ columns: [{ key: 's1', name: 'New', count: 2, label: '', cards: [card('n1', { contact_status: 'no_contact' }), card('n2', { contact_status: 'in_contact' })] }], total: 2 });
    await signedIn(<PipelineScreen />, api({ board: jest.fn(async () => b) }));
    await waitFor(() => screen.getByTestId('no-contact-n1'));
    expect(screen.queryByTestId('no-contact-n2')).toBeNull();
  });

  it('switches pipeline from the sheet, which lists each one with its open count', async () => {
    const a = api({ board: jest.fn(async (_s: any, uid?: string) => (uid === 'p2' ? board({ pipeline: { uid: 'p2', name: 'Inquiries' }, total: 1, columns: [{ key: 's9', name: 'Lead', count: 1, label: '', cards: [card('x1', { contact: { uid: 'k9', name: 'Sam Reed', phone: '+15552220002' } })] }] }) : board())) });
    await signedIn(<PipelineScreen />, a);
    await waitFor(() => screen.getByText('Mila Wilson'));
    await fireEvent.press(screen.getByTestId('pipeline-switch'));
    await waitFor(() => screen.getByText('1 open · $2,450'));
    await fireEvent.press(screen.getByTestId('pipeline-option-p2'));
    await waitFor(() => screen.getByText('Sam Reed'));
    expect(a.board).toHaveBeenCalledWith(expect.anything(), 'p2', 'open', '');
  });

  it('moves a deal to another stage from the Move sheet, passing the stage it is in', async () => {
    const a = api();
    await signedIn(<PipelineScreen />, a);
    await waitFor(() => screen.getByText('Mila Wilson'));
    await fireEvent.press(screen.getAllByLabelText(/^Move /)[0]);
    await waitFor(() => screen.getByText('Now'));
    await fireEvent.press(screen.getByTestId('move-s2'));
    await waitFor(() => expect(a.moveDeal).toHaveBeenCalledWith(expect.anything(), 'd1', 's2', 's1'));
  });

  it('marks a deal won from the Move sheet', async () => {
    const a = api();
    await signedIn(<PipelineScreen />, a);
    await waitFor(() => screen.getByText('Mila Wilson'));
    await fireEvent.press(screen.getAllByLabelText(/^Move /)[0]);
    await fireEvent.press(await screen.findByLabelText('Won'));
    await waitFor(() => expect(a.dealAction).toHaveBeenCalledWith(expect.anything(), 'd1', 'won'));
  });
});

describe('Keypad (design: formatted number, contact suggestion, round keys)', () => {
  it('offers a saved contact whose number matches what is typed, and Use fills it in', async () => {
    const a = api({ callHistory: jest.fn(async () => []), callingCapability: jest.fn(async () => ({ available: true })), callNumbers: jest.fn(async () => [{ id: 'n1', number: '+18774120284', primary: true }]),
      searchContacts: jest.fn(async () => [{ uid: 'k2', name: 'Alex Brooks', phone: '+15125550177' }]) });
    await signedIn(<CallsScreen />, a);
    await fireEvent.press(await screen.findByText('Keypad'));
    for (const k of '5125550') await fireEvent.press(screen.getByLabelText(k));
    expect(screen.getByTestId('dial-display')).toHaveTextContent('(512) 555-0');
    await waitFor(() => screen.getByTestId('dial-suggestion'));
    expect(screen.getByText(/Alex Brooks/)).toBeTruthy();
    expect(screen.getByText(/Calling from/)).toBeTruthy();
    await fireEvent.press(screen.getByTestId('dial-suggestion'));
    expect(screen.getByTestId('dial-display')).toHaveTextContent('(512) 555-0177');
  });
});
