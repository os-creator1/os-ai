<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\CapabilityDefinition;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\ReadTool;

abstract class BaseRead implements ReadTool
{
    use ResolvesRecords;

    protected const KEY = '';

    protected const TITLE = '';

    protected const MODULE = 'core';

    /** @var array<int, string> */
    protected const PERMISSIONS = [];

    /** @var array<int, string> */
    protected const FEATURES = [];

    public function key(): string
    {
        return static::KEY;
    }

    public function definition(): CapabilityDefinition
    {
        return new CapabilityDefinition(static::TITLE, static::MODULE, Risk::Read, static::PERMISSIONS, static::FEATURES);
    }

    public function rules(): array
    {
        return [];
    }

    public function available(AssistantContext $context): bool
    {
        return $this->allowedBy($context, static::PERMISSIONS, static::FEATURES);
    }
}
