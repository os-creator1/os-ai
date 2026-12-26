<?php

namespace App\Library\Assistant\Capability;

/** A JSON Schema view of a tool's Laravel rules, for discovery. The rules stay the authority; this only describes them. */
final class InputSchema
{
    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function fromRules(array $rules): array
    {
        $properties = [];
        $required = [];

        foreach ($rules as $field => $rule) {
            // `steps.*.type` style rules describe items of an array declared by its parent key.
            if (str_contains((string) $field, '.')) {
                continue;
            }

            $parts = is_array($rule) ? $rule : explode('|', (string) $rule);
            $property = ['type' => 'string'];

            foreach ($parts as $part) {
                if (! is_string($part)) {
                    continue;
                }

                [$name, $value] = array_pad(explode(':', $part, 2), 2, null);

                match ($name) {
                    'required' => $required[] = $field,
                    'integer' => $property['type'] = 'integer',
                    'numeric' => $property['type'] = 'number',
                    'boolean' => $property['type'] = 'boolean',
                    'array' => $property['type'] = 'array',
                    'uuid' => $property['format'] = 'uuid',
                    'email' => $property['format'] = 'email',
                    'in' => $property['enum'] = explode(',', (string) $value),
                    'min' => $property[$property['type'] === 'string' ? 'minLength' : 'minimum'] = (int) $value,
                    'max' => $property[match ($property['type']) {
                        'string' => 'maxLength',
                        'array' => 'maxItems',
                        default => 'maximum',
                    }] = (int) $value,
                    'date_format' => $property['format'] = $value === 'Y-m-d' ? 'date' : (string) $value,
                    default => null,
                };
            }

            $properties[$field] = $property;
        }

        return ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties, 'required' => array_values($required), 'additionalProperties' => false];
    }
}
