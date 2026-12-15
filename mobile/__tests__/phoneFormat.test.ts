import { formatPhone, toE164 } from '../src/calling/phone';

describe('formatPhone', () => {
  it('formats US/Canada numbers and never alters anything else', () => {
    expect(formatPhone('+18336406767')).toBe('+1 (833) 640-6767');
    expect(formatPhone('18336406767')).toBe('+1 (833) 640-6767');
    expect(formatPhone('+442071838750')).toBe('+442071838750');
    expect(formatPhone('')).toBe('');
    expect(formatPhone(null)).toBe('');
  });
});

describe('toE164', () => {
  it('turns what was typed into E.164 for the server', () => {
    expect(toE164('(833) 640-6767')).toBe('+18336406767');
    expect(toE164('+44 20 7183 8750')).toBe('+442071838750');
    expect(toE164('18336406767')).toBe('+18336406767');
  });
});
