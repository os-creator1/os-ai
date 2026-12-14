import { useContext, useEffect, useState } from 'react';
import { Keyboard } from 'react-native';
import { SafeAreaInsetsContext } from 'react-native-safe-area-context';

/**
 * Height of the system area at the bottom of the screen (Android navigation bar, iOS home indicator). The app draws
 * edge-to-edge, so anything pinned to the bottom must add this as padding or it sits under the system bar. Reads the
 * context directly (0 without a SafeAreaProvider) instead of useSafeAreaInsets(), which throws outside a provider.
 */
export function useBottomInset(): number {
  const bottom = useContext(SafeAreaInsetsContext)?.bottom ?? 0;
  const [keyboard, setKeyboard] = useState(Keyboard.isVisible?.() ?? false);
  useEffect(() => {
    // While the keyboard is open it covers the system bar, and the screen already lifts by the keyboard's height: adding the bar's
    // height again would leave a gap above the keyboard.
    const show = Keyboard.addListener('keyboardDidShow', () => setKeyboard(true));
    const hide = Keyboard.addListener('keyboardDidHide', () => setKeyboard(false));
    return () => { show.remove(); hide.remove(); };
  }, []);
  return keyboard ? 0 : bottom;
}

/** Same as useBottomInset, for the status bar / notch at the top. */
export function useTopInset(): number {
  return useContext(SafeAreaInsetsContext)?.top ?? 0;
}
