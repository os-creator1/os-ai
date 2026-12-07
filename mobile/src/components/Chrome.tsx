import React from 'react';
import { Pressable, StyleSheet, Switch, View, type StyleProp, type ViewStyle } from 'react-native';
import { colors, radius, space } from '../theme';
import { useBottomInset, useTopInset } from '../theme/insets';
import { IconButton } from './Controls';
import { Icon, type IconName } from './Icon';
import { Text } from './Text';

/** A centered-title navigation bar (back or close on the left, optional text action or icon on the right). */
export function NavBar({ title, sub, left = 'back', onLeft, right, white, style, onSub }: {
  title?: string; sub?: string; left?: 'back' | 'close' | 'none'; onLeft: () => void;
  right?: { label: string; onPress?: () => void; disabled?: boolean } | { icon: IconName; label: string; onPress?: () => void };
  white?: boolean; style?: StyleProp<ViewStyle>; onSub?: () => void;
}) {
  const top = useTopInset();
  const subContent = sub ? (
    <View style={s.subRow}>
      <Text size={12.5} weight="500" color={colors.textSecondary} numberOfLines={1}>{sub}</Text>
      {onSub ? <Icon name="chevron-right" size={13} color={colors.textSecondary} /> : null}
    </View>
  ) : null;
  return (
    <View style={[s.nav, { paddingTop: top + space.sm }, white && s.navWhite, style]}>
      {left === 'none' ? <View style={s.side} /> : (
        <IconButton icon={left === 'back' ? 'chevron-left' : 'x'} size={left === 'back' ? 26 : 22} accessibilityLabel={left === 'back' ? 'Back' : 'Close'} onPress={onLeft} />
      )}
      <View style={s.navTitle}>
        {title ? <Text variant="headline" numberOfLines={1} accessibilityRole="header">{title}</Text> : null}
        {subContent && onSub ? <Pressable accessibilityRole="button" onPress={onSub} hitSlop={6}>{subContent}</Pressable> : subContent}
      </View>
      {right ? ('icon' in right
        ? <IconButton icon={right.icon} accessibilityLabel={right.label} onPress={right.onPress ?? (() => undefined)} />
        : (
          <Pressable accessibilityRole="button" accessibilityState={{ disabled: !!right.disabled }} disabled={right.disabled} onPress={right.onPress} style={s.side} hitSlop={6}>
            <Text size={16} weight="700" color={right.disabled ? colors.placeholder : colors.brandPressed}>{right.label}</Text>
          </Pressable>
        )) : <View style={s.side} />}
    </View>
  );
}

/** Dimmed backdrop + bottom sheet with grabber and a title row with a close button. Tapping the dim area closes. */
export function Sheet({ title, onClose, children, scrollable }: { title: string; onClose: () => void; children: React.ReactNode; scrollable?: boolean }) {
  const bottom = useBottomInset();
  return (
    <View style={s.fill} pointerEvents="box-none" testID="sheet">
      <Pressable accessibilityLabel="Close" accessibilityRole="button" style={s.dim} onPress={onClose} />
      <View style={[s.sheet, scrollable && s.sheetTall, { paddingBottom: space.md + bottom }]} accessibilityViewIsModal>
        <View style={s.grab} />
        <View style={s.sheetHead}>
          <Text size={18} weight="800" style={s.flex} accessibilityRole="header">{title}</Text>
          <IconButton icon="x" size={18} filled accessibilityLabel="Close sheet" onPress={onClose} style={s.close} />
        </View>
        {children}
      </View>
    </View>
  );
}

/** Settings-style row with a switch. */
export function ToggleRow({ title, sub, value, onChange, disabled }: { title: string; sub?: string; value: boolean; onChange: (v: boolean) => void; disabled?: boolean }) {
  return (
    <View style={s.toggle}>
      <View style={s.flex}>
        <Text size={16}>{title}</Text>
        {sub ? <Text size={13} color={colors.textSecondary}>{sub}</Text> : null}
      </View>
      <Switch accessibilityLabel={title} value={value} onValueChange={onChange} disabled={disabled}
        trackColor={{ true: colors.brand, false: colors.borderStrong }} thumbColor={colors.surface} ios_backgroundColor={colors.borderStrong} />
    </View>
  );
}

const s = StyleSheet.create({
  fill: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0, justifyContent: 'flex-end' },
  flex: { flex: 1, minWidth: 0 },
  nav: { flexDirection: 'row', alignItems: 'center', gap: space.xs, paddingHorizontal: space.md, paddingBottom: 6, backgroundColor: colors.background },
  navWhite: { backgroundColor: colors.surface, borderBottomWidth: 1, borderBottomColor: colors.border },
  navTitle: { flex: 1, minWidth: 0, alignItems: 'center', minHeight: 44, justifyContent: 'center' },
  subRow: { flexDirection: 'row', alignItems: 'center', gap: 3 },
  side: { minWidth: 44, minHeight: 44, alignItems: 'center', justifyContent: 'center' },
  dim: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0, backgroundColor: colors.scrim },
  sheet: { backgroundColor: colors.surface, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, paddingTop: space.sm, paddingHorizontal: space.md, gap: space.sm, maxHeight: '88%' },
  sheetTall: { maxHeight: '92%' },
  grab: { width: 38, height: 5, borderRadius: 3, backgroundColor: colors.grabber, alignSelf: 'center', marginBottom: 4 },
  sheetHead: { flexDirection: 'row', alignItems: 'center', gap: space.sm },
  close: { width: 36, height: 36 },
  toggle: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 52, paddingHorizontal: 14, paddingVertical: 8, backgroundColor: colors.surface },
});
