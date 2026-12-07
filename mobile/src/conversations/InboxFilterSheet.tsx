import React, { useEffect, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import type { InboxFilter, LocationOption } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Button, Chip, Icon, ListGroup, ListRow, Sheet, Text } from '../components';
import { colors, space } from '../theme';

export type InboxChannel = 'sms' | 'email';
export type InboxView = { filter: InboxFilter; channel: InboxChannel; location: string | null };
export const DEFAULT_VIEW: InboxView = { filter: 'all', channel: 'sms', location: null };

/** Design "Inbox filters": Show · Channel · Location, with a live result count and Reset. Nothing applies until "Show N results". */
export function InboxFilterSheet({ view, onApply, onClose }: { view: InboxView; onApply: (v: InboxView) => void; onClose: () => void }) {
  const { api, scope } = useAuth();
  const [draft, setDraft] = useState(view);
  const [locations, setLocations] = useState<LocationOption[]>([]);
  const [count, setCount] = useState<number | null>(null);

  useEffect(() => { if (scope) api.locations(scope).then(setLocations).catch(() => setLocations([])); }, [api, scope]);

  // The button's number is the real server count for the draft, not a guess.
  useEffect(() => {
    if (!scope) return;
    let live = true;
    setCount(null);
    const run = draft.channel === 'email'
      ? api.emailThreads(scope, { filter: draft.filter === 'unread' ? 'unread' : 'all' })
      : api.conversations(scope, { filter: draft.filter, location: draft.location ?? undefined });
    run.then((r) => { if (live) setCount(r.meta.total ?? r.data.length); }).catch(() => { if (live) setCount(null); });
    return () => { live = false; };
  }, [api, scope, draft]);

  const show: { v: InboxFilter; label: string }[] = [
    { v: 'all', label: 'All open' }, { v: 'unread', label: 'Unread' },
    ...(draft.channel === 'sms' ? [{ v: 'assigned' as const, label: 'Assigned to me' }, { v: 'closed' as const, label: 'Closed' }] : []),
  ];
  const label = count === null ? 'Show results' : `Show ${count} result${count === 1 ? '' : 's'}`;
  return (
    <Sheet title="Filter conversations" onClose={onClose} scrollable>
      <Text size={13} weight="600" color={colors.textSecondary} style={s.sec}>SHOW</Text>
      <View style={s.wrap}>
        {show.map((o) => <Chip key={o.v} label={o.label} selected={draft.filter === o.v} onPress={() => setDraft({ ...draft, filter: o.v })} />)}
      </View>
      <Text size={13} weight="600" color={colors.textSecondary} style={s.sec}>CHANNEL</Text>
      <View style={s.wrap}>
        <Chip label="SMS" icon="message-circle" selected={draft.channel === 'sms'} onPress={() => setDraft({ ...draft, channel: 'sms' })} />
        <Chip label="Email" icon="mail" selected={draft.channel === 'email'} onPress={() => setDraft({ ...draft, channel: 'email', filter: draft.filter === 'unread' ? 'unread' : 'all', location: null })} />
      </View>
      {locations.length > 1 && draft.channel === 'sms' ? (
        <>
          <Text size={13} weight="600" color={colors.textSecondary} style={s.sec}>LOCATION</Text>
          <ListGroup>
            <ListRow title="All locations" trailing={draft.location === null ? <Icon name="check" size={18} color={colors.brand} /> : null} onPress={() => setDraft({ ...draft, location: null })} />
            {locations.map((l) => (
              <ListRow key={l.uid} title={l.name} trailing={draft.location === l.uid ? <Icon name="check" size={18} color={colors.brand} /> : null} onPress={() => setDraft({ ...draft, location: l.uid })} />
            ))}
          </ListGroup>
        </>
      ) : null}
      <View style={s.actions}>
        <Button title="Reset" variant="secondary" onPress={() => setDraft(DEFAULT_VIEW)} />
        <View style={s.grow}><Button title={label} fullWidth onPress={() => onApply(draft)} /></View>
      </View>
    </Sheet>
  );
}

const s = StyleSheet.create({
  sec: { letterSpacing: 0.8, marginTop: space.xs },
  wrap: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
  actions: { flexDirection: 'row', gap: space.sm, marginTop: space.sm },
  grow: { flex: 1 },
});
