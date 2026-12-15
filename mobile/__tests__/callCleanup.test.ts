import { selectCallNotifications } from '../src/notifications/callCleanup';

const n = (identifier: string, data: Record<string, unknown>) => ({ request: { identifier, content: { data } } });

describe('call notification cleanup', () => {
  const shown = [n('a', { t: 'call', c: 'call-1' }), n('b', { t: 'call_invite', c: 'inv-1' }), n('c', { t: 'message', c: 'conv-1' }), n('d', { t: 'call', c: 'call-2' }), n('e', {})];

  it('removes only that call\'s alert and never a message or other notification', () => {
    expect(selectCallNotifications(shown, 'call-1')).toEqual(['a']);
  });

  it('with no known call, removes call alerts only', () => {
    expect(selectCallNotifications(shown, null).sort()).toEqual(['a', 'b', 'd']);
  });
});
