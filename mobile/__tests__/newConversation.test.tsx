import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { NewConversationScreen } from '../src/screens/NewConversationScreen';

const mockApi = {
  senders: jest.fn(async () => [{ number: '+14155550199', label: 'Main', primary: true }]),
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
