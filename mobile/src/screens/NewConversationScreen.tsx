import React, { useCallback, useEffect, useRef, useState } from 'react';
import { FlatList, KeyboardAvoidingView, Pressable, StyleSheet, TextInput, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { ContactHit, SenderNumber } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Avatar, Banner, Chip, Icon, NavBar, Text } from '../components';
import { uuidv4 } from '../conversations/uuid';
import { formatPhone, toE164 } from '../calling/phone';
import type { RootStack } from '../navigation/types';
import { colors, fontFamilyFor, space } from '../theme';
import { useBottomInset } from './ui';

type Props = NativeStackScreenProps<RootStack, 'NewConversation'>;

/** SMS only here: starting an email needs the mailbox composer (see Email thread → Reply). */
export function NewConversationScreen({ navigation, route }: Props) {
  const { api, scope } = useAuth();
  const bottom = useBottomInset();
  const [to, setTo] = useState(route.params?.phone ?? '');
  const [picked, setPicked] = useState<ContactHit | null>(null);
  const [hits, setHits] = useState<ContactHit[] | null>(null);
  const [senders, setSenders] = useState<SenderNumber[] | null>(null);
  // A failed lookup is NOT "texting isn't set up": only an answered, empty list is that.
  const [sendersFailed, setSendersFailed] = useState(false);
  const [from, setFrom] = useState<string | null>(null);
  const [fromOpen, setFromOpen] = useState(false);
  const [body, setBody] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // One logical message = one key, kept across taps so a double tap or a retry after a timeout can never text twice.
  const key = useRef(uuidv4());
  const seq = useRef(0);

  const loadSenders = useCallback(() => {
    if (!scope) return;
    setSendersFailed(false);
    api.senders(scope).then((list) => {
      setSenders(list);
      // Keep a sender the person already chose if it is still offered; otherwise the primary one.
      setFrom((cur) => (cur && list.some((x) => x.number === cur) ? cur : (list.find((x) => x.primary) ?? list[0])?.number ?? null));
    }).catch(() => { setSenders(null); setSendersFailed(true); });
  }, [api, scope]);

  useEffect(() => { loadSenders(); }, [loadSenders]);

  useEffect(() => {
    if (!scope || picked) return;
    const mine = ++seq.current;
    const t = setTimeout(() => {
      api.searchContacts(scope, to.trim()).then((r) => { if (mine === seq.current) setHits(r); }).catch(() => { if (mine === seq.current) setHits([]); });
    }, 200);
    return () => clearTimeout(t);
  }, [api, scope, to, picked]);

  const digits = to.replace(/[^\d]/g, '');
  const typedNumber = !picked && digits.length >= 7;
  const canSend = !sending && body.trim() !== '' && (picked !== null || typedNumber) && from !== null;
  const notReady = senders !== null && senders.length === 0;

  const send = async () => {
    if (!canSend || !scope) return;
    setSending(true);
    setError(null);
    try {
      const r = await api.startConversation(scope, picked ? { contact_uid: picked.uid, from: from!, body: body.trim() } : { phone: toE164(to), from: from!, body: body.trim() }, key.current);
      navigation.replace('ConversationDetail', { uid: r.conversation_uid, title: picked?.name ?? picked?.phone ?? to.trim() });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not send.');
      setSending(false);
    }
  };

  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding">
      <NavBar title="New message" left="close" white onLeft={() => navigation.goBack()} />
      <View style={s.toBox}>
        <Text size={15} color={colors.textSecondary}>To:</Text>
        {picked ? (
          <Pressable accessibilityRole="button" accessibilityLabel={`Recipient ${picked.name ?? picked.phone}. Remove`} onPress={() => { setPicked(null); setTo(''); }} style={s.token}>
            <Text size={15} weight="600">{picked.name ?? picked.phone}</Text><Icon name="x" size={14} color={colors.textSecondary} />
          </Pressable>
        ) : (
          <TextInput testID="to-field" accessibilityLabel="To" style={[s.toInput, fontFamilyFor('400')]} value={to} onChangeText={setTo} autoFocus
            placeholder="Name or number" placeholderTextColor={colors.placeholder} keyboardType="default" autoCorrect={false} />
        )}
      </View>
      <View style={s.chips}>
        <Chip label="SMS" selected icon="message-circle" />
        <Chip label={from ? `From ${senders?.find((x) => x.number === from)?.label ?? from}` : 'From —'} icon="chevron-down" onPress={() => senders && senders.length > 1 && setFromOpen((o) => !o)} />
      </View>
      {fromOpen && senders ? (
        <View style={s.fromList}>
          {senders.map((x) => (
            <Pressable key={x.number} accessibilityRole="button" onPress={() => { setFrom(x.number); setFromOpen(false); }} style={s.fromRow}>
              <Text size={15} weight={x.number === from ? '700' : '400'}>{x.label}</Text>
            </Pressable>
          ))}
        </View>
      ) : null}
      {sendersFailed ? <View style={s.pad}><Banner tone="error" message="Couldn't load your sending numbers. Check your connection." onRetry={loadSenders} testID="senders-error" /></View> : null}
      {notReady ? <View style={s.pad}><Banner tone="warning" message="Texting isn't set up for this business yet, so new messages can't be sent from the app." /></View> : null}
      {error ? <View style={s.pad}><Banner tone="error" message={error} testID="new-error" /></View> : null}
      {!picked ? (
        <FlatList
          style={s.flex}
          keyboardShouldPersistTaps="handled"
          data={hits ?? []}
          keyExtractor={(h) => h.uid}
          ListHeaderComponent={<Text size={13} weight="600" color={colors.textSecondary} style={s.sec}>CONTACTS</Text>}
          renderItem={({ item }) => (
            <Pressable accessibilityRole="button" accessibilityLabel={`${item.name ?? item.phone}, ${item.phone}`} testID={`hit-${item.uid}`} style={s.hit}
              onPress={() => { setPicked(item); setHits(null); }}>
              <Avatar name={item.name} />
              <View style={s.flex}><Text size={16} weight="600" numberOfLines={1}>{item.name ?? item.phone}</Text>{item.name ? <Text size={13.5} color={colors.textSecondary}>{item.phone}</Text> : null}</View>
            </Pressable>
          )}
          ListFooterComponent={typedNumber ? (
            <View>
              <View style={s.hit} testID="text-new-number">
                <View style={s.plus}><Icon name="message-circle" size={18} color={colors.brandPressed} /></View>
                <Text size={16} weight="700" color={colors.brandPressed}>Message {formatPhone(toE164(to))}</Text>
              </View>
              <Pressable accessibilityRole="button" testID="add-new-number" style={s.hit} onPress={() => navigation.navigate('AddContact', { phone: to.trim() })}>
                <View style={s.plus}><Icon name="plus" size={18} color={colors.brandPressed} /></View>
                <Text size={16} weight="700" color={colors.brandPressed}>Create new contact</Text>
              </Pressable>
            </View>
          ) : undefined}
        />
      ) : <View style={s.flex} />}
      <View style={[s.composer, { paddingBottom: space.sm + bottom }]}>
        <TextInput style={[s.input, fontFamilyFor('400')]} accessibilityLabel="Message" placeholder="Message" placeholderTextColor={colors.textSecondary}
          value={body} onChangeText={setBody} multiline maxLength={1600} />
        <Pressable accessibilityRole="button" accessibilityLabel="Send" accessibilityState={{ disabled: !canSend }} disabled={!canSend} onPress={() => { void send(); }}
          style={[s.send, !canSend && { opacity: 0.45 }]}><Icon name="send" size={19} color={colors.onBrand} /></Pressable>
      </View>
    </KeyboardAvoidingView>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.surface },
  flex: { flex: 1, minWidth: 0 },
  pad: { paddingHorizontal: space.md, paddingBottom: space.sm },
  toBox: { flexDirection: 'row', alignItems: 'center', gap: 8, margin: space.md, minHeight: 48, paddingHorizontal: 14, borderRadius: 12, borderWidth: 1.5, borderColor: colors.brand, backgroundColor: colors.surface },
  toInput: { flex: 1, fontSize: 16, color: colors.textPrimary, paddingVertical: 10 },
  token: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: colors.brandSoft, borderRadius: 14, paddingHorizontal: 10, minHeight: 32 },
  chips: { flexDirection: 'row', gap: space.sm, paddingHorizontal: space.md, paddingBottom: space.sm },
  fromList: { marginHorizontal: space.md, marginBottom: space.sm, borderWidth: 1, borderColor: colors.border, borderRadius: 12 },
  fromRow: { minHeight: 44, justifyContent: 'center', paddingHorizontal: 14 },
  sec: { paddingHorizontal: space.md, paddingVertical: space.sm, letterSpacing: 0.8 },
  hit: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 60, paddingHorizontal: space.md },
  plus: { width: 40, height: 40, borderRadius: 20, backgroundColor: colors.brandSoft, alignItems: 'center', justifyContent: 'center' },
  composer: { flexDirection: 'row', alignItems: 'flex-end', gap: 6, paddingTop: space.sm, paddingHorizontal: 10, backgroundColor: colors.surface, borderTopWidth: 1, borderTopColor: colors.border },
  input: { flex: 1, minHeight: 44, maxHeight: 120, borderRadius: 22, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.composerFill, paddingHorizontal: 16, paddingTop: 10, fontSize: 16, color: colors.textPrimary },
  send: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.brand, alignItems: 'center', justifyContent: 'center' },
});
