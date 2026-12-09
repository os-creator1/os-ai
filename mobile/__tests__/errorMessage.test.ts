import { fallbackMessage } from '../src/api/client';

describe('fallbackMessage', () => {
  it.each([
    [500, undefined, 'HTTP 500'],
    [404, undefined, 'HTTP 404'],
    [429, undefined, 'Too many tries'],
    [422, 'The week field is required.', 'The week field is required. (HTTP 422)'],
    [403, undefined, 'Request failed (HTTP 403)'],
  ])('status %s', (status, msg, expected) => {
    expect(fallbackMessage(status, msg)).toContain(expected);
  });
});
