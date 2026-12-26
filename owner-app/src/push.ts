import Constants from 'expo-constants';
import * as Notifications from 'expo-notifications';
import { Platform } from 'react-native';
import { api } from './api';

/**
 * Owner alerts. The token is only this phone's push address; the server decides what is sent, and what a lock screen
 * shows is a fixed phrase. A build without Firebase and an Expo project id cannot get an address, and says so.
 */
export async function enableAlerts(): Promise<string | null> {
  const projectId = Constants.expoConfig?.extra?.eas?.projectId;
  if (Platform.OS !== 'android' || !projectId) return 'This build was made without phone alerts. Alerts still appear here. See the setup guide.';
  await Notifications.setNotificationChannelAsync('default', {
    name: 'Owner alerts', importance: Notifications.AndroidImportance.HIGH,
    lockscreenVisibility: Notifications.AndroidNotificationVisibility.PRIVATE,
  });
  let { status } = await Notifications.getPermissionsAsync();
  if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
  if (status !== 'granted') return 'Android has notifications turned off for this app.';
  const { data } = await Notifications.getExpoPushTokenAsync({ projectId });
  await api.request('push-token', { method: 'PUT', body: { token: data } });
  return null;
}

export const disableAlerts = () => api.request('push-token', { method: 'PUT', body: { token: null } });
