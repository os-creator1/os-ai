import { useContext } from 'react';
import { SafeAreaInsetsContext } from 'react-native-safe-area-context';

/**
 * Height of the system area at the bottom of the screen (Android navigation bar, iOS home indicator). The app draws
 * edge-to-edge, so anything pinned to the bottom must add this as padding or it sits under the system bar. Reads the
 * context directly (0 without a SafeAreaProvider) instead of useSafeAreaInsets(), which throws outside a provider.
 */
export function useBottomInset(): number {
  return useContext(SafeAreaInsetsContext)?.bottom ?? 0;
}

/** Same as useBottomInset, for the status bar / notch at the top. */
export function useTopInset(): number {
  return useContext(SafeAreaInsetsContext)?.top ?? 0;
}
