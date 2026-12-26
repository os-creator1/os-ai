<?php

namespace App\Library\Assistant\Insights;

/** One recommended thing to do, optionally tied to a capability the customer can prepare from it. */
final readonly class Insight
{
    /** @param array<string, mixed> $actionArgs */
    public function __construct(
        public string $id,
        public string $title,
        public string $detail = '',
        public string $severity = 'info',
        public ?string $actionTool = null,
        public array $actionArgs = [],
        public ?string $url = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'detail' => $this->detail, 'severity' => $this->severity, 'action' => $this->actionTool === null ? null : ['tool' => $this->actionTool, 'args' => $this->actionArgs], 'url' => $this->url];
    }
}
