import type { VoiceClient, VoiceLeg } from '../voiceClient';

/**
 * Who owns what, for incoming calls. Three things are tracked so no two parts of the app ever act on the same call or SDK client:
 *
 *  1. Which SERVER calls the native call layer (CallKit / Telecom) already owns. The in-app softphone (CallManager) must stay out of
 *     those: two audio legs answering one call is the duplicate-connection bug. A push still being verified blocks it too, for a short
 *     window, because the in-app client can receive the same invite a moment before the server answer is in.
 *  2. The in-app LINE client (the always-on socket). Telnyx delivers an invitation to every socket signed in with this credential, so when
 *     the line is up it already HOLDS the invitation (its Call and peer connection). The native layer adopts THAT leg instead of opening a
 *     second socket on the same credential, and the line is never closed or reconnected while it carries a live call.
 *  3. The invitations the line client has received and nobody has taken yet (a short, bounded list, each taken at most once).
 */
const owned = new Set<string>();
let pendingUntil = 0;
let active = false;
const PENDING_MS = 12_000;
const OFFER_TTL_MS = 60_000;
const MAX_OFFERS = 6;
/** How long an invitation may wait for the call push before the app starts the native call itself (the push never comes while the app is open). */
export const ORPHAN_AFTER_MS = 1_500;

type Offer = { leg: VoiceLeg; at: number; taken: boolean };
let lineClient: VoiceClient | null = null;
const offers: Offer[] = [];
const offerWaiters = new Set<() => void>();
let lineHolds = 0; // native calls currently using a leg that lives on the line client
const lineFreed = new Set<() => void>();
type Outbound = { pending(): boolean; adopt(leg: VoiceLeg): boolean };
let outbound: Outbound | null = null;
let orphanHandler: (() => void) | null = null;

const fresh = (now: number) => offers.filter((o) => !o.taken && now - o.at < OFFER_TTL_MS && o.leg.state !== 'ended');

export const nativeCalls = {
  /** The OS call layer (CallKit / Telecom) is installed in this build: it owns every incoming call's audio; the in-app softphone never touches one. */
  setActive(v: boolean) { active = v; },
  isActive() { return active; },
  /** A call push has arrived and is being resolved. */
  markPending(now = Date.now()) { pendingUntil = now + PENDING_MS; },
  own(callUid: string) { owned.add(callUid); },
  release(callUid: string) { owned.delete(callUid); },
  releaseAll() { owned.clear(); pendingUntil = 0; offers.length = 0; lineHolds = 0; lineFreed.clear(); },
  handles(callUid: string | null | undefined) { return !!callUid && owned.has(callUid); },
  /** True while any native call is active or a push is still being resolved. */
  busy(now = Date.now()) { return owned.size > 0 || now < pendingUntil || lineHolds > 0; },

  // ---- the in-app line client
  setLine(client: VoiceClient | null) { lineClient = client; if (!client) offers.length = 0; },
  line(): VoiceClient | null { return lineClient; },
  /** The line client received an invitation: keep it for the native layer (never touched, answered or rejected here). */
  offerLeg(leg: VoiceLeg, now = Date.now()) {
    const offer: Offer = { leg, at: now, taken: false };
    offers.push(offer);
    while (offers.length > MAX_OFFERS) offers.shift();
    offerWaiters.forEach((w) => w());
    // With the app open, the provider delivers the call on the live socket and may send no wake-up at all: nothing would ever ring. If no
    // wake-up is being resolved shortly after the invitation, hand it to the app to start the native call itself.
    setTimeout(() => {
      if (offer.taken || offer.leg.state === 'ended' || Date.now() < pendingUntil || !offers.includes(offer)) return;
      try { orphanHandler?.(); } catch { /* never break the line */ }
    }, ORPHAN_AFTER_MS);
  },
  /** Called when an invitation has waited for a wake-up that is not coming. */
  setOrphanHandler(h: (() => void) | null) { orphanHandler = h; },
  /** Takes (once) an offered invitation: the one whose provider id equals `id`, or, with `orSole`, the only fresh one there is. */
  takeOffered(id: string | null, orSole: boolean, now = Date.now()): { leg: VoiceLeg; byId: boolean } | null {
    const live = fresh(now);
    const exact = id ? live.find((o) => o.leg.id.toLowerCase() === id.toLowerCase()) : undefined;
    const pick = exact ?? (orSole && live.length === 1 ? live[0] : undefined);
    if (!pick) return null;
    pick.taken = true;
    return { leg: pick.leg, byId: !!exact };
  },
  /** An invitation the line received that nobody has taken yet (a call is ringing on it). */
  hasFreshOffers(now = Date.now()): boolean { return fresh(now).length > 0; },
  onOffer(cb: () => void) { offerWaiters.add(cb); return () => { offerWaiters.delete(cb); }; },
  /** A native call is using a leg of the line client: the line must not be closed or reconnected until it lets go. */
  holdLine() { lineHolds += 1; },
  releaseLine() { lineHolds = Math.max(0, lineHolds - 1); if (lineHolds === 0) { const fns = [...lineFreed]; lineFreed.clear(); fns.forEach((f) => f()); } },
  lineHeld() { return lineHolds > 0; },
  /** Runs `fn` now if no native call is using the line, else as soon as none is. */
  whenLineFree(fn: () => void) { if (lineHolds === 0) fn(); else lineFreed.add(fn); },

  // ---- the staff-first leg of a call THIS person placed (outbound): only the in-app softphone may answer it
  setOutbound(h: Outbound | null) { outbound = h; },
  /** This phone has just placed a call, so a leg ringing it may be the audio leg of THAT call rather than an incoming one. */
  outboundPending(): boolean { try { return outbound ? outbound.pending() : false; } catch { return false; } },
  /** Gives an invitation that is not an incoming customer call back to the in-app softphone. True when it took it. */
  handBackToApp(leg: VoiceLeg): boolean { try { return outbound ? outbound.adopt(leg) : false; } catch { return false; } },
};
