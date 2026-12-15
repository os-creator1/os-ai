import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AddContactScreen } from '../src/screens/AddContactScreen';

const mockCreate = jest.fn(async (_s: unknown, b: { phone: string }) => ({ uid: 'c-new', name: 'Dana', phone: b.phone }));
jest.mock('../src/auth/AuthContext', () => ({ useAuth: () => ({ api: { createContact: mockCreate }, scope: { workspaceUid: 'w', businessUid: 'b' } }) }));

describe('Add contact', () => {
  it('prefills the number, saves to the business and opens the contact', async () => {
    const navigation: any = { replace: jest.fn(), goBack: jest.fn() };
    await render(<AddContactScreen navigation={navigation} route={{ key: 'k', name: 'AddContact', params: { phone: '(833) 640-6767' } } as any} />);
    expect(screen.getByTestId('add-contact-phone').props.value).toBe('+1 (833) 640-6767');
    await fireEvent.changeText(screen.getByTestId('add-contact-first'), ' Dana ');
    await fireEvent.press(screen.getByTestId('add-contact-save'));
    await waitFor(() => expect(navigation.replace).toHaveBeenCalledWith('ContactProfile', { uid: 'c-new' }));
    expect(mockCreate).toHaveBeenCalledWith(expect.anything(), { phone: '+18336406767', first_name: 'Dana' });
  });
});
