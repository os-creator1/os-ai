/** How each server action is asked for on the phone. The server validates everything again; this is only the form. */
export type FieldSpec =
  | { name: string; label: string; type: 'choice'; options: { value: string; label: string }[]; optional?: boolean }
  | { name: string; label: string; type: 'number' | 'text' | 'reason'; optional?: boolean; hint?: string }
  | { name: string; label: string; type: 'account'; optional?: boolean }
  | { name: string; label: string; type: 'when'; optional?: boolean };

export type ActionSpec = { title: string; needsAccount?: boolean; fields: FieldSpec[] };

const TIERS = [{ value: 'core', label: 'Core' }, { value: 'growth', label: 'Growth' }, { value: 'agency', label: 'Agency' }];
const REASON: FieldSpec = { name: 'reason', label: 'Reason (kept in the audit history)', type: 'reason' };

export const actionSpecs: Record<string, ActionSpec> = {
  owner_set_trial: {
    title: 'Trial',
    needsAccount: true,
    fields: [
      { name: 'days', label: 'Days to add (negative shortens)', type: 'number', optional: true },
      { name: 'ends_on', label: 'Or set the end date (YYYY-MM-DD)', type: 'text', optional: true },
      { name: 'tier', label: 'Plan (only if the account has none)', type: 'choice', options: TIERS, optional: true },
      REASON,
    ],
  },
  owner_complimentary_access: {
    title: 'Complimentary access',
    needsAccount: true,
    fields: [
      { name: 'op', label: 'Change', type: 'choice', options: [{ value: 'grant', label: 'Grant' }, { value: 'revoke', label: 'Remove' }] },
      { name: 'days', label: 'Days (empty means no end date)', type: 'number', optional: true },
      { name: 'tier', label: 'Plan (only if the account has none)', type: 'choice', options: TIERS, optional: true },
      REASON,
    ],
  },
  owner_temporary_plan_access: {
    title: 'Temporary plan access',
    needsAccount: true,
    fields: [
      { name: 'tier', label: 'Give the features of', type: 'choice', options: TIERS },
      { name: 'days', label: 'For how many days', type: 'number' },
      REASON,
    ],
  },
  owner_set_module: {
    title: 'Module access',
    needsAccount: true,
    fields: [
      { name: 'state', label: 'Setting', type: 'choice', options: [{ value: 'enabled', label: 'Enabled' }, { value: 'disabled', label: 'Disabled' }, { value: 'default', label: 'Plan default' }] },
      { name: 'days', label: 'Days (empty means until changed)', type: 'number', optional: true },
      REASON,
    ],
  },
  owner_set_service: {
    title: 'Service switch',
    needsAccount: true,
    fields: [
      { name: 'state', label: 'Setting', type: 'choice', options: [{ value: 'off', label: 'Off' }, { value: 'on', label: 'On' }] },
      { name: 'days', label: 'When turning off: days (empty means until changed)', type: 'number', optional: true },
      REASON,
    ],
  },
  owner_change_plan: { title: 'Change plan', needsAccount: true, fields: [{ name: 'tier', label: 'New plan', type: 'choice', options: TIERS }, REASON] },
  owner_account_status: {
    title: 'Account status',
    needsAccount: true,
    fields: [{ name: 'op', label: 'Change', type: 'choice', options: [{ value: 'suspend', label: 'Suspend' }, { value: 'restore', label: 'Restore' }, { value: 'unlock', label: 'Unlock' }] }, REASON],
  },
  owner_business_status: {
    title: 'Business status',
    fields: [{ name: 'status', label: 'New status', type: 'choice', options: [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }] }, REASON],
  },
  owner_user_account: {
    title: 'User recovery',
    fields: [
      {
        name: 'op', label: 'Action', type: 'choice',
        options: [
          { value: 'password_reset', label: 'Send password reset' }, { value: 'resend_verification', label: 'Resend verification' },
          { value: 'revoke_sessions', label: 'Sign out everywhere' }, { value: 'suspend', label: 'Suspend' }, { value: 'reactivate', label: 'Reactivate' },
        ],
      },
      REASON,
    ],
  },
  owner_agency_link: {
    title: 'Agency assignment',
    needsAccount: true,
    fields: [
      { name: 'op', label: 'Change', type: 'choice', options: [{ value: 'assign', label: 'Assign to agency' }, { value: 'remove', label: 'Remove from agency' }] },
      { name: 'agency', label: 'Agency (for assigning)', type: 'account', optional: true },
      REASON,
    ],
  },
  owner_end_grant: { title: 'End temporary access', fields: [] },
  owner_announcement: {
    title: 'Send announcement',
    fields: [
      { name: 'op', label: 'When', type: 'choice', options: [{ value: 'test', label: 'Test on one phone' }, { value: 'publish', label: 'Send now' }, { value: 'schedule', label: 'Schedule' }, { value: 'cancel', label: 'Cancel it' }] },
      { name: 'test_email', label: 'For a test: the email of the person to notify', type: 'text', optional: true },
      { name: 'publish_at', label: 'Schedule time', type: 'when', optional: true },
    ],
  },
  owner_retry: { title: 'Retry', fields: [] },
};

/** Keeps what was filled in, typed for the server; empty optional fields are left out. */
export function buildArgs(spec: ActionSpec, values: Record<string, string>, fixed: Record<string, unknown>): { args: Record<string, unknown>; missing: string | null } {
  const args: Record<string, unknown> = { ...fixed };
  for (const field of spec.fields) {
    if (args[field.name] !== undefined) continue;
    const raw = (values[field.name] ?? '').trim();
    if (raw === '') {
      if (!field.optional) return { args, missing: field.label };
      continue;
    }
    if (field.type === 'number') {
      if (!/^-?\d+$/.test(raw)) return { args, missing: field.label };
      args[field.name] = Number(raw);
    } else if (field.type === 'when') {
      const at = new Date(raw.replace(' ', 'T'));
      if (Number.isNaN(at.getTime())) return { args, missing: `${field.label} (YYYY-MM-DD HH:MM)` };
      args[field.name] = at.toISOString();
    } else {
      args[field.name] = raw;
    }
  }
  return { args, missing: null };
}
