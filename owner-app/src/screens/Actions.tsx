import React from 'react';
import { Card, Row, Screen, T } from '../components/ui';
import { useLoad } from '../useLoad';

export function ActionsScreen({ navigation }: any) {
  const load = useLoad<any>('actions');
  const accounts = (filter: string, days?: number) => navigation.navigate('Tabs', { screen: 'Accounts', params: { filter, days, stamp: Date.now() } });
  return (
    <Screen load={load}>
      <Card title="Assistant">
        <Row label="Ask in your own words" sub="Answers from your records; changes are previewed and you confirm" onPress={() => navigation.navigate('Assistant')} last />
      </Card>
      <Card title="Find">
        <Row label="Trials expiring tomorrow" onPress={() => accounts('trial_expiring', 1)} />
        <Row label="Accounts quiet for 14 days" onPress={() => accounts('inactive', 14)} />
        <Row label="Locked accounts" onPress={() => accounts('locked')} last />
      </Card>
      <Card title="Do">
        <Row label="Change one account" sub="Trial, access, modules, status, agency" onPress={() => accounts('all')} />
        <Row label="Announcements" sub="Banners, notifications and email" onPress={() => navigation.navigate('Announcements')} last />
      </Card>
      <T v="small">Every change shows a preview first, is written to the audit history, and sensitive ones ask for your password.</T>
    </Screen>
  );
}
