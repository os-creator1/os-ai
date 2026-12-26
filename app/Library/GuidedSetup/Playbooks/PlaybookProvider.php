<?php

namespace App\Library\GuidedSetup\Playbooks;

/** Add an industry by implementing this and listing the class in config('guided_setup.playbook_providers'). */
interface PlaybookProvider
{
    /** @return list<Playbook> */
    public function playbooks(): array;
}
