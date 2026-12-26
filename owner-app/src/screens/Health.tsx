import React from 'react';
import { Badge, Card, Notice, Row, Screen, T } from '../components/ui';
import { when, words } from '../format';
import { useLoad } from '../useLoad';

const TONE = { ok: 'ok', warning: 'warn', critical: 'bad', unknown: 'neutral' } as const;

export function HealthScreen({ navigation }: any) {
  const load = useLoad<any>('health');
  return (
    <Screen load={load}>
      {(data: any) => (
        <>
          <Notice tone={data.problems === 0 ? 'ok' : 'warn'} text={data.problems === 0 ? 'No problems found in the checks that ran.' : `${data.problems} area(s) need attention.`} />
          {data.checks.map((c: any) => (
            <Card key={c.key}>
              <Row label={c.label} sub={c.summary} right={<Badge text={words(c.status)} tone={TONE[c.status as keyof typeof TONE]} />} last={c.items.length === 0} />
              {c.items.map((item: any, i: number) => (
                <Row key={i} label={item.title} last={i === c.items.length - 1}
                  sub={[item.detail, item.at ? when(item.at) : null, item.retry ? 'Tap to retry' : null].filter(Boolean).join(' · ')}
                  onPress={item.retry ? () => navigation.navigate('Action', { action: 'owner_retry', fixed: item.retry, subject: item.title }) : undefined} />
              ))}
            </Card>
          ))}
          <T v="small">Checked {when(data.generated_at)} from the platform’s own records. No provider is contacted.</T>
        </>
      )}
    </Screen>
  );
}
