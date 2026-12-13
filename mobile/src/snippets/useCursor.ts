import { useCallback, useRef, useState } from 'react';
import type { TextInputSelectionChangeEvent } from 'react-native';
import type { Sel } from './tokens';

/**
 * Tracks the cursor of one TextInput so a variable or snippet can be inserted exactly there, and lets code move the cursor after an insert.
 * `forced` is passed as the input's `selection` only until the input confirms it, so later typing is never fought.
 */
export function useCursor() {
  const [sel, setSel] = useState<Sel>({ start: 0, end: 0 });
  const selRef = useRef<Sel>({ start: 0, end: 0 });
  // Until the input has reported a cursor (never focused), insertions go to the end of the text.
  const known = useRef(false);
  const [forced, setForced] = useState<Sel | undefined>(undefined);

  const onSelectionChange = useCallback((e: TextInputSelectionChangeEvent) => {
    const s = e.nativeEvent.selection;
    known.current = true;
    selRef.current = s;
    setSel(s);
    setForced((f) => (f && f.start === s.start && f.end === s.end ? undefined : f));
  }, []);

  const place = useCallback((cursor: number) => {
    const s = { start: cursor, end: cursor };
    known.current = true;
    selRef.current = s;
    setSel(s);
    setForced(s);
  }, []);

  /** Where an insert goes: the cursor/selection, or the end of `text` if the input was never touched. */
  const at = useCallback((text: string): Sel => (known.current ? selRef.current : { start: text.length, end: text.length }), []);

  return { sel, selRef, forced, onSelectionChange, place, at };
}
