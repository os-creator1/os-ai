<?php

namespace App\Library\AgencyOutreach;

use App\Models\AgencyOutreachTemplate;
use App\Models\AgencyProspectCampaign;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Saved Outreach campaign templates: the one reader/writer, always scoped to the owning Workspace.
 *
 * A template is a name, a reply mode and a copy of the message settings. A campaign made from it gets
 * its OWN copy (`script_snapshot`), so editing or renaming a template later never touches a campaign.
 * Only message settings are copied; approved answers, the booking link, the AI switch and the pause
 * switch are read live from the Workspace so they stay effective after launch.
 */
final class OutreachTemplateManager
{
    /** Copied into a campaign (everything except the opener, which is the campaign's own `opening_message`). */
    public const SNAPSHOT_FIELDS = ['message_1', 'message_2', 'message_3', 'followup_message', 'followup_enabled', 'follow_up_delay_hours', 'sequence_steps'];

    public const MODES = [AgencyProspectCampaign::REPLY_AUTOMATED, AgencyProspectCampaign::REPLY_OPENER_ONLY];

    private const MAX_NAME = 120;

    /** The Workspace's current automated sequence as template settings (what existing campaigns already use). */
    public static function currentSettings(Workspace $workspace): array
    {
        $script = OutreachScript::forWorkspace($workspace);
        $sequence = OutreachSequence::forWorkspace($workspace);
        $raw = $script->settings()?->sequence_steps;

        return [
            'opening_message' => $sequence->enabledSteps()[0]['body'] ?? $script->get('message_1'),
            'message_1' => $script->get('message_1'),
            'message_2' => $script->get('message_2'),
            'message_3' => $script->get('message_3'),
            'followup_message' => $script->get('followup_message'),
            'followup_enabled' => $script->followUpEnabled(),
            'follow_up_delay_hours' => $script->followUpDelayHours(),
            'sequence_steps' => is_array($raw) ? OutreachSequence::normalise($raw) : null,
        ];
    }

    /** What a campaign stores as its own copy. */
    public static function snapshotOf(array $settings): array
    {
        $current = array_intersect_key($settings, array_flip(self::SNAPSHOT_FIELDS));

        return $current + ['sequence_steps' => null];
    }

    /** @return array<string, mixed> the follow-up chain as the owner sees it: text of every automated message after the opener */
    public static function followUps(array $settings): array
    {
        $steps = $settings['sequence_steps'] ?? null;

        if (is_array($steps)) {
            $enabled = array_values(array_filter(OutreachSequence::normalise($steps), fn ($s) => $s['enabled']));

            return array_map(fn ($s) => [
                'body' => $s['body'],
                'when' => $s['advance_on'] === OutreachSequence::TIME ? 'After ' . $s['delay_hours'] . 'h with no reply' : 'When they reply',
            ], array_slice($enabled, 1));
        }

        $out = [
            ['body' => (string) ($settings['message_2'] ?? ''), 'when' => 'When they reply'],
            ['body' => (string) ($settings['message_3'] ?? ''), 'when' => 'When they reply again'],
        ];

        if ($settings['followup_enabled'] ?? true) {
            $out[] = ['body' => (string) ($settings['followup_message'] ?? ''), 'when' => 'After ' . (int) ($settings['follow_up_delay_hours'] ?? 24) . 'h with no reply'];
        }

        return array_values(array_filter($out, fn ($f) => trim($f['body']) !== ''));
    }

    public function find(Workspace $workspace, string $uid): ?AgencyOutreachTemplate
    {
        return AgencyOutreachTemplate::query()
            ->where('workspace_id', (int) $workspace->id)
            ->where('uid', $uid)
            ->first();
    }

    /** @return \Illuminate\Support\Collection<int, AgencyOutreachTemplate> */
    public function all(Workspace $workspace)
    {
        return AgencyOutreachTemplate::query()->where('workspace_id', (int) $workspace->id)->orderBy('name')->orderBy('id')->get();
    }

    /** "Save my current setup": a named copy of what the Workspace's campaigns use today. */
    public function saveCurrent(Workspace $workspace, string $name, string $mode = AgencyProspectCampaign::REPLY_AUTOMATED): AgencyOutreachTemplate
    {
        return AgencyOutreachTemplate::create([
            'workspace_id' => (int) $workspace->id,
            'name' => $this->name($name),
            'reply_mode' => $this->mode($mode),
            'settings' => self::currentSettings($workspace),
        ]);
    }

    public function duplicate(Workspace $workspace, AgencyOutreachTemplate $template): AgencyOutreachTemplate
    {
        $this->assertOwned($workspace, $template);

        return AgencyOutreachTemplate::create([
            'workspace_id' => (int) $workspace->id,
            'name' => mb_substr('Copy of ' . $template->name, 0, self::MAX_NAME),
            'reply_mode' => $template->reply_mode,
            'settings' => $template->settings,
        ]);
    }

    public function rename(Workspace $workspace, AgencyOutreachTemplate $template, string $name): AgencyOutreachTemplate
    {
        $this->assertOwned($workspace, $template);
        $template->update(['name' => $this->name($name)]);

        return $template;
    }

    /** @param array<string, mixed> $input */
    public function update(Workspace $workspace, AgencyOutreachTemplate $template, array $input): AgencyOutreachTemplate
    {
        $this->assertOwned($workspace, $template);

        $template->update([
            'name' => array_key_exists('name', $input) ? $this->name((string) $input['name']) : $template->name,
            'reply_mode' => array_key_exists('reply_mode', $input) ? $this->mode((string) $input['reply_mode']) : $template->reply_mode,
            'settings' => self::validatedSettings($input, (array) $template->settings),
        ]);

        return $template->fresh();
    }

    /**
     * Validate posted message settings over a base. Only the known fields are read; sequence steps can be
     * reworded, re-timed or switched off but keep their ids (a campaign's progress is tracked by id).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validatedSettings(array $input, array $base): array
    {
        $settings = $base;
        $errors = [];

        foreach (['opening_message', 'message_1', 'message_2', 'message_3', 'followup_message'] as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $text = OutreachScriptTokens::canonicalise(trim((string) $input[$field]));

            if (mb_strlen($text) > 1600) {
                $errors[$field] = 'Keep each message under 1600 characters.';
            } elseif ($field === 'opening_message' && $text === '') {
                $errors[$field] = 'Write the first text.';
            } else {
                $settings[$field] = $text;
            }
        }

        if (array_key_exists('followup_enabled', $input) || array_key_exists('_followup_present', $input)) {
            $settings['followup_enabled'] = filter_var($input['followup_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('follow_up_delay_hours', $input)) {
            $hours = filter_var($input['follow_up_delay_hours'], FILTER_VALIDATE_INT);

            if ($hours === false || $hours < 1 || $hours > 168) {
                $errors['follow_up_delay_hours'] = 'Choose a follow-up delay between 1 and 168 hours.';
            } else {
                $settings['follow_up_delay_hours'] = $hours;
            }
        }

        if (array_key_exists('sequence_steps', $input) && is_array($base['sequence_steps'] ?? null)) {
            $known = array_column($base['sequence_steps'], null, 'id');
            $posted = [];

            foreach ((array) $input['sequence_steps'] as $step) {
                if (is_array($step) && isset($known[$step['id'] ?? ''])) {
                    $posted[$step['id']] = $step + ['advance_on' => $known[$step['id']]['advance_on']];
                }
            }

            $merged = [];

            foreach ($base['sequence_steps'] as $existing) {
                $step = $posted[$existing['id']] ?? $existing;
                // Which step is a reply step and which is a timer is structure, not wording: it never changes here.
                $step['advance_on'] = $existing['advance_on'];
                $merged[] = $step;
            }

            [$steps, $stepErrors] = OutreachScriptManager::steps($merged);
            $errors += $stepErrors;
            $settings['sequence_steps'] = $steps;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $settings;
    }

    private function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw ValidationException::withMessages(['name' => 'Give the template a name of up to ' . self::MAX_NAME . ' characters.']);
        }

        return $name;
    }

    private function mode(string $mode): string
    {
        if (! in_array($mode, self::MODES, true)) {
            throw ValidationException::withMessages(['reply_mode' => 'Choose how replies are handled.']);
        }

        return $mode;
    }

    private function assertOwned(Workspace $workspace, AgencyOutreachTemplate $template): void
    {
        if ((int) $template->workspace_id !== (int) $workspace->id) {
            abort(404);
        }
    }
}
