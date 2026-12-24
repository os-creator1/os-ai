<?php

namespace App\Library\Assistant\Capability;

/** The declared facts about one capability (contract §3.3). Authorization is enforced by available(), not by this. */
final readonly class CapabilityDefinition
{
    /**
     * @param  array<int, string>  $permissions
     * @param  array<int, string>  $features
     * @param  array<int, string>  $outputs
     */
    public function __construct(
        public string $title,
        public string $module,
        public Risk $risk,
        public array $permissions = [],
        public array $features = [],
        public array $outputs = [],
        public bool $reversible = false,
        public string $scope = 'business',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'module' => $this->module,
            'risk' => $this->risk->value,
            'permissions' => $this->permissions,
            'features' => $this->features,
            'outputs' => $this->outputs,
            'reversible' => $this->reversible,
            'scope' => $this->scope,
        ];
    }
}
