import React from 'react';
import { query } from '../api';
import { BarChart, Button, Card, Empty, Row, Screen } from '../components/ui';
import { delta, formatValue, micro, money, when } from '../format';
import { useLoad } from '../useLoad';

export function MetricScreen({ route, navigation }: any) {
  const { metric, series, records, label } = route.params;
  return (
    <Screen>
      <Card>
        <Row label="This period" value={formatValue(metric.value, metric.unit)} />
        <Row label="Previous period" value={metric.previous === null ? 'Not available' : formatValue(metric.previous, metric.unit)} sub={delta(metric)} />
        <Row label="About this figure" sub={metric.note ?? DEFINITIONS[route.params.label] ?? 'Counted from the platform’s own records.'} last />
      </Card>
      {records ? <Button title="See the records" onPress={() => navigation.navigate('Records', { label, ...records })} /> : null}
      {series ? (
        <Card title={series.title}>
          <BarChart points={series.points} format={(v) => (series.kind === 'microusd' ? micro(v) : String(v))} />
        </Card>
      ) : null}
    </Screen>
  );
}

const DEFINITIONS: Record<string, string> = {
  MRR: 'Active and past-due subscriptions at their agreed price, converted to one month. Trials and complimentary accounts are excluded.',
  ARR: 'MRR × 12.',
  Churn: 'Subscriptions cancelled in the period ÷ paying subscriptions that existed when it started.',
  'Trial conversion': 'Of subscriptions whose trial ended in the period, the share now active or past due.',
};

/** The rows a figure is made of; each opens its account. */
export function RecordsScreen({ route, navigation }: any) {
  const { metric, query: period } = route.params;
  const load = useLoad<any>(`records/${metric}${query(period)}`);
  const amount = (value: number | null, unit: string, currency?: string | null) =>
    value === null ? undefined : unit === 'microusd' ? micro(value) : unit === 'money' || unit === 'money_month' ? money(value, currency ?? 'USD') + (unit === 'money_month' ? '/mo' : '') : String(value);
  return (
    <Screen load={load}>
      {(data: any) => (
        <>
          <Card>
            <Row label="Records" value={String(data.count)} sub={data.count > data.items.length ? `Showing the first ${data.items.length}` : null} last />
          </Card>
          {data.items.length === 0 ? <Empty text="No records for this period." /> : (
            <Card>
              {data.items.map((r: any, i: number) => (
                <Row key={i} label={r.title} sub={[r.detail, r.at ? when(r.at) : null].filter(Boolean).join(' · ')} value={amount(r.value, r.unit, r.currency)}
                  last={i === data.items.length - 1} onPress={r.account_uid ? () => navigation.navigate('Account', { uid: r.account_uid }) : undefined} />
              ))}
            </Card>
          )}
        </>
      )}
    </Screen>
  );
}
