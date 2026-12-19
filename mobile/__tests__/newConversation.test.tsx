import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import type { SenderNumber } from '../src/api/types';
import { NewConversationScreen } from '../src/screens/NewConversationScreen';

const mockApi = {
  senders: jest.fn(async (): Promise<SenderNumber[]> => [{ number: '+14155550199', label: 'Main', primary: true }]),
  searchContacts: jest.fn(async () => []),
  startConversation: jest.fn(async () => ({ conversation_uid: 'conv-1', send_uid: 'k', status: 'sent' })),
};
const mockScope = { workspaceUid: 'w', businessUid: 'b' };
jest.mock('../src/auth/AuthContext', () => ({ useAuth: () => ({ api: mockApi, scope: mockScope }) }));

describe('New message to an unsaved number', () => {
  it('texts the typed number as E.164, and offers to save it as a contact', async () => {
    const navigation: any = { replace: jest.fn(), goBack: jest.fn(), navigate: jest.fn() };
    await render(<NewConversationScreen navigation={navigation} route={{ key: 'k', name: 'NewConversation', params: undefined } as any} />);
    await fireEvent.changeText(screen.getByTestId('to-field'), '(202) 555-0143');
    await waitFor(() => screen.getByTestId('text-new-number'));
    expect(screen.getByText('Message +1 (202) 555-0143')).toBeTruthy();

    await fireEvent.press(screen.getByTestId('add-new-number'));
    expect(navigation.navigate).toHaveBeenCalledWith('AddContact', { phone: '(202) 555-0143' });

    await fireEvent.changeText(screen.getByLabelText('Message'), 'Hello');
    await waitFor(() => expect(mockApi.senders).toHaveBeenCalled());
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(mockApi.startConversation).toHaveBeenCalled());
    expect(mockApi.startConversation).toHaveBeenCalledWith(expect.anything(), { phone: '+12025550143', from: '+14155550199', body: 'Hello' }, expect.any(String));
    expect(navigation.replace).toHaveBeenCalledWith('ConversationDetail', expect.objectContaining({ uid: 'conv-1' }));
  });
});

describe('New message: sender lookup states', () => {
  const nav = (): any => ({ replace: jest.fn(), goBack: jest.fn(), navigate: jest.fn() });
  const open = () => render(<NewConversationScreen navigation={nav()} route={{ key: 'k', name: 'NewConversation', params: undefined } as any} />);
  const NOT_SET_UP = "Texting isn't set up for this business yet, so new messages can't be sent from the app.";

  beforeEach(() => { mockApi.senders.mockReset(); mockApi.startConversation.mockClear(); });

  it('selects the primary sender, not merely the first, and lists every Agency BYO and managed number', async () => {
    mockApi.senders.mockResolvedValue([
      { number: '+14155550199', label: '(415) 555-0199', primary: false, kind: 'managed' },
      { number: '+12025552000', label: '(202) 555-2000', primary: true, kind: 'byo' },
      { number: '+12025552001', label: '(202) 555-2001', primary: false, kind: 'byo' },
    ]);
    await open();
    await screen.findByText('From (202) 555-2000');
    await fireEvent.press(screen.getByText('From (202) 555-2000'));
    expect(screen.getByText('(415) 555-0199')).toBeTruthy();
    expect(screen.getByText('(202) 555-2001')).toBeTruthy();

    await fireEvent.press(screen.getByText('(202) 555-2001'));
    await fireEvent.changeText(screen.getByTestId('to-field'), '(202) 555-0143');
    await fireEvent.changeText(screen.getByLabelText('Message'), 'Hello');
    await fireEvent.press(screen.getByLabelText('Send'));
    await waitFor(() => expect(mockApi.startConversation).toHaveBeenCalledTimes(1));
    expect(mockApi.startConversation).toHaveBeenCalledWith(expect.anything(), { phone: '+12025550143', from: '+12025552001', body: 'Hello' }, expect.any(String));
  });

  it('an API failure shows an error with Retry, never the "not set up" message, and Retry recovers', async () => {
    mockApi.senders.mockRejectedValueOnce(new Error('network down')).mockResolvedValue([{ number: '+12025552000', label: '(202) 555-2000', primary: true, kind: 'byo' }]);
    await open();
    await screen.findByTestId('senders-error');
    expect(screen.queryByText(NOT_SET_UP)).toBeNull();
    expect(screen.getByText('From —')).toBeTruthy();

    await fireEvent.press(screen.getByText('Retry'));
    await screen.findByText('From (202) 555-2000');
    expect(screen.queryByTestId('senders-error')).toBeNull();
    expect(mockApi.senders).toHaveBeenCalledTimes(2);
  });

  it('only an answered, empty list says texting is not set up', async () => {
    mockApi.senders.mockResolvedValue([]);
    await open();
    await screen.findByText(NOT_SET_UP);
    expect(screen.queryByTestId('senders-error')).toBeNull();
  });
});
