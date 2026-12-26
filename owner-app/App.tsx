import { Ionicons } from '@expo/vector-icons';
import { createBottomTabNavigator } from '@react-navigation/bottom-tabs';
import { DarkTheme, DefaultTheme, NavigationContainer } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { StatusBar } from 'expo-status-bar';
import React from 'react';
import { ActivityIndicator, View } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AccountDetailScreen } from './src/screens/AccountDetail';
import { AlertsScreen, AlertSettingsScreen } from './src/screens/Alerts';
import { AccountsScreen } from './src/screens/Accounts';
import { ActionScreen } from './src/screens/ActionForm';
import { ActionsScreen } from './src/screens/Actions';
import { AnnouncementEditScreen, AnnouncementsScreen } from './src/screens/Announcements';
import { AssistantScreen } from './src/screens/Assistant';
import { EnrollScreen, LockScreen } from './src/screens/Enroll';
import { HealthScreen } from './src/screens/Health';
import { InsightsScreen } from './src/screens/Insights';
import { PlanPreviewScreen } from './src/screens/PlanPreview';
import { MetricScreen, RecordsScreen } from './src/screens/Metric';
import { AuditScreen, DevicesScreen, MoreScreen } from './src/screens/More';
import { OverviewScreen } from './src/screens/Overview';
import { SessionProvider, useSession } from './src/session';
import { ThemeProvider, useTheme } from './src/theme';

const Stack = createNativeStackNavigator();
const Tab = createBottomTabNavigator();

const ICONS = { Overview: 'stats-chart', Accounts: 'people', Actions: 'flash', Health: 'pulse', More: 'ellipsis-horizontal' } as const;

function Tabs() {
  const { t } = useTheme();
  return (
    <Tab.Navigator screenOptions={({ route }) => ({
      tabBarActiveTintColor: t.link,
      tabBarInactiveTintColor: t.mute,
      tabBarStyle: { backgroundColor: t.card2, borderTopColor: t.line },
      tabBarIcon: ({ color, size }) => <Ionicons name={ICONS[route.name as keyof typeof ICONS]} color={color} size={size} />,
    })}>
      <Tab.Screen name="Overview" component={OverviewScreen} />
      <Tab.Screen name="Accounts" component={AccountsScreen} />
      <Tab.Screen name="Actions" component={ActionsScreen} />
      <Tab.Screen name="Health" component={HealthScreen} />
      <Tab.Screen name="More" component={MoreScreen} />
    </Tab.Navigator>
  );
}

function Root() {
  const { phase } = useSession();
  const { t } = useTheme();
  const base = t.dark ? DarkTheme : DefaultTheme;
  const navTheme = { ...base, colors: { ...base.colors, background: t.bg, card: t.card2, text: t.ink, border: t.line, primary: t.link } };

  return (
    <View style={{ flex: 1, backgroundColor: t.bg }}>
      <StatusBar style={t.dark ? 'light' : 'dark'} />
      {phase === 'starting' ? <ActivityIndicator style={{ flex: 1 }} color={t.brand} /> : null}
      {phase === 'signed_out' ? <EnrollScreen /> : null}
      {phase === 'locked' ? <LockScreen /> : null}
      {phase === 'ready' ? (
        <NavigationContainer theme={navTheme}>
          <Stack.Navigator>
            <Stack.Screen name="Tabs" component={Tabs} options={{ headerShown: false }} />
            <Stack.Screen name="Account" component={AccountDetailScreen} />
            <Stack.Screen name="PlanPreview" component={PlanPreviewScreen} options={{ title: 'Plan change preview' }} />
            <Stack.Screen name="Insights" component={InsightsScreen} options={{ title: 'Business insights' }} />
            <Stack.Screen name="Action" component={ActionScreen} options={{ title: 'Change' }} />
            <Stack.Screen name="Metric" component={MetricScreen} options={({ route }: any) => ({ title: route.params.label })} />
            <Stack.Screen name="Records" component={RecordsScreen} options={({ route }: any) => ({ title: route.params.label })} />
            <Stack.Screen name="Announcements" component={AnnouncementsScreen} />
            <Stack.Screen name="AnnouncementEdit" component={AnnouncementEditScreen} options={{ title: 'Announcement' }} />
            <Stack.Screen name="Assistant" component={AssistantScreen} />
            <Stack.Screen name="Alerts" component={AlertsScreen} />
            <Stack.Screen name="AlertSettings" component={AlertSettingsScreen} options={{ title: 'Alert settings' }} />
            <Stack.Screen name="Audit" component={AuditScreen} options={{ title: 'Audit history' }} />
            <Stack.Screen name="Devices" component={DevicesScreen} options={{ title: 'Registered devices' }} />
          </Stack.Navigator>
        </NavigationContainer>
      ) : null}
    </View>
  );
}

export default function App() {
  return (
    <SafeAreaProvider>
      <ThemeProvider>
        <SessionProvider>
          <Root />
        </SessionProvider>
      </ThemeProvider>
    </SafeAreaProvider>
  );
}
