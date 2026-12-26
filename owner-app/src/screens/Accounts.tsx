import React, { useEffect, useState } from 'react';
import { View } from 'react-native';
import { query } from '../api';
import { Badge, Button, Card, Chips, Empty, Field, Row, Screen, Tone } from '../components/ui';
import { timezone, when } from '../format';
import { useLoad } from '../useLoad';

const FILTERS = [
  { value: 'all', label: 'All', days: undefined },
  { value: 'paying', label: 'Paying', days: undefined },
  { value: 'tomorrow', label: 'Expiring tomorrow', filter: 'trial_expiring', days: 1 },
  { value: 'trials', label: 'Trials', days: undefined },
  { value: 'inactive', label: 'Quiet 14+ days', days: 14 },
  { value: 'locked', label: 'Locked', days: undefined },
  { value: 'suspended', label: 'Suspended', days: undefined },
  { value: 'complimentary', label: 'Complimentary', days: undefined },
  { value: 'agencies', label: 'Agencies', days: undefined },
  { value: 'no_plan', label: 'No plan', days: undefined },
] as { value: string; label: string; filter?: string; days?: number }[];

type Access = { state: string; grace?: boolean; trial_ends_at?: string | null; complimentary?: boolean };

/** Words and colour for the server's access decision (usable, locked, locked_suspended, locked_inactive). */
export function accessBadge({ state, grace, trial_ends_at, complimentary }: Access): { text: string; tone: Tone } {
  if (state === 'no_plan') return { text: 'No plan', tone: 'warn' };
  if (state === 'locked_suspended') return { text: 'Suspended', tone: 'bad' };
  if (state === 'locked_inactive') return { text: 'Inactive', tone: 'bad' };
  if (state !== 'usable') return { text: 'Locked', tone: 'bad' };
  if (grace) return { text: 'Grace', tone: 'warn' };
  if (trial_ends_at && new Date(trial_ends_at).getTime() > Date.now()) return { text: 'Trial', tone: 'ok' };
  return { text: complimentary ? 'Complimentary' : 'Active', tone: 'ok' };
}

export function AccountsScreen({ navigation, route }: any) {
  const [term, setTerm] = useState('');
  const [q, setQ] = useState('');
  const [chip, setChip] = useState('all');
  const [page, setPage] = useState(1);

  // Arriving from the Overview with a filter.
  useEffect(() => {
    if (!route?.params?.filter) return;
    const { filter, days } = route.params;
    setChip(filter === 'trial_expiring' ? (days === 1 ? 'tomorrow' : 'week') : filter);
    setPage(1);
  }, [route?.params?.stamp]);

  useEffect(() => {
    const timer = setTimeout(() => { setQ(term.trim()); setPage(1); }, 350);
    return () => clearTimeout(timer);
  }, [term]);

  const options = chip === 'week' ? [...FILTERS, { value: 'week', label: 'Expiring in 7 days', filter: 'trial_expiring', days: 7 }] : FILTERS;
  const active = options.find((f) => f.value === chip) ?? FILTERS[0];
  const load = useLoad<any>(`accounts${query({ q, filter: active.filter ?? active.value, days: active.days, timezone: timezone(), page })}`);

  return (
    <Screen load={load}>
      <Field label="Search businesses, people or agencies" value={term} onChangeText={setTerm} autoCapitalize="none" />
      <Chips options={options} value={chip} onChange={(v) => { setChip(v); setPage(1); }} />
      {load.data ? (
        <>
          {load.data.items.length === 0 ? <Empty text="No accounts match." /> : (
            <Card title={`${load.data.total} account${load.data.total === 1 ? '' : 's'}`}>
              {load.data.items.map((a: any, i: number) => (
                <Row key={a.uid} label={a.name} last={i === load.data.items.length - 1}
                  sub={[a.owner.email, a.plan ?? 'No plan', a.trial_ends_at ? `Trial ends ${when(a.trial_ends_at, false)}` : null, `Last active ${when(a.last_active_at, false)}`].filter(Boolean).join(' · ')}
                  right={<Badge {...accessBadge({ ...a, state: a.access })} />}
                  onPress={() => navigation.navigate('Account', { uid: a.uid, name: a.name })} />
              ))}
            </Card>
          )}
          <View style={{ flexDirection: 'row', gap: 8, justifyContent: 'center' }}>
            {page > 1 ? <Button title="Previous" kind="secondary" onPress={() => setPage(page - 1)} /> : null}
            {load.data.has_more ? <Button title="Next" kind="secondary" onPress={() => setPage(page + 1)} /> : null}
          </View>
        </>
      ) : null}
    </Screen>
  );
}
