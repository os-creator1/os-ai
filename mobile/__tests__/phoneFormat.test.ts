import { formatPhone } from '../src/calling/phone';

describe('formatPhone', () => {
  it('formats US/Canada numbers and never alters anything else', () => {
    expect(formatPhone('+18336406767')).toBe('+1 (833) 640-6767');
    expect(formatPhone('18336406767')).toBe('+1 (833) 640-6767');
    expect(formatPhone('+442071838750')).toBe('+442071838750');
    expect(formatPhone('')).toBe('');
    expect(formatPhone(null)).toBe('');
  });
});
