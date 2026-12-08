/**
 * Where a contact probably is, from their phone number, and what a time in the business zone is for them.
 *
 * North American numbers (+1) map by area code to ONE IANA zone. The table starts from the area-code list of the MIT-licensed
 * `phone-number-to-timezone` package, with known errors corrected (Saskatchewan, Jamaica, Dominican Republic) and missing codes added.
 * A few area codes straddle two zones (for example 850, 605, 308, 906); we pick the larger side and the screen always lets the person
 * change it, so this is a good first guess, never a fact. Other country codes are not guessed: the person picks the zone.
 * Pure functions on Intl (provided by Hermes); no date library.
 */

const GROUPS: Record<string, string> = {
  'America/Anchorage': '907',
  'America/Cayman': '345',
  'America/Chicago': '204 205 210 214 217 218 219 224 225 228 251 254 256 262 270 274 281 308 309 312 314 316 318 319 320 325 327 331 334 337 346 361 364 402 405 409 414 417 430 431 432 447 448 464 469 474 479 501 504 507 512 515 531 534 539 557 563 572 573 580 584 601 605 608 612 615 618 620 625 629 630 636 641 651 659 660 662 682 701 708 712 713 715 726 731 737 763 769 773 779 785 806 815 816 817 830 832 847 850 861 870 872 901 903 913 918 920 931 936 938 940 945 952 956 972 975 979 985',
  'America/Denver': '208 303 307 368 385 403 406 435 505 575 587 719 720 780 801 825 915 970 983 986',
  'America/Halifax': '506 782 902',
  'America/Jamaica': '658 876',
  'America/Los_Angeles': '206 209 213 236 250 253 257 279 310 323 341 350 360 369 408 415 424 425 442 458 503 509 510 530 541 559 562 564 604 619 626 628 650 657 661 669 672 702 707 714 725 747 760 775 778 805 818 820 831 840 858 909 916 925 949 951 971',
  'America/New_York': '201 202 203 207 212 215 216 220 223 226 227 229 231 234 239 240 242 248 249 252 260 263 267 269 272 276 283 289 301 302 304 305 313 315 317 321 326 329 330 332 336 339 343 347 351 352 354 363 365 367 380 382 386 401 404 407 410 412 413 416 418 419 423 428 434 437 438 440 443 445 450 463 468 470 472 475 478 484 502 508 513 514 516 517 518 519 540 548 551 561 567 570 571 574 579 581 582 585 586 603 606 607 609 610 613 614 616 617 631 640 645 646 647 649 656 667 678 680 681 683 689 703 704 705 706 716 717 718 724 727 728 732 734 740 742 743 753 754 757 762 765 770 771 772 774 781 786 802 803 804 807 810 812 813 814 819 826 828 835 838 839 843 845 848 854 856 857 859 860 862 863 864 865 873 878 904 905 906 908 910 912 914 917 919 929 930 934 937 941 942 943 947 948 954 959 973 978 980 984 989',
  'America/Phoenix': '480 520 602 623 928',
  'America/Puerto_Rico': '246 264 268 284 340 473 664 721 758 767 784 787 868 869 939',
  'America/Regina': '306 639',
  'America/Santo_Domingo': '809 829 849',
  'America/St_Johns': '709 879',
  'America/Whitehorse': '867',
  'Atlantic/Bermuda': '441',
  'Pacific/Guam': '670 671',
  'Pacific/Honolulu': '808',
  'Pacific/Pago_Pago': '684',
};

const BY_AREA: Record<string, string> = (() => {
  const m: Record<string, string> = {};
  for (const [zone, codes] of Object.entries(GROUPS)) for (const c of codes.split(' ')) m[c] = zone;
  return m;
})();

/** The zone and area code a +1 number most likely belongs to, or null (not a +1 number, or an area code we do not know). */
export function zoneForPhone(phone: string | null | undefined): { zone: string; areaCode: string } | null {
  const digits = String(phone ?? '').replace(/\D/g, '');
  if (!/^1\d{10}$/.test(digits)) return null;
  const areaCode = digits.slice(1, 4);
  const zone = BY_AREA[areaCode];
  return zone ? { zone, areaCode } : null;
}

/** Zones offered when the guess is wrong. Labels are what a person says, not IANA names. */
export const ZONE_CHOICES: { zone: string; label: string }[] = [
  { zone: 'America/New_York', label: 'Eastern' },
  { zone: 'America/Chicago', label: 'Central' },
  { zone: 'America/Denver', label: 'Mountain' },
  { zone: 'America/Phoenix', label: 'Arizona' },
  { zone: 'America/Los_Angeles', label: 'Pacific' },
  { zone: 'America/Anchorage', label: 'Alaska' },
  { zone: 'Pacific/Honolulu', label: 'Hawaii' },
  { zone: 'America/Halifax', label: 'Atlantic' },
  { zone: 'America/St_Johns', label: 'Newfoundland' },
  { zone: 'America/Regina', label: 'Saskatchewan' },
  { zone: 'Europe/London', label: 'London' },
  { zone: 'Europe/Paris', label: 'Paris / Berlin' },
  { zone: 'Europe/Vilnius', label: 'Vilnius' },
  { zone: 'Asia/Dubai', label: 'Dubai' },
  { zone: 'Asia/Kolkata', label: 'India' },
  { zone: 'Asia/Singapore', label: 'Singapore' },
  { zone: 'Australia/Sydney', label: 'Sydney' },
];

/** "Eastern", or the city of the zone when it is not one of the common choices. */
export function zoneLabel(zone: string): string {
  return ZONE_CHOICES.find((z) => z.zone === zone)?.label ?? zone.split('/').pop()!.replace(/_/g, ' ');
}

const MS = 60_000;

/** Minutes the zone is ahead of UTC at an instant. */
function offsetMinutes(zone: string, at: Date): number {
  const p = Object.fromEntries(
    new Intl.DateTimeFormat('en-US', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
      .formatToParts(at).map((x) => [x.type, x.value]),
  );
  const asUtc = Date.UTC(Number(p.year), Number(p.month) - 1, Number(p.day), Number(p.hour), Number(p.minute), Number(p.second));
  return Math.round((asUtc - Math.floor(at.getTime() / 1000) * 1000) / MS);
}

/** The instant at which the wall clock in `zone` reads `ymd` + `hhmm` ("2027-03-01", "10:00"). */
export function instantInZone(ymd: string, hhmm: string, zone: string): Date {
  const [y, mo, d] = ymd.split('-').map(Number);
  const [h, mi] = hhmm.split(':').map(Number);
  const naive = Date.UTC(y, mo - 1, d, h, mi);
  let guess = new Date(naive - offsetMinutes(zone, new Date(naive)) * MS);
  guess = new Date(naive - offsetMinutes(zone, guess) * MS); // second pass lands correctly across a daylight-saving change
  return guess;
}

export type TheirTime = { time: string; abbr: string; dayShift: -1 | 0 | 1; hour: number };

/** What the instant reads on a clock in `zone`. */
export function clockIn(zone: string, at: Date, ymdOfReference?: string, referenceZone?: string): TheirTime {
  const time = new Intl.DateTimeFormat('en-US', { timeZone: zone, hour: 'numeric', minute: '2-digit' }).format(at);
  const abbr = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'short' }).formatToParts(at).find((x) => x.type === 'timeZoneName')?.value ?? zoneLabel(zone);
  const hour = Number(new Intl.DateTimeFormat('en-US', { timeZone: zone, hourCycle: 'h23', hour: '2-digit' }).format(at));
  const dateOf = (z: string) => {
    const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: z, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(at).map((x) => [x.type, x.value]));
    return `${p.year}-${p.month}-${p.day}`;
  };
  const ref = ymdOfReference ?? (referenceZone ? dateOf(referenceZone) : dateOf(zone));
  const theirs = dateOf(zone);
  const dayShift = theirs === ref ? 0 : theirs < ref ? -1 : 1;
  return { time, abbr, dayShift, hour };
}

/** "3 hours behind you", "5 hours 30 minutes ahead of you", "the same time as you". */
export function offsetFromYou(yourZone: string, theirZone: string, at: Date = new Date()): string {
  const diff = offsetMinutes(theirZone, at) - offsetMinutes(yourZone, at);
  if (diff === 0) return 'the same time as you';
  const abs = Math.abs(diff);
  const h = Math.floor(abs / 60);
  const m = abs % 60;
  const span = [h ? `${h} hour${h === 1 ? '' : 's'}` : '', m ? `${m} minutes` : ''].filter(Boolean).join(' ');
  return `${span} ${diff < 0 ? 'behind' : 'ahead of'} you`;
}

/** Whether a local hour is an unfriendly time to ring or meet someone (before 8am or from 9pm). */
export const isOddHour = (hour: number) => hour < 8 || hour >= 21;
