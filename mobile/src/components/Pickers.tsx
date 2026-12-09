import React, { useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, View } from 'react-native';
import { addDays, monthName, todayInZone } from '../format/zone';
import { colors, radius, space } from '../theme';
import { Button } from './Button';
import { Sheet } from './Chrome';
import { IconButton } from './Controls';
import { Text } from './Text';

/** "13:05" → "1:05 PM". */
export function clock12(hhmm: string): string {
  const [h, m] = hhmm.split(':').map(Number);
  return `${h % 12 === 0 ? 12 : h % 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
}

const MONTH_LEN = (y: number, m: number) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
const ymd = (y: number, m: number, d: number) => `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;

/**
 * A month grid (design "Away for a few days"). Single date: `start` only. Range: `start`..`end`; tapping once starts a range, a second tap
 * (on or after the start) ends it. Days before `min` are disabled.
 */
export function MonthGrid({ start, end, min, onPick }: { start: string | null; end?: string | null; min?: string; onPick: (d: string) => void }) {
  const seed = start ?? min ?? todayInZone('UTC');
  const [ym, setYm] = useState<[number, number]>([Number(seed.slice(0, 4)), Number(seed.slice(5, 7)) - 1]);
  const [y, m] = ym;
  const lead = (new Date(Date.UTC(y, m, 1)).getUTCDay() + 6) % 7; // Monday first
  const cells = useMemo(() => [...Array(lead).fill(null), ...Array.from({ length: MONTH_LEN(y, m) }, (_, i) => i + 1)], [y, m, lead]);
  const step = (n: number) => setYm(([yy, mm]) => { const t = mm + n; return [yy + Math.floor(t / 12), ((t % 12) + 12) % 12]; });
  const lo = start ?? null;
  const hi = end ?? start ?? null;
  return (
    <View testID="month-grid">
      <View style={s.mHead}>
        <IconButton icon="chevron-left" accessibilityLabel="Previous month" onPress={() => step(-1)} />
        <Text weight="700">{`${monthName(ymd(y, m, 1))} ${y}`}</Text>
        <IconButton icon="chevron-right" accessibilityLabel="Next month" onPress={() => step(1)} />
      </View>
      <View style={s.mRow}>{['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((d, i) => <Text key={i} size={12} weight="600" color={colors.textSecondary} style={s.mCell}>{d}</Text>)}</View>
      <View style={s.mWrap}>
        {cells.map((d, i) => {
          if (d === null) return <View key={`b${i}`} style={s.mCell} />;
          const key = ymd(y, m, d);
          const disabled = !!min && key < min;
          const inRange = !!lo && !!hi && key >= lo && key <= hi;
          const edge = key === lo || key === hi;
          return (
            <Pressable key={key} accessibilityRole="button" accessibilityLabel={key} accessibilityState={{ selected: inRange, disabled }} disabled={disabled} onPress={() => onPick(key)}
              style={[s.mCell, s.mDay, inRange && s.mIn, edge && s.mEdge]}>
              <Text size={15} weight={edge ? '800' : '500'} color={edge ? colors.onBrand : disabled ? colors.placeholder : colors.textPrimary}>{d}</Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

export function DatePickerSheet({ title = 'Pick a date', value, min, onPick, onClose }: { title?: string; value: string; min?: string; onPick: (d: string) => void; onClose: () => void }) {
  return (
    <Sheet title={title} onClose={onClose}>
      <MonthGrid start={value} min={min} onPick={(d) => { onPick(d); onClose(); }} />
    </Sheet>
  );
}

const HOURS = Array.from({ length: 12 }, (_, i) => i + 1);
const MINUTES = Array.from({ length: 12 }, (_, i) => i * 5);

/** Hour / minute (5-minute steps) / AM-PM wheels-as-lists. */
export function TimePickerSheet({ title = 'Pick a time', value, onPick, onClose }: { title?: string; value: string; onPick: (hhmm: string) => void; onClose: () => void }) {
  const [h24, m0] = value.split(':').map(Number);
  const [h, setH] = useState(h24 % 12 === 0 ? 12 : h24 % 12);
  const [m, setM] = useState(Math.round(m0 / 5) * 5 % 60);
  const [pm, setPm] = useState(h24 >= 12);
  const done = () => { onPick(`${String(((h % 12) + (pm ? 12 : 0)) % 24).padStart(2, '0')}:${String(m).padStart(2, '0')}`); onClose(); };
  const col = (items: number[], sel: number, set: (n: number) => void, fmt: (n: number) => string, label: string) => (
    <ScrollView style={s.col} showsVerticalScrollIndicator={false} accessibilityLabel={label}>
      {items.map((n) => (
        <Pressable key={n} accessibilityRole="button" accessibilityLabel={`${label} ${fmt(n)}`} accessibilityState={{ selected: n === sel }} onPress={() => set(n)} style={[s.opt, n === sel && s.optOn]}>
          <Text size={18} weight={n === sel ? '800' : '500'} color={n === sel ? colors.onBrand : colors.textPrimary}>{fmt(n)}</Text>
        </Pressable>
      ))}
    </ScrollView>
  );
  return (
    <Sheet title={title} onClose={onClose}>
      <View style={s.cols} testID="time-picker">
        {col(HOURS, h, setH, String, 'Hour')}
        {col(MINUTES, m, setM, (n) => String(n).padStart(2, '0'), 'Minute')}
        <View style={s.col}>
          {(['AM', 'PM'] as const).map((p) => (
            <Pressable key={p} accessibilityRole="button" accessibilityLabel={p} accessibilityState={{ selected: pm === (p === 'PM') }} onPress={() => setPm(p === 'PM')} style={[s.opt, pm === (p === 'PM') && s.optOn]}>
              <Text size={18} weight="700" color={pm === (p === 'PM') ? colors.onBrand : colors.textPrimary}>{p}</Text>
            </Pressable>
          ))}
        </View>
      </View>
      <Button title="Done" onPress={done} />
    </Sheet>
  );
}

export { addDays };

const s = StyleSheet.create({
  mHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: space.xs },
  mRow: { flexDirection: 'row' },
  mWrap: { flexDirection: 'row', flexWrap: 'wrap' },
  mCell: { width: `${100 / 7}%`, textAlign: 'center', alignItems: 'center' },
  mDay: { height: 42, justifyContent: 'center', borderRadius: 21 },
  mIn: { backgroundColor: colors.brandSoft },
  mEdge: { backgroundColor: colors.brand },
  cols: { flexDirection: 'row', gap: space.sm, height: 200, marginBottom: space.md },
  col: { flex: 1 },
  opt: { height: 44, alignItems: 'center', justifyContent: 'center', borderRadius: radius.md },
  optOn: { backgroundColor: colors.brand },
});
