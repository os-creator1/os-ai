import React from 'react';
import { BarChart, Card, Row, Screen } from '../components/ui';
import { delta, formatValue, micro } from '../format';

export function MetricScreen({ route }: any) {
  const { metric, series } = route.params;
  return (
    <Screen>
      <Card>
        <Row label="This period" value={formatValue(metric.value, metric.unit)} />
        <Row label="Previous period" value={metric.previous === null ? 'Not available' : formatValue(metric.previous, metric.unit)} sub={delta(metric)} />
        <Row label="About this figure" sub={metric.note ?? DEFINITIONS[route.params.label] ?? 'Counted from the platform’s own records.'} last />
      </Card>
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
