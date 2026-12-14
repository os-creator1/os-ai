import type { WakePayload } from './types';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const asObject = (v: unknown): Record<string, unknown> | null => {
  if (v && typeof v === 'object') return v as Record<string, unknown>;
  if (typeof v === 'string') { try { const p = JSON.parse(v); return p && typeof p === 'object' ? p as Record<string, unknown> : null; } catch { return null; } }
  return null;
};

/**
 * Reads a Telnyx call wake-up out of whatever the OS delivered: a PushKit dictionary (iOS), or an FCM data message as expo-notifications
 * hands it to a background task (Android). Only an id and display hints are taken from it: they open the OS call screen, and the SERVER
 * decides what is really ringing. Returns null when this is not a call wake-up, so ordinary pushes are never turned into rings.
 */
export function parseWake(raw: unknown): WakePayload | null {
  const o = asObject(raw);
  if (!o) return null;
  const candidates = [o, asObject(o.data), asObject(o.dataString), asObject((o.notification as any)?.data), asObject((o.notification as any)?.request?.content?.data), asObject((o as any).payload)];
  for (const c of candidates) {
    const meta = asObject(c?.metadata);
    if (!meta) continue;
    const callId = meta.call_id ?? meta.callId;
    if (typeof callId !== 'string' || callId === '') continue;
    const number = typeof meta.caller_number === 'string' && meta.caller_number ? meta.caller_number : null;
    const name = typeof meta.caller_name === 'string' && meta.caller_name ? meta.caller_name : null;
    // Same rule as the iOS PushKit shim: only a valid-UUID call_id is a call, and it IS the OS call id. No invented ids on either side.
    if (!UUID.test(callId)) continue;
    return { uuid: callId.toLowerCase(), number, name, raw: { metadata: meta } };
  }
  return null;
}
