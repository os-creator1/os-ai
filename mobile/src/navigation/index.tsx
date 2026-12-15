import React, { useEffect } from 'react';
import { AppState } from 'react-native';
import * as Notifications from 'expo-notifications';
import { useOptionalCalls } from '../calling/CallManager';
import { onCallWake, wakeCalls } from '../calling/wake';
import { parseNotificationTarget } from '../notifications/target';
import { CommonActions, DefaultTheme, NavigationContainer, createNavigationContainerRef, type Theme } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { createBottomTabNavigator } from '@react-navigation/bottom-tabs';
import { useAuth } from '../auth/AuthContext';
import { AboutScreen } from '../screens/AboutScreen';
import { BusinessSelectorScreen } from '../screens/BusinessSelectorScreen';
import { CallsScreen } from '../screens/CallsScreen';
import { ContactProfileScreen } from '../screens/ContactProfileScreen';
import { ConversationDetailScreen } from '../screens/ConversationDetailScreen';
import { ConversationsScreen } from '../screens/ConversationsScreen';
import { AddContactScreen } from '../screens/AddContactScreen';
import { NewConversationScreen } from '../screens/NewConversationScreen';
import { EmailThreadScreen } from '../screens/EmailThreadScreen';
import { ActivityScreen } from '../screens/ActivityScreen';
import { NotificationPreferencesScreen } from '../screens/NotificationPreferencesScreen';
import { NotificationsExplainerScreen } from '../screens/NotificationsExplainerScreen';
import { CalendarScreen } from '../screens/CalendarScreen';
import { AppointmentDetailScreen } from '../screens/AppointmentDetailScreen';
import { NewAppointmentScreen } from '../screens/NewAppointmentScreen';
import { DayHoursScreen } from '../screens/DayHoursScreen';
import { SnippetsScreen } from '../screens/SnippetsScreen';
import { SnippetEditScreen } from '../screens/SnippetEditScreen';
import { MyAvailabilityScreen } from '../screens/MyAvailabilityScreen';
import { PipelineScreen } from '../screens/PipelineScreen';
import { OpportunityDetailScreen } from '../screens/OpportunityDetailScreen';
import { NewOpportunityScreen } from '../screens/NewOpportunityScreen';
import { LoginScreen } from '../screens/LoginScreen';
import { SessionRestoreErrorScreen } from '../screens/SessionRestoreErrorScreen';
import { SettingsScreen } from '../screens/SettingsScreen';
import { Loading } from '../screens/ui';
import { colors } from '../theme';
import type { NotificationTarget } from '../notifications/target';
import { NotificationRouter } from './NotificationRouter';
import { TabBar } from './TabBar';
import type { MainTabs, RootStack } from './types';
import { UnreadProvider } from './unread';

const Stack = createNativeStackNavigator<RootStack>();
const Tabs = createBottomTabNavigator<MainTabs>();
const navRef = createNavigationContainerRef<RootStack>();

const theme: Theme = {
  ...DefaultTheme,
  colors: { ...DefaultTheme.colors, primary: colors.brand, background: colors.background, card: colors.surface, text: colors.textPrimary, border: colors.border },
};

/** Re-asks the server what is ringing whenever the app comes to the foreground (a call push opens the app; the audio leg arrives from the client). */
export function CallPushWatcher() {
  const calls = useOptionalCalls();
  useEffect(() => {
    if (!calls) return;
    const sub = AppState.addEventListener('change', (s) => { if (s === 'active') void calls.checkIncoming(); });
    // A call / call-request push that arrives (or is tapped) while the app is running re-asks the server right away. The payload itself is
    // never trusted: only what the server then says is ringing or offered is shown.
    const wake = onCallWake(() => { void calls.checkIncoming(); });
    const recv = typeof Notifications.addNotificationReceivedListener === 'function'
      ? Notifications.addNotificationReceivedListener((n) => {
        const k = parseNotificationTarget(n.request.content.data)?.kind;
        if (k === 'call' || k === 'call_invite') void calls.checkIncoming();
      }) : null;
    void calls.checkIncoming();
    return () => { sub.remove(); wake(); recv?.remove(); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [calls?.line]);
  return null;
}

function openConversation(uid: string) {
  // Reset to [tabs on Conversations, this conversation]: a tap can switch Business, and a screen left open under the
  // previous Business must not survive beneath the new one (its API calls would now target the wrong tenant).
  if (navRef.isReady()) {
    navRef.dispatch(CommonActions.reset({
      index: 1,
      routes: [
        { name: 'Main', state: { routes: [{ name: 'Conversations' }] } },
        { name: 'ConversationDetail', params: { uid, title: 'Conversation' } },
      ],
    }));
  }
}

function openTarget(target: NotificationTarget) {
  // A call push opens no screen: the call overlay appears once the app re-asks the server what is ringing (see CallPushWatcher).
  if (!navRef.isReady() || target.kind === 'call' || target.kind === 'call_invite') { wakeCalls(); return; }
  // Same reset rule as conversations: nothing from the previous Business survives under the new one.
  const top = { name: 'Main' as const, state: { routes: [{ name: target.kind === 'appointment' ? 'Calendar' : target.kind === 'opportunity' ? 'Pipeline' : 'Conversations' }] } };
  const leaf =
    target.kind === 'appointment' && target.locationUid ? { name: 'AppointmentDetail' as const, params: { uid: target.uid, locationUid: target.locationUid } }
    : target.kind === 'contact' ? { name: 'ContactProfile' as const, params: { uid: target.uid } }
    : target.kind === 'opportunity' ? { name: 'OpportunityDetail' as const, params: { uid: target.uid } }
    : null;
  navRef.dispatch(CommonActions.reset({ index: leaf ? 1 : 0, routes: leaf ? [top, leaf] : [top] }));
}

/** Conversations · Calls · Settings. Each tab root draws its own large-title header (as in the design). */
export function MainTabsNavigator() {
  const { business } = useAuth();
  // Older servers omit these flags: a missing flag means the module is unavailable, never available.
  const calendar = business?.features.calendar === true;
  const pipeline = business?.features.opportunities === true;
  return (
    <UnreadProvider>
      <Tabs.Navigator tabBar={(props) => <TabBar {...props} />} screenOptions={{ headerShown: false }}>
        <Tabs.Screen name="Conversations" component={ConversationsScreen} />
        {calendar ? <Tabs.Screen name="Calendar" component={CalendarScreen} /> : null}
        {pipeline ? <Tabs.Screen name="Pipeline" component={PipelineScreen} /> : null}
        <Tabs.Screen name="Calls" component={CallsScreen} />
        <Tabs.Screen name="Settings" component={SettingsScreen} />
      </Tabs.Navigator>
    </UnreadProvider>
  );
}

export function Navigation() {
  const { ready, restoreError, retryRestore, discardStoredSession, signedIn, scope } = useAuth();
  if (!ready) return <Loading />;
  if (restoreError) {
    return <SessionRestoreErrorScreen message={restoreError} onRetry={retryRestore} onSignInAgain={discardStoredSession} />;
  }

  return (
    <NavigationContainer ref={navRef} theme={theme}>
      <CallPushWatcher />
      <NotificationRouter openConversation={openConversation} openTarget={openTarget} />
      <Stack.Navigator screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.background } }}>
        {!signedIn ? (
          <Stack.Screen name="Login" component={LoginScreen} />
        ) : !scope ? (
          <Stack.Screen name="BusinessSelector" component={BusinessSelectorScreen} />
        ) : (
          <>
            <Stack.Screen name="Main" component={MainTabsNavigator} />
            <Stack.Screen name="ConversationDetail" component={ConversationDetailScreen} getId={({ params }) => params.uid} />
            <Stack.Screen name="ContactProfile" component={ContactProfileScreen} />
            <Stack.Screen name="About" component={AboutScreen} />
            <Stack.Screen name="Activity" component={ActivityScreen} />
            <Stack.Screen name="NotificationPreferences" component={NotificationPreferencesScreen} />
            <Stack.Screen name="NotificationsExplainer" component={NotificationsExplainerScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="AppointmentDetail" component={AppointmentDetailScreen} />
            <Stack.Screen name="NewAppointment" component={NewAppointmentScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="DayHours" component={DayHoursScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="Snippets" component={SnippetsScreen} />
            <Stack.Screen name="SnippetEdit" component={SnippetEditScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="MyAvailability" component={MyAvailabilityScreen} />
            <Stack.Screen name="OpportunityDetail" component={OpportunityDetailScreen} />
            <Stack.Screen name="NewOpportunity" component={NewOpportunityScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="EmailThread" component={EmailThreadScreen} />
            <Stack.Screen name="AddContact" component={AddContactScreen} options={{ presentation: 'modal' }} />
            <Stack.Screen name="NewConversation" component={NewConversationScreen} options={{ presentation: 'modal' }} />
            {__DEV__ ? (
              <>
                {/* Required lazily so release bundles never include the gallery or its fake data. */}
                <Stack.Screen name="DesignGallery" getComponent={() => require('../gallery/GalleryScreens').DesignGalleryScreen} />
                <Stack.Screen name="DesignPreview" getComponent={() => require('../gallery/GalleryScreens').DesignPreviewScreen} />
              </>
            ) : null}
          </>
        )}
      </Stack.Navigator>
    </NavigationContainer>
  );
}
