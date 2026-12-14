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
    /** A message that is only an apology for being slow, a thank-you, or laughter. Never a stop, a yes or a question. */
    private const COURTESY = '/^(?:(?:sorry|apologies|my bad|oops)\b[^?]*\b(?:late|delay|delayed|slow|slowly|missed|miss|getting back|get back|reply|replying|respond|responding)\b[^?]*|(?:thanks|thank you|thx|ty)(?:\s+so much|\s+a lot)?|no worries|lol|haha+)[\s.!,]*$/iu';

    /** @param Collection<int, AgencyProspectMessage> $rows oldest first */
    private function __construct(public readonly Collection $rows, public readonly int $leaderId)
    {
    }

    /**
     * The unanswered inbound rows of the member (of the member's own Workspace only) up to and including `$leaderId`, oldest first;
     * null when `$leaderId` is not itself unanswered.
     */
    public static function through(int $memberId, int $workspaceId, int $leaderId): ?self
    {
        $rows = AgencyProspectMessage::query()
            ->where('campaign_member_id', $memberId)
            ->where('workspace_id', $workspaceId)
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->where('status', '!=', OutreachInboundLedger::STATUS_HANDLED)
            ->where('id', '<=', $leaderId)
            ->orderBy('id')
            ->get();

        return $rows->contains('id', $leaderId) ? new self($rows, $leaderId) : null;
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

        foreach ($this->rows as $row) {
            $class = OutreachStopClassifier::classify((string) $row->body);

            if ($rank[$class] > $rank[$strongest]) {
                $strongest = $class;
            }
        }

        return $strongest;
    }

    public function classification(bool $linkRepeatUsed = false): OutreachClassification
    {
        $body = $this->body();

        return new OutreachClassification(
            $this->stop(),
            OutreachIntentClassifier::classify($body),
            OutreachIntentClassifier::isSchedulingReply($body),
            $linkRepeatUsed,
        );
    }

    public function endsNegative(): bool
    {
        $parts = $this->substantive();

        return $parts !== [] && OutreachStepTone::isBareNegative((string) end($parts));
    }

    /** The newest row, carrying the group's text, for code that reads one inbound (scheduler, unanswered queue). In memory only. */
    public function asSingleInbound(): AgencyProspectMessage
    {
        /** @var AgencyProspectMessage $leader */
        $leader = clone $this->rows->firstWhere('id', $this->leaderId);
        $leader->setAttribute('body', $this->body());

        return $leader;
    }

    public static function isCourtesy(string $body): bool
    {
        return preg_match(self::COURTESY, trim($body)) === 1;
    }
}
