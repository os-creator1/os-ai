import { buildArgs, actionSpecs } from '../src/actions';
import { delta, formatValue, UNAVAILABLE } from '../src/format';

test('unknown is never shown as zero', () => {
  expect(formatValue(null, 'money')).toBe(UNAVAILABLE);
  expect(formatValue(null, 'count')).toBe(UNAVAILABLE);
  expect(formatValue({}, 'money')).toBe('$0.00');
  expect(formatValue(0, 'count')).toBe('0');
});

test('currencies are shown separately and never added', () => {
  expect(formatValue({ USD: 1234567, JPY: 500 }, 'money')).toBe('$12,345.67 · 500 JPY');
  expect(delta({ available: true, value: { USD: 2, EUR: 1 }, previous: { USD: 1 }, unit: 'money', note: null })).toBeNull();
});

test('a comparison needs both figures', () => {
  expect(delta({ available: true, value: 5, previous: null, unit: 'count', note: null })).toBeNull();
  expect(delta({ available: true, value: 6, previous: 4, unit: 'count', note: null })).toBe('+50% vs previous');
});

test('forms send typed values, keep what was preset and refuse gaps', () => {
  const spec = actionSpecs.owner_set_module;
  expect(buildArgs(spec, { state: 'enabled', days: '14', reason: 'Because' }, { workspace: 'w', module: 'seo' }).args)
    .toEqual({ workspace: 'w', module: 'seo', state: 'enabled', days: 14, reason: 'Because' });
  expect(buildArgs(spec, { state: 'enabled' }, {}).missing).toContain('Reason');
  expect(buildArgs(spec, { state: 'enabled', days: 'soon', reason: 'x' }, {}).missing).toContain('Days');
});

test('access states from the server read as words, and a healthy account is never shown as a problem', () => {
  const { accessBadge } = require('../src/screens/Accounts');
  expect(accessBadge({ state: 'usable' })).toEqual({ text: 'Active', tone: 'ok' });
  expect(accessBadge({ state: 'usable', trial_ends_at: '2999-01-01' })).toEqual({ text: 'Trial', tone: 'ok' });
  expect(accessBadge({ state: 'usable', grace: true }).tone).toBe('warn');
  expect(accessBadge({ state: 'locked_suspended' })).toEqual({ text: 'Suspended', tone: 'bad' });
  expect(accessBadge({ state: 'something_new' }).tone).toBe('bad');
});
