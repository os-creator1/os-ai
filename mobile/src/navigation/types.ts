import type { NavigatorScreenParams } from '@react-navigation/native';

/** Bottom tabs shown once a Business is selected. */
export type MainTabs = {
  Conversations: undefined;
  Calendar: undefined;
  Pipeline: undefined;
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
  AppointmentDetail: { uid: string; locationUid: string; textFailed?: boolean };
  Snippets: undefined;
  SnippetEdit: { uid?: string } | undefined;
  DayHours: { date?: string; weekday?: number };
  MyAvailability: undefined;
  NewAppointment: { date?: string; rescheduleUid?: string; locationUid?: string; bookingTypeName?: string; contact?: { uid: string; name: string | null; phone: string } } | undefined;
  OpportunityDetail: { uid: string };
  NewOpportunity: { pipelineUid?: string; contact?: { uid: string; name: string | null; phone: string } } | undefined;
  EmailThread: { key: string };
  NewConversation: { phone?: string } | undefined;
  AddContact: { phone?: string } | undefined;
  /** Development builds only: static previews of planned screens (src/gallery). */
  DesignGallery: undefined;
  DesignPreview: { id: string };
};
