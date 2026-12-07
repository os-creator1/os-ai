export type CallRow = {
  id: string; direction: 'inbound' | 'outbound'; status: 'requested' | 'initiated' | 'answered' | 'ended' | 'failed';
  ui_state: 'connecting' | 'ringing' | 'connected' | 'ended' | 'failed'; missed: boolean; duration_seconds: number | null; at: string | null;
  contact: { uid: string; name: string | null; phone: string } | null; number: string | null;
};
export type CallNumber = { id: string; number: string; primary: boolean };
