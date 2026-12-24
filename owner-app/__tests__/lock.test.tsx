import * as LocalAuthentication from 'expo-local-authentication';
import { unlock } from '../src/lock';

jest.mock('expo-local-authentication', () => ({
  SecurityLevel: { NONE: 0 },
  getEnrolledLevelAsync: jest.fn(),
  authenticateAsync: jest.fn(),
}));

test('a phone without a screen lock is refused, and a failed biometric does not unlock', async () => {
  (LocalAuthentication.getEnrolledLevelAsync as jest.Mock).mockResolvedValue(0);
  await expect(unlock()).resolves.toBe('no_screen_lock');
  expect(LocalAuthentication.authenticateAsync).not.toHaveBeenCalled();

  (LocalAuthentication.getEnrolledLevelAsync as jest.Mock).mockResolvedValue(3);
  (LocalAuthentication.authenticateAsync as jest.Mock).mockResolvedValueOnce({ success: false }).mockResolvedValueOnce({ success: true });
  await expect(unlock()).resolves.toBe('failed');
  await expect(unlock()).resolves.toBe('ok');
});
