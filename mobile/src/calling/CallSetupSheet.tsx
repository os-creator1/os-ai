import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, Linking, Modal, Pressable, StyleSheet, View } from 'react-native';
import { Button, Icon, Text } from '../components';
import { useBottomInset } from '../theme/insets';
import { colors, radius, space } from '../theme';
import { onCallSetupRequested, refreshCallingAccountStatus } from './native/accountSetup';
import { hasCallPermissions, openCallingAccountSettings, requestCallPermissions } from './native/platform';

type Stage = 'intro' | 'permission' | 'retry' | 'done';

const STEPS = [
  'Allow phone access when asked.',
  'On the Calling accounts page, tap “Active calling accounts” (Samsung) or “Calling accounts”.',
  'Turn on MotionGrove, then come back here.',
];

/**
 * The "Never miss a call" bottom sheet (Android). It explains the system steps BEFORE leaving the app, then re-reads the real calling
 * status when the person returns, so it can say "done" or guide them again. It changes nothing on the phone itself, and never the SIM:
 * it only opens the system's own Calling accounts page.
 */
export function CallSetupSheetHost() {
  const [open, setOpen] = useState(false);
  const [stage, setStage] = useState<Stage>('intro');
  const [busy, setBusy] = useState(false);
  const waiting = useRef<'accounts' | 'permission' | null>(null);

  useEffect(() => onCallSetupRequested(() => { waiting.current = null; setStage('intro'); setBusy(false); setOpen(true); }), []);

  const close = useCallback(() => { waiting.current = null; setOpen(false); void refreshCallingAccountStatus(); }, []);

  // Back from the system's settings screens: look at what really changed.
  useEffect(() => {
    if (!open) return undefined;
    const sub = AppState.addEventListener?.('change', (state) => {
      if (state !== 'active' || !waiting.current) return;
      const was = waiting.current;
      waiting.current = null;
      void (async () => {
        const status = await refreshCallingAccountStatus();
        if (status === 'enabled') { setStage('done'); return; }
        setStage((await hasCallPermissions()) ? 'retry' : was === 'permission' ? 'permission' : 'retry');
      })();
    });
    return () => { sub?.remove?.(); };
  }, [open]);

  const enable = useCallback(async () => {
    setBusy(true);
    try {
      if (!(await requestCallPermissions())) { setStage('permission'); return; }
      if ((await refreshCallingAccountStatus()) === 'enabled') { setStage('done'); return; }
      waiting.current = 'accounts';
      await openCallingAccountSettings();
    } finally { setBusy(false); }
  }, []);

  const openAppSettings = useCallback(() => { waiting.current = 'permission'; void Linking.openSettings().catch(() => undefined); }, []);

  if (!open) return null;
  return (
    <Modal transparent visible animationType="slide" onRequestClose={close} statusBarTranslucent>
      <Sheet stage={stage} busy={busy} onEnable={enable} onAppSettings={openAppSettings} onClose={close} />
    </Modal>
  );
}

function Sheet({ stage, busy, onEnable, onAppSettings, onClose }: { stage: Stage; busy: boolean; onEnable: () => void; onAppSettings: () => void; onClose: () => void }) {
  const bottom = useBottomInset();
  const done = stage === 'done';
  const title = done ? 'Incoming calls are on' : stage === 'retry' ? 'Almost there' : stage === 'permission' ? 'Phone access is needed' : 'Never miss a call';
  const body = done
    ? 'Business calls will now ring even when MotionGrove is closed or your phone is locked.'
    : stage === 'retry'
      ? 'MotionGrove is not turned on in Calling accounts yet. Open it again and switch MotionGrove on.'
      : stage === 'permission'
        ? 'Calls cannot ring while MotionGrove is closed without phone access. Open the app’s settings, choose Permissions, and allow Phone.'
        : 'Receive business calls even when MotionGrove is closed or your phone is locked.';
  return (
    <View style={s.fill} testID="call-setup-sheet">
      <Pressable accessibilityLabel="Close" accessibilityRole="button" style={s.dim} onPress={onClose} />
      <View style={[s.sheet, { paddingBottom: space.lg + bottom }]} accessibilityViewIsModal>
        <View style={s.grab} />
        <View style={[s.iconWrap, done && s.iconDone]}>
          <Icon name={done ? 'check' : 'phone-incoming'} size={30} color={done ? colors.success : colors.brandPressed} />
        </View>
        <Text size={22} weight="800" align="center" accessibilityRole="header">{title}</Text>
        <Text size={15.5} color={colors.textSecondary} align="center" style={s.body}>{body}</Text>

        {!done && stage !== 'permission' ? (
          <View style={s.steps} testID="call-setup-steps">
            <Text size={13} weight="700" color={colors.textSecondary} style={s.stepsHead}>WHAT HAPPENS NEXT</Text>
            {STEPS.map((t, i) => (
              <View key={i} style={s.stepRow}>
                <View style={s.stepNum}><Text size={12.5} weight="800" color={colors.brandPressed}>{i + 1}</Text></View>
                <Text size={14.5} style={s.stepText}>{t}</Text>
              </View>
            ))}
            <Text size={12.5} color={colors.textSecondary} style={s.note}>This only turns on calls for MotionGrove. Your SIM and preferred calling settings are not changed.</Text>
          </View>
        ) : null}

        <View style={s.actions}>
          {done ? (
            <Button title="Done" onPress={onClose} fullWidth testID="call-setup-done" />
          ) : stage === 'permission' ? (
            <>
              <Button title="Open app settings" onPress={onAppSettings} fullWidth testID="call-setup-app-settings" />
              <Button title="Maybe later" variant="plain" onPress={onClose} fullWidth testID="call-setup-later" />
            </>
          ) : (
            <>
              <Button title={stage === 'retry' ? 'Open Calling accounts' : 'Enable incoming calls'} loading={busy} onPress={onEnable} fullWidth testID="call-setup-enable" />
              <Button title="Maybe later" variant="plain" onPress={onClose} fullWidth testID="call-setup-later" />
            </>
          )}
        </View>
      </View>
    </View>
  );
}

const s = StyleSheet.create({
  fill: { flex: 1, justifyContent: 'flex-end' },
  dim: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0, backgroundColor: colors.scrim },
  sheet: { backgroundColor: colors.surface, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, paddingTop: space.sm, paddingHorizontal: space.lg, gap: space.sm, alignItems: 'stretch' },
  grab: { width: 38, height: 5, borderRadius: 3, backgroundColor: colors.grabber, alignSelf: 'center', marginBottom: space.sm },
  iconWrap: { width: 68, height: 68, borderRadius: 34, backgroundColor: colors.brandSoft, alignItems: 'center', justifyContent: 'center', alignSelf: 'center', marginTop: space.xs },
  iconDone: { backgroundColor: colors.successSoft },
  body: { marginBottom: space.xs },
  steps: { backgroundColor: colors.background, borderRadius: radius.md, padding: space.md, gap: space.mid },
  stepsHead: { letterSpacing: 0.6 },
  stepRow: { flexDirection: 'row', alignItems: 'flex-start', gap: space.mid },
  stepNum: { width: 24, height: 24, borderRadius: 12, backgroundColor: colors.brandSoft, alignItems: 'center', justifyContent: 'center' },
  stepText: { flex: 1, minWidth: 0 },
  note: { marginTop: 2 },
  actions: { gap: space.xs, marginTop: space.sm },
});
