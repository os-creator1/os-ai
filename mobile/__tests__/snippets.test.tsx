import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { ApiError } from '../src/api/client';
import { ConversationDetailScreen } from '../src/screens/ConversationDetailScreen';
import { SnippetEditScreen } from '../src/screens/SnippetEditScreen';
import { SnippetsScreen } from '../src/screens/SnippetsScreen';
import { fillToken, formatValue, insertAt, replaceSlash, slashAt, smsParts, spansOf, tokensIn } from '../src/snippets/tokens';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
jest.mock('@react-navigation/native', () => ({ ...jest.requireActual('@react-navigation/native'), useFocusEffect: (cb: () => void) => { require('react').useEffect(cb, [cb]); } }));

const business = { workspace_uid: 'ws-1', workspace_name: 'Alpha WS', business_uid: 'biz-1', name: 'Alpha Studio', features: { conversations: true, contacts: true } };
const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [business] };
const inbound = { id: 1, direction: 'inbound', type: 'plain', body: 'Hello there', media_url: null, send_uid: null, status: null, failure_reason: null, status_message: null, retryable: false, created_at: '2026-01-01T10:00:00Z' };
const detail = (uid = 'c1') => ({ conversation: { uid, unread: false, display_name: 'Ava Martinez' }, contact_uid: null, has_more: false, messages: [inbound] });

const groups = [
  { group: 'contact', title: 'Contact', fields: [{ key: 'contact_first_name', token: '{{contact_first_name}}', label: 'First name' }] },
  { group: 'payments', title: 'Payments', fields: [{ key: 'deposit_amount', token: '{{deposit_amount}}', label: 'Deposit amount' }] },
];
const render0 = (text: string, over: Record<string, any> = {}) => ({
  text, segments: [{ t: 'text', v: text }], filled: {}, unresolved: [], complete: true, booking_status: 'none', booking: null, bookings: [], ...over,
});

function fakeApi(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    conversation: jest.fn(async (_s: unknown, uid: string) => detail(uid)),
    markRead: jest.fn(async () => ({ uid: 'c1', unread: false })),
    reply: jest.fn(async (_s: unknown, _u: string, _b: string, key: string) => ({ message: { send_uid: key, status: 'sent' } })),
    retry: jest.fn(), snippets: jest.fn(async () => ({ snippets: [], variables: groups })),
    ...over,
  };
}
const nav: any = { navigate: jest.fn(), goBack: jest.fn(), setOptions: jest.fn(), replace: jest.fn() };
beforeEach(() => { nav.navigate.mockClear(); nav.goBack.mockClear(); });

async function signedIn(ui: React.ReactElement, api: any) {
  const { Login } = require('./helpers');
  const r = await render(<AuthProvider apiOverride={api}><Login api={api}>{ui}</Login></AuthProvider>);
  await waitFor(() => expect(screen.queryByText('ready')).toBeTruthy());
  return r;
}
const thread = (uid: string) => <ConversationDetailScreen {...({ navigation: nav, route: { params: { uid, title: 'Ava' } } } as any)} />;
const msg = () => screen.getByLabelText('Message');
const type = (t: string) => fireEvent.changeText(msg(), t);
const cursorAt = (n: number) => fireEvent(msg(), 'selectionChange', { nativeEvent: { selection: { start: n, end: n } } });
const sendDisabled = () => screen.getByLabelText('Send').props.accessibilityState?.disabled === true;

describe('snippet text helpers', () => {
  it('finds the /shortcut before the cursor and splices without losing surrounding text', () => {
    expect(slashAt('Hello /dep', 10)).toEqual({ start: 6, end: 10, query: 'dep' });
    expect(slashAt('a/b', 3)).toBeNull(); // not after whitespace
    expect(slashAt('Hello', 5)).toBeNull();
    const t = 'Hello /dep world';
    const s = slashAt(t, 10)!;
    expect(replaceSlash(t, s, '/dep', { start: 10, end: 10 }, 'DEPOSIT')).toEqual({ text: 'Hello DEPOSIT world', cursor: 13 });
    // the text changed under the slash: insert at the cursor, delete nothing
    expect(replaceSlash('Hello world', s, '/dep', { start: 5, end: 5 }, 'X').text).toBe('HelloX world');
    expect(insertAt('abc', { start: 1, end: 1 }, 'ZZ')).toEqual({ text: 'aZZbc', cursor: 3 });
  });
  it('detects tokens of any length, fills them, keeps zero amounts, and counts SMS parts', () => {
    expect(tokensIn('Hi {{a}} {{a}} {{some.very.long.token.name}} {x}')).toEqual(['{{a}}', '{{some.very.long.token.name}}']);
    expect(fillToken('{{a}} and {{a}}', '{{a}}', '$0')).toBe('$0 and $0');
    expect(formatValue('deposit_amount', '0')).toBe('$0');
    expect(formatValue('deposit_amount', '150.50')).toBe('$150.50');
    expect(formatValue('event_date', ' Dec 12 ')).toBe('Dec 12');
    expect(smsParts('x'.repeat(161))).toEqual({ length: 161, limit: 160, parts: 2 });
    expect(smsParts('héllo ✓').limit).toBe(70);
    expect(spansOf('Hi Ava {{x}}!', ['Ava']).map((s) => s.kind)).toEqual(['plain', 'fill', 'plain', 'token', 'plain']);
  });
});

describe('snippet list', () => {
  it('shows the saved snippets with their channels and opens one', async () => {
    const api = fakeApi({ snippets: jest.fn(async () => ({ variables: groups, snippets: [
      { uid: 's1', name: 'Deposit reminder', shortcut: 'deposit', sms: true, email: true, draft: false, preview: 'Hi {{contact_first_name}}' },
      { uid: 's2', name: 'Half done', shortcut: 'half', sms: true, email: false, draft: true, preview: '' },
    ] })) });
    await signedIn(<SnippetsScreen {...({ navigation: nav, route: { params: undefined } } as any)} />, api);
    await waitFor(() => screen.getByText('Deposit reminder'));
    expect(screen.getByText('/deposit')).toBeTruthy();
    expect(screen.getByText('Draft')).toBeTruthy();
    await fireEvent.press(screen.getByTestId('snippet-deposit'));
    expect(nav.navigate).toHaveBeenCalledWith('SnippetEdit', { uid: 's1' });
  });
});

describe('edit snippet', () => {
  const edit = (uid?: string) => <SnippetEditScreen {...({ navigation: nav, route: { params: uid ? { uid } : {} } } as any)} />;

  it('creates a snippet: variable inserted at the cursor in existing text, saved to the shared API', async () => {
    const createSnippet = jest.fn(async (..._a: any[]) => ({ uid: 'n1' }));
    const api = fakeApi({ createSnippet });
    await signedIn(edit(), api);
    await waitFor(() => screen.getByLabelText('Name'));
    await fireEvent.changeText(screen.getByLabelText('Name'), 'Deposit reminder');
    await fireEvent.changeText(screen.getByLabelText('Shortcut'), '/Deposit');
    await fireEvent.changeText(screen.getByLabelText('Text message'), 'Hi , your deposit is due.');
    await fireEvent(screen.getByLabelText('Text message'), 'selectionChange', { nativeEvent: { selection: { start: 3, end: 3 } } });
    await fireEvent.press(screen.getByTestId('var-contact_first_name'));
    expect(screen.getByLabelText('Text message').props.value).toBe('Hi {{contact_first_name}}, your deposit is due.');
    await fireEvent.press(screen.getByText('Save'));
    await waitFor(() => expect(createSnippet).toHaveBeenCalledTimes(1));
    expect((createSnippet.mock.calls[0] as any[])[1]).toMatchObject({ name: 'Deposit reminder', shortcut: 'deposit', sms_enabled: true, email_enabled: false, sms_body: 'Hi {{contact_first_name}}, your deposit is due.' });
    await waitFor(() => expect(nav.goBack).toHaveBeenCalled());
  });

  it('shows the server\'s validation message and keeps the work when saving is refused', async () => {
    const createSnippet = jest.fn(async () => { throw new ApiError(422, 'validation_failed', 'That shortcut is already used by another snippet.', false, null, null, { shortcut: ['That shortcut is already used by another snippet.'] }); });
    await signedIn(edit(), fakeApi({ createSnippet }));
    await waitFor(() => screen.getByLabelText('Name'));
    await fireEvent.changeText(screen.getByLabelText('Name'), 'X');
    await fireEvent.changeText(screen.getByLabelText('Shortcut'), 'taken');
    await fireEvent.changeText(screen.getByLabelText('Text message'), 'Hello');
    await fireEvent.press(screen.getByText('Save'));
    await waitFor(() => screen.getByText('That shortcut is already used by another snippet.'));
    expect(nav.goBack).not.toHaveBeenCalled();
    expect(screen.getByLabelText('Text message').props.value).toBe('Hello');
  });

  it('opens an existing snippet, edits the email tab and updates it', async () => {
    const updateSnippet = jest.fn(async (..._a: any[]) => ({}));
    const snippet = jest.fn(async () => ({ variables: groups, snippet: { uid: 's1', name: 'Quote', shortcut: 'quote', sms: false, email: true, draft: false, preview: '', sms_body: null, email_subject: 'Your quote', email_body: 'Hello', first_name_fallback: 'there', version: 1 } }));
    await signedIn(edit('s1'), fakeApi({ snippet, updateSnippet }));
    await waitFor(() => screen.getByLabelText('Email body'));
    expect(screen.getByLabelText('Email subject').props.value).toBe('Your quote');
    expect(screen.getByLabelText('First name fallback').props.value).toBe('there');
    await fireEvent.changeText(screen.getByLabelText('Email body'), 'Hello again');
    await fireEvent.press(screen.getByText('Save'));
    await waitFor(() => expect(updateSnippet).toHaveBeenCalledTimes(1));
    expect((updateSnippet.mock.calls[0] as any[])[1]).toBe('s1');
    expect((updateSnippet.mock.calls[0] as any[])[2]).toMatchObject({ email_enabled: true, sms_enabled: false, email_subject: 'Your quote', email_body: 'Hello again', first_name_fallback: 'there' });
  });
});

describe('snippets in the conversation composer', () => {
  const row = { uid: 's1', name: 'Deposit reminder', shortcut: 'deposit', preview: render0('Quick reminder: your {{deposit_amount}} deposit') };
  const apiWith = (renderSnippet: jest.Mock, over: Record<string, any> = {}) => fakeApi({
    conversationSnippets: jest.fn(async () => ({ contact_uid: 'k1', snippets: [row] })),
    renderSnippet, ...over,
  });

  it('typing /dep offers the snippet; choosing it replaces only the shortcut and keeps the text around it, and never sends', async () => {
    const renderSnippet = jest.fn(async () => ({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('Hi Ava, deposit $150 due.', { filled: { contact_first_name: 'Ava', deposit_amount: '$150' } }) }));
    const api = apiWith(renderSnippet);
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('Thanks! /dep world');
    await cursorAt(12);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => expect(msg().props.value).toBe('Thanks! Hi Ava, deposit $150 due. world'));
    expect(renderSnippet).toHaveBeenCalledTimes(1);
    expect(api.reply).not.toHaveBeenCalled();
    expect(sendDisabled()).toBe(false);
  });

  it('the Snippets sheet previews for this contact and Insert puts the text at the cursor without sending', async () => {
    const renderSnippet = jest.fn(async () => ({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('Hi Ava.', { filled: { contact_first_name: 'Ava' } }) }));
    const api = apiWith(renderSnippet, { conversationSnippets: jest.fn(async () => ({ contact_uid: 'k1', snippets: [{ ...row, preview: render0('Hi Ava.') }] })) });
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('Before  after');
    await cursorAt(7);
    await fireEvent.press(screen.getByTestId('composer-snippets'));
    await waitFor(() => screen.getByTestId('snippet-insert'));
    expect(screen.getByText('Filled for Ava')).toBeTruthy();
    await fireEvent.press(screen.getByTestId('snippet-insert'));
    await waitFor(() => expect(msg().props.value).toBe('Before Hi Ava. after'));
    expect(api.reply).not.toHaveBeenCalled();
  });

  it('a missing value is flagged, Send stays disabled, the operator fills it, manual edits survive, then it sends', async () => {
    const withToken = render0('Hi Ava, your {{deposit_amount}} deposit is due.', {
      segments: [{ t: 'text', v: 'Hi ' }, { t: 'value', v: 'Ava', token: 'contact_first_name' }, { t: 'text', v: ', your ' }, { t: 'missing', v: '{{deposit_amount}}', token: 'deposit_amount' }, { t: 'text', v: ' deposit is due.' }],
      filled: { contact_first_name: 'Ava' }, unresolved: [{ token: 'deposit_amount', label: 'Deposit amount', reason: 'missing' }], complete: false,
    });
    const renderSnippet = jest.fn(async () => ({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: withToken }));
    const api = apiWith(renderSnippet);
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep');
    await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => screen.getByTestId('missing-bar'));
    expect(screen.getByText('deposit amount')).toBeTruthy();
    expect(sendDisabled()).toBe(true);
    await fireEvent.press(screen.getByLabelText('Send'));
    expect(api.reply).not.toHaveBeenCalled(); // disabled, and the guard in send() agrees

    // a manual edit made while the value is still missing must survive filling it
    await type(`${msg().props.value} Thanks!`);
    await fireEvent.changeText(screen.getByTestId('missing-input'), '0');
    await fireEvent.press(screen.getByTestId('missing-fill'));
    await waitFor(() => expect(msg().props.value).toBe('Hi Ava, your $0 deposit is due. Thanks!'));
    expect(screen.queryByTestId('missing-bar')).toBeNull();
    expect(sendDisabled()).toBe(false);
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(api.reply).toHaveBeenCalledTimes(1));
    expect(api.reply.mock.calls[0][2]).toBe('Hi Ava, your $0 deposit is due. Thanks!');
  });

  it('several bookings: the operator chooses one and only the still-missing values are filled, nothing else changes', async () => {
    const ambiguous = render0('Event {{event_date}} for {{contact_first_name}}', {
      filled: {}, unresolved: [{ token: 'event_date', label: 'Event date', reason: 'ambiguous' }], complete: false, booking_status: 'ambiguous',
      bookings: [{ uid: 'b1', label: 'Sat, Dec 12 · Wedding', location_uid: 'l1' }, { uid: 'b2', label: 'Sun, Dec 20 · Party', location_uid: 'l1' }],
    });
    const renderSnippet = jest.fn()
      .mockResolvedValueOnce({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: ambiguous })
      .mockResolvedValueOnce({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('Event Dec 20 for Ava', { filled: { event_date: 'Dec 20' } }) });
    const api = apiWith(renderSnippet);
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep');
    await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => screen.getByTestId('choose-booking-b2'));
    expect(sendDisabled()).toBe(true);
    await fireEvent.press(screen.getByTestId('choose-booking-b2'));
    await waitFor(() => expect(renderSnippet).toHaveBeenCalledTimes(2));
    expect(renderSnippet.mock.calls[1][3]).toBe('b2');
    await waitFor(() => expect(msg().props.value).toBe('Event Dec 20 for {{contact_first_name}}'));
  });

  it('two snippets with different booking values: choosing a booking fills BOTH, not only the last one inserted', async () => {
    const bookings = [{ uid: 'b1', label: 'Sat, Dec 12 · Wedding', location_uid: 'l1' }, { uid: 'b2', label: 'Sun, Dec 20 · Party', location_uid: 'l1' }];
    const amb = (text: string, token: string, label: string) => render0(text, { unresolved: [{ token, label, reason: 'ambiguous' }], complete: false, booking_status: 'ambiguous', bookings });
    const renderSnippet = jest.fn(async (_s: unknown, _u: string, snippetUid: string, booking?: string) => {
      if (snippetUid === 's2') return { snippet: { uid: 's2', name: 'When', shortcut: 'when' }, contact_uid: 'k1', render: booking ? render0('Dec 20', { filled: { event_date: 'Dec 20' } }) : amb('{{event_date}}', 'event_date', 'Event date') };
      return { snippet: { uid: 's3', name: 'Kind', shortcut: 'kind' }, contact_uid: 'k1', render: booking ? render0('Party', { filled: { event_type: 'Party' } }) : amb('{{event_type}}', 'event_type', 'Event type') };
    });
    const rows = [{ uid: 's2', name: 'When', shortcut: 'when', preview: render0('x') }, { uid: 's3', name: 'Kind', shortcut: 'kind', preview: render0('x') }];
    await signedIn(thread('c1'), apiWith(renderSnippet as any, { conversationSnippets: jest.fn(async () => ({ contact_uid: 'k1', snippets: rows })) }));
    await waitFor(() => screen.getByText('Hello there'));
    await type('/when');
    await cursorAt(5);
    await waitFor(() => screen.getByTestId('slash-when'));
    await fireEvent.press(screen.getByTestId('slash-when'));
    await waitFor(() => expect(msg().props.value).toBe('{{event_date}}'));
    await type('{{event_date}} /kind');
    await cursorAt('{{event_date}} /kind'.length);
    await waitFor(() => screen.getByTestId('slash-kind'));
    await fireEvent.press(screen.getByTestId('slash-kind'));
    await waitFor(() => expect(msg().props.value).toBe('{{event_date}} {{event_type}}'));
    await waitFor(() => screen.getByTestId('choose-booking-b2'));
    await fireEvent.press(screen.getByTestId('choose-booking-b2'));
    await waitFor(() => expect(msg().props.value).toBe('Dec 20 Party'));
    expect(screen.queryByTestId('missing-bar')).toBeNull();
    expect(sendDisabled()).toBe(false);
  });

  it('after a booking is chosen, a value that is still ambiguous (two payment documents) is typed in, not asked again', async () => {
    const bookings = [{ uid: 'b1', label: 'Sat, Dec 12 · Wedding', location_uid: 'l1' }, { uid: 'b2', label: 'Sun, Dec 20 · Party', location_uid: 'l1' }];
    const unresolved = [{ token: 'deposit_amount', label: 'Deposit amount', reason: 'ambiguous' }];
    const renderSnippet = jest.fn(async (_s: unknown, _u: string, _id: string, booking?: string) => ({
      snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1',
      render: render0('Deposit {{deposit_amount}}', { unresolved, complete: false, booking_status: booking ? 'selected' : 'ambiguous', bookings, booking: booking ? bookings[1] : null }),
    }));
    await signedIn(thread('c1'), apiWith(renderSnippet as any));
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep');
    await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await fireEvent.press(await screen.findByTestId('choose-booking-b2'));
    await waitFor(() => screen.getByTestId('missing-input'));
    expect(screen.queryByTestId('choose-booking-b2')).toBeNull();
    await fireEvent.changeText(screen.getByTestId('missing-input'), '150');
    await fireEvent.press(screen.getByTestId('missing-fill'));
    await waitFor(() => expect(msg().props.value).toBe('Deposit $150'));
    expect(sendDisabled()).toBe(false);
  });

  it('sending clears the chosen booking, so the next message starts without it', async () => {
    const bookings = [{ uid: 'b1', label: 'Sat, Dec 12 · Wedding', location_uid: 'l1' }, { uid: 'b2', label: 'Sun, Dec 20 · Party', location_uid: 'l1' }];
    const renderSnippet = jest.fn(async (_s: unknown, _u: string, _id: string, booking?: string) => ({
      snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1',
      render: booking ? render0('Dec 20', { filled: { event_date: 'Dec 20' }, booking: bookings[1], bookings }) : render0('{{event_date}}', { unresolved: [{ token: 'event_date', label: 'Event date', reason: 'ambiguous' }], complete: false, booking_status: 'ambiguous', bookings }),
    }));
    const api = apiWith(renderSnippet as any);
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep'); await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await fireEvent.press(await screen.findByTestId('choose-booking-b2'));
    await waitFor(() => expect(msg().props.value).toBe('Dec 20'));
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(api.reply).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(msg().props.value).toBe(''));
    await type('/dep'); await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => expect(renderSnippet.mock.calls.length).toBeGreaterThan(2));
    expect(renderSnippet.mock.calls[renderSnippet.mock.calls.length - 1][3]).toBeUndefined();
    await screen.findByTestId('choose-booking-b1'); // asked again for this new message
  });

  it('a snippet still rendering when the message is sent never lands in the next draft', async () => {
    let release: (v: any) => void = () => undefined;
    const slow = new Promise((resolve) => { release = resolve; });
    const renderSnippet = jest.fn(() => slow);
    const api = apiWith(renderSnippet as any);
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('Hi /dep'); await cursorAt(7);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));          // render starts and hangs
    await fireEvent.press(screen.getByLabelText('Send'));                // the current text goes out meanwhile
    await waitFor(() => expect(api.reply).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(msg().props.value).toBe(''));
    await act(async () => { release({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('OLD SNIPPET') }); await Promise.resolve(); });
    expect(msg().props.value).toBe('');
  });

  it('a reply that arrives after switching to another contact is discarded and never touches that draft', async () => {
    let release: (v: any) => void = () => undefined;
    const slow = new Promise((resolve) => { release = resolve; });
    const renderSnippet = jest.fn(() => slow);
    const api = apiWith(renderSnippet);
    const r = await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep');
    await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => expect(renderSnippet).toHaveBeenCalledTimes(1));

    // the operator opens a different conversation while the first answer is still on its way
    const { Login } = require('./helpers');
    await r.rerender(<AuthProvider apiOverride={api}><Login api={api}>{thread('c2')}</Login></AuthProvider>);
    await waitFor(() => screen.getByText('Hello there'));
    await type('Hi, new person');
    await act(async () => { release({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0("Ava's private deposit text") }); await Promise.resolve(); });
    expect(msg().props.value).toBe('Hi, new person');
    expect(screen.queryByText(/private deposit/)).toBeNull();
  });

  it('an older insert that finishes after a newer one is discarded (same thread: booking or snippet changed meanwhile)', async () => {
    let release: (v: any) => void = () => undefined;
    const slow = new Promise((resolve) => { release = resolve; });
    const renderSnippet = jest.fn()
      .mockImplementationOnce(() => slow)
      .mockResolvedValueOnce({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('NEW TEXT') });
    await signedIn(thread('c1'), apiWith(renderSnippet));
    await waitFor(() => screen.getByText('Hello there'));
    await type('/dep');
    await cursorAt(4);
    await waitFor(() => screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await fireEvent.press(screen.getByTestId('slash-deposit'));
    await waitFor(() => expect(msg().props.value).toBe('NEW TEXT'));
    await act(async () => { release({ snippet: { uid: 's1', name: 'x', shortcut: 'deposit' }, contact_uid: 'k1', render: render0('OLD TEXT') }); await Promise.resolve(); });
    expect(msg().props.value).toBe('NEW TEXT');
  });

  it('keeps the draft when the server refuses an unresolved value (no failed bubble) and when sending fails', async () => {
    const reply = jest.fn(async () => { throw new ApiError(422, 'unresolved_variable', 'This message still has an unfilled value ({{x}}). Fill it in before sending.'); });
    const api = apiWith(jest.fn(), { reply });
    await signedIn(thread('c1'), api);
    await waitFor(() => screen.getByText('Hello there'));
    await type('Hello there friend');
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(reply).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(msg().props.value).toBe('Hello there friend'));
    expect(screen.getByTestId('action-error').props.children).toContain('unfilled value');
    expect(screen.queryByText('Retry')).toBeNull();
  });
});
