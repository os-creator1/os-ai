import React from 'react';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { colors, space } from '../theme';

export { useBottomInset, useTopInset } from '../theme/insets';

export const Center = ({ children }: { children: React.ReactNode }) => <View style={s.center}>{children}</View>;
export const Loading = () => <Center><ActivityIndicator accessibilityLabel="Loading" color={colors.brand} /></Center>;

// The shared design-system components. Re-exported here so existing imports (`./ui`) keep working.
export { Button, ErrorState } from '../components';

const s = StyleSheet.create({
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space.lg, backgroundColor: colors.background },
});
