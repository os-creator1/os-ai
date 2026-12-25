import React from 'react';
import { Linking } from 'react-native';
import { apiOrigin } from '../api';
import { Badge, Button, Card, Empty, Notice, Row, Screen, T } from '../components/ui';
import { micro, money, when, words } from '../format';
import { useLoad } from '../useLoad';
import { accessBadge } from './Accounts';

export function AccountDetailScreen({ navigation, route }: any) {
  const load = useLoad<any>(`accounts/${route.params.uid}`);
  return <Screen load={load}>{(a: any) => <Body a={a} navigation={navigation} />}</Screen>;
}

function Body({ a, navigation }: { a: any; navigation: any }) {
  const act = (action: string, fixed: Record<string, unknown> = {}, subject = a.name) =>
    navigation.navigate('Action', { action, fixed: { workspace: a.uid, ...fixed }, subject });
  const plan = a.plan;
  // Web admin, behind its normal sign-in. Only this server's own https address is ever opened.
  const webUrl = typeof a.web_url === 'string' && apiOrigin && a.web_url.startsWith(`${apiOrigin}/`) ? a.web_url : null;

  return (
    <>
      <T v="title">{a.name}</T>
      <Badge {...accessBadge({ state: a.access.state, grace: !!plan.grace_started_at, trial_ends_at: plan.trial_ends_at, complimentary: plan.complimentary })} />
      {a.mismatch ? <Notice text={String(a.mismatch.message ?? a.mismatch)} /> : null}

      <Card title="Plan">
        <Row label="Plan" value={plan.assigned ? plan.name : 'None'} />
        <Row label="Trial ends" value={plan.trial_ends_at ? when(plan.trial_ends_at) : '—'} />
        <Row label="Complimentary" value={plan.complimentary ? 'Yes' : 'No'} />
        <Row label="Stripe subscription" value={a.subscription ? words(a.subscription.status) : 'None'}
          sub={a.subscription?.current_period_end ? `Period ends ${when(a.subscription.current_period_end, false)}${a.subscription.cancel_at_period_end ? ', then cancels' : ''}` : null} />
        <Row label="Last active" value={when(a.last_active_at)} last />
      </Card>

      <Card>
        <Row label="Ask about this account" sub="“Disable calling”, “Enable SEO”…" onPress={() => navigation.navigate('Assistant', { account: a.uid, name: a.name })} last />
      </Card>

      <Shortcuts a={a} navigation={navigation} />

      <Card title="Change access">
        <Row label="Grant or change trial" onPress={() => act('owner_set_trial')} />
        <Row label="Temporary plan access" sub="Extra features, billing untouched" onPress={() => act('owner_temporary_plan_access')} />
        <Row label="Complimentary access" onPress={() => act('owner_complimentary_access')} />
        {a.subscription?.live ? <Row label="Preview a paid plan change" sub="Read-only: nothing is changed at Stripe" onPress={() => navigation.navigate('PlanPreview', { uid: a.uid, name: a.name })} /> : null}
        <Row label="Change plan" sub="Only when Stripe is not billing" onPress={() => act('owner_change_plan')} />
        <Row label="Suspend, restore or unlock" onPress={() => act('owner_account_status')} />
        <Row label="Agency assignment" sub={a.agency?.managed_by ? `Managed by ${a.agency.managed_by.name}` : a.agency?.managed_clients ? `${a.agency.managed_clients} client accounts` : 'Not managed by an agency'} onPress={() => act('owner_agency_link')} last />
      </Card>

      <Card title="Services">
        {a.services.map((s: any, i: number) => (
          <Row key={s.key} label={s.label} last={i === a.services.length - 1}
            sub={`Default: on · Override: ${s.override ? `off${s.expires_at ? ` until ${when(s.expires_at)}` : ''}` : 'none'}${s.reason ? ` · ${s.reason}` : ''}`}
            right={<Badge text={s.effective ? 'On' : 'Off'} tone={s.effective ? 'ok' : 'neutral'} />}
            onPress={() => act('owner_set_service', { service: s.key }, `${s.label} · ${a.name}`)} />
        ))}
      </Card>

      <Card title="Modules">
        {a.modules.map((m: any, i: number) => (
          <Row key={m.id} label={m.label} last={i === a.modules.length - 1}
            sub={`Plan: ${m.in_plan ? 'included' : 'not included'} · Override: ${m.override === 'default' || !m.override ? 'none' : words(m.override)}${m.reason ? ` · ${m.reason}` : ''}`}
            right={<Badge text={m.effective ? 'On' : 'Off'} tone={m.effective ? 'ok' : 'neutral'} />}
            onPress={() => act('owner_set_module', { module: m.id }, `${m.label} · ${a.name}`)} />
        ))}
      </Card>

      <Card title="Other features">
        {a.features.filter((f: any) => f.available && !f.in_module).map((f: any, i: number, all: any[]) => (
          <Row key={f.key} label={words(f.key)} last={i === all.length - 1}
            sub={f.override ? `Override: ${words(f.override)}` : f.in_plan ? 'From the plan' : 'Not in the plan'}
            right={<Badge text={f.effective ? 'On' : 'Off'} tone={f.effective ? 'ok' : 'neutral'} />}
            onPress={() => act('owner_set_module', { feature: f.key }, `${words(f.key)} · ${a.name}`)} />
        ))}
      </Card>

      <Card title="Temporary access">
        {a.temporary_grants.length === 0 ? <Empty text="None." /> : a.temporary_grants.map((g: any, i: number) => (
          <Row key={g.uid} label={g.label} last={i === a.temporary_grants.length - 1}
            sub={`${words(g.status)} · ${g.status === 'active' ? 'ends' : 'was until'} ${when(g.expires_at)} · ${g.reason}`}
            onPress={g.status === 'active' ? () => navigation.navigate('Action', { action: 'owner_end_grant', fixed: { grant: g.uid }, subject: g.label }) : undefined} />
        ))}
      </Card>

      <Card title="Businesses">
        {a.businesses.length === 0 ? <Empty text="No businesses." /> : a.businesses.map((b: any, i: number) => (
          <Row key={b.uid} label={b.name} last={i === a.businesses.length - 1}
            sub={`${words(b.status)} · Onboarding: ${b.onboarding.status ? words(b.onboarding.status) : 'not started'}${b.onboarding.step ? ` (${words(b.onboarding.step)})` : ''} · Google ${b.google_connected ? 'connected' : 'not connected'} · Email ${b.email_connected ? 'connected' : 'not connected'}`}
            onPress={() => navigation.navigate('Action', { action: 'owner_business_status', fixed: { business: b.uid }, subject: b.name })} />
        ))}
      </Card>

      <Card title="People">
        {a.owner ? (
          <Row label={a.owner.name} sub={`Owner · ${a.owner.email}${a.owner.enabled ? '' : ' · suspended'}`}
            onPress={() => navigation.navigate('Action', { action: 'owner_user_account', fixed: { user: a.owner.uid }, subject: a.owner.email })} />
        ) : null}
        {a.members.filter((m: any) => m.user_uid && m.user_uid !== a.owner?.uid).map((m: any) => (
          <Row key={m.user_uid} label={m.name} sub={`${words(m.role)} · ${m.email}${m.active ? '' : ' · inactive'}`}
            onPress={() => navigation.navigate('Action', { action: 'owner_user_account', fixed: { user: m.user_uid }, subject: m.email })} />
        ))}
      </Card>

      <Card title="Billing history">
        {a.billing.invoices.length === 0 && a.billing.usage_wallet.length === 0 ? <Empty text="No payments recorded." /> : null}
        {a.billing.invoices.map((p: any, i: number) => (
          <Row key={`i${i}`} label={p.outcome === 'paid' ? 'Subscription paid' : 'Payment failed'} sub={when(p.at)} value={money(p.amount_minor, p.currency)} />
        ))}
        {a.billing.usage_wallet.map((e: any, i: number) => (
          <Row key={`w${i}`} label={words(e.type)} sub={when(e.at)} value={micro(e.amount_micro, e.currency ?? 'USD')} />
        ))}
      </Card>

      <Card title="Recent activity">
        {a.activity.length === 0 ? <Empty text="Nothing recorded." /> : a.activity.map((e: any, i: number) => (
          <Row key={i} label={e.source === 'admin' ? e.detail : words(e.label)} sub={[when(e.at), e.reason].filter(Boolean).join(' · ')} last={i === a.activity.length - 1} />
        ))}
      </Card>

      {webUrl ? <Button title="Open in web admin (View As)" kind="secondary" onPress={() => Linking.openURL(webUrl)} /> : null}
      <T v="small">View As runs in the web admin after your normal sign-in. The app hands over no session.</T>
    </>
  );
}

/** The configured one-tap shortcuts. Each opens the ordinary preview and confirmation, already filled in. */
function Shortcuts({ a, navigation }: { a: any; navigation: any }) {
  const load = useLoad<any>('actions');
  const presets: any[] = load.data?.presets ?? [];
  if (presets.length === 0) return null;
  return (
    <Card title="Quick actions">
      {presets.map((p, i) => (
        <Row key={p.key} label={p.label} last={i === presets.length - 1}
          onPress={() => navigation.navigate('Action', {
            action: p.action, quick: true, subject: a.name, defaults: p.defaults,
            fixed: { workspace: a.uid, reason: p.label, ...p.args },
          })} />
      ))}
    </Card>
  );
}
