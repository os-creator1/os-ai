import React, { useEffect, useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { Person, SmsTemplate } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Banner, Icon, ListGroup, ListRow, SearchField, Sheet, Text, type IconName } from '../components';
import { colors, radius, space } from '../theme';

/** Thread actions (design "Thread actions"): mark unread, assign, add note, close / reopen. Every action is a real API call by the caller. */
export function ThreadActionsSheet({ title, assignedTo, closed, onClose, onMarkUnread, onAssign, onAddNote, onToggleClosed }: {
  title: string; assignedTo: Person | null; closed: boolean; onClose: () => void;
  onMarkUnread: () => void; onAssign: () => void; onAddNote: () => void; onToggleClosed: () => void;
}) {
  return (
    <Sheet title={title} onClose={onClose}>
      <ListGroup>
        <ListRow icon={{ name: 'target', bg: colors.brandSoft, fg: colors.brandPressed }} title="Mark as unread" onPress={onMarkUnread} testID="action-unread" />
        <ListRow icon={{ name: 'user', bg: colors.infoSoft, fg: colors.info }} title="Assign to teammate" value={assignedTo?.name ?? 'Unassigned'} chevron onPress={onAssign} testID="action-assign" />
        <ListRow icon={{ name: 'file-text', bg: colors.warningSoft, fg: colors.warning }} title="Add internal note" onPress={onAddNote} testID="action-note" />
      </ListGroup>
      <ListGroup>
        <ListRow icon={{ name: closed ? 'inbox' : 'archive' }} title={closed ? 'Reopen conversation' : 'Close conversation'} onPress={onToggleClosed} testID="action-close" />
      </ListGroup>
    </Sheet>
  );
}

/** Pick a teammate (or nobody) from the people the server says may be assigned in this Business. */
export function AssignSheet({ current, onPick, onClose }: { current: Person | null; onPick: (p: Person | null) => void; onClose: () => void }) {
  const { api, scope } = useAuth();
  const [team, setTeam] = useState<Person[] | null>(null);
  const [error, setError] = useState(false);
  useEffect(() => {
    if (!scope) return;
    api.team(scope).then(setTeam).catch(() => setError(true));
  }, [api, scope]);
  return (
    <Sheet title="Assign to" onClose={onClose}>
      {error ? <Banner tone="error" message="Could not load your team. Try again." /> : null}
      <ListGroup>
        <ListRow title="Unassigned" trailing={!current ? <Icon name="check" size={18} color={colors.brand} /> : null} onPress={() => onPick(null)} testID="assign-none" />
        {(team ?? []).map((p) => (
          <ListRow key={p.uid} title={p.name} trailing={current?.uid === p.uid ? <Icon name="check" size={18} color={colors.brand} /> : null}
            onPress={() => onPick(p)} testID={`assign-${p.uid}`} />
        ))}
      </ListGroup>
    </Sheet>
  );
}

/** Placeholders a template may carry that this app fills in from the conversation. Anything else is left visible for the person to edit. */
export function fillTemplate(body: string, ctx: { name?: string | null }): string {
  const first = (ctx.name ?? '').trim().split(/\s+/)[0] ?? '';
  return body
    .replace(/\{(?:first_name|name)\}/gi, first || '{name}')
    .replace(/\{(?:full_name)\}/gi, (ctx.name ?? '').trim() || '{name}');
}

/** True while the text still contains an unfilled {placeholder}: sending it as-is would text a literal "{date}" to a customer. */
export function hasUnfilledPlaceholder(text: string): boolean {
  return /\{[a-z_ ]+\}/i.test(text);
}

/** Saved SMS templates for this Business (design "Templates sheet"). Choosing one fills the composer; it never sends. */
export function TemplatesSheet({ contactName, onPick, onClose }: { contactName?: string | null; onPick: (text: string) => void; onClose: () => void }) {
  const { api, scope } = useAuth();
  const [all, setAll] = useState<SmsTemplate[] | null>(null);
  const [error, setError] = useState(false);
  const [q, setQ] = useState('');
  useEffect(() => {
    if (!scope) return;
    api.templates(scope).then(setAll).catch(() => setError(true));
  }, [api, scope]);
  const shown = useMemo(() => {
    const needle = q.trim().toLowerCase();
    return (all ?? []).filter((t) => !needle || t.name.toLowerCase().includes(needle) || t.body.toLowerCase().includes(needle));
  }, [all, q]);
  return (
    <Sheet title="Templates" onClose={onClose} scrollable>
      <SearchField value={q} onChangeText={setQ} placeholder="Search templates" />
      {error ? <Banner tone="error" message="Could not load templates." /> : null}
      <ScrollView style={s.scroll} keyboardShouldPersistTaps="handled">
        {all !== null && shown.length === 0 && !error ? (
          <Text color={colors.textSecondary} align="center" style={s.empty}>{all.length === 0 ? 'No saved templates yet. Create them in MotionGrove on the web.' : 'No templates match.'}</Text>
        ) : null}
        <ListGroup>
          {shown.map((t) => (
            <Pressable key={t.uid} accessibilityRole="button" accessibilityLabel={`Use template ${t.name}`} testID={`template-${t.uid}`}
              onPress={() => onPick(fillTemplate(t.body, { name: contactName }))} style={s.tpl}>
              <Text size={15.5} weight="700">{t.name}</Text>
              <Text size={13.5} color={colors.textSecondary} numberOfLines={2}>{t.body}</Text>
            </Pressable>
          ))}
        </ListGroup>
      </ScrollView>
    </Sheet>
  );
}

export type AttachChoice = 'library' | 'camera' | 'file' | 'templates';

/** "Add to message" (design "Attachments + photo messages"): photo library, camera, templates. Arbitrary files are not MMS-capable
 * through the messaging transport (images and short videos only), so that row says so instead of pretending. */
export function AttachSheet({ onChoose, onClose, note, error }: { onChoose: (c: AttachChoice) => void; onClose: () => void; note?: string; error?: string | null }) {
  const [fileNote, setFileNote] = React.useState(false);
  const row = (icon: IconName, bg: string, fg: string, title: string, choice: AttachChoice) => (
    <ListRow icon={{ name: icon, bg, fg }} title={title} chevron onPress={() => (choice === 'file' ? setFileNote(true) : onChoose(choice))} testID={`attach-${choice}`} />
  );
  return (
    <Sheet title="Add to message" onClose={onClose}>
      <ListGroup>
        {row('image', colors.infoSoft, colors.info, 'Photo library', 'library')}
        {row('camera', colors.successSoft, colors.success, 'Take a photo', 'camera')}
        {row('file', colors.neutralSoft, colors.neutral, 'File', 'file')}
        {row('message-square', colors.brandSoft, colors.brandPressed, 'Templates', 'templates')}
      </ListGroup>
      {fileNote ? <Text size={13} color={colors.danger} testID="attach-unsupported">Text messages can carry photos and short videos only. Documents can't be sent as a text message.</Text> : null}
      {error ? <Text size={13} color={colors.danger} testID="attach-error" accessibilityRole="alert">{error}</Text> : null}
      {note ? <Text size={12.5} color={colors.textSecondary}>{note}</Text> : null}
    </Sheet>
  );
}

const s = StyleSheet.create({
  scroll: { maxHeight: 420 },
  empty: { paddingVertical: space.lg },
  tpl: { padding: 14, gap: 3, backgroundColor: colors.surface, borderRadius: radius.sm },
});
