import React, { useEffect, useRef, useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { ApiError } from '../api/client';
import type { ContactHit, EmailMessage } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Banner, Button, Sheet, TextField, Text, SearchField } from '../components';
import { uuidv4 } from '../conversations/uuid';
import { colors, space } from '../theme';

export type EmailComposeMode = 'reply' | 'forward';

/**
 * Reply to / forward one email through the connected business mailbox. One `send_token` per sheet: a failed or unconfirmed send is retried
 * with the SAME token, so the server answers from its recorded row and a provider is never called twice for one logical email. Forwarding
 * is addressed to a Contact of this business (the sender only ever mails recorded addresses), never a free-typed address.
 */
export function EmailComposeSheet({ mode, message, subject, onClose, onSent }: {
  mode: EmailComposeMode; message: EmailMessage; subject: string; onClose: () => void; onSent: (note: string) => void;
}) {
  const { api, scope } = useAuth();
  const token = useRef(uuidv4()).current;
  const base = subject.replace(/^\s*((re|fwd?):\s*)+/i, '').trim() || '(no subject)';
  const [body, setBody] = useState('');
  const [search, setSearch] = useState('');
  const [hits, setHits] = useState<ContactHit[]>([]);
  const [target, setTarget] = useState<ContactHit | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [retryable, setRetryable] = useState(false);

  useEffect(() => {
    if (mode !== 'forward' || !scope || search.trim().length < 2 || target) { setHits([]); return; }
    let live = true;
    const t = setTimeout(() => { api.searchContacts(scope, search.trim()).then((h) => { if (live) setHits(h.slice(0, 6)); }).catch(() => { if (live) setHits([]); }); }, 250);
    return () => { live = false; clearTimeout(t); };
  }, [api, scope, mode, search, target]);

  const canSend = !busy && (mode === 'reply' ? body.trim() !== '' : target !== null);

  const send = async () => {
    if (!scope || !canSend) return;
    setBusy(true);
    setError(null);
    try {
      const r = mode === 'reply'
        ? await api.emailReply(scope, message.uid, `Re: ${base}`, body.trim(), token)
        : await api.emailForward(scope, message.uid, target!.uid, body.trim(), token);
      onSent(r.status === 'sending' ? 'Already being sent.' : mode === 'reply' ? 'Reply sent.' : 'Forwarded.');
    } catch (e) {
      const err = e instanceof ApiError ? e : null;
      setRetryable(err ? err.retryable || err.status === 0 : true);
      setError(err?.status === 0 ? 'No connection. The email was not confirmed; you can try again safely.' : (err?.message ?? 'The email could not be sent.'));
      setBusy(false);
    }
  };

  return (
    <Sheet title={mode === 'reply' ? 'Reply by email' : 'Forward email'} onClose={onClose}>
      <View style={s.gap}>
        <Text size={13} color={colors.textSecondary}>{mode === 'reply' ? `To ${message.direction === 'outbound' ? (message.to_email ?? '') : (message.from_email ?? '')}` : `Subject: Fwd: ${base}`}</Text>
        {mode === 'forward' ? (
          target ? (
            <Pressable accessibilityRole="button" accessibilityLabel="Change recipient" testID="forward-target" onPress={() => { setTarget(null); setSearch(''); }} style={s.chip}>
              <Text size={14} weight="600">{target.name ?? target.phone}</Text>
              <Text size={12.5} color={colors.textSecondary}>Change</Text>
            </Pressable>
          ) : (
            <>
              <SearchField placeholder="Search a contact to forward to" value={search} onChangeText={setSearch} testID="forward-search" accessibilityLabel="Search contacts" />
              {hits.map((h) => (
                <Pressable key={h.uid} accessibilityRole="button" testID={`forward-hit-${h.uid}`} onPress={() => setTarget(h)} style={s.hit}>
                  <Text size={15} weight="600">{h.name ?? h.phone}</Text>
                </Pressable>
              ))}
            </>
          )
        ) : null}
        <TextField label={mode === 'reply' ? 'Message' : 'Add a note (optional)'} value={body} onChangeText={setBody} multiline testID="email-body" accessibilityLabel="Email message" style={s.body} />
        {mode === 'forward' ? <Text size={12.5} color={colors.textSecondary}>The original message is included. Attachments are not forwarded.</Text> : null}
        {error ? <Banner tone="error" message={error} /> : null}
        <Button title={busy ? 'Sending…' : error && retryable ? 'Try again' : mode === 'reply' ? 'Send reply' : 'Forward'} onPress={() => { void send(); }} disabled={!canSend} testID="email-send" />
      </View>
    </Sheet>
  );
}

const s = StyleSheet.create({
  gap: { gap: space.sm },
  chip: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', padding: 12, borderRadius: 10, backgroundColor: colors.neutralSoft },
  hit: { paddingVertical: 12, paddingHorizontal: 4, borderBottomWidth: 1, borderBottomColor: colors.divider },
  body: { minHeight: 110, textAlignVertical: 'top' },
});
