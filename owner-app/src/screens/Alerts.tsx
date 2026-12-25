import React, { useEffect, useState } from 'react';
import { Platform, Switch, View } from 'react-native';
import { api } from '../api';
import { Button, Card, Empty, Field, Notice, Row, Screen, T } from '../components/ui';
import { timezone, when } from '../format';
import { disableAlerts, enableAlerts } from '../push';
import { useTheme } from '../theme';
import { useLoad } from '../useLoad';

export function AlertsScreen({ navigation }: any) {
  const [page, setPage] = useState(1);
  const load = useLoad<any>(`notifications?page=${page}`);
  const unread = load.data?.unread ?? 0;

  // Seen once shown. The list keeps its "new" marks until it is next opened.
  useEffect(() => {
    if (unread > 0) api.request('notifications/read', { method: 'POST' }).catch(() => {});
  }, [unread > 0]);

  return (
    <Screen load={load}>
      <Card>
        <Row label="Alert settings" sub="What to be told about, quiet hours and limits" onPress={() => navigation.navigate('AlertSettings')} last />
      </Card>
      {load.data && load.data.items.length === 0 ? <Empty text="Nothing has needed your attention." /> : null}
      {(load.data?.items ?? []).map((n: any) => (
        <Card key={n.uid}>
          <Row label={n.title} sub={[n.read ? null : 'New', when(n.at), n.detail].filter(Boolean).join(' · ')} last
            onPress={n.account_uid ? () => navigation.navigate('Account', { uid: n.account_uid }) : undefined} />
        </Card>
      ))}
      {page > 1 ? <Button title="Newer" kind="secondary" onPress={() => setPage(page - 1)} /> : null}
      {load.data?.has_more ? <Button title="Older" kind="secondary" onPress={() => setPage(page + 1)} /> : null}
    </Screen>
  );
}

export function AlertSettingsScreen() {
  const load = useLoad<any>('notification-settings');
  return <Screen load={load}>{(s: any) => <Settings s={s} reload={load.reload} />}</Screen>;
}

function Settings({ s, reload }: { s: any; reload: () => void }) {
  const { t } = useTheme();
  const [form, setForm] = useState({ quiet_start: s.quiet_start ?? '', quiet_end: s.quiet_end ?? '', trial_days: String(s.trial_days), ssl_days: String(s.ssl_days), spend_floor_usd: String(s.spend_floor_usd) });
  const [message, setMessage] = useState<{ text: string; bad?: boolean } | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof form) => (v: string) => setForm((f) => ({ ...f, [k]: v }));

  async function run(work: () => Promise<unknown>, done: string) {
    setBusy(true);
    setMessage(null);
    try {
      const problem = await work();
      setMessage(typeof problem === 'string' ? { text: problem, bad: true } : { text: done });
      reload();
    } catch (e: any) {
      setMessage({ text: e.message, bad: true });
    } finally {
      setBusy(false);
    }
  }

  const save = (body: Record<string, unknown>) => api.request('notification-settings', { method: 'PUT', body }).then(() => undefined);

  return (
    <>
      {message ? <Notice tone={message.bad ? 'bad' : 'ok'} text={message.text} /> : null}
      {!s.push.server ? <Notice text="Phone alerts are switched off on the server. Alerts are still recorded in the app." /> : null}
      <Card title="This phone">
        <Row label="Phone alerts" sub={s.push.this_phone ? 'On for this phone. A lock screen shows no names or amounts.' : 'Off for this phone'} last />
        {s.push.this_phone
          ? <Button title="Turn off on this phone" kind="secondary" busy={busy} onPress={() => run(disableAlerts, 'Turned off.')} />
          : <Button title="Turn on phone alerts" busy={busy} onPress={() => run(enableAlerts, 'Alerts are on.')} />}
      </Card>
      <Card title="Tell me about">
        {Object.entries<string>(s.labels).map(([key, label], i, all) => (
          <Row key={key} label={label} last={i === all.length - 1}
            sub={(key === 'website_down' && !s.checks.website_downtime) || (key === 'ssl_expiry' && !s.checks.ssl_expiry) ? 'The server check for this is off' : null}
            right={<Switch accessibilityLabel={label} value={!!s.types[key]} trackColor={{ true: t.brand, false: t.fill }} thumbColor={t.ink}
              {...(Platform.OS === 'web' ? { activeThumbColor: t.ink } : {})}
              onValueChange={(on) => run(() => save({ types: { [key]: on } }), on ? `${label}: on` : `${label}: off`)} />} />
        ))}
      </Card>
      <Card title="Quiet hours and limits">
        <View style={{ gap: 10, paddingVertical: 10 }}>
          <Field label="Quiet from (HH:MM, empty for none)" value={form.quiet_start} onChangeText={set('quiet_start')} keyboardType="numbers-and-punctuation" />
          <Field label="Quiet until (HH:MM)" value={form.quiet_end} onChangeText={set('quiet_end')} keyboardType="numbers-and-punctuation" />
          <Field label="Warn this many days before a trial ends" value={form.trial_days} onChangeText={set('trial_days')} keyboardType="number-pad" />
          <Field label="Warn this many days before a certificate expires" value={form.ssl_days} onChangeText={set('ssl_days')} keyboardType="number-pad" />
          <Field label="Ignore AI spending below (US$ a day)" value={form.spend_floor_usd} onChangeText={set('spend_floor_usd')} keyboardType="decimal-pad" />
          <T v="small">Times are in {timezone()}. Alerts held during quiet hours are sent together afterwards.</T>
          <Button title="Save" busy={busy} onPress={() => run(() => save({
            quiet_start: form.quiet_start.trim() || null, quiet_end: form.quiet_end.trim() || null, timezone: timezone(),
            trial_days: Number(form.trial_days), ssl_days: Number(form.ssl_days), spend_floor_usd: Number(form.spend_floor_usd),
          }), 'Saved.')} />
        </View>
      </Card>
    </>
  );
}
