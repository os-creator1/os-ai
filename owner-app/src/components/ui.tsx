import { Ionicons } from '@expo/vector-icons';
import { BottomTabBarHeightContext } from '@react-navigation/bottom-tabs';
import { HeaderHeightContext } from '@react-navigation/elements';
import React, { useContext } from 'react';
import { SafeAreaInsetsContext } from 'react-native-safe-area-context';
import { ActivityIndicator, KeyboardAvoidingView, Pressable, RefreshControl, ScrollView, StyleSheet, Text, TextInput, TextInputProps, View } from 'react-native';
import { useTheme } from '../theme';
import type { Load } from '../useLoad';

export type Tone = 'neutral' | 'ok' | 'warn' | 'bad';

export function T({ children, v = 'body', color, style, lines }: { children: React.ReactNode; v?: 'title' | 'head' | 'body' | 'sub' | 'small' | 'big'; color?: string; style?: any; lines?: number }) {
  const { t } = useTheme();
  const tone = color ?? (v === 'sub' || v === 'small' ? t.mute : t.ink);
  return <Text numberOfLines={lines} accessibilityRole={v === 'title' || v === 'big' ? 'header' : undefined} style={[styles[v], { color: tone }, style]}>{children}</Text>;
}

/** A scrolling screen with pull to refresh and honest loading, error and empty states. */
export function Screen<D>({ load, children }: { load?: Load<D>; children: React.ReactNode | ((data: D) => React.ReactNode) }) {
  const { t } = useTheme();
  // Android draws edge to edge: keep clear of the status bar, the navigation bar and the keyboard. A screen with a
  // header or a tab bar already has that edge covered.
  const insets = useContext(SafeAreaInsetsContext) ?? { top: 0, bottom: 0, left: 0, right: 0 };
  const header = useContext(HeaderHeightContext) ?? 0;
  const tabs = useContext(BottomTabBarHeightContext) ?? 0;
  return (
    <KeyboardAvoidingView behavior="padding" keyboardVerticalOffset={header} style={{ flex: 1, backgroundColor: t.bg }}>
    <ScrollView
      style={{ flex: 1 }}
      contentContainerStyle={[styles.screen, {
        paddingTop: 16 + (header ? 0 : insets.top), paddingBottom: 40 + (tabs ? 0 : insets.bottom),
        paddingLeft: 16 + insets.left, paddingRight: 16 + insets.right,
      }]}
      keyboardShouldPersistTaps="handled"
      refreshControl={load ? <RefreshControl refreshing={load.loading && load.data !== null} onRefresh={load.reload} tintColor={t.brand} colors={[t.brand]} /> : undefined}
    >
      {load?.error ? (
        <Card>
          <T color={t.bad}>{load.error}</T>
          <Button title="Try again" kind="secondary" onPress={load.reload} />
        </Card>
      ) : null}
      {load && load.data === null && load.loading ? <ActivityIndicator color={t.brand} style={{ marginTop: 40 }} accessibilityLabel="Loading" /> : null}
      {typeof children === 'function' ? (load && load.data !== null ? children(load.data) : null) : children}
    </ScrollView>
    </KeyboardAvoidingView>
  );
}

export function Card({ children, title }: { children: React.ReactNode; title?: string }) {
  const { t } = useTheme();
  return (
    <View style={{ gap: 8 }}>
      {title ? <T v="small" style={styles.section}>{title.toUpperCase()}</T> : null}
      <View style={[styles.card, { backgroundColor: t.card, borderColor: t.line }]}>{children}</View>
    </View>
  );
}

export function Row({ label, value, sub, onPress, right, last }: { label: string; value?: string; sub?: string | null; onPress?: () => void; right?: React.ReactNode; last?: boolean }) {
  const { t } = useTheme();
  const body = (
    <View style={[styles.row, !last && { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: t.line }]}>
      <View style={{ flex: 1, gap: 2 }}>
        <T>{label}</T>
        {sub ? <T v="sub">{sub}</T> : null}
      </View>
      {value !== undefined ? <T v="sub" style={styles.rowValue}>{value}</T> : null}
      {right}
      {onPress ? <Ionicons name="chevron-forward" size={18} color={t.mute} /> : null}
    </View>
  );
  return onPress ? <Pressable accessibilityRole="button" accessibilityLabel={[label, value, sub].filter(Boolean).join(', ')} onPress={onPress} style={({ pressed }) => pressed && { opacity: 0.6 }}>{body}</Pressable> : body;
}

export function Button({ title, onPress, kind = 'primary', busy, disabled }: { title: string; onPress: () => void; kind?: 'primary' | 'secondary' | 'danger'; busy?: boolean; disabled?: boolean }) {
  const { t } = useTheme();
  const off = !!(busy || disabled);
  const bg = kind === 'primary' ? t.brand : kind === 'danger' ? t.badBg : t.fill;
  const fg = kind === 'primary' ? t.onBrand : kind === 'danger' ? t.bad : t.ink;
  return (
    <Pressable accessibilityRole="button" accessibilityState={{ disabled: off, busy: !!busy }} disabled={off} onPress={onPress}
      style={({ pressed }) => [styles.button, { backgroundColor: bg, opacity: off ? 0.5 : pressed ? 0.75 : 1 }]}>
      {busy ? <ActivityIndicator color={fg} /> : <T v="head" color={fg}>{title}</T>}
    </Pressable>
  );
}

export function Chips<V extends string>({ options, value, onChange }: { options: { value: V; label: string }[]; value: V; onChange: (v: V) => void }) {
  const { t } = useTheme();
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }} style={{ flexGrow: 0 }}>
      {options.map((o) => {
        const on = o.value === value;
        return (
          <Pressable key={o.value} hitSlop={{ top: 6, bottom: 6 }} accessibilityRole="button" accessibilityState={{ selected: on }} onPress={() => onChange(o.value)}
            style={[styles.chip, { backgroundColor: on ? t.brand : t.fill }]}>
            <T v="small" color={on ? t.onBrand : t.ink2}>{o.label}</T>
          </Pressable>
        );
      })}
    </ScrollView>
  );
}

export function Badge({ text, tone = 'neutral' }: { text: string; tone?: Tone }) {
  const { t } = useTheme();
  const [bg, fg] = { neutral: [t.fill, t.ink2], ok: [t.okBg, t.ok], warn: [t.warnBg, t.warn], bad: [t.badBg, t.bad] }[tone];
  return <View style={[styles.badge, { backgroundColor: bg }]}><T v="small" color={fg}>{text}</T></View>;
}

export function Field({ label, ...props }: TextInputProps & { label: string }) {
  const { t } = useTheme();
  return (
    <View style={{ gap: 6 }}>
      <T v="small">{label}</T>
      <TextInput accessibilityLabel={label} placeholderTextColor={t.mute} autoCorrect={false} {...props}
        style={[styles.input, { backgroundColor: t.card, borderColor: t.line, color: t.ink }, props.multiline && { minHeight: 96, textAlignVertical: 'top' }]} />
    </View>
  );
}

export function Empty({ text }: { text: string }) {
  return <T v="sub" style={{ textAlign: 'center', padding: 24 }}>{text}</T>;
}

export function Notice({ text, tone = 'warn' }: { text: string; tone?: Tone }) {
  const { t } = useTheme();
  const [bg, fg] = { neutral: [t.fill, t.ink2], ok: [t.okBg, t.ok], warn: [t.warnBg, t.warn], bad: [t.badBg, t.bad] }[tone];
  return <View accessibilityRole="alert" style={[styles.notice, { backgroundColor: bg }]}><T v="sub" color={fg}>{text}</T></View>;
}

/** Single-series daily bars. The first and last dates and the peak are labelled; no dependency, no invented points. */
export function BarChart({ points, format }: { points: { date: string; value: number }[]; format: (v: number) => string }) {
  const { t } = useTheme();
  if (points.length === 0) return <Empty text="No data for this period." />;
  const max = Math.max(...points.map((p) => p.value));
  const total = points.reduce((sum, p) => sum + p.value, 0);
  return (
    <View accessible accessibilityLabel={`Daily values. Total ${format(total)}, highest day ${format(max)}.`} style={{ paddingVertical: 12, gap: 6 }}>
      <T v="small">Peak {format(max)}</T>
      <View style={[styles.bars, { borderBottomColor: t.line }]}>
        {points.map((p) => (
          <View key={p.date} style={{ flex: 1, marginHorizontal: points.length > 45 ? 0 : 1, height: max > 0 ? Math.max(p.value > 0 ? 2 : 0, (p.value / max) * 96) : 0, backgroundColor: t.brand, borderTopLeftRadius: 2, borderTopRightRadius: 2 }} />
        ))}
      </View>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
        <T v="small">{points[0].date}</T>
        <T v="small">{points[points.length - 1].date}</T>
      </View>
    </View>
  );
}

export const styles = StyleSheet.create({
  // Capped and centred so a tablet or unfolded screen stays readable.
  screen: { gap: 16, width: '100%', maxWidth: 640, alignSelf: 'center' },
  card: { borderRadius: 14, borderWidth: StyleSheet.hairlineWidth, paddingHorizontal: 14, paddingVertical: 4, gap: 4 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 48, paddingVertical: 10 },
  rowValue: { maxWidth: '55%', textAlign: 'right' },
  button: { minHeight: 48, borderRadius: 13, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 16, marginVertical: 4 },
  chip: { minHeight: 36, borderRadius: 999, paddingHorizontal: 14, justifyContent: 'center' },
  badge: { borderRadius: 999, paddingHorizontal: 9, paddingVertical: 3, alignSelf: 'flex-start' },
  input: { borderWidth: 1, borderRadius: 12, minHeight: 48, paddingHorizontal: 12, paddingVertical: 10, fontSize: 16 },
  notice: { borderRadius: 12, padding: 12 },
  section: { fontWeight: '700', letterSpacing: 0.6, paddingHorizontal: 4 },
  bars: { flexDirection: 'row', alignItems: 'flex-end', height: 100, borderBottomWidth: 1 },
  title: { fontSize: 22, fontWeight: '800' },
  big: { fontSize: 24, fontWeight: '800', letterSpacing: -0.4 },
  head: { fontSize: 16, fontWeight: '700' },
  body: { fontSize: 15.5 },
  sub: { fontSize: 13.5 },
  small: { fontSize: 12.5, fontWeight: '600' },
});
