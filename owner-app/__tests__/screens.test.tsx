import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import React from 'react';
import { api, ApiError } from '../src/api';
import { Confirm } from '../src/screens/ActionForm';

jest.mock('expo-crypto', () => ({ randomUUID: () => 'key-1' }));
jest.mock('expo-secure-store', () => ({ getItemAsync: async () => null, setItemAsync: async () => {}, deleteItemAsync: async () => {} }));

const preview = { action: 'owner_set_trial', title: 'Set Core trial', lines: [{ label: 'New trial end', value: 'Jan 1' }], warnings: ['Heads up'], requires_step_up: true, fingerprint: 'f' };

test('nothing runs until Confirm, and a sensitive change asks for the password then reuses one idempotency key', async () => {
  const request = jest.spyOn(api, 'request')
    .mockRejectedValueOnce(new ApiError(403, 'step_up_required', 'Enter your password.'))
    .mockResolvedValueOnce({})
    .mockResolvedValueOnce({ message: 'Trial now ends Jan 1.' });
  await render(<Confirm preview={preview} args={{ days: 3 }} onBack={jest.fn()} onDone={jest.fn()} />);
  expect(screen.getByText('Heads up')).toBeTruthy();
  expect(request).not.toHaveBeenCalled();

  await fireEvent.press(screen.getByText('Confirm'));
  await waitFor(() => screen.getByLabelText('Your password, to confirm'));
  await fireEvent.changeText(screen.getByLabelText('Your password, to confirm'), 'secret');
  await fireEvent.press(screen.getByText('Confirm'));
  await waitFor(() => screen.getByText('Trial now ends Jan 1.'));

  const executes = request.mock.calls.filter(([path]) => path.endsWith('/execute'));
  expect(executes).toHaveLength(2);
  expect(executes.map(([, o]) => (o!.body as any).idempotency_key)).toEqual(['key-1', 'key-1']);
});

test('a stale preview sends the owner back to review again', async () => {
  jest.spyOn(api, 'request').mockRejectedValueOnce(new ApiError(409, 'stale_preview', 'This changed.'));
  const onBack = jest.fn();
  await render(<Confirm preview={preview} args={{}} onBack={onBack} onDone={jest.fn()} />);
  await fireEvent.press(screen.getByText('Confirm'));
  await waitFor(() => expect(onBack).toHaveBeenCalledWith('This changed.'));
});
