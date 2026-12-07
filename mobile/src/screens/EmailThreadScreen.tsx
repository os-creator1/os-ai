import React, { useEffect, useState } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { EmailThread } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { EmailComposeSheet, type EmailComposeMode } from '../email/EmailComposeSheet';
import { Avatar, Button, ErrorState, NavBar, Pill, Text } from '../components';
import { clockTime, dayLabel } from '../format/time';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { Loading, useBottomInset } from './ui';

/** One email thread (design "Email message"), oldest first. Opening reads it. Reply / Forward send through the business mailbox. */
export function EmailThreadScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'EmailThread'>) {
  const { api, scope } = useAuth();
  const bottom = useBottomInset();
  const [thread, setThread] = useState<EmailThread | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [compose, setCompose] = useState<EmailComposeMode | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = () => {
    if (!scope) return;
    setError(null);
    api.emailThread(scope, route.params.key).then(setThread).catch((e) => setError(e instanceof Error ? e.message : 'Could not load this email.'));
  };
  useEffect(load, [api, scope, route.params.key]); // eslint-disable-line react-hooks/exhaustive-deps

  const act = async (action: 'unread' | 'archive') => {
    if (!scope || busy) return;
    setBusy(true);
    try { await api.emailThreadAction(scope, route.params.key, action); navigation.goBack(); } catch (e) { setError(e instanceof Error ? e.message : 'That did not work.'); setBusy(false); }
  };

  return (
    <View style={s.wrap} testID="email-thread">
      <NavBar title={thread?.messages.at(-1)?.from_name ?? 'Email'} sub="Email" onLeft={() => navigation.goBack()} white />
      {error && !thread ? <ErrorState title="Email didn't load" message={error} retryLabel="Retry" onRetry={load} /> : !thread ? <Loading /> : (
        <>
          <ScrollView contentContainerStyle={s.content}>
            <Text size={22} weight="800" accessibilityRole="header">{thread.subject}</Text>
            {thread.messages.map((m) => (
              <View key={m.uid} style={s.msg} testID={`email-msg-${m.uid}`}>
                <View style={s.head}>
                  <Avatar name={m.from_name ?? m.from_email} />
                  <View style={s.flex}>
                    <Text size={15} weight="700" numberOfLines={1}>{m.direction === 'outbound' ? 'You' : (m.from_name ?? m.from_email ?? '')}</Text>
                    <Text size={13} color={colors.textSecondary} numberOfLines={1}>{m.direction === 'outbound' ? `to ${m.to_email ?? ''}` : 'to you'} · {dayLabel(m.at)} {clockTime(m.at)}</Text>
                  </View>
                  <Pill label="Email" tone="info" />
                </View>
                <Text size={16} style={s.body}>{m.body}</Text>
                {m.status === 'failed' ? <Text size={12.5} weight="600" color={colors.danger}>This email was not delivered.</Text> : null}
              </View>
            ))}
            {error ? <Text size={13} color={colors.danger} accessibilityRole="alert">{error}</Text> : null}
            {notice ? <Text size={13} color={colors.success} accessibilityRole="alert" testID="email-notice">{notice}</Text> : null}
          </ScrollView>
          <View style={[s.actions, { paddingBottom: space.sm + bottom }]}>
            <Button title="Reply" onPress={() => setCompose('reply')} disabled={busy} testID="email-reply" />
            <Button title="Forward" variant="secondary" onPress={() => setCompose('forward')} disabled={busy} testID="email-forward" />
            <Button title="Unread" variant="secondary" onPress={() => { void act('unread'); }} disabled={busy} />
            <Button title="Archive" variant="secondary" onPress={() => { void act('archive'); }} disabled={busy} />
          </View>
          {compose ? (
            <EmailComposeSheet mode={compose} message={thread.messages.filter((m) => m.direction === 'inbound').at(-1) ?? thread.messages.at(-1)!} subject={thread.subject}
              onClose={() => setCompose(null)} onSent={(n) => { setCompose(null); setNotice(n); load(); }} />
          ) : null}
        </>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.surface },
  content: { padding: space.md, gap: space.md },
  msg: { gap: space.sm, paddingBottom: space.md, borderBottomWidth: 1, borderBottomColor: colors.divider },
  head: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  flex: { flex: 1, minWidth: 0 },
  body: { lineHeight: 23 },
  actions: { flexDirection: 'row', gap: space.sm, paddingHorizontal: space.md, paddingTop: space.sm, borderTopWidth: 1, borderTopColor: colors.border, backgroundColor: colors.surface },
});
