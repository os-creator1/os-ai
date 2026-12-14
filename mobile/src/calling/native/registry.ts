/**
 * Which server calls the NATIVE call layer (CallKit / Telecom) already owns. The in-app softphone (CallManager) must stay out of
 * those: two audio legs answering one call is the duplicate-connection bug. A push that is still being verified blocks it too,
 * for a short window, because the in-app client can receive the same invite a moment before the server answer is in.
 */
const owned = new Set<string>();
let pendingUntil = 0;
const PENDING_MS = 12_000;

export const nativeCalls = {
  /** A call push has arrived and is being resolved. */
  markPending(now = Date.now()) { pendingUntil = now + PENDING_MS; },
  own(callUid: string) { owned.add(callUid); },
  release(callUid: string) { owned.delete(callUid); },
  releaseAll() { owned.clear(); pendingUntil = 0; },
  handles(callUid: string | null | undefined) { return !!callUid && owned.has(callUid); },
  /** True while any native call is active or a push is still being resolved. */
  busy(now = Date.now()) { return owned.size > 0 || now < pendingUntil; },
};
