import React from 'react';
import { Card, Empty, Notice, Row, Screen, T } from '../components/ui';
import { when, words } from '../format';
import { useLoad } from '../useLoad';

/** A section the server could not compute shows why. It is never drawn as zero. */
function Section({ title, data, children }: { title: string; data: any; children: (data: any) => React.ReactNode }) {
  return <Card title={title}>{data.available ? children(data) : <Empty text={data.note ?? 'Not available.'} />}</Card>;
}

export function InsightsScreen({ navigation }: any) {
  const load = useLoad<any>('insights');

  const accounts = (items: any[], empty: string) =>
    items.length === 0 ? <Empty text={empty} /> : items.map((i, n) => (
      <Row key={`${i.uid}-${n}`} label={i.title} sub={i.detail} last={n === items.length - 1}
        onPress={i.uid ? () => navigation.navigate('Account', { uid: i.uid, name: i.title }) : undefined} />
    ));

  const more = (d: any) => (d.total > d.items.length ? <T v="small">Showing {d.items.length} of {d.total}.</T> : null);

  return (
    <Screen load={load}>
      {(data: any) => (
        <>
          <Section title="Needs attention" data={data.attention}>{(d) => <>{accounts(d.items, 'No account needs attention.')}{more(d)}</>}</Section>
          <Section title="Trials to follow up" data={data.trial_follow_up}>{(d) => <>{accounts(d.items, 'No trial needs a nudge.')}{more(d)}</>}</Section>
          <Section title="Broken integrations" data={data.broken_integrations}>{(d) => <>{accounts(d.items, 'No connection is broken.')}{more(d)}</>}</Section>
          <Section title={`No sign-in for ${data.inactive.days ?? 14} days`} data={data.inactive}>{(d) => <>{accounts(d.items, 'Everyone has been in recently.')}{more(d)}</>}</Section>

          <Section title="Onboarding" data={data.onboarding}>
            {(d) => (
              <>
                <Row label="Started" value={String(d.started)} />
                <Row label="Completed" value={String(d.completed)} />
                <Row label="Conversion" value={d.conversion_percent === null ? 'No data yet' : `${d.conversion_percent}%`} last />
              </>
            )}
          </Section>

          <Section title="Conversational setup (90 days)" data={data.guided_setup}>
            {(d) => (
              <>
                <Row label="Sessions" value={String(d.total)} />
                <Row label="Built" value={String(d.built)} />
                <Row label="Activated" value={String(d.activated)} />
                <Row label="Took a first action" value={String(d.first_action)} />
                <Row label="Average progress" value={d.average_percent === null ? 'No data yet' : `${d.average_percent}%`} />
                <Row label="Median time to build" value={d.median_minutes === null ? 'No data yet' : `${d.median_minutes} min`} last={Object.keys(d.drop_off ?? {}).length === 0} />
                {Object.entries(d.drop_off ?? {}).map(([step, n], i, all) => (
                  <Row key={step} label={`Stopped at: ${step}`} value={String(n)} last={i === all.length - 1} />
                ))}
              </>
            )}
          </Section>

          <Section title="Feature adoption" data={data.adoption}>
            {(d) => d.items.map((i: any, n: number) => (
              <Row key={i.label} label={i.label} last={n === d.items.length - 1}
                value={i.percent === null ? 'No businesses' : `${i.businesses} of ${d.businesses} · ${i.percent}%`} />
            ))}
          </Section>

          <Section title="Platform-wide problems" data={data.problems}>
            {(d) => d.items.length === 0 ? <Empty text="No problems found." /> : d.items.map((p: any, n: number) => (
              <Row key={p.type} label={p.title} sub={`${p.businesses} business(es), ${p.findings} finding(s)`} last={n === d.items.length - 1} />
            ))}
          </Section>

          <Section title="Operational issues" data={data.operations}>
            {(d) => d.items.length === 0 ? <Empty text="Every check passed." /> : d.items.map((c: any, n: number) => (
              <Row key={c.label} label={c.label} sub={`${words(c.status)}: ${c.summary}`} last={n === d.items.length - 1}
                onPress={() => navigation.navigate('Tabs', { screen: 'Health' })} />
            ))}
          </Section>
          <T v="small">Calculated {when(data.generated_at)}.</T>
        </>
      )}
    </Screen>
  );
}
