import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { NewOpportunityScreen } from '../src/screens/NewOpportunityScreen';
import { OpportunityDetailScreen } from '../src/screens/OpportunityDetailScreen';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, opportunities: true } }] };
const stages = [{ uid: 's1', name: 'New inquiry' }, { uid: 's2', name: 'Qualified' }];
const deal = (over: Record<string, unknown> = {}) => ({ uid: 'd1', title: 'Gala booth', value: '$900.00', value_input: '900.00', currency: 'USD', status: 'open', contact_status: null, lost_reason: null, pipeline: { uid: 'p1', name: 'Sales' }, stage: stages[0], stages, stage_entered_at: null, created_at: null, contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }, history: [], ...over });

function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    pipelines: jest.fn(async () => [{ uid: 'p1', name: 'Sales', stages }]),
    searchContacts: jest.fn(async () => [{ uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }]),
    deal: jest.fn(async () => deal()),
    ...over,
  };
}
async function signedIn(ui: React.ReactElement, a: any) {
  const { Login } = require('./helpers');
  await render(<AuthProvider apiOverride={a}><Login api={a}>{ui}</Login></AuthProvider>);
  await waitFor(() => expect(screen.queryByText('ready')).toBeTruthy());
}

describe('NewOpportunityScreen', () => {
  it('creates a deal for a real contact in the first stage and opens it', async () => {
    const nav: any = { goBack: jest.fn(), replace: jest.fn() };
    const a = api({ createDeal: jest.fn(async () => deal()) });
    await signedIn(<NewOpportunityScreen navigation={nav} route={{ key: 'k', name: 'NewOpportunity', params: undefined } as any} />, a);
    expect(screen.getByText('Create opportunity')).toBeDisabled();
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Gala booth');
    await fireEvent.changeText(screen.getByLabelText('Search contacts'), 'Ann');
    await fireEvent.press(await screen.findByText('Ann Lee'));
    await fireEvent.changeText(screen.getByLabelText('Value (optional)'), '900');
    await fireEvent.press(screen.getByText('Create opportunity'));
    await waitFor(() => expect(a.createDeal).toHaveBeenCalledWith(expect.anything(), { title: 'Gala booth', contact_uid: 'k1', pipeline_uid: 'p1', stage_uid: undefined, value: '900' }));
    await waitFor(() => expect(nav.replace).toHaveBeenCalledWith('OpportunityDetail', { uid: 'd1' }));
  });

  it('keeps what was typed and shows the server reason when creation is refused', async () => {
    const a = api({ createDeal: jest.fn(async () => { throw new Error('That contact belongs to a different business location.'); }) });
    await signedIn(<NewOpportunityScreen navigation={{ goBack: jest.fn(), replace: jest.fn() } as any} route={{ key: 'k', name: 'NewOpportunity', params: undefined } as any} />, a);
    await fireEvent.changeText(screen.getByLabelText('Title'), 'Gala booth');
    await fireEvent.changeText(screen.getByLabelText('Search contacts'), 'Ann');
    await fireEvent.press(await screen.findByText('Ann Lee'));
    await fireEvent.press(screen.getByText('Create opportunity'));
    await waitFor(() => expect(screen.getByTestId('deal-error')).toHaveTextContent(/different business location/));
    expect(screen.getByLabelText('Title').props.value).toBe('Gala booth');
  });
});

describe('OpportunityDetailScreen', () => {
  const route: any = { key: 'k', name: 'OpportunityDetail', params: { uid: 'd1' } };
  it('moves the deal to another stage, passing the stage it last saw', async () => {
    const move = jest.fn(async () => deal({ stage: stages[1] }));
    const a = api({ moveDeal: move });
    await signedIn(<OpportunityDetailScreen navigation={{ goBack: jest.fn(), navigate: jest.fn() } as any} route={route} />, a);
    await fireEvent.press(await screen.findByText('Qualified'));
    await waitFor(() => expect(move).toHaveBeenCalledWith(expect.anything(), 'd1', 's2', 's1'));
  });

  it('marks won and then offers Reopen', async () => {
    const act = jest.fn(async () => deal({ status: 'won' }));
    const a = api({ dealAction: act });
    await signedIn(<OpportunityDetailScreen navigation={{ goBack: jest.fn(), navigate: jest.fn() } as any} route={route} />, a);
    await fireEvent.press(await screen.findByText('Mark won'));
    await waitFor(() => expect(act).toHaveBeenCalledWith(expect.anything(), 'd1', 'won'));
    await waitFor(() => expect(screen.getByText('Reopen')).toBeTruthy());
  });

  it('shows the server refusal and reloads on a stage conflict', async () => {
    const conflict = Object.assign(new Error('Someone moved this deal.'), { code: 'stage_conflict' });
    const a = api({ moveDeal: jest.fn(async () => { throw conflict; }) });
    await signedIn(<OpportunityDetailScreen navigation={{ goBack: jest.fn(), navigate: jest.fn() } as any} route={route} />, a);
    await fireEvent.press(await screen.findByText('Qualified'));
    await waitFor(() => expect(screen.getByTestId('deal-notice')).toHaveTextContent(/Someone moved/));
    await waitFor(() => expect(a.deal.mock.calls.length).toBeGreaterThan(1));
  });
});
