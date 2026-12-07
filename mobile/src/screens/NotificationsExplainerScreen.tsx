import React, { useState } from 'react';
import { Linking, StyleSheet, View } from 'react-native';
import Constants from 'expo-constants';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import { useAuth } from '../auth/AuthContext';
import { BrandMark, Button, Text } from '../components';
import { requestPushPermission, type PushPermission } from '../notifications/permission';
import { registerForPush } from '../notifications/registerDevice';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset } from './ui';

/** Shown BEFORE the Android permission prompt so the person knows why we ask. "Not now" never asks. A denial points at phone settings. */
export function NotificationsExplainerScreen({ navigation }: NativeStackScreenProps<RootStack, 'NotificationsExplainer'>) {
  const { api } = useAuth();
  const bottom = useBottomInset();
  const [result, setResult] = useState<PushPermission | null>(null);
  const [busy, setBusy] = useState(false);

  const turnOn = async () => {
    setBusy(true);
    const r = await requestPushPermission();
    if (r === 'granted') await registerForPush(api, Constants.expoConfig?.version, { ask: false }).catch(() => undefined);
    setBusy(false);
    if (r === 'granted') navigation.goBack();
    else setResult(r);
  };

  return (
    <View style={s.wrap} testID="notifications-explainer">
      <View style={s.body}>
        <View style={s.cards}>
          <View style={s.card}><BrandMark size={34} /><View style={s.flex}><Text size={14} weight="700">Ava Martinez</Text><Text size={13.5} color={colors.textSecondary}>Perfect! Can we add the guest book too?</Text></View></View>
        </View>
        <Text size={28} weight="800" align="center" accessibilityRole="header">Never miss a lead</Text>
        <Text size={16} color={colors.textSecondary} align="center" style={s.copy}>
          We'll ping you for new messages, bookings and payments. You choose what you get in Settings.
        </Text>
        {result === 'denied' ? (
          <Text size={14} weight="600" color={colors.warning} align="center" accessibilityRole="alert">
            Notifications are blocked for this app. You can allow them in your phone's settings.
          </Text>
        ) : null}
        {result === 'unavailable' ? <Text size={14} color={colors.textSecondary} align="center">This device can't receive notifications.</Text> : null}
      </View>
      <View style={[s.actions, { paddingBottom: space.md + bottom }]}>
        {result === 'denied'
          ? <Button title="Open phone settings" fullWidth onPress={() => { void Linking.openSettings(); }} />
          : <Button title="Turn on notifications" fullWidth loading={busy} onPress={() => { void turnOn(); }} />}
        <Button title={result ? 'Close' : 'Not now'} variant="plain" fullWidth onPress={() => navigation.goBack()} />
      </View>
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  body: { flex: 1, justifyContent: 'center', gap: space.md, paddingHorizontal: space.lg },
  cards: { marginBottom: space.md },
  card: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: colors.surface, borderRadius: 16, padding: 12, borderWidth: 1, borderColor: colors.borderSoft },
  flex: { flex: 1, minWidth: 0 },
  copy: { lineHeight: 24 },
  actions: { paddingHorizontal: space.md, gap: space.sm },
});
