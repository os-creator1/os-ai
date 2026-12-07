export type ActivityCategory = 'automations' | 'bookings' | 'payments' | 'leads' | 'failures';
export type ActivityTarget =
  | { type: 'conversation'; uid: string }
  | { type: 'appointment'; uid: string; location_uid: string }
  | { type: 'contact'; uid: string }
  | null;
export type ActivityItem = {
  key: string; category: ActivityCategory; icon: string; title: string; subtitle: string; at: string; unread: boolean; target: ActivityTarget;
};
export type PrefKey = 'new_messages' | 'only_assigned' | 'automation_activity' | 'failures' | 'new_bookings' | 'payments' | 'new_leads';
export type Preferences = Record<PrefKey, boolean>;
