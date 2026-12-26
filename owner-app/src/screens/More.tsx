import React, { useState } from 'react';
import { api } from '../api';
import { Badge, Button, Card, Chips, Empty, Notice, Row, Screen, T } from '../components/ui';
import { when, words } from '../format';
import { useSession } from '../session';
import { ThemeName, useTheme } from '../theme';
import { useLoad } from '../useLoad';

export function MoreScreen({ navigation }: any) {
  const { name, setTheme } = useTheme();
  const { signOut } = useSession();
  return (
    <Screen>
      <Card title="Appearance">
        <Chips<ThemeName> options={[{ value: 'mocha', label: 'Mocha' }, { value: 'light', label: 'Light' }, { value: 'dark', label: 'Dark' }]} value={name} onChange={setTheme} />
      </Card>
      <Card title="Manage">
        <Row label="Alerts" onPress={() => navigation.navigate('Alerts')} />
        <Row label="Business insights" onPress={() => navigation.navigate('Insights')} />
        <Row label="Announcements" onPress={() => navigation.navigate('Announcements')} />
        <Row label="Audit history" onPress={() => navigation.navigate('Audit')} />
        <Row label="Registered devices" onPress={() => navigation.navigate('Devices')} last />
      </Card>
      <Button title="Sign out of this phone" kind="danger" onPress={signOut} />
      <T v="small">MotionGrove Owner 1.0.0 · private build</T>
    </Screen>
  );
}

export function DevicesScreen() {
  const load = useLoad<any[]>('devices');
  const [error, setError] = useState<string | null>(null);
  const revoke = (uid: string) => api.request(`devices/${uid}`, { method: 'DELETE' }).then(load.reload, (e) => setError(e.message));
  return (
    <Screen load={load}>
      {error ? <Notice tone="bad" text={error} /> : null}
      {(load.data ?? []).map((d) => (
        <Card key={d.uid}>
          <Row label={d.name ?? 'Phone'} sub={`Added ${when(d.enrolled_at, false)} · last used ${when(d.last_seen_at)}${d.revoked_at ? ` · revoked (${words(d.revoked_reason)})` : ` · must re-register by ${when(d.expires_at, false)}`}`}
            right={<Badge text={d.revoked_at ? 'Revoked' : d.current ? 'This phone' : 'Active'} tone={d.revoked_at ? 'neutral' : 'ok'} />} last />
          {!d.revoked_at && !d.current ? <Button title="Revoke" kind="danger" onPress={() => revoke(d.uid)} /> : null}
        </Card>
      ))}
    </Screen>
  );
}

export function AuditScreen() {
  const [page, setPage] = useState(1);
  const load = useLoad<any>(`audit?page=${page}`);
  const show = (v: unknown) => (v === null || v === undefined ? null : JSON.stringify(v));
  return (
    <Screen load={load}>
      {load.data && load.data.items.length === 0 ? <Empty text="Nothing recorded yet." /> : null}
      {(load.data?.items ?? []).map((e: any) => (
        <Card key={e.id}>
          <Row label={e.summary} sub={[when(e.at), e.actor, e.reason].filter(Boolean).join(' · ')} last={!e.before && !e.after} />
          {show(e.before) ? <Row label="Before" sub={show(e.before)} /> : null}
          {show(e.after) ? <Row label="After" sub={show(e.after)} last /> : null}
        </Card>
      ))}
      {page > 1 ? <Button title="Newer" kind="secondary" onPress={() => setPage(page - 1)} /> : null}
      {load.data?.has_more ? <Button title="Older" kind="secondary" onPress={() => setPage(page + 1)} /> : null}
    </Screen>
  );
}
