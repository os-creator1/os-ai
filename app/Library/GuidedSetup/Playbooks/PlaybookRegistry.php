<?php

namespace App\Library\GuidedSetup\Playbooks;

use LogicException;

final class PlaybookRegistry
{
    /** @var array<string, Playbook>|null */
    private ?array $all = null;

    /** @return array<string, Playbook> */
    public function all(): array
    {
        if ($this->all === null) {
            $this->all = [];

            foreach ((array) config('guided_setup.playbook_providers', [PlaybookLibrary::class]) as $class) {
                foreach (app($class)->playbooks() as $playbook) {
                    if (isset($this->all[$playbook->key])) {
                        throw new LogicException("Duplicate playbook key [{$playbook->key}].");
                    }

                    $this->all[$playbook->key] = $playbook;
                }
            }
        }

        return $this->all;
    }

    public function find(?string $key): ?Playbook
    {
        return $key === null ? null : ($this->all()[$key] ?? null);
    }

    /** The playbook whose keywords appear most; null when nothing points anywhere, so the owner is asked. */
    public function detect(string $text, int $minimum = 1): ?Playbook
    {
        $text = ' '.mb_strtolower($text).' ';
        $best = null;
        $bestScore = $minimum - 1;

        foreach ($this->all() as $playbook) {
            $score = 0;

            foreach ($playbook->keywords as $keyword) {
                // A longer phrase ("wedding photograph") says more than a single word ("photograph").
                $score += min(5, substr_count($text, $keyword)) * (str_contains(trim($keyword), ' ') ? 3 : 1);
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$playbook, $score];
            }
        }

        return $best;
    }
}
