import React, { createContext, useContext, useEffect, useMemo, useState } from 'react';
import { storage } from './storage';

/** Mocha is the default. Colors follow the MotionGrove next generation prototype; terracotta is the brand accent. */
export const themes = {
  mocha: {
    dark: true, bg: '#171312', card: '#211B19', card2: '#1C1715', line: '#3A302D', ink: '#F3EEEA', ink2: '#CFC6C0', mute: '#A39A94',
    brand: '#B5524C', onBrand: '#FFFFFF', link: '#E59A93', fill: '#2C2523',
    ok: '#7FD1AE', okBg: '#1D3328', warn: '#F2C46D', warnBg: '#3A2D16', bad: '#F09085', badBg: '#3A2421',
  },
  dark: {
    dark: true, bg: '#121212', card: '#1C1C1E', card2: '#18181A', line: '#323236', ink: '#F2F2F3', ink2: '#CBCBD0', mute: '#9B9BA1',
    brand: '#B5524C', onBrand: '#FFFFFF', link: '#F0938B', fill: '#2A2A2D',
    ok: '#7FD1AE', okBg: '#183326', warn: '#F2C46D', warnBg: '#3A2F14', bad: '#F09085', badBg: '#37201E',
  },
  light: {
    dark: false, bg: '#F6F4F1', card: '#FFFFFF', card2: '#FBF9F7', line: '#E9E4DF', ink: '#1F1A19', ink2: '#4A4340', mute: '#6B625E',
    brand: '#B5524C', onBrand: '#FFFFFF', link: '#8F3B35', fill: '#F1EDE9',
    ok: '#17693F', okBg: '#E3F3EA', warn: '#7A4A05', warnBg: '#FDF1DC', bad: '#A3352A', badBg: '#FBEDEB',
  },
};

export type ThemeName = keyof typeof themes;
export type Theme = (typeof themes)['mocha'];

const KEY = 'mgowner.theme';
const Ctx = createContext<{ name: ThemeName; t: Theme; setTheme: (n: ThemeName) => void }>({ name: 'mocha', t: themes.mocha, setTheme: () => {} });
export const useTheme = () => useContext(Ctx);

export function ThemeProvider({ children }: { children: React.ReactNode }) {
  const [name, setName] = useState<ThemeName>('mocha');
  useEffect(() => {
    storage.get(KEY).then((v) => { if (v && v in themes) setName(v as ThemeName); }).catch(() => {});
  }, []);
  const value = useMemo(() => ({ name, t: themes[name], setTheme: (n: ThemeName) => { setName(n); storage.set(KEY, n).catch(() => {}); } }), [name]);
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
