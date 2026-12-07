/** A tiny in-process signal: "re-ask the server what is ringing / offered". Carries no data on purpose. */
const listeners = new Set<() => void>();
export const onCallWake = (fn: () => void) => { listeners.add(fn); return () => { listeners.delete(fn); }; };
export const wakeCalls = () => { listeners.forEach((f) => f()); };
