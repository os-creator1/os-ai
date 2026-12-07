import type { NavigatorScreenParams } from '@react-navigation/native';

/** Bottom tabs shown once a Business is selected. */
export type MainTabs = {
  Conversations: undefined;
  Calls: undefined;
  Settings: undefined;
};

export type RootStack = {
  Login: undefined;
  BusinessSelector: undefined;
  Main: NavigatorScreenParams<MainTabs> | undefined;
  ConversationDetail: { uid: string; title: string };
  ContactProfile: { uid: string };
  About: undefined;
  Activity: undefined;
  NotificationPreferences: undefined;
  NotificationsExplainer: undefined;
  AppointmentDetail: { uid: string; locationUid: string };
  EmailThread: { key: string };
  NewConversation: { phone?: string } | undefined;
  /** Development builds only: static previews of planned screens (src/gallery). */
  DesignGallery: undefined;
  DesignPreview: { id: string };
};
