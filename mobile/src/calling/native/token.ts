/** The wake-up address of this phone (PushKit VoIP / FCM), once known. Passed to Telnyx at login; never logged or shown. */
let current: string | null = null;
export const getNativeToken = () => current;
export const setNativeToken = (t: string | null) => { current = t; };
