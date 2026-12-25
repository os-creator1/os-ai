import * as SecureStore from 'expo-secure-store';

/** Everything the app persists goes through here, into Android Keystore-backed storage under its own namespace. */
const options = { keychainService: 'com.motiongrove.owner' };

export const storage = {
  get: (key: string) => SecureStore.getItemAsync(key, options),
  set: (key: string, value: string) => SecureStore.setItemAsync(key, value, options),
  remove: (key: string) => SecureStore.deleteItemAsync(key, options),
};
