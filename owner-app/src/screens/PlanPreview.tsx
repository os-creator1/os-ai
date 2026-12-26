import React, { useState } from 'react';
import { Card, Chips, Notice, Row, Screen, T } from '../components/ui';
import { money, when, words } from '../format';
import { useLoad } from '../useLoad';

const PLANS = [{ value: 'core', label: 'Core' }, { value: 'growth', label: 'Growth' }, { value: 'agency', label: 'Agency' }] as const;

/** Stripe amounts arrive in minor units; a missing amount is said to be missing, never shown as zero. */
const amount = (m: { amount_minor: number; currency: string | null } | null) =>
  m === null ? 'Not available' : money(m.amount_minor, (m.currency ?? '').toUpperCase());

export function PlanPreviewScreen({ route }: any) {
  const { uid, name } = route.params;
  const [tier, setTier] = useState<string>('growth');
  const load = useLoad<any>(`accounts/${uid}/plan-preview?tier=${tier}`);
  return (
    <Screen load={load}>
      <T v="title">{name}</T>
      <Chips options={[...PLANS]} value={tier as any} onChange={setTier} />
      {load.data ? (
        <>
          {load.data.warnings.map((w: string) => <Notice key={w} tone="warn" text={w} />)}
          <Card title={words(load.data.kind)}>
            <Row label="Current" value={`${words(load.data.current.tier)} · ${load.data.current.price ?? '—'} ${load.data.current.currency ?? ''}`} sub={words(load.data.current.status)} />
            <Row label="Proposed" value={`${words(load.data.proposed.tier)} · ${load.data.proposed.price} ${load.data.proposed.currency ?? ''}`} />
            <Row label="Proration" value={load.data.proration ? amount(load.data.proration) : load.data.kind === 'downgrade' ? 'None' : 'Not available'} />
            <Row label="Estimated charge now" value={amount(load.data.immediate_charge)} />
            <Row label="Next renewal" value={when(load.data.next_renewal_at, false)} last />
          </Card>
          <T v="small">{load.data.note}</T>
          <Notice tone="neutral" text={load.data.alternative} />
          <T v="small">This is a preview only. The app cannot change a Stripe subscription.</T>
        </>
      ) : null}
    </Screen>
  );
}
