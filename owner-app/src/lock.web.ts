export type UnlockResult = 'ok' | 'failed' | 'no_screen_lock';

/** Development preview only; the web build is never shipped. */
export async function unlock(): Promise<UnlockResult> {
  return 'ok';
}
