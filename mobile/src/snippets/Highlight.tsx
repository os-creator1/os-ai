import React from 'react';
import { StyleSheet, Text as RNText, TextInput, View, type StyleProp, type TextInputProps, type TextStyle, type ViewStyle } from 'react-native';
import type { SnippetSegment } from '../api/snippets';
import { Text } from '../components';
import { fontFamilyFor } from '../theme';
import { spansOf } from './tokens';

/** Design colours for a variable chip, a filled-in value, and a value still missing. */
export const hl = {
  tokenBg: '#FBF0EE', tokenFg: '#8F3B35',
  fillBg: '#FFF4D1',
  missBg: '#FDF1DC', missFg: '#7A4A05',
};
const mono = { fontFamily: 'monospace' } as const;

/** A saved text with its {{variables}} shown as chips (list rows, previews). */
export function TokenText({ text, size = 14.5, color, lines }: { text: string; size?: number; color?: string; lines?: number }) {
  return (
    <Text size={size} color={color} numberOfLines={lines} testID="token-text">
      {spansOf(text).map((s, i) => (s.kind === 'token'
        ? <Text key={i} size={size - 1.5} weight="600" color={hl.tokenFg} style={[{ backgroundColor: hl.tokenBg }, mono]}>{` ${s.text} `}</Text>
        : s.text))}
    </Text>
  );
}

/** A rendered text: filled values highlighted, missing ones flagged. */
export function SegmentText({ segments, size = 14.5, color, lines }: { segments: SnippetSegment[]; size?: number; color?: string; lines?: number }) {
  return (
    <Text size={size} color={color} numberOfLines={lines} testID="segment-text">
      {segments.map((s, i) => (s.t === 'value'
        ? <Text key={i} size={size} style={{ backgroundColor: hl.fillBg }}>{s.v}</Text>
        : s.t === 'missing'
          ? <Text key={i} size={size - 1.5} weight="600" color={hl.missFg} style={[{ backgroundColor: hl.missBg }, mono]}>{s.v}</Text>
          : s.v))}
    </Text>
  );
}

type Props = Omit<TextInputProps, 'value' | 'children' | 'style'> & {
  value: string;
  /** Values that were filled in: marked yellow while they are still in the text. */
  fills?: string[];
  /** 'token' = pink chips (the editor); 'missing' = amber (an unfilled value in a draft). */
  tokenTone?: 'token' | 'missing';
  inputStyle: StyleProp<TextStyle>;
  containerStyle?: StyleProp<ViewStyle>;
};

/**
 * A multiline input that marks {{variables}} and filled values WITHOUT touching what is typed: a transparent copy of the text sits behind
 * the real input and only its background colours show, so the keyboard, cursor and selection behave exactly as in any TextInput.
 */
export const HighlightInput = React.forwardRef<React.ComponentRef<typeof TextInput>, Props>(function HighlightInput({ value, fills = [], tokenTone = 'token', inputStyle, containerStyle, ...rest }, ref) {
  const flat = (StyleSheet.flatten(inputStyle) ?? {}) as TextStyle;
  const layer: TextStyle = {
    padding: flat.padding, paddingHorizontal: flat.paddingHorizontal, paddingVertical: flat.paddingVertical,
    paddingTop: flat.paddingTop, paddingBottom: flat.paddingBottom, paddingLeft: flat.paddingLeft, paddingRight: flat.paddingRight,
    fontSize: flat.fontSize, lineHeight: flat.lineHeight, color: 'transparent', ...fontFamilyFor('400'),
  };
  const tokenBg = tokenTone === 'missing' ? hl.missBg : hl.tokenBg;
  return (
    <View style={containerStyle}>
      <View pointerEvents="none" style={StyleSheet.absoluteFill} testID="highlight-layer" accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <RNText style={layer}>
          {spansOf(value, fills).map((s, i) => (
            <RNText key={i} style={{ color: 'transparent', backgroundColor: s.kind === 'token' ? tokenBg : s.kind === 'fill' ? hl.fillBg : 'transparent' }}>{s.text}</RNText>
          ))}
        </RNText>
      </View>
      <TextInput ref={ref} {...rest} value={value} multiline style={[inputStyle, { backgroundColor: 'transparent' }]} />
    </View>
  );
});
