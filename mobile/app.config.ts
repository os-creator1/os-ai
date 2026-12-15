import type { ExpoConfig } from 'expo/config';

// Android push: path to Firebase's google-services.json. EAS supplies it from the file-type environment variable
// GOOGLE_SERVICES_JSON; the file itself is gitignored. Without it the build runs but cannot obtain a push token.
const googleServicesFile = process.env.GOOGLE_SERVICES_JSON;

/**
 * MotionGrove Mobile. The API origin is the ONLY environment-specific value and is public by nature.
 * No provider key, Telnyx credential or SIP secret is ever read here or bundled: the phone only ever holds a
 * short-lived Sanctum token for this one platform (see docs/mobile/ARCHITECTURE.md).
 */
const config: ExpoConfig = {
  name: 'MotionGrove',
  slug: 'motiongrove-mobile',
  owner: 'getmotiongrove', // Expo account that owns the EAS project below
  scheme: 'motiongrove',
  version: '0.1.0',
  orientation: 'portrait',
  icon: './assets/icon.png',
  userInterfaceStyle: 'light',
  ios: {
    bundleIdentifier: 'com.motiongrove.mobile',
    supportsTablet: false,
    infoPlist: {
      ITSAppUsesNonExemptEncryption: false,
      // An active voice call keeps its audio when the screen locks or the app is backgrounded. Closed-app ringing is PushKit + CallKit (the 'voip' mode, see plugins/withNativeCalls.js).
      UIBackgroundModes: ['audio', 'voip'],
      NSMicrophoneUsageDescription: 'MotionGrove uses the microphone for voice calls with your customers.',
    },
  },
  android: {
    package: 'com.motiongrove.mobile',
    adaptiveIcon: {
      backgroundColor: '#B4514A',
      foregroundImage: './assets/android-icon-foreground.png',
      backgroundImage: './assets/android-icon-background.png',
      monochromeImage: './assets/android-icon-monochrome.png',
    },
    permissions: [
      'android.permission.POST_NOTIFICATIONS',
      // Voice calling (native WebRTC audio). No camera: the app only ever carries audio.
      'android.permission.RECORD_AUDIO',
      'android.permission.MODIFY_AUDIO_SETTINGS',
      'android.permission.WAKE_LOCK',
      'android.permission.USE_FULL_SCREEN_INTENT',
      'android.permission.FOREGROUND_SERVICE',
      'android.permission.FOREGROUND_SERVICE_MICROPHONE',
    ],
    // Firebase client config for FCM (public client identifiers, not a server credential). Only set when provided.
    ...(googleServicesFile ? { googleServicesFile } : {}),
  },
  plugins: [
    'expo-dev-client',
    'expo-secure-store',
    'expo-web-browser',
    ['@config-plugins/react-native-webrtc', { microphonePermission: 'MotionGrove uses the microphone for voice calls with your customers.' }],
    ['expo-image-picker', { photosPermission: 'MotionGrove attaches photos you choose to messages.', cameraPermission: 'MotionGrove takes photos to attach to messages.', microphonePermission: 'MotionGrove uses the microphone for voice calls with your customers.' }],
    ['expo-notifications', { icon: './assets/notification-icon.png', color: '#B4514A' }],
    './plugins/withNativeCalls', // listed BEFORE callkeep's plugin: mods run in reverse, so it sees the service callkeep adds
    '@config-plugins/react-native-callkeep',
    './plugins/withAndroidSelfManagedCalls', // Android self-managed calling (default); EXPO_PUBLIC_ANDROID_CALLS_MODE=managed selects the callkeep fallback
    ['expo-build-properties', { android: { usesCleartextTraffic: process.env.EXPO_PUBLIC_ALLOW_LOCAL_HTTP === '1' } }],
  ],
  extra: {
    apiUrl: process.env.EXPO_PUBLIC_API_URL ?? '',
    eas: { projectId: '79fd85a8-386a-49e2-ab53-35421cb09bbb' }, // @getmotiongrove/motiongrove-mobile; required for Expo push tokens
  },
};

export default config;
