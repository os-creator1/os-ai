import { CommonActions, createNavigationContainerRef } from '@react-navigation/native';
import type { RootStack } from './types';

/** The app's one navigation container ref: also lets the call screen (rendered above the navigator) open a screen once a call is over. */
export const navRef = createNavigationContainerRef<RootStack>();

/** Opens a screen on top of whatever is showing. A no-op until the navigator is ready. */
export function pushScreen<T extends keyof RootStack>(name: T, params: RootStack[T]): boolean {
  if (!navRef.isReady()) return false;
  navRef.dispatch(CommonActions.navigate({ name: name as string, params: params as object }));
  return true;
}
