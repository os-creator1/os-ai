import React, { useState } from 'react';
import { Pressable, View } from 'react-native';
import { query } from '../api';
import { BarChart, Card, Chips, Field, Row, Screen, T } from '../components/ui';
import { delta, formatValue, Metric, micro, money, timezone, words } from '../format';
import { useTheme } from '../theme';
import { useLoad } from '../useLoad';

const RANGES = [
  { value: 'today', label: 'Today' }, { value: 'week', label: 'Week' }, { value: 'month', label: 'Month' },
  { value: '30d', label: '30 days' }, { value: '90d', label: '90 days' }, { value: 'year', label: 'Year' }, { value: 'custom', label: 'Custom' },
] as const;

/** Metrics that open the matching account list; the rest open their own detail. */
const ACCOUNT_LINKS: Record<string, { filter: string; days?: number }> = {
  trial_accounts: { filter: 'trials' },
  expiring_trials: { filter: 'trial_expiring', days: 7 },
  agency_accounts: { filter: 'agencies' },
};

const LABELS: Record<string, string> = {
  mrr: 'MRR', arr: 'ARR', past_due_mrr: 'MRR past due', active_subscriptions: 'Paying subscriptions',
  today: 'Today', week: 'This week', month: 'This month', range: 'Selected period',
  trial_accounts: 'Trial accounts', expiring_trials: 'Trials expiring', new_registrations: 'New registrations', conversion_rate: 'Trial conversion',
  cancellations: 'Cancellations', failed_payments: 'Failed payments', churn_rate: 'Churn', active_businesses: 'Active businesses',
  active_users: 'Active users', agency_accounts: 'Agency accounts', ai_cost: 'AI cost', ai_requests: 'AI requests', sms_cost: 'SMS cost',
  call_count: 'Calls', call_minutes: 'Call minutes', call_cost: 'Voice cost', other_provider_cost: 'Other provider cost',
  number_rental_monthly: 'Number rental (monthly)', gross_margin: 'Estimated gross contribution',
};

export function OverviewScreen({ navigation }: any) {
  const [range, setRange] = useState<string>('30d');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const customReady = /^\d{4}-\d\d-\d\d$/.test(from) && /^\d{4}-\d\d-\d\d$/.test(to) && from <= to;
  const effective = range === 'custom' && !customReady ? '30d' : range;
  const load = useLoad<any>(`overview${query({ range: effective, timezone: timezone(), from: effective === 'custom' ? from : null, to: effective === 'custom' ? to : null })}`);

  function open(key: string, metric: Metric, data: any) {
    const link = ACCOUNT_LINKS[key];
    if (link) return navigation.navigate('Tabs', { screen: 'Accounts', params: { ...link, stamp: Date.now() } });
    const series =
      key === 'new_registrations' ? { title: 'Registrations per day', points: data.series.registrations, kind: 'count' } :
      key === 'ai_cost' ? { title: 'AI cost per day', points: data.series.ai_cost_microusd, kind: 'microusd' } : null;
    navigation.navigate('Metric', { label: LABELS[key] ?? words(key), metric, series });
  }

  return (
    <Screen load={load}>
      <Chips options={[...RANGES]} value={range as any} onChange={setRange} />
      {range === 'custom' ? (
        <View style={{ flexDirection: 'row', gap: 8 }}>
          <View style={{ flex: 1 }}><Field label="From (YYYY-MM-DD)" value={from} onChangeText={setFrom} /></View>
          <View style={{ flex: 1 }}><Field label="To (YYYY-MM-DD)" value={to} onChangeText={setTo} /></View>
        </View>
      ) : null}
      <Card>
        <Row label="Business insights" sub="Who needs attention, onboarding and adoption" onPress={() => navigation.navigate('Insights')} last />
      </Card>
      {load.data ? <Body data={load.data} open={open} /> : null}
    </Screen>
  );
}

function Body({ data, open }: { data: any; open: (key: string, m: Metric, data: any) => void }) {
  const revenue = Object.entries(data.series.revenue as Record<string, any[]>);
  const tiles = (group: Record<string, Metric>, keys: string[]) => (
    <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 10 }}>
      {keys.map((k) => <Tile key={k} label={LABELS[k]} metric={group[k]} onPress={() => open(k, group[k], data)} />)}
    </View>
  );
  return (
    <>
      {tiles(data.recurring, ['mrr', 'arr', 'active_subscriptions', 'past_due_mrr'])}
      <Card title="Revenue collected">
        {(['today', 'week', 'month', 'range'] as const).map((k, i) => (
          <Row key={k} label={LABELS[k]} value={formatValue(data.revenue[k].value, 'money')} sub={data.revenue[k].note ?? delta(data.revenue[k])} last={i === 3} />
        ))}
      </Card>
      {revenue.map(([currency, points]) => (
        <Card key={currency} title={`Revenue per day (${currency})`}>
          <BarChart points={points} format={(v) => money(v, currency)} />
        </Card>
      ))}
      <T v="small">ACCOUNTS</T>
      {tiles(data.accounts, ['trial_accounts', 'expiring_trials', 'new_registrations', 'conversion_rate', 'cancellations', 'failed_payments', 'churn_rate', 'active_businesses', 'active_users', 'agency_accounts'])}
      <T v="small">USAGE AND PROFITABILITY</T>
      {tiles(data.usage, ['ai_cost', 'sms_cost', 'call_cost', 'other_provider_cost', 'number_rental_monthly', 'ai_requests', 'call_count', 'call_minutes'])}
      {tiles(data.profitability, ['gross_margin'])}
      <Card title="AI cost per day">
        <BarChart points={data.series.ai_cost_microusd} format={(v) => micro(v)} />
      </Card>
      <Card title="New registrations per day">
        <BarChart points={data.series.registrations} format={(v) => String(v)} />
      </Card>
      <T v="small">Times in {data.range.timezone}. Tap a figure for what it means.</T>
    </>
  );
}

export function Tile({ label, metric, onPress }: { label: string; metric: Metric; onPress: () => void }) {
  const { t } = useTheme();
  const change = delta(metric);
  return (
    <Pressable accessibilityRole="button" accessibilityLabel={`${label}: ${formatValue(metric.value, metric.unit)}`} onPress={onPress}
      style={({ pressed }) => ({ flexBasis: '47%', flexGrow: 1, backgroundColor: t.card, borderColor: t.line, borderWidth: 1, borderRadius: 14, padding: 12, gap: 4, opacity: pressed ? 0.6 : 1 })}>
      <T v="small" color={t.mute}>{label}</T>
      {metric.available ? <T v="big">{formatValue(metric.value, metric.unit)}</T> : <T v="head" color={t.mute}>Not available</T>}
      {change ? <T v="small" color={t.mute}>{change}</T> : null}
    </Pressable>
  );
}
