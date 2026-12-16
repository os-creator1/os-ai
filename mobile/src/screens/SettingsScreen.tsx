import React, { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, AppState, Linking, ScrollView, StyleSheet, View } from 'react-native';
import Constants from 'expo-constants';
import type { CompositeScreenProps } from '@react-navigation/native';
import type { BottomTabScreenProps } from '@react-navigation/bottom-tabs';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import { useAuth } from '../auth/AuthContext';
import { useOptionalCalls } from '../calling/CallManager';
import { requestCallSetupSheet, useCallReadiness } from '../calling/native/accountSetup';
import { getCallReadiness, openCallingAccountSettings } from '../calling/native/platform';
import { timerStatusLine } from '../calling/native/backgroundTimers';
import { runBackgroundSelfTest, selfTestLines } from '../calling/selfTest';
import { openFullScreenSettings, openNotificationSettings, requestSelfPermissions, retryAccountSetup, getSelfDiagnostics, type MissingStep } from '../calling/native/androidSelf';
import { Avatar, Button, LargeTitle, ListGroup, ListRow, Pill, SectionHeader, Text } from '../components';
import type { MainTabs, RootStack } from '../navigation/types';
import { getPushPermission, type PushPermission } from '../notifications/permission';
import { colors, space } from '../theme';
import { useTopInset } from './ui';

const PUSH_PILL: Record<PushPermission, { label: string; tone: 'success' | 'warning' | 'neutral' }> = {
  granted: { label: 'On', tone: 'success' },
  denied: { label: 'Off', tone: 'warning' },
  undetermined: { label: 'Off', tone: 'warning' },
  unavailable: { label: 'Not available', tone: 'neutral' },
};

const CALLS_PILL: Record<'ready' | 'limited' | 'off' | 'unavailable', { label: string; tone: 'success' | 'warning' | 'neutral' }> = {
  ready: { label: 'On', tone: 'success' }, limited: { label: 'Limited', tone: 'warning' }, off: { label: 'Off', tone: 'warning' }, unavailable: { label: 'Not available', tone: 'neutral' },
};
const CALLS_SUBTITLE = {
  ready: 'Business calls ring even when MotionGrove is closed or your phone is locked.',
  readyBanner: 'Business calls ring with a banner showing Answer and Decline, plus your ringtone and vibration, even when MotionGrove is closed. A full-screen call screen on the lock screen is optional.',
  limited: 'Calls ring as a banner with Answer and Decline, but Android is not letting MotionGrove take over a locked screen.',
  off: 'Calls ring only while MotionGrove is open.',
  unavailable: '',
} as const;
const FIX_TITLE: Record<MissingStep, string> = {
  notifications: 'Allow notifications', microphone: 'Allow microphone', fullscreen: 'Allow full-screen calls', account: 'Set up incoming calls',
};

/** One step at a time, started by the person tapping: the standard Android prompt first, the matching settings screen only if that cannot ask. */
async function fixCallStep(step: MissingStep): Promise<void> {
  if (step === 'fullscreen') { openFullScreenSettings(); return; }
  if (step === 'notifications' || step === 'microphone') {
    await requestSelfPermissions();
    // Android shows a permission prompt only until it is refused twice; after that only the settings screen can grant it.
    if ((await getCallReadiness()).missing.includes(step)) { if (step === 'notifications') openNotificationSettings(); else void Linking.openSettings(); }
  }
}

// Temporary support section: only in builds made with EXPO_PUBLIC_CALLS_DIAGNOSTICS=1 (the test APK workflow sets it).
const callDiagnostics = (): boolean => process.env.EXPO_PUBLIC_CALLS_DIAGNOSTICS === '1';

type Props = Partial<CompositeScreenProps<BottomTabScreenProps<MainTabs, 'Settings'>, NativeStackScreenProps<RootStack>>>;

/** Account, current Business (switch), notification status, app version, sign out — and, in development builds, the Design gallery. */
export function SettingsScreen({ navigation }: Props = {}) {
  const { me, business, clearBusiness, signOut } = useAuth();
  const topInset = useTopInset();
  const [push, setPush] = useState<PushPermission | null>(null);
  const [signingOut, setSigningOut] = useState(false);
  const { readiness: calls, refresh: refreshCalls } = useCallReadiness(); // real state, re-read whenever the app returns from Android settings
  const callsCtx = useOptionalCalls(); // actual calling connectivity (not the same as permissions)
  const [fixing, setFixing] = useState(false);
  const [fixError, setFixError] = useState<string | null>(null);
  const [diagOpen, setDiagOpen] = useState(false);
  const [diag, setDiag] = useState<string[] | null>(null);
  const loadDiag = useCallback(async () => { const l = [...(await getSelfDiagnostics()), timerStatusLine()]; const t = selfTestLines(); setDiag(t.length ? [...l, 'Self-test:', ...t.map((x) => ` ${x}`)] : l); }, []);

  /** One tap = one real attempt, with progress shown and the true outcome (or error) afterwards. Nothing is assumed to have worked. */
  const runFix = async () => {
    const step = calls?.missing[0];
    if (!step || fixing) return;
    setFixing(true); setFixError(null);
    try {
      if (step === 'account') {
        const r = await retryAccountSetup(business?.name ?? null);
        if (!r.ok) setFixError(r.error ?? 'Android did not accept the calling account.');
      } else {
        await fixCallStep(step);
      }
    } catch (e) {
      setFixError(e instanceof Error ? e.message.slice(0, 160) : 'Something went wrong.');
    } finally {
      await refreshCalls().catch(() => undefined);
      if (callDiagnostics() && diagOpen) await loadDiag().catch(() => undefined);
      setFixing(false);
    }
  };

  const readPush = useCallback(() => { void getPushPermission().then(setPush).catch(() => setPush('unavailable')); }, []);
  useEffect(() => {
    readPush();
    // Coming back from the phone's Settings: show the permission as it is now.
    const sub = AppState.addEventListener?.('change', (state) => { if (state === 'active') readPush(); });
    return () => { sub?.remove?.(); };
  }, [readPush]);

  const version = Constants.expoConfig?.version ?? '';
  const pill = push ? PUSH_PILL[push] : null;

  return (
    <ScrollView testID="settings-screen" style={s.wrap} contentContainerStyle={[s.content, { paddingTop: topInset + space.sm }]}>
      <View style={s.titleRow}><LargeTitle>Settings</LargeTitle></View>

      <ListGroup>
        <ListRow
          minHeight={76}
          leading={<Avatar name={me?.user.name} />}
          title={me?.user.name ?? ''}
          strong
          subtitle={me?.user.email}
        />
      </ListGroup>

      <View style={s.section}>
        <SectionHeader title="Business" />
        <ListGroup>
          <ListRow icon={{ name: 'grid', bg: colors.brandSoft, fg: colors.brandPressed }} title={business?.name ?? ''} subtitle={business?.workspace_name} />
          <ListRow icon={{ name: 'repeat' }} title="Switch business" accent chevron onPress={() => { void clearBusiness(); }} />
        </ListGroup>
      </View>

      {business?.features?.conversations ? (
        <View style={s.section}>
          <SectionHeader title="Messaging" />
          <ListGroup>
            <ListRow icon={{ name: 'file-text' }} title="Email & SMS snippets" subtitle="Saved messages you insert with /shortcut" chevron testID="settings-snippets"
              onPress={navigation ? () => navigation.navigate('Snippets') : undefined} />
          </ListGroup>
        </View>
      ) : null}

      {calls && calls.status !== 'unavailable' ? (
        <View style={s.section} testID="settings-incoming-calls">
          <SectionHeader title="Incoming calls" />
          <ListGroup>
            <ListRow
              icon={{ name: 'phone-incoming', bg: colors.brandSoft, fg: colors.brandPressed }}
              title="Calls when the app is closed"
              subtitle={calls.status === 'ready' && calls.mode === 'self' && calls.fullScreen === false ? CALLS_SUBTITLE.readyBanner : CALLS_SUBTITLE[calls.status]}
              trailing={<Pill label={CALLS_PILL[calls.status].label} tone={CALLS_PILL[calls.status].tone} />}
              wrap
            />
            {calls.mode === 'managed'
              ? (calls.status === 'off'
                ? <ListRow icon={{ name: 'settings' }} title="Set up incoming calls" accent chevron testID="settings-calls-setup" onPress={() => requestCallSetupSheet('manual')} />
                : <ListRow icon={{ name: 'external-link' }} title="Open calling accounts" accent chevron testID="settings-calls-manage" onPress={() => { void openCallingAccountSettings(); }} />)
              : calls.missing[0]
                ? <ListRow icon={{ name: 'settings' }} title={fixing ? 'Setting up…' : FIX_TITLE[calls.missing[0]]} accent chevron={!fixing} testID="settings-calls-fix"
                    trailing={fixing ? <ActivityIndicator testID="settings-calls-fixing" /> : undefined}
                    onPress={() => { void runFix(); }} />
                : null}
            {callsCtx && calls.mode === 'self' && calls.status === 'ready'
              ? <ListRow icon={{ name: 'wifi', bg: colors.brandSoft, fg: colors.brandPressed }} title="Calling connection" testID="settings-calls-line"
                  subtitle={callsCtx.line === 'ready' ? 'Connected. Outgoing and incoming calls can be placed.' : callsCtx.line === 'connecting' ? 'Connecting…' : 'Not connected. Calls will try to reconnect when you place one.'}
                  wrap
                  trailing={<Pill label={callsCtx.line === 'ready' ? 'Connected' : callsCtx.line === 'connecting' ? 'Connecting' : 'Offline'} tone={callsCtx.line === 'ready' ? 'success' : 'warning'} />} />
              : null}
            {callsCtx && calls.mode === 'self' && calls.status === 'ready' && callsCtx.line === 'error'
              ? <ListRow icon={{ name: 'refresh-cw' }} title="Reconnect calling" accent chevron testID="settings-calls-reconnect" onPress={() => callsCtx.reconnect()} />
              : null}
            {calls.mode === 'self' && calls.status === 'ready' && calls.fullScreen === false
              ? <ListRow icon={{ name: 'smartphone' }} title="Show full-screen on lock screen" subtitle="Optional. Opens Android's setting for MotionGrove." accent chevron wrap testID="settings-calls-fullscreen"
                  onPress={() => openFullScreenSettings()} />
              : null}
            {fixError ? <ListRow title="Couldn't finish setup" subtitle={fixError} wrap testID="settings-calls-error" /> : null}
            {callDiagnostics() && calls.mode === 'self'
              ? <ListRow icon={{ name: 'activity' }} title="Call diagnostics (test build)" chevron testID="settings-calls-diag-toggle"
                  onPress={() => { const open = !diagOpen; setDiagOpen(open); if (open) void loadDiag(); }} />
              : null}
            {callDiagnostics() && calls.mode === 'self' && diagOpen
              ? <ListRow icon={{ name: 'play' }} title="Run background self-test" subtitle="Tap, press Home, wait 15s, come back and reopen diagnostics." accent wrap testID="settings-calls-selftest"
                  onPress={() => { void runBackgroundSelfTest(); }} />
              : null}
            {callDiagnostics() && diagOpen && diag
              ? <View style={s.diag} testID="settings-calls-diag">{diag.map((l, i) => <Text key={i} size={12.5} color={colors.textSecondary} selectable>{l}</Text>)}</View>
              : null}
          </ListGroup>
        </View>
      ) : null}

      <View style={s.section}>
        <SectionHeader title="Notifications" />
        <ListGroup>
          <ListRow
            icon={{ name: 'bell', bg: colors.warningSoft, fg: colors.warning }}
            title="Push notifications"
            accessibilityLabel={pill ? `Push notifications: ${pill.label}` : 'Push notifications'}
            trailing={pill ? <Pill label={pill.label} tone={pill.tone} /> : null}
            onPress={navigation && push === 'undetermined' ? () => navigation.navigate('NotificationsExplainer') : undefined}
          />
          <ListRow icon={{ name: 'sliders' }} title="Notification preferences" chevron testID="settings-notification-prefs"
            onPress={navigation ? () => navigation.navigate('NotificationPreferences') : undefined} />
          <ListRow icon={{ name: 'external-link' }} title="Open phone settings" accent chevron onPress={() => { void Linking.openSettings(); }} />
        </ListGroup>
      </View>

      <View style={s.section}>
        <SectionHeader title="App" />
        <ListGroup>
          <ListRow icon={{ name: 'info' }} title="About" chevron onPress={navigation ? () => navigation.navigate('About') : undefined} testID="settings-about" />
          <ListRow title="Version" value={version} />
        </ListGroup>
      </View>

      {__DEV__ && navigation ? (
        <View style={s.section}>
          <SectionHeader title="Developer" />
          <ListGroup>
            <ListRow icon={{ name: 'layout', bg: colors.infoSoft, fg: colors.info }} title="Design gallery" subtitle="Planned screens with fake data"
              chevron onPress={() => navigation.navigate('DesignGallery')} />
          </ListGroup>
        </View>
      ) : null}

      <Button
        title="Sign out"
        icon="log-out"
        variant="destructive"
        fullWidth
        loading={signingOut}
        onPress={() => { setSigningOut(true); void signOut().finally(() => setSigningOut(false)); }}
      />
      <Text size={12.5} color={colors.textSecondary} align="center">Signed in as {me?.user.email ?? ''}</Text>
    </ScrollView>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { paddingHorizontal: space.md, paddingBottom: space.lg, gap: 20 },
  diag: { paddingHorizontal: space.md, paddingVertical: space.sm, gap: 4 },
  titleRow: { minHeight: 44, justifyContent: 'center' },
  section: { gap: space.sm },
});
