import { useOptionalCalls } from '../calling/CallManager';
import React, { useCallback, useEffect, useState } from 'react';
import { Linking, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { ContactProfile } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Avatar, ErrorState, Icon, IconButton, ListGroup, ListRow, Pill, SectionHeader, Text, type IconName } from '../components';
import { openConversationWith } from '../conversations/openConversation';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { Loading, useBottomInset, useTopInset } from './ui';

type Props = NativeStackScreenProps<RootStack, 'ContactProfile'>;

export function ContactProfileScreen({ route, navigation }: Props) {
  const { api, scope, business } = useAuth();
  const calls = useOptionalCalls();
  const bottomInset = useBottomInset();
  const topInset = useTopInset();
  const [c, setC] = useState<ContactProfile | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    if (!scope) return;
    setError(null);
    try { setC(await api.contact(scope, route.params.uid)); }
    catch (e) { setError(e instanceof Error ? e.message : 'Could not load this contact.'); }
  }, [api, scope, route.params.uid]);
  useEffect(() => { void load(); }, [load]);

  const header = (
    <View style={[s.nav, { paddingTop: topInset + space.sm }]}>
      <IconButton icon="chevron-left" size={26} accessibilityLabel="Back" onPress={() => navigation.goBack()} />
    </View>
  );

  if (error) return <View style={s.wrap}>{header}<ErrorState title="Contact didn't load" message={error} onRetry={load} /></View>;
  if (!c) return <View style={s.wrap}>{header}<Loading /></View>;

  const name = c.display_name ?? c.phone;
  return (
    <View style={s.wrap}>
      {header}
      <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.md + bottomInset }]}>
        <View style={s.hero}>
          <Avatar name={c.display_name} size={88} />
          <Text size={24} weight="800" align="center" accessibilityRole="header">{name}</Text>
          {!c.subscribed ? <Pill label="Opted out of messages" tone="danger" icon="slash" /> : null}
        </View>

        <View style={s.actions}>
          <Action icon="message-circle" label="Message" onPress={() => { if (scope) void openConversationWith(api, scope, navigation, { name: c.display_name, phone: c.phone }); }} />
          <Action icon="phone" label="Call" onPress={() => { if (calls && business?.features.calls) void calls.place({ contact_uid: c.uid }, { name: c.display_name, phone: c.phone }); else void Linking.openURL(`tel:${c.phone}`); }} />
          {c.email ? <Action icon="mail" label="Email" onPress={() => { void Linking.openURL(`mailto:${c.email}`); }} /> : null}
        </View>

        <View style={s.section}>
          <SectionHeader title="Contact" />
          <ListGroup>
            <ListRow overline="Mobile" title={c.phone} />
            {c.email ? <ListRow overline="Email" title={c.email} /> : null}
          </ListGroup>
        </View>

        <Scraped custom={c.custom ?? []} />

        {c.fields.length > 0 ? (
          <View style={s.section}>
            <SectionHeader title="Details" />
            <ListGroup>
              {c.fields.map((f) => <ListRow key={f.tag} title={f.label} value={f.value ?? '—'} />)}
            </ListGroup>
          </View>
        ) : null}
      </ScrollView>
    </View>
  );
}

const url = (v: string) => (/^https?:\/\//i.test(v) ? v : `https://${v}`);
const host = (v: string) => v.replace(/^https?:\/\//i, '').replace(/^www\./i, '').replace(/\/.*$/, '');
const KNOWN = ['rating', 'review_count', 'business_type', 'website', 'social_url', 'maps_url', 'address', 'city', 'state', 'country', 'opening_hours', 'has_website', 'source', 'latitude', 'longitude'];

/** Everything we know about a prospect (Google Maps scrape and any other custom fields): links open, address opens in Maps. */
export function Scraped({ custom }: { custom: NonNullable<ContactProfile['custom']> }) {
  if (custom.length === 0) return null;
  const by = (k: string) => custom.find((f) => f.key === k)?.value ?? null;
  const open = (u: string) => { void Linking.openURL(u); };
  const rating = by('rating'); const reviews = by('review_count');
  const website = by('website'); const maps = by('maps_url'); const social = by('social_url'); const hours = by('opening_hours');
  const place = [by('address'), by('city'), by('state'), by('country')].filter(Boolean).join(', ');
  const lat = by('latitude'); const lng = by('longitude');
  const mapTarget = maps ? url(maps.split(/\s+/)[0]!) : lat && lng ? `https://www.google.com/maps/search/?api=1&query=${lat},${lng}` : place ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(place)}` : null;
  const extra = custom.filter((f) => !KNOWN.includes(f.key));
  return (
    <View style={s.section}>
      <SectionHeader title="About this business" />
      <ListGroup>
        {by('business_type') ? <ListRow overline="Type" title={by('business_type')!} /> : null}
        {rating ? <ListRow overline="Google rating" title={`★ ${rating}${reviews ? ` · ${reviews} reviews` : ''}`} /> : reviews ? <ListRow overline="Reviews" title={reviews} /> : null}
        {website ? <ListRow testID="scraped-website" overline="Website" title={host(website)} accent chevron onPress={() => open(url(website))} accessibilityLabel={`Open website ${host(website)}`} /> : by('has_website') === 'No' ? <ListRow overline="Website" title="No website" /> : null}
        {mapTarget ? <ListRow testID="scraped-maps" overline="Google Maps" title="Open in Google Maps" accent chevron onPress={() => open(mapTarget)} accessibilityLabel="Open in Google Maps" /> : null}
        {place ? <ListRow overline="Address" title={place} wrap /> : null}
        {social ? social.split(/[\s,]+/).filter(Boolean).map((u) => <ListRow key={u} overline="Social" title={host(u)} accent chevron onPress={() => open(url(u))} accessibilityLabel={`Open ${host(u)}`} />) : null}
        {hours ? <ListRow overline="Opening hours" title={hours} wrap /> : null}
        {by('source') ? <ListRow overline="Source" title={by('source')!} /> : null}
        {extra.map((f) => <ListRow key={f.key} overline={f.label} title={f.value ?? '—'} wrap />)}
      </ListGroup>
    </View>
  );
}

/** Square-ish action button: icon over a label (Message · Call · Email). */
function Action({ icon, label, onPress }: { icon: IconName; label: string; onPress: () => void }) {
  return (
    <Pressable accessibilityRole="button" accessibilityLabel={label} onPress={onPress}
      style={({ pressed }) => [s.action, pressed && { backgroundColor: colors.neutralTile }]}>
      <Icon name={icon} size={20} color={colors.brandPressed} />
      <Text size={13} weight="700" color={colors.brandPressed}>{label}</Text>
    </Pressable>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  nav: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: space.md, minHeight: 44 },
  content: { paddingHorizontal: space.md, paddingTop: space.sm, gap: 18 },
  hero: { alignItems: 'center', gap: space.sm },
  actions: { flexDirection: 'row', gap: 10 },
  action: { flex: 1, minHeight: 64, borderRadius: radius.button, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center', gap: 4 },
  section: { gap: space.sm },
});
