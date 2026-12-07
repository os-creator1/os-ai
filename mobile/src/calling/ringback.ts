/**
 * Local ringback: what the person hears while the lead's phone rings (the audio leg to the lead has no media until the lead answers, so
 * without this the staff member hears silence and cannot tell "ringing" from "dead"). The provider is not asked for ringback: playing it on
 * the phone needs no hosted audio file, no extra provider command to stop in the right order against the bridge, and cannot outlive the call.
 *
 * The CallManager starts it when the server says the lead is ringing and stops it on EVERY other outcome (answer, cancel, busy, timeout,
 * hang-up, error, unmount). The player itself is behind this tiny seam so that behaviour is proved in Jest without audio hardware.
 */
export interface Ringback {
  start(): void;
  stop(): void;
}

export type RingbackFactory = () => Ringback;

/** The real thing: a 2 s on / 4 s off North-American ringback tone (440 + 480 Hz) looped through expo-audio. Needs a device to hear. */
export function createDeviceRingback(): Ringback {
  let player: { play(): void; pause(): void; remove(): void; loop: boolean; volume: number } | null = null;
  return {
    start() {
      if (player) return;
      try {
        // Loaded lazily so tests and any platform without the native module never touch it.
        const audio = require('expo-audio');
        void audio.setAudioModeAsync?.({ playsInSilentMode: true, interruptionMode: 'duckOthers' }).catch?.(() => undefined);
        player = audio.createAudioPlayer(require('../../assets/ringback.wav'));
        player!.loop = true;
        player!.volume = 0.6;
        player!.play();
      } catch {
        player = null; // no ringback is better than a crashed call
      }
    },
    stop() {
      const p = player;
      player = null;
      try { p?.pause(); p?.remove(); } catch { /* already gone */ }
    },
  };
}
