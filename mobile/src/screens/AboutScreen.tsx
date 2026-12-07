import React from 'react';
import { Linking, ScrollView, StyleSheet, View } from 'react-native';
import Constants from 'expo-constants';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import { BrandMark, Icon, ListGroup, ListRow, NavBar, Text } from '../components';
import { legalLinks } from '../config';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset } from './ui';

/** Settings → About: version, legal pages, help, and a link to delete the account on the web. Opens pages in the system browser. */
export function AboutScreen({ navigation }: NativeStackScreenProps<RootStack, 'About'>) {
  const bottom = useBottomInset();
  const links = legalLinks();
  const version = Constants.expoConfig?.version ?? '';
  const ext = <Icon name="external-link" size={17} color={colors.textSecondary} />;
  const open = (url: string | null) => () => { if (url) void Linking.openURL(url); };
  return (
    <View testID="about-screen" style={s.wrap}>
      <NavBar title="About" onLeft={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.lg + bottom }]}>
        <View style={s.hero}>
          <BrandMark size={72} />
          <Text size={21} weight="800">MotionGrove</Text>
          <Text size={14} color={colors.textSecondary}>Version {version}</Text>
        </View>
        <ListGroup>
          <ListRow title="Privacy policy" trailing={ext} onPress={open(links.privacy)} testID="about-privacy" />
          <ListRow title="Terms of service" trailing={ext} onPress={open(links.terms)} testID="about-terms" />
          <ListRow title="Help & support" trailing={ext} onPress={open(links.help)} testID="about-help" />
        </ListGroup>
        <ListGroup>
          <ListRow icon={{ name: 'trash-2', bg: colors.dangerSoft, fg: colors.danger }} title="Delete account" accent trailing={ext}
            onPress={open(links.deleteAccount)} testID="about-delete" />
        </ListGroup>
        <Text size={12.5} color={colors.textSecondary} style={s.note}>Opens the MotionGrove website, where you can permanently delete your account and data.</Text>
      </ScrollView>
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { paddingHorizontal: space.md, gap: 20 },
  hero: { alignItems: 'center', gap: 6, paddingVertical: space.lg },
  note: { paddingHorizontal: space.xs },
});
