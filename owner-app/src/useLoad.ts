import { useFocusEffect } from '@react-navigation/native';
import { useCallback, useRef, useState } from 'react';
import { api } from './api';

export type Load<T> = { data: T | null; error: string | null; loading: boolean; reload: () => void };

/** Loads on focus, so a screen is current again after an action. Stale responses are dropped. */
export function useLoad<T = any>(path: string): Load<T> {
  const [state, setState] = useState<{ data: T | null; error: string | null; loading: boolean }>({ data: null, error: null, loading: true });
  const latest = useRef(0);
  const shown = useRef(path);

  const load = useCallback(() => {
    const mine = ++latest.current;
    const changed = shown.current !== path;
    shown.current = path;
    setState((s) => ({ data: changed ? null : s.data, error: null, loading: true }));
    api.request<T>(path).then(
      (data) => { if (mine === latest.current) setState({ data, error: null, loading: false }); },
      (e) => { if (mine === latest.current) setState((s) => ({ data: s.data, error: e.message, loading: false })); },
    );
  }, [path]);

  useFocusEffect(load);

  return { ...state, reload: load };
}
