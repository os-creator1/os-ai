export type Person = { uid: string; name: string | null; phone: string };
export type Stage = { uid: string; name: string };
export type Pipeline = { uid: string; name: string; stages: Stage[] };
export type DealStatus = 'open' | 'won' | 'lost';
export type DealCard = { uid: string; title: string; value: string | null; value_minor: number; status: DealStatus; contact_status: string | null; stage_entered_at: string | null; contact: Person | null };
export type BoardColumn = { key: string; name: string; count: number; label: string; cards: DealCard[] };
export type Board = { pipeline: { uid: string; name: string } | null; currency: string | null; total: number; columns: BoardColumn[] };
export type DealHistory = { event: string; from_stage: string | null; to_stage: string | null; actor: string | null; at: string | null };
export type Deal = {
  uid: string; title: string; value: string | null; value_input: string; currency: string | null; status: DealStatus; contact_status: string | null; lost_reason: string | null;
  pipeline: { uid: string; name: string } | null; stage: Stage | null; stages: Stage[]; stage_entered_at: string | null; created_at: string | null;
  contact: Person | null; history: DealHistory[];
};
