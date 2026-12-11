import React, { useEffect, useMemo, useState } from 'react';
import { KeyboardAvoidingView, Pressable, ScrollView, StyleSheet, TextInput, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import { ApiError } from '../api/client';
import type { SnippetVariable, SnippetVariableGroup } from '../api/snippets';
import { useAuth } from '../auth/AuthContext';
import { Banner, ErrorState, Icon, NavBar, Sheet, SkeletonList, Text, ToggleRow } from '../components';
import type { RootStack } from '../navigation/types';
import { HighlightInput, hl } from '../snippets/Highlight';
import { insertAt, smsParts } from '../snippets/tokens';
import { useCursor } from '../snippets/useCursor';
import { colors, radius, space } from '../theme';
import { fontFamilyFor } from '../theme';
import { useBottomInset } from './ui';

type Tab = 'sms' | 'email';
type FieldKey = 'sms_body' | 'email_subject' | 'email_body';
const QUICK = ['contact_first_name', 'event_date', 'deposit_amount', 'balance_due'];

/** "Edit snippet · insert variables" (design). One saved snippet: name, /shortcut, the channels it works on, the text, a first-name fallback. */
export function SnippetEditScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'SnippetEdit'>) {
  const { api, scope } = useAuth();
  const bottom = useBottomInset();
  const uid = route.params?.uid;
  const [ready, setReady] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [groups, setGroups] = useState<SnippetVariableGroup[]>([]);
  const [name, setName] = useState('');
  const [shortcut, setShortcut] = useState('');
  const [tab, setTab] = useState<Tab>('sms');
  const [smsOn, setSmsOn] = useState(true);
  const [emailOn, setEmailOn] = useState(false);
  const [bodies, setBodies] = useState<Record<FieldKey, string>>({ sms_body: '', email_subject: '', email_body: '' });
  const [fallback, setFallback] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [picker, setPicker] = useState(false);
  const [focused, setFocused] = useState<FieldKey>('sms_body');
  const smsCursor = useCursor();
  const subjectCursor = useCursor();
  const emailCursor = useCursor();
  const cursors = { sms_body: smsCursor, email_subject: subjectCursor, email_body: emailCursor };

  useEffect(() => {
    if (!scope) return;
    let live = true;
    (async () => {
      try {
        if (uid) {
          const r = await api.snippet(scope, uid);
          if (!live) return;
          const sn = r.snippet;
          setGroups(r.variables); setName(sn.name); setShortcut(sn.shortcut); setSmsOn(sn.sms); setEmailOn(sn.email);
          setBodies({ sms_body: sn.sms_body ?? '', email_subject: sn.email_subject ?? '', email_body: sn.email_body ?? '' });
          setFallback(sn.first_name_fallback ?? '');
          setTab(sn.sms || !sn.email ? 'sms' : 'email');
        } else {
          const r = await api.snippets(scope);
          if (!live) return;
          setGroups(r.variables);
        }
        setReady(true);
      } catch (e) { if (live) setLoadError(e instanceof Error ? e.message : 'Could not load this snippet.'); }
    })();
    return () => { live = false; };
  }, [api, scope, uid]);

  const variables = useMemo<SnippetVariable[]>(() => {
    const all = groups.flatMap((g) => g.fields);
    return [...QUICK.map((k) => all.find((v) => v.key === k)).filter((v): v is SnippetVariable => !!v), ...all.filter((v) => !QUICK.includes(v.key))];
  }, [groups]);

  const setField = (k: FieldKey, v: string) => setBodies((b) => ({ ...b, [k]: v }));
  // A variable goes where the cursor is, in whichever box was last used on this tab.
  const target: FieldKey = tab === 'sms' ? 'sms_body' : focused === 'email_subject' ? 'email_subject' : 'email_body';
  const insertVariable = (v: SnippetVariable) => {
    const c = cursors[target];
    const r = insertAt(bodies[target], c.at(bodies[target]), v.token);
    setField(target, r.text);
    c.place(r.cursor);
    setPicker(false);
  };

  const save = async () => {
    if (!scope || saving) return;
    const e: Record<string, string> = {};
    if (!name.trim()) e.name = 'Give the snippet a name.';
    if (!shortcut.trim()) e.shortcut = 'Add a shortcut, like /deposit.';
    if (!smsOn && !emailOn) e.channels = 'Choose where this snippet can be used: SMS, Email or both.';
    setErrors(e);
    if (Object.keys(e).length) return;
    setSaving(true); setSaveError(null);
    const input = {
      name: name.trim(), shortcut: shortcut.trim(), sms_enabled: smsOn, email_enabled: emailOn,
      sms_body: bodies.sms_body || null, email_subject: bodies.email_subject || null, email_body: bodies.email_body || null, first_name_fallback: fallback.trim() || null,
    };
    try {
      if (uid) await api.updateSnippet(scope, uid, input); else await api.createSnippet(scope, input);
      navigation.goBack();
    } catch (err) {
      if (err instanceof ApiError && err.fields) setErrors(Object.fromEntries(Object.entries(err.fields).map(([k, v]) => [k, v[0] ?? ''])));
      setSaveError(err instanceof Error ? err.message : 'Could not save.');
      setSaving(false);
    }
  };

  const header = <NavBar title={uid ? 'Edit snippet' : 'New snippet'} left="close" onLeft={() => navigation.goBack()} right={{ label: 'Save', onPress: () => void save(), disabled: saving || !ready }} />;
  if (loadError) return <View style={s.wrap}>{header}<ErrorState message={loadError} onRetry={() => navigation.replace('SnippetEdit', { uid })} /></View>;
  if (!ready) return <View style={s.wrap}>{header}<SkeletonList rows={3} /></View>;

  const sms = smsParts(bodies.sms_body);
  const bodyErr = errors[tab === 'sms' ? 'sms_body' : 'email_body'];
  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding" testID="snippet-edit">
      {header}
      <ScrollView contentContainerStyle={s.content} keyboardShouldPersistTaps="handled">
        {saveError && !Object.keys(errors).length ? <Banner tone="error" title="Not saved" message={saveError} /> : null}
        <View style={s.two}>
          <View style={{ flex: 1.6, gap: 6 }}>
            <Text size={13.5} weight="700" color={colors.textInk}>Name</Text>
            <TextInput style={[s.input, fontFamilyFor('400'), errors.name ? s.inputErr : null]} value={name} onChangeText={setName} accessibilityLabel="Name" placeholder="Deposit reminder" placeholderTextColor={colors.placeholder} maxLength={120} />
          </View>
          <View style={{ flex: 1, gap: 6 }}>
            <Text size={13.5} weight="700" color={colors.textInk}>Shortcut</Text>
            <View style={[s.input, s.shortcutBox, errors.shortcut ? s.inputErr : null]}>
              <Text color={colors.textSecondary} style={s.mono}>/</Text>
              <TextInput style={[s.shortcutInput, s.mono]} value={shortcut} onChangeText={(v) => setShortcut(v.replace(/^\/+/, '').toLowerCase())} accessibilityLabel="Shortcut" placeholder="deposit" placeholderTextColor={colors.placeholder} autoCapitalize="none" autoCorrect={false} maxLength={32} />
            </View>
          </View>
        </View>
        {errors.name || errors.shortcut ? <Text size={13} color={colors.danger} accessibilityRole="alert">{errors.name ?? errors.shortcut}</Text> : null}

        <View style={s.tabRow}>
          {(['sms', 'email'] as const).map((t) => (
            <Pressable key={t} testID={`tab-${t}`} accessibilityRole="tab" accessibilityState={{ selected: tab === t }} onPress={() => setTab(t)} style={[s.tab, tab === t && s.tabOn]}>
              <Icon name={t === 'sms' ? 'message-circle' : 'mail'} size={15} color={tab === t ? colors.onBrand : colors.textPrimary} />
              <Text size={14} weight="700" color={tab === t ? colors.onBrand : colors.textPrimary}>{t === 'sms' ? 'SMS' : 'Email'}</Text>
              {(t === 'sms' ? smsOn : emailOn) ? <Icon name="check" size={13} color={tab === t ? colors.onBrand : colors.success} /> : null}
            </Pressable>
          ))}
          {tab === 'sms' ? <Text size={12.5} color={colors.textSecondary} style={s.counter} testID="sms-count">{`~${sms.length}/${sms.limit} · ${sms.parts} text${sms.parts === 1 ? '' : 's'}`}</Text> : null}
        </View>

        {tab === 'email' ? (
          <View style={{ gap: 6 }}>
            <Text size={13.5} weight="700" color={colors.textInk}>Subject</Text>
            <TextInput style={[s.input, fontFamilyFor('400'), errors.email_subject ? s.inputErr : null]} value={bodies.email_subject} accessibilityLabel="Email subject" placeholder="Your deposit" placeholderTextColor={colors.placeholder}
              onChangeText={(v) => setField('email_subject', v.replace(/[\r\n]+/g, ' '))} onFocus={() => setFocused('email_subject')}
              selection={subjectCursor.forced} onSelectionChange={subjectCursor.onSelectionChange} maxLength={200} />
          </View>
        ) : null}

        <HighlightInput
          key={tab}
          testID={tab === 'sms' ? 'sms-body' : 'email-body'}
          accessibilityLabel={tab === 'sms' ? 'Text message' : 'Email body'}
          value={tab === 'sms' ? bodies.sms_body : bodies.email_body}
          onChangeText={(v) => setField(tab === 'sms' ? 'sms_body' : 'email_body', v)}
          onFocus={() => setFocused(tab === 'sms' ? 'sms_body' : 'email_body')}
          selection={cursors[tab === 'sms' ? 'sms_body' : 'email_body'].forced}
          onSelectionChange={cursors[tab === 'sms' ? 'sms_body' : 'email_body'].onSelectionChange}
          placeholder={tab === 'sms' ? 'Write the text. Insert variables with the buttons below.' : 'Write the email.'}
          placeholderTextColor={colors.placeholder}
          maxLength={tab === 'sms' ? 1600 : 20000}
          textAlignVertical="top"
          inputStyle={[s.body, tab === 'email' && s.bodyTall, fontFamilyFor('400')]}
          containerStyle={[s.bodyBox, bodyErr ? s.inputErr : null]}
        />
        {bodyErr ? <Text size={13} color={colors.danger} accessibilityRole="alert">{bodyErr}</Text> : null}

        <ToggleRow title={tab === 'sms' ? 'Use as a text snippet' : 'Use as an email snippet'} sub={(tab === 'sms' ? smsOn : emailOn) ? 'Offered when you write a message.' : 'Saved, but not offered yet.'} value={tab === 'sms' ? smsOn : emailOn} onChange={tab === 'sms' ? setSmsOn : setEmailOn} />
        {errors.channels ? <Text size={13} color={colors.danger} accessibilityRole="alert">{errors.channels}</Text> : null}

        <View style={{ gap: 6 }}>
          <Text size={13.5} weight="700" color={colors.textInk}>If a first name is missing, say</Text>
          <TextInput style={[s.input, fontFamilyFor('400'), errors.first_name_fallback ? s.inputErr : null]} value={fallback} onChangeText={setFallback} accessibilityLabel="First name fallback" placeholder="there" placeholderTextColor={colors.placeholder} maxLength={60} />
          {errors.first_name_fallback ? <Text size={13} color={colors.danger}>{errors.first_name_fallback}</Text> : null}
        </View>
      </ScrollView>

      <View style={[s.acc, { paddingBottom: 8 + bottom }]} testID="variable-bar">
        <Pressable testID="open-variables" accessibilityRole="button" accessibilityLabel="All variables" onPress={() => setPicker(true)} hitSlop={6} style={s.braces}><Text weight="700" color={colors.brandPressed} style={s.mono}>{'{ }'}</Text></Pressable>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} keyboardShouldPersistTaps="always" contentContainerStyle={{ gap: 8, paddingRight: 8 }}>
          {variables.map((v) => (
            <Pressable key={v.key} testID={`var-${v.key}`} accessibilityRole="button" accessibilityLabel={`Insert ${v.label}`} onPress={() => insertVariable(v)} style={s.chip}><Text size={14} weight="600">{v.label}</Text></Pressable>
          ))}
        </ScrollView>
      </View>

      {picker ? (
        <Sheet title="Insert a variable" onClose={() => setPicker(false)} scrollable>
          <ScrollView keyboardShouldPersistTaps="handled">
            {groups.map((g) => (
              <View key={g.group} style={{ gap: 4, marginBottom: 12 }}>
                <Text size={12} weight="700" color={colors.textSecondary} style={{ letterSpacing: 0.6 }}>{g.title.toUpperCase()}</Text>
                {g.fields.map((v) => (
                  <Pressable key={v.key} testID={`pick-${v.key}`} accessibilityRole="button" onPress={() => insertVariable(v)} style={s.pickRow}>
                    <Text weight="600" style={{ flex: 1 }}>{v.label}</Text>
                    <Text size={12.5} weight="600" color={hl.tokenFg} style={[s.mono, { backgroundColor: hl.tokenBg }]}>{` ${v.token} `}</Text>
                  </Pressable>
                ))}
              </View>
            ))}
          </ScrollView>
        </Sheet>
      ) : null}
    </KeyboardAvoidingView>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.surface },
  content: { padding: space.md, gap: 14, paddingBottom: space.xl },
  two: { flexDirection: 'row', gap: 10 },
  input: { minHeight: 46, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface, paddingHorizontal: 14, fontSize: 16, color: colors.textPrimary },
  inputErr: { borderColor: colors.danger },
  shortcutBox: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 12, gap: 4 },
  shortcutInput: { flex: 1, fontSize: 16, color: colors.textPrimary, padding: 0 },
  mono: { fontFamily: 'monospace' },
  tabRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  tab: { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 40, paddingHorizontal: 14, borderRadius: 20, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  tabOn: { backgroundColor: colors.textPrimary, borderColor: colors.textPrimary },
  counter: { marginLeft: 'auto' },
  bodyBox: { borderRadius: radius.md, borderWidth: 1, borderColor: colors.brand, backgroundColor: colors.surface, minHeight: 130 },
  body: { minHeight: 130, paddingHorizontal: 14, paddingTop: 12, paddingBottom: 12, fontSize: 16, lineHeight: 24, color: colors.textPrimary },
  bodyTall: { minHeight: 200 },
  acc: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: 10, paddingTop: 8, backgroundColor: '#F2F0EE', borderTopWidth: 1, borderTopColor: colors.borderStrong },
  braces: { width: 36, height: 36, alignItems: 'center', justifyContent: 'center' },
  chip: { minHeight: 36, paddingHorizontal: 14, borderRadius: 18, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center' },
  pickRow: { flexDirection: 'row', alignItems: 'center', gap: 8, minHeight: 48, borderBottomWidth: 1, borderBottomColor: colors.divider },
});
