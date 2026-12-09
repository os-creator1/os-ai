import { clockIn, instantInZone, isOddHour, offsetFromYou, zoneForPhone, zoneLabel } from '../src/format/contactZone';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));

describe('area code to time zone', () => {
  it.each([
    ['+12125550182', 'America/New_York'], ['+14155550182', 'America/Los_Angeles'], ['+13125550182', 'America/Chicago'], ['+13035550182', 'America/Denver'],
    ['+16025550182', 'America/Phoenix'], ['+18085550182', 'Pacific/Honolulu'], ['+19075550182', 'America/Anchorage'], ['+14165550182', 'America/New_York'],
    ['+16045550182', 'America/Los_Angeles'], ['+13065550182', 'America/Regina'], ['+18765550182', 'America/Jamaica'], ['+17095550182', 'America/St_Johns'],
    // codes the source list did not have
    ['+19155550182', 'America/Denver'], ['+17015550182', 'America/Chicago'], ['+18505550182', 'America/Chicago'], ['+12085550182', 'America/Denver'],
    // formatting does not matter
    ['1 (212) 555-0182', 'America/New_York'],
  ])('%s -> %s', (phone, zone) => expect(zoneForPhone(phone)?.zone).toBe(zone));

  it('does not guess for non-North-American numbers or unknown area codes', () => {
    expect(zoneForPhone('+37060000000')).toBeNull();
    expect(zoneForPhone('+442071234567')).toBeNull();
    expect(zoneForPhone('+15551110001')).toBeNull(); // 555 is not an area code
    expect(zoneForPhone('+1212555')).toBeNull();
    expect(zoneForPhone(null)).toBeNull();
  });

  it('covers every in-service US area code', () => {
    const codes = '201 202 203 205 206 207 208 209 210 212 213 214 215 216 217 218 219 220 223 224 225 227 228 229 231 234 239 240 248 251 252 253 254 256 260 262 267 269 270 272 274 276 279 281 301 302 303 304 305 307 308 309 310 312 313 314 315 316 317 318 319 320 321 323 325 326 329 330 331 332 334 336 337 339 341 346 347 351 352 360 361 364 369 380 385 386 401 402 404 405 406 407 408 409 410 412 413 414 415 417 419 423 424 425 430 432 434 435 440 442 443 445 447 448 458 463 464 469 470 475 478 479 480 484 501 502 503 504 505 507 508 509 510 512 513 515 516 517 518 520 530 531 534 539 540 541 551 559 561 562 563 564 567 570 571 572 573 574 575 580 582 585 586 601 602 603 605 606 607 608 609 610 612 614 615 616 617 618 619 620 623 626 628 629 630 631 636 641 646 647 650 651 657 659 660 661 662 667 669 678 680 681 682 689 701 702 703 704 706 707 708 712 713 714 715 716 717 718 719 720 724 725 727 731 732 734 737 740 743 747 754 757 760 762 763 765 769 770 771 772 773 774 775 779 781 785 786 801 802 803 804 805 806 807 808 810 812 813 814 815 816 817 818 828 830 831 832 835 838 839 840 843 845 847 848 850 854 856 857 858 859 860 861 862 863 864 865 870 872 878 901 903 904 906 907 908 909 910 912 913 914 915 916 917 918 919 920 925 928 929 930 931 934 936 937 938 939 940 941 943 945 947 948 949 951 952 954 956 959 970 971 972 973 975 978 979 980 984 985 986 989'.split(' ');
    const missing = codes.filter((c) => zoneForPhone(`+1${c}5550182`) === null);
    expect(missing).toEqual([]);
  });
});

describe('time maths', () => {
  it('turns a business wall-clock time into the instant, across daylight saving', () => {
    expect(instantInZone('2027-03-01', '10:00', 'Europe/Vilnius').toISOString()).toBe('2027-03-01T08:00:00.000Z'); // UTC+2
    expect(instantInZone('2027-07-01', '10:00', 'Europe/Vilnius').toISOString()).toBe('2027-07-01T07:00:00.000Z'); // UTC+3
    expect(instantInZone('2027-03-01', '10:00', 'America/Chicago').toISOString()).toBe('2027-03-01T16:00:00.000Z');
  });

  it('shows what it reads for them, with a day shift and the zone abbreviation', () => {
    const at = instantInZone('2027-03-01', '03:00', 'Europe/Vilnius'); // 01:00Z
    const ny = clockIn('America/New_York', at, '2027-03-01', 'Europe/Vilnius');
    expect(ny.time).toBe('8:00 PM');
    expect(ny.dayShift).toBe(-1);
    expect(ny.abbr).toBe('EST');
    expect(clockIn('Europe/Vilnius', at, '2027-03-01', 'Europe/Vilnius').dayShift).toBe(0);
  });

  it('describes the gap to you, including the weeks the US and Europe change clocks on different days', () => {
    expect(offsetFromYou('Europe/Vilnius', 'America/New_York', new Date('2027-01-15T12:00:00Z'))).toBe('7 hours behind you');
    expect(offsetFromYou('Europe/Vilnius', 'America/New_York', new Date('2027-03-20T12:00:00Z'))).toBe('6 hours behind you');
    expect(offsetFromYou('America/New_York', 'Asia/Kolkata', new Date('2027-01-15T12:00:00Z'))).toBe('10 hours 30 minutes ahead of you');
    expect(offsetFromYou('Europe/Vilnius', 'Europe/Vilnius')).toBe('the same time as you');
  });

  it('flags unfriendly hours and names zones the way people say them', () => {
    expect([isOddHour(7), isOddHour(8), isOddHour(20), isOddHour(21)]).toEqual([true, false, false, true]);
    expect(zoneLabel('America/New_York')).toBe('Eastern');
    expect(zoneLabel('Africa/Nairobi')).toBe('Nairobi');
  });
});
