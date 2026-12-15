import React, { useState } from 'react';
import { KeyboardAvoidingView, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import { useAuth } from '../auth/AuthContext';
import { formatPhone, toE164 } from '../calling/phone';
import { Banner, Button, NavBar, TextField } from '../components';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset } from '../theme/insets';

/**
 * Save a number as a contact of the CURRENT MotionGrove business (never the phone's address book). The server de-duplicates by number,
 * so saving a number that already exists opens that contact instead of making a second one, and it starts no automation or messages.
 */
export function AddContactScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'AddContact'>) {
  const { api, scope } = useAuth();
  const bottom = useBottomInset();
  const start = route.params?.phone ? toE164(route.params.phone) : '';
  const [phone, setPhone] = useState(start ? formatPhone(start) : '');
  const [first, setFirst] = useState('');
  const [last, setLast] = useState('');
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const valid = /^\+[0-9]{8,15}$/.test(toE164(phone));

  const save = async () => {
    if (!scope || !valid || busy) return;
    setBusy(true);
    setError(null);
    try {
      const c = await api.createContact(scope, { phone: toE164(phone), ...(first.trim() ? { first_name: first.trim() } : {}), ...(last.trim() ? { last_name: last.trim() } : {}), ...(email.trim() ? { email: email.trim() } : {}) });
      navigation.replace('ContactProfile', { uid: c.uid });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save the contact.');
      setBusy(false);
    }
  };

  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding">
      <NavBar title="Add contact" left="close" onLeft={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={[s.content, { paddingBottom: bottom + space.lg }]} keyboardShouldPersistTaps="handled">
        {error ? <Banner tone="error" title="Not saved" message={error} testID="add-contact-error" /> : null}
        <TextField label="Phone" value={phone} onChangeText={setPhone} keyboardType="phone-pad" testID="add-contact-phone" />
        <TextField label="First name" value={first} onChangeText={setFirst} autoCapitalize="words" testID="add-contact-first" />
        <TextField label="Last name" value={last} onChangeText={setLast} autoCapitalize="words" testID="add-contact-last" />
        <TextField label="Email" value={email} onChangeText={setEmail} keyboardType="email-address" autoCapitalize="none" testID="add-contact-email" />
        <View style={s.gap} />
        <Button title="Save contact" disabled={!valid || busy} loading={busy} onPress={() => void save()} testID="add-contact-save" />
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.md },
  gap: { height: space.sm },
});
