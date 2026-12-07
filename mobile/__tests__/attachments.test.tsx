import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { ApiError } from '../src/api/client';
import { ConversationDetailScreen } from '../src/screens/ConversationDetailScreen';
import { EmailThreadScreen } from '../src/screens/EmailThreadScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return {
    getItemAsync: async (k: string) => m.get(k) ?? null,
    setItemAsync: async (k: string, v: string) => { m.set(k, v); },
    deleteItemAsync: async (k: string) => { m.delete(k); },
  };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
jest.mock('../src/attachments/picker', () => ({ pickFromLibrary: jest.fn(), takePhoto: jest.fn() }));

const picker = require('../src/attachments/picker');
const business = { workspace_uid: 'ws-1', workspace_name: 'Alpha WS', business_uid: 'biz-1', name: 'Alpha Studio', features: { conversations: true, contacts: true } };
const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [business] };
const inbound = { id: 1, direction: 'inbound', type: 'plain', body: 'Hello there', media_url: null, send_uid: null, status: null, failure_reason: null, status_message: null, retryable: false, created_at: '2026-01-01T10:00:00Z' };
const detail = (messages: any[]) => ({ conversation: { uid: 'c1', unread: false }, contact_uid: null, has_more: false, messages });
const photo = { uri: 'file:///cache/roof.jpg', name: 'roof.jpg', type: 'image/jpeg' };
const nav: any = { navigate: jest.fn(), setOptions: jest.fn(), goBack: jest.fn() };

function fakeApi(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    conversation: jest.fn(async () => detail([inbound])),
    markRead: jest.fn(async () => ({ uid: 'c1', unread: false })),
    reply: jest.fn(async (_s, _u, _b, key) => ({ message: { send_uid: key, status: 'sent' } })),
    ...over,
  };
}

async function open(ui: React.ReactElement, api: any, wait: string) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={api}><Login api={api}>{ui}</Login></AuthProvider>);
  await waitFor(() => screen.getByText(wait));
}

describe('photo messages', () => {
  beforeEach(() => jest.clearAllMocks());
  const thread = (api: any) => open(<ConversationDetailScreen {...({ navigation: nav, route: { params: { uid: 'c1', title: 'Ann' } } } as any)} />, api, 'Hello there');

  it('attaches a library photo, sends it with the text under one key, and clears the attachment', async () => {
    picker.pickFromLibrary.mockResolvedValue({ media: photo });
    const api = fakeApi();
    await thread(api);
    await fireEvent.press(screen.getByTestId('composer-attach'));
    await fireEvent.press(screen.getByTestId('attach-library'));
    await waitFor(() => screen.getByTestId('attachment-chip'));
    // A photo alone is sendable.
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(api.reply).toHaveBeenCalledTimes(1));
    const [, , body, key, media] = api.reply.mock.calls[0];
    expect(body).toBe('');
    expect(media).toEqual(photo);
    expect(key).toMatch(/^[0-9a-f-]{36}$/);
    await waitFor(() => expect(screen.queryByTestId('attachment-chip')).toBeNull());
  });

  it('can remove the attachment before sending, and a cancelled pick changes nothing', async () => {
    picker.pickFromLibrary.mockResolvedValueOnce({ media: photo }).mockResolvedValueOnce({ cancelled: true });
    const api = fakeApi();
    await thread(api);
    await fireEvent.press(screen.getByTestId('composer-attach'));
    await fireEvent.press(screen.getByTestId('attach-library'));
    await waitFor(() => screen.getByTestId('attachment-chip'));
    await fireEvent.press(screen.getByTestId('attachment-remove'));
    expect(screen.queryByTestId('attachment-chip')).toBeNull();
    await fireEvent.press(screen.getByTestId('composer-attach'));
    await fireEvent.press(screen.getByTestId('attach-library'));
    await waitFor(() => expect(picker.pickFromLibrary).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId('attachment-chip')).toBeNull();
    expect(api.reply).not.toHaveBeenCalled();
  });

  it('shows a picker error (camera denied / too large) in the sheet without attaching', async () => {
    picker.takePhoto.mockResolvedValue({ error: 'Camera access is off. Allow it in Settings to take a photo.' });
    await thread(fakeApi());
    await fireEvent.press(screen.getByTestId('composer-attach'));
    await fireEvent.press(screen.getByTestId('attach-camera'));
    await waitFor(() => screen.getByTestId('attach-error'));
    expect(screen.queryByTestId('attachment-chip')).toBeNull();
  });

  it('a failed upload resends the SAME key with the SAME file, and documents are honestly unsupported', async () => {
    picker.pickFromLibrary.mockResolvedValue({ media: photo });
    const reply = jest.fn()
      .mockRejectedValueOnce(new ApiError(0, 'network', 'offline'))
      .mockImplementation(async (_s, _u, _b, key) => ({ message: { send_uid: key, status: 'sent' } }));
    const api = fakeApi({ reply });
    await thread(api);
    await fireEvent.press(screen.getByTestId('composer-attach'));
    await fireEvent.press(screen.getByTestId('attach-file'));
    expect(screen.getByTestId('attach-unsupported')).toBeTruthy();
    await fireEvent.press(screen.getByTestId('attach-library'));
    await waitFor(() => screen.getByTestId('attachment-chip'));
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => screen.getByText(/No connection/));
    await fireEvent.press(screen.getByText(/retry/i));
    await waitFor(() => expect(reply).toHaveBeenCalledTimes(2));
    expect(reply.mock.calls[1][3]).toBe(reply.mock.calls[0][3]);
    expect(reply.mock.calls[1][4]).toEqual(photo);
  });
});

describe('email reply and forward', () => {
  const msgs = [
    { uid: 'm1', direction: 'inbound', from_name: 'Pat Doe', from_email: 'pat@example.com', to_email: 'owner@biz.test', body: 'Can you quote a deck?', status: 'received', at: '2026-01-01T10:00:00Z' },
  ];
  const emailApi = (over: Record<string, any> = {}) => fakeApi({
    emailThread: jest.fn(async () => ({ key: 't1', subject: 'Quote request', messages: msgs, contact_uid: 'k1' })),
    emailThreadAction: jest.fn(),
    emailReply: jest.fn(async () => ({ uid: 'o1', status: 'accepted', message: 'Reply sent.' })),
    emailForward: jest.fn(async () => ({ uid: 'o2', status: 'accepted', message: 'Forwarded.' })),
    searchContacts: jest.fn(async () => [{ uid: 'k9', name: 'Lee Park', phone: '+15550001111' }]),
    ...over,
  });
  const screenEl = () => <EmailThreadScreen {...({ navigation: nav, route: { params: { key: 't1' } } } as any)} />;

  it('replies with "Re:" subject, one send token, and shows the confirmation', async () => {
    const api = emailApi();
    await open(screenEl(), api, 'Quote request');
    await fireEvent.press(screen.getByTestId('email-reply'));
    await fireEvent.changeText(screen.getByLabelText('Email message'), 'Yes, Tuesday works.');
    await fireEvent.press(screen.getByTestId('email-send'));
    await waitFor(() => expect(api.emailReply).toHaveBeenCalledTimes(1));
    const [, uid, subject, body, token] = api.emailReply.mock.calls[0];
    expect([uid, subject, body]).toEqual(['m1', 'Re: Quote request', 'Yes, Tuesday works.']);
    expect(token).toMatch(/^[0-9a-f-]{36}$/);
    await waitFor(() => screen.getByTestId('email-notice'));
  });

  it('a retryable failure keeps the draft and the retry uses the same send token', async () => {
    const emailReply = jest.fn()
      .mockRejectedValueOnce(new ApiError(422, 'send_failed', 'Your email provider is busy.', true))
      .mockResolvedValue({ uid: 'o1', status: 'accepted', message: 'Reply sent.' });
    const api = emailApi({ emailReply });
    await open(screenEl(), api, 'Quote request');
    await fireEvent.press(screen.getByTestId('email-reply'));
    await fireEvent.changeText(screen.getByLabelText('Email message'), 'Hello');
    await fireEvent.press(screen.getByTestId('email-send'));
    await waitFor(() => screen.getByText('Your email provider is busy.'));
    expect(screen.getByLabelText('Email message').props.value).toBe('Hello');
    await fireEvent.press(screen.getByTestId('email-send'));
    await waitFor(() => expect(emailReply).toHaveBeenCalledTimes(2));
    expect(emailReply.mock.calls[1][4]).toBe(emailReply.mock.calls[0][4]);
  });

  it('forwards only to a searched contact', async () => {
    const api = emailApi();
    await open(screenEl(), api, 'Quote request');
    await fireEvent.press(screen.getByTestId('email-forward'));
    expect(screen.getByTestId('email-send').props.accessibilityState?.disabled).toBe(true);
    await fireEvent.changeText(screen.getByTestId('forward-search'), 'lee');
    await waitFor(() => screen.getByTestId('forward-hit-k9'));
    await fireEvent.press(screen.getByTestId('forward-hit-k9'));
    await fireEvent.changeText(screen.getByLabelText('Email message'), 'FYI');
    await fireEvent.press(screen.getByTestId('email-send'));
    await waitFor(() => expect(api.emailForward).toHaveBeenCalledTimes(1));
    expect(api.emailForward.mock.calls[0].slice(1, 4)).toEqual(['m1', 'k9', 'FYI']);
  });
});
