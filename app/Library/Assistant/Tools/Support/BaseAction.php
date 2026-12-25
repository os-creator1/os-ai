<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\CapabilityDefinition;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\ActionTool;
use App\Library\Opportunity\CanonicalJson;

/**
 * The shared shape of an action. Subclasses declare their facts as constants and implement prepare/execute against an
 * existing domain service. The default fingerprint hashes resolved arguments together with `state()`, so a subclass
 * only has to say which live facts its preview depended on.
 */
abstract class BaseAction implements ActionTool
{
    use ResolvesRecords;

    protected const KEY = '';

    protected const TITLE = '';

    protected const MODULE = 'core';

    protected const RISK = Risk::Low;

    /** @var array<int, string> every one must be held */
    protected const PERMISSIONS = [];

    /** @var array<int, string> every one must be entitled */
    protected const FEATURES = [];

    /** @var array<int, string> */
    protected const OUTPUTS = [];

    protected const REVERSIBLE = false;

    public function key(): string
    {
        return static::KEY;
    }

    public function definition(): CapabilityDefinition
    {
        return new CapabilityDefinition(static::TITLE, static::MODULE, static::RISK, static::PERMISSIONS, static::FEATURES, static::OUTPUTS, static::REVERSIBLE);
    }

    public function mode(): string
    {
        return self::MODE_EXECUTE;
    }

    public function available(AssistantContext $context): bool
    {
        return $this->allowedBy($context, static::PERMISSIONS, static::FEATURES);
    }

    public function fingerprint(AssistantContext $context, array $resolved): string
    {
        return hash('sha256', CanonicalJson::encode(['resolved' => $resolved, 'state' => $this->state($context, $resolved)]));
    }

    /**
     * The live facts the preview depended on. Throw AssistantActionRefused when something needed is gone.
     *
     * @param  array<string, mixed>  $resolved
     * @return array<mixed>
     */
    protected function state(AssistantContext $context, array $resolved): array
    {
        return [];
    }

    /** @return array<string, string> */
    protected function line(string $label, string $value): array
    {
        return ['label' => $label, 'value' => $value];
    }
}
