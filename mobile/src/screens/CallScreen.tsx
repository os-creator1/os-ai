import * as Notifications from 'expo-notifications';
import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { Button, Icon, Text } from '../components';
import { useAuth } from '../auth/AuthContext';
import { useOptionalCalls } from '../calling/CallManager';
import { setSpeakerphone, speakerSupported } from '../calling/native/androidSelf';
import { pushScreen } from '../navigation/ref';
import { useBottomInset, useTopInset } from './ui';
import {
  BigButton, CallBackdrop, Ctl, GlassButton, InfoCard, Initials, LinePill, NotesSheet, agoText, call as C, formatEvent, formatEventDate, mmss, useCallContext,
} from './callUi';

const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];
const REMIND_AFTER_S = 30 * 60;

/**
 * Full-screen call UI over the whole app, in the approved call designs: an incoming call (Answer / Decline / Message / Remind me), a new
 * lead to answer-to-connect, "calling the lead for you", the in-call screen with Stage / Event / Date, and Notes during a call.
 * Rendered by App above the navigator so a ringing call is reachable from any screen.
 */
export function CallOverlay() {
  const calls = useOptionalCalls();
  const { business, scope } = useAuth();
  const top = useTopInset();
  const bottom = useBottomInset();
  const [now, setNow] = useState(Date.now());
  const [keypad, setKeypad] = useState(false);
  const [typed, setTyped] = useState('');
  const [speaker, setSpeaker] = useState(false);
  const [notesOpen, setNotesOpen] = useState(false);
  const [away, setAway] = useState(false); // the person opened the contact: the call carries on behind a "return to call" bar
  const call = calls?.call ?? null;
  const invite = calls?.invite ?? null;
  const contactUid = call?.contactUid ?? invite?.lead.contact_uid ?? null;
  const { ctx, addNote, saving, noteError } = useCallContext(call || invite ? contactUid : null);

  const live = call?.phase === 'connected' || call?.phase === 'ringing' || call?.phase === 'dialing' || call?.phase === 'connecting';
  useEffect(() => {
    if (!live) return;
    const t = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(t);
  }, [live]);
  useEffect(() => {
    if (call?.phase !== 'connected') { setKeypad(false); setTyped(''); setSpeaker(false); }
    if (!call || call.phase === 'ended') { setNotesOpen(false); setAway(false); }
  }, [call?.phase, !call]); // eslint-disable-line react-hooks/exhaustive-deps

  const elapsed = call?.phase === 'connected' && call.connectedAt ? mmss(Math.max(0, Math.floor((now - call.connectedAt) / 1000))) : null;
  const lineName = invite?.business.name ?? business?.name ?? 'MotionGrove';
  const pad = { paddingTop: top + 14, paddingBottom: bottom + 24 };

  const stageRow = ctx?.stage ? { icon: 'user' as const, label: 'Stage', value: ctx.stage } : null;
  const eventLabel = formatEvent(ctx);
  const eventRow = eventLabel ? { icon: 'star' as const, label: 'Event', value: eventLabel } : null;
  const dateLabel = formatEventDate(ctx?.event_date);
  const dateRow = dateLabel ? { icon: 'calendar' as const, label: 'Date', value: dateLabel } : null;
  const source = invite?.inquiry.source ?? null;
  const sourceRow = source ? { icon: 'globe' as const, label: 'Came from', value: source } : null;

  const openContact = () => {
    if (!contactUid) return;
    setNotesOpen(false);
    setAway(true);
    pushScreen('ContactProfile', { uid: contactUid });
  };

  // ---- A new lead to answer-to-connect ------------------------------------------------------------------------------------------
  if (calls && invite && (!call || call.phase === 'ended' && invite.ui_state === 'ringing')) {
    const first = invite.lead.first_name ?? invite.lead.name ?? 'the lead';
    const full = invite.lead.name ?? first;
    const ended = invite.ui_state === 'ended';
    const eventFull = formatEvent(ctx, true);
    const dateFull = formatEventDate(ctx?.event_date, true);
    const received = [source, agoText(invite.inquiry.received_at, now)].filter(Boolean).join(' · ');
    return (
      <CallBackdrop lead testID="invite-overlay">
        <View style={[s.fill, pad]}>
          <View style={s.badge}><View style={s.pulse} /><Text size={13} weight="800" color={C.yellowInk} style={{ letterSpacing: 1 }}>NEW LEAD</Text></View>
          <View style={{ marginTop: 34 }}><Initials name={full} size={116} bg="#FFFFFF" fg={C.redDeep} rings /></View>
          <Text variant="title" size={32} weight="800" color="#FFFFFF" align="center" testID="invite-lead" style={{ marginTop: 30 }}>{full}</Text>
          <Text size={17} color={C.softer} testID="invite-business" style={{ marginTop: 4 }}>{invite.business.name}</Text>
          <View style={s.leadCard} testID="invite-card">
            {eventFull ? <LeadRow icon="star" tint="#F8E9E6" ink="#8F3B35" label="Event" value={eventFull} /> : null}
            {dateFull ? <LeadRow icon="calendar" tint="#E4EEF6" ink="#1F5682" label="Date" value={dateFull} /> : null}
            <View style={[s.leadRow, (eventFull || dateFull) && { paddingTop: 10, borderTopWidth: 1, borderTopColor: '#F0EBE6' }]}>
              <Icon name="globe" size={16} color="#6B625E" />
              <Text size={13} color="#6B625E" testID="invite-inquiry">{received || 'New inquiry'}</Text>
            </View>
          </View>
          <View style={{ flex: 1 }} />
          <Text size={14} color={C.softer} align="center" testID="invite-status" style={{ marginBottom: 16, lineHeight: 20 }}>
            {ended ? (invite.outcome_text ?? 'This request has ended.') : `Answer and we’ll call ${first} for you.\n${first} sees your business number.`}
          </Text>
          {ended ? <Button title="Close" onPress={calls.dismissInvite} testID="invite-close" /> : (<>
            <View style={{ flexDirection: 'row', gap: 12, width: '100%' }}>
              <Pressable testID="invite-decline" accessibilityRole="button" accessibilityLabel="Not now" onPress={() => void calls.declineInvite()} style={[s.ans, { flex: 0, width: 64, backgroundColor: 'rgba(255,255,255,.16)' }]}>
                <Icon name="x" size={26} color="#FFFFFF" />
              </Pressable>
              <Pressable testID="invite-accept" accessibilityRole="button" onPress={() => void calls.acceptInvite()} style={[s.ans, { backgroundColor: C.accept }]}>
                <Icon name="phone" size={22} color="#FFFFFF" />
                <Text size={18} weight="800" color="#FFFFFF">{`Answer & call ${first}`}</Text>
              </Pressable>
            </View>
            <Text size={13} color="rgba(255,255,255,.75)" style={{ marginTop: 12 }}>Not now skips this call</Text>
          </>)}
        </View>
      </CallBackdrop>
    );
  }
  if (!calls || !call) return null;

  const who = call.name ?? call.phone ?? 'Unknown caller';
  const first = (call.name ?? '').split(/\s+/)[0] || 'them';
  const status = {
    idle: '', connecting: 'Connecting…', incoming: 'Incoming call', answering: 'Answering…', dialing: 'Connecting your phone…', ringing: `Calling ${call.name ?? call.phone ?? ''}…`,
    connected: elapsed ?? 'On call', ended: call.message ?? 'Call ended',
  }[call.phase];

  const sheet = notesOpen ? (
    <NotesSheet first={first === 'them' ? who : first} ctx={ctx} elapsed={elapsed} saving={saving} error={noteError} onSave={addNote} onClose={() => setNotesOpen(false)} onOpenContact={openContact} />
  ) : null;
  const toolRow = contactUid ? (
    <View style={s.tools}>
      <GlassButton testID="call-notes" icon="file-text" title="Notes" badge={ctx?.notes_count} onPress={() => setNotesOpen(true)} />
      <GlassButton testID="call-contact" icon="user" title="Contact" onPress={openContact} />
    </View>
  ) : null;

  if (away && call.phase !== 'ended') {
    // The call carries on while the contact is open: a bar at the top returns to it.
    return (
      <Pressable testID="call-return" accessibilityRole="button" accessibilityLabel="Return to call" onPress={() => setAway(false)}
        style={[s.returnBar, { paddingTop: top + 8 }]}>
        <Text size={14} weight="700" color="#FFFFFF">● {elapsed ?? status} · {who}</Text>
        <Text size={13} color={C.softer}>Tap to return to the call</Text>
      </Pressable>
    );
  }

  // ---- The call is over ---------------------------------------------------------------------------------------------------------
  if (call.phase === 'ended') {
    return (
      <CallBackdrop testID="call-overlay">
        <View style={[s.fill, pad]}>
          <LinePill name={lineName} />
          <View style={{ marginTop: 34 }}><Initials name={call.name} size={96} /></View>
          <Text variant="title" size={30} weight="800" color="#FFFFFF" align="center" testID="call-who" style={{ marginTop: 20 }}>{who}</Text>
          <Text size={16} weight="600" color={C.softer} align="center" testID="call-status" style={{ marginTop: 10 }}>{status}</Text>
          <View style={{ flex: 1 }} />
          <View style={{ gap: 12, width: '100%' }}>
            {call.callback ? <Button title={`Call ${call.callback.name ?? 'the lead'} back`} onPress={() => { const c = call.callback!; calls.dismiss(); void calls.place({ contact_uid: c.contact_uid }); }} testID="call-callback" /> : null}
            <Button title="Close" variant="secondary" onPress={() => { calls.dismiss(); calls.dismissInvite(); }} testID="call-close" />
          </View>
        </View>
      </CallBackdrop>
    );
  }

  // ---- Incoming call ------------------------------------------------------------------------------------------------------------
  if (call.phase === 'incoming') {
    const message = () => {
      const phone = call.phone;
      void calls.decline().then(() => { if (phone) pushScreen('NewConversation', { phone }); });
    };
    const remind = () => {
      void calls.decline();
      void scheduleReminder(call.name ?? call.phone ?? 'this caller', scope?.businessUid ?? null, contactUid);
    };
    return (
      <CallBackdrop testID="call-overlay">
        <View style={[s.fill, pad]}>
          <LinePill name={lineName} />
          <View style={{ marginTop: 34, transform: [{ scale: 0.8 }] }}><Initials name={call.name} size={116} rings /></View>
          <Text variant="title" size={32} weight="800" color="#FFFFFF" align="center" testID="call-who" style={{ marginTop: 14 }}>{who}</Text>
          {call.name && call.phone ? <Text size={17} color={C.soft} style={{ marginTop: 6 }}>{call.phone}</Text> : null}
          <Text size={15} weight="600" color={C.softer} testID="call-status" style={{ marginTop: 14 }}>{status}</Text>
          {!call.legReady ? <Text size={13} color={C.soft} style={{ marginTop: 4 }}>Connecting audio…</Text> : null}
          <View style={{ marginTop: 24, width: '100%' }}><InfoCard testID="call-info" rows={[stageRow, eventRow, dateRow]} /></View>
          <View style={{ flex: 1 }} />
          <View style={{ flexDirection: 'row', gap: 40, marginBottom: 24 }}>
            <Ctl testID="call-message" icon="message-circle" label="Message" onPress={message} disabled={!call.phone} />
            <Ctl testID="call-remind" icon="clock" label="Remind me" onPress={remind} />
          </View>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', width: '100%', paddingHorizontal: 28 }}>
            <BigButton testID="call-decline" kind="red" label="Decline" icon="phone-off" onPress={() => void calls.decline()} />
            <BigButton testID="call-answer" kind="green" label="Answer" icon="phone" disabled={!call.legReady} onPress={() => void calls.answer()} />
          </View>
        </View>
      </CallBackdrop>
    );
  }

  // ---- Calling the lead for you (answer-to-connect), and any call this person placed -----------------------------------------------
  const forLead = call.direction === 'outbound' && invite !== null && call.phase !== 'connected';
  const connected = call.phase === 'connected';
  const end = (
    <BigButton testID="call-end" kind="red" label={connected ? 'End call' : 'Cancel'} icon="phone-off" onPress={() => void calls.hangup()} />
  );
  const controls = (
    <View style={{ flexDirection: 'row', gap: 34, marginBottom: 34 }}>
      <Ctl testID="call-mute" icon={call.muted ? 'mic-off' : 'mic'} label={call.muted ? 'Muted' : 'Mute'} on={call.muted} onPress={() => calls.setMuted(!call.muted)} disabled={!connected && !forLead} />
      <Ctl testID="call-keypad" icon="grid" label="Keypad" on={keypad} onPress={() => setKeypad((k) => !k)} disabled={!connected} />
      {speakerSupported() ? <Ctl testID="call-speaker" icon="volume-2" label="Speaker" on={speaker} onPress={() => { setSpeaker(!speaker); setSpeakerphone(!speaker); }} /> : null}
    </View>
  );

  if (forLead) {
    const lead = invite.lead.name ?? call.name ?? 'the lead';
    const leadFirst = invite.lead.first_name ?? lead;
    const onYourPhone = call.phase === 'ringing';
    return (
      <CallBackdrop testID="call-overlay">
        <View style={[s.fill, pad]}>
          <View style={[s.badge, { backgroundColor: 'rgba(246,210,122,.18)' }]}><View style={[s.pulse, { backgroundColor: C.yellow }]} /><Text size={13} weight="800" color={C.yellow} style={{ letterSpacing: 1 }}>NEW LEAD</Text></View>
          <View style={s.prog}>
            <View style={s.pn}>
              <View style={[s.pd, { backgroundColor: onYourPhone ? C.accept : C.glass }]}><Icon name={onYourPhone ? 'check' : 'smartphone'} size={22} color="#FFFFFF" /></View>
              <Text size={13} weight="600" color={C.softer} align="center">{onYourPhone ? 'You’re on' : 'Your phone'}</Text>
            </View>
            <View style={s.dash} />
            <View style={s.pn}>
              <View style={[s.pd, { backgroundColor: C.red }]}><Initials name={lead} size={44} /></View>
              <Text size={13} weight="600" color={C.softer} align="center" testID="call-progress">{onYourPhone ? `Ringing ${leadFirst}` : 'Next'}</Text>
            </View>
          </View>
          <Text variant="title" size={32} weight="800" color="#FFFFFF" align="center" testID="call-who" style={{ marginTop: 44 }}>{`Calling ${leadFirst}…`}</Text>
          {call.phone ? <Text size={17} color={C.soft} style={{ marginTop: 6 }}>{call.phone}</Text> : null}
          <Text size={13} color={C.soft} align="center" testID="call-status" style={{ marginTop: 8 }}>{status}</Text>
          <View style={{ marginTop: 22, width: '100%' }}>
            <InfoCard testID="call-info" rows={[stageRow, eventRow, dateRow]} />
          </View>
          {toolRow}
          <View style={{ flex: 1 }} />
          {controls}
          {end}
        </View>
        {sheet}
      </CallBackdrop>
    );
  }

  // ---- In call (and the same layout while a call this person placed is connecting / ringing) -------------------------------------------
  return (
    <CallBackdrop testID="call-overlay">
      <View style={[s.fill, pad]}>
        <LinePill name={lineName} />
        <View style={s.who}>
          <Initials name={call.name} size={64} />
          <View style={{ flex: 1, gap: 2 }}>
            <Text size={24} weight="800" color="#FFFFFF" numberOfLines={1} testID="call-who">{who}</Text>
            <View style={{ flexDirection: 'row', gap: 6 }}>
              {connected ? <Text size={15} weight="600" color={C.online}>●</Text> : null}
              <Text size={15} weight="600" color={connected ? C.online : C.softer} testID="call-status" style={{ fontVariant: ['tabular-nums'] }}>{status}</Text>
            </View>
            {call.name && call.phone ? <Text size={13} color={C.soft}>{call.phone}</Text> : null}
          </View>
        </View>
        {keypad && connected ? (
          <View style={s.keypad}>
            <Text size={24} weight="600" color="#FFFFFF" align="center" style={{ minHeight: 34 }}>{typed}</Text>
            <View style={s.keys}>{KEYS.map((k) => (
              <Pressable key={k} accessibilityRole="button" accessibilityLabel={`Key ${k}`} onPress={() => { setTyped((x) => x + k); void calls.sendDtmf(k); }} style={s.key}>
                <Text size={26} weight="500" color="#FFFFFF">{k}</Text>
              </Pressable>
            ))}</View>
          </View>
        ) : (
          <View style={{ marginTop: 24, width: '100%' }}>
            <InfoCard testID="call-info" rows={[stageRow, eventRow, dateRow, sourceRow]} />
          </View>
        )}
        {toolRow}
        <View style={{ flex: 1 }} />
        {controls}
        {end}
      </View>
      {sheet}
    </CallBackdrop>
  );
}

function LeadRow({ icon, tint, ink, label, value }: { icon: 'star' | 'calendar'; tint: string; ink: string; label: string; value: string }) {
  return (
    <View style={s.leadRow}>
      <View style={[s.leadIc, { backgroundColor: tint }]}><Icon name={icon} size={18} color={ink} /></View>
      <View>
        <Text size={13} color="#6B625E">{label}</Text>
        <Text size={16} weight="700">{value}</Text>
      </View>
    </View>
  );
}

/** "Remind me": a local notification in half an hour that opens the caller's profile. Never throws: the call is already declined. */
async function scheduleReminder(who: string, businessUid: string | null, contactUid: string | null): Promise<void> {
  try {
    const data = businessUid && contactUid ? { v: 1, t: 'contact', b: businessUid, c: contactUid } : {};
    await Notifications.scheduleNotificationAsync({
      content: { title: `Call ${who} back`, body: 'You asked to be reminded about this call.', data },
      trigger: { type: Notifications.SchedulableTriggerInputTypes.TIME_INTERVAL, seconds: REMIND_AFTER_S },
    });
  } catch { /* no reminder: the person can still call back from Calls */ }
}

const s = StyleSheet.create({
  fill: { flex: 1, width: '100%', alignItems: 'center' },
  badge: { flexDirection: 'row', alignItems: 'center', gap: 7, height: 32, paddingHorizontal: 14, borderRadius: 16, backgroundColor: C.yellow },
  pulse: { width: 9, height: 9, borderRadius: 5, backgroundColor: C.yellowInk },
  leadCard: { marginTop: 26, width: '100%', borderRadius: 20, backgroundColor: '#FFFFFF', padding: 16, gap: 12, shadowColor: '#3C0F0C', shadowOpacity: 0.35, shadowRadius: 20, shadowOffset: { width: 0, height: 18 }, elevation: 10 },
  leadRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  leadIc: { width: 38, height: 38, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  ans: { flex: 1, height: 64, borderRadius: 32, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 10 },
  who: { flexDirection: 'row', alignItems: 'center', gap: 14, width: '100%', marginTop: 34 },
  tools: { flexDirection: 'row', gap: 10, width: '100%', marginTop: 12 },
  prog: { flexDirection: 'row', alignItems: 'center', gap: 10, width: '100%', justifyContent: 'center', marginTop: 60 },
  pn: { alignItems: 'center', gap: 8, width: 92 },
  pd: { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  dash: { flex: 1, height: 0, borderTopWidth: 2, borderStyle: 'dashed', borderColor: 'rgba(255,255,255,.55)', marginBottom: 26 },
  keypad: { width: '100%', marginTop: 12 },
  keys: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center' },
  key: { width: '33.33%', height: 54, alignItems: 'center', justifyContent: 'center' },
  returnBar: { position: 'absolute', top: 0, left: 0, right: 0, zIndex: 1000, elevation: 1000, backgroundColor: C.accept, paddingHorizontal: 16, paddingBottom: 10 },
});
