<?php

namespace App\Library\AgencyOutreach;

use App\Models\AgencyProspectMessage;
use Illuminate\Support\Collection;

/**
 * Every still-unanswered inbound message of ONE prospect conversation, read as one reply.
 *
 * A prospect who sends several texts inside the reply delay gets ONE answer, written from all
 * of them in the order they arrived, not an answer to whichever came last. Each message keeps
 * its own ledger row and due moment; the responder for the NEWEST pending row owns the group
 * (an older row's job stands down), answers once under that newest row's reply key, and marks
 * every row of the group handled together. The group is a read of the ledger, never stored.
 *
 * What the group decides:
 *   body()           the meaningful text, oldest first. A bare courtesy such as "Sorry for the late
 *                    reply" or "Thanks!" is left out whenever something substantive was said, so it
 *                    can neither erase an earlier yes nor an earlier question. When EVERYTHING is a
 *                    courtesy the whole text is used, exactly as a single message would be.
 *   stop()           the strongest stop class of ANY message (opt-out > hard no > soft no).
 *   endsNegative()   the LAST substantive message is a plain "no": a later correction wins over an
 *                    earlier yes, and a later yes wins over an earlier plain no.
 */
final class OutreachInboundGroup
{
    /** Words a bare apology for being slow may consist of; any other word means the message says something else. */
    private const APOLOGY_WORDS = ['sorry', 'apologies', 'apologize', 'apologise', 'my', 'bad', 'oops', 'so', 'very', 'really', 'truly', 'for', 'the', 'a', 'about', 'that', 'being', 'this', 'late', 'delay', 'delayed', 'slow', 'slowly', 'reply', 'replying', 'response', 'respond', 'responding', 'text', 'message', 'getting', 'get', 'back', 'to', 'you', 'i', 'im', 'am', 'was', 'it', 'again', 'long', 'took', 'wait', 'waiting'];

    private const THANKS_WORDS = ['thanks', 'thank', 'thx', 'ty', 'you', 'so', 'much', 'a', 'lot', 'very'];

    /** The words of an apology that names the delay; one of these must be present. */
    private const DELAY_WORDS = ['late', 'delay', 'delayed', 'slow', 'slowly', 'reply', 'replying', 'response', 'respond', 'responding', 'getting', 'get', 'back', 'wait', 'waiting', 'long', 'took'];

    /** @param Collection<int, AgencyProspectMessage> $rows oldest first */
    private function __construct(public readonly Collection $rows, public readonly int $leaderId)
    {
    }

    /**
     * The unanswered inbound rows of the member (of the member's own Workspace only) up to and including `$leaderId`, oldest first;
     * null when `$leaderId` is not itself unanswered. `$notBefore` is the moment of the owner's latest manual reply: a message
     * the owner already answered by hand belongs to an earlier turn and is never part of the group.
     */
    public static function through(int $memberId, int $workspaceId, int $leaderId, ?\Illuminate\Support\Carbon $notBefore = null): ?self
    {
        $rows = AgencyProspectMessage::query()
            ->where('campaign_member_id', $memberId)
            ->where('workspace_id', $workspaceId)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->where('status', '!=', OutreachInboundLedger::STATUS_HANDLED)
            ->where('id', '<=', $leaderId)
            ->when($notBefore !== null, fn ($q) => $q->where('created_at', '>=', $notBefore))
            ->orderBy('id')
            ->get();

        return $rows->contains('id', $leaderId) ? new self($rows, $leaderId) : null;
    }

    /**
     * This message must not be answered by ITS responder any more: it was already answered (marked handled by a newer
     * responder that took the whole group while this one was still composing), or a newer message is waiting.
     */
    public static function supersededFor(int $memberId, int $workspaceId, int $inboundId): bool
    {
        $status = AgencyProspectMessage::query()->whereKey($inboundId)->value('status');

        return $status === OutreachInboundLedger::STATUS_HANDLED || self::newerPendingExists($memberId, $workspaceId, $inboundId);
    }

    /** A newer unanswered inbound row exists: ITS responder answers the whole group, not this one. */
    public static function newerPendingExists(int $memberId, int $workspaceId, int $inboundId): bool
    {
        return AgencyProspectMessage::query()
            ->where('campaign_member_id', $memberId)
            ->where('workspace_id', $workspaceId)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->where('status', '!=', OutreachInboundLedger::STATUS_HANDLED)
            ->where('id', '>', $inboundId)
            ->exists();
    }

    /** @return list<int> */
    public function ids(): array
    {
        return $this->rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @return list<string> the meaningful message bodies, oldest first */
    public function substantive(): array
    {
        $all = $this->rows->map(static fn (AgencyProspectMessage $row): string => trim((string) $row->body))->filter(static fn (string $b): bool => $b !== '')->values()->all();
        $kept = array_values(array_filter($all, static fn (string $b): bool => ! self::isCourtesy($b)));

        return $kept === [] ? $all : $kept;
    }

    public function body(): string
    {
        return implode("\n", $this->substantive());
    }

    public function stop(): string
    {
        $rank = [OutreachStopClassifier::NONE => 0, OutreachStopClassifier::REJECTED_SOFT => 1, OutreachStopClassifier::REJECTED_HARD => 2, OutreachStopClassifier::OPT_OUT => 3];
        $strongest = OutreachStopClassifier::NONE;

        $softAt = null;

        foreach ($this->rows->values() as $i => $row) {
            $class = OutreachStopClassifier::classify((string) $row->body);

            if ($class === OutreachStopClassifier::REJECTED_SOFT) {
                $softAt = $i;
            }

            if ($rank[$class] > $rank[$strongest]) {
                $strongest = $class;
            }
        }

        // A polite "no" followed, in the same turn, by a question, a request to talk or an agreement ("we're busy" ... "but what do you
        // charge?") is a correction, not a rejection: the later message is read with it. Opt-outs and plain "not interested" stand.
        if ($strongest === OutreachStopClassifier::REJECTED_SOFT && $softAt !== null) {
            foreach ($this->rows->values()->slice($softAt + 1) as $later) {
                if (OutreachRejectionClassifier::isEngaged((string) $later->body) || OutreachRejectionClassifier::affirms((string) $later->body)) {
                    return OutreachStopClassifier::NONE;
                }
            }
        }

        return $strongest;
    }

    public function classification(bool $linkRepeatUsed = false): OutreachClassification
    {
        $body = $this->body();
        $stop = $this->stop();

        // Uncertainty is judged on the whole grouped reply: a later question or agreement clears an earlier weak signal.
        $detected = OutreachRejectionClassifier::detect($body);
        $uncertain = $detected['verdict'] === OutreachRejectionClassifier::UNCERTAIN;
        $rule = $detected['rule'];

        return new OutreachClassification(
            $stop,
            OutreachIntentClassifier::classify($body),
            OutreachIntentClassifier::isSchedulingReply($body),
            $linkRepeatUsed,
            $stop === OutreachStopClassifier::NONE && $uncertain,
            $rule,
        );
    }

    public function endsNegative(): bool
    {
        $parts = $this->substantive();

        return $parts !== [] && OutreachStepTone::isBareNegative((string) end($parts));
    }

    /** The newest meaningful row: the last one that is not a bare courtesy (the newest row when all of them are). */
    private function latestRow(): AgencyProspectMessage
    {
        $meaningful = $this->rows->reject(static fn (AgencyProspectMessage $row): bool => self::isCourtesy((string) $row->body) || trim((string) $row->body) === '');

        return $meaningful->isNotEmpty() ? $meaningful->last() : $this->rows->last();
    }

    /** The newest meaningful message alone: what a later correction ("Actually 4pm") or a new time is read from. */
    public function latest(): string
    {
        return trim((string) $this->latestRow()->body);
    }

    /** Every meaningful message BEFORE the newest one, oldest first. */
    public function earlier(): string
    {
        return implode("\n", array_slice($this->substantive(), 0, -1));
    }

    /**
     * The newest row carrying only the newest meaningful message, for the scheduler, which reads ONE message
     * (a time, a yes, an email) at the time it was sent. Flattening the group would let an earlier "3pm" beat a later "Actually 4pm".
     * In memory only: nothing is saved.
     */
    public function asSchedulingInbound(): AgencyProspectMessage
    {
        /** @var AgencyProspectMessage $leader */
        $leader = clone $this->rows->firstWhere('id', $this->leaderId);
        $source = $this->latestRow();

        // The words AND the moment they were written: "Monday at 3pm" is relative to when it was SENT, not to a later "Thanks!".
        $leader->setAttribute('body', trim((string) $source->body));
        $leader->setAttribute('created_at', $source->created_at);

        return $leader;
    }

    /**
     * True only for a BARE courtesy: an apology for the delay, a thank-you, "no worries", laughter. Every word must
     * belong to the courtesy vocabulary, so anything appended ("..., how much does it cost", "..., wrong number",
     * "... call me at 5") makes the message substantive and it is kept whole.
     */
    public static function isCourtesy(string $body): bool
    {
        $text = mb_strtolower(trim($body));
        $text = str_replace(["'", "\u{2019}", "\u{2018}", '`'], '', $text);
        $text = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');

        if ($text === '') {
            return false;
        }

        if (in_array($text, ['no worries', 'lol', 'haha', 'hahaha', 'hahah'], true)) {
            return true;
        }

        $words = explode(' ', $text);

        if (array_diff($words, self::THANKS_WORDS) === [] && in_array($words[0], ['thanks', 'thank', 'thx', 'ty'], true)) {
            return true;
        }

        return in_array($words[0], ['sorry', 'apologies', 'apologize', 'apologise', 'my', 'oops', 'so', 'im', 'i'], true)
            && array_diff($words, self::APOLOGY_WORDS) === []
            && array_intersect($words, self::DELAY_WORDS) !== []
            && array_intersect($words, ['sorry', 'apologies', 'apologize', 'apologise', 'bad', 'oops']) !== [];
    }
}
