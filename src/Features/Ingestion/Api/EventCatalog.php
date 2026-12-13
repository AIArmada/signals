<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use InvalidArgumentException;

final class EventCatalog
{
    /** @return array<string, mixed> */
    public function definitions(): array
    {
        $definitions = config('signals.ingestion.event_definitions', []);

        if (! is_array($definitions)) {
            throw new InvalidArgumentException('Invalid Signals event catalog.');
        }

        return array_filter($definitions, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    /** @param array<string, mixed> $properties */
    public function assertPayload(string $name, string $source, array $properties): void
    {
        $definition = $this->definitionFor($name);

        if ($definition === null) {
            if (config('signals.ingestion.unknown_event_policy', 'allow') !== 'allow') {
                throw new InvalidArgumentException('Unknown Signals event.');
            }

            return;
        }

        if (! is_array($definition) || ! is_string($definition['producer'] ?? null) || $definition['producer'] === ''
            || ! is_array($definition['sources'] ?? null) || ! in_array($source, $definition['sources'], true)) {
            throw new InvalidArgumentException('Signals event is not declared for this source.');
        }

        foreach ($this->propertyDefinitions($definition) as $key => $rule) {
            $type = $rule['type'] ?? null;
            $sensitivity = $rule['sensitivity'] ?? null;
            $required = ($rule['required'] ?? false) === true;

            if (! in_array($type, ['string', 'integer', 'number', 'boolean', 'object', 'array'], true)
                || ! in_array($sensitivity, ['analytics', 'marketing', 'prohibited'], true)
                || ($required && $sensitivity !== 'analytics')) {
                throw new InvalidArgumentException('Invalid Signals property declaration.');
            }

            if (! array_key_exists($key, $properties)) {
                if ($required) {
                    throw new InvalidArgumentException('Required Signals event property is missing.');
                }

                continue;
            }

            if ($sensitivity === 'prohibited' || ! $this->validType($properties[$key], $type)) {
                throw new InvalidArgumentException('Signals event property violates its declaration.');
            }
        }
    }

    /** @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    public function withoutMarketing(string $name, array $properties): array
    {
        $definition = $this->definitionFor($name);

        if (is_array($definition)) {
            foreach ($this->propertyDefinitions($definition) as $key => $rule) {
                if (($rule['sensitivity'] ?? null) === 'marketing') {
                    unset($properties[$key]);
                }
            }
        }

        return $properties;
    }

    private function definitionFor(string $name): mixed
    {
        $definitions = config('signals.ingestion.event_definitions', []);

        if (! is_array($definitions)) {
            throw new InvalidArgumentException('Invalid Signals event catalog.');
        }

        return $definitions[$name] ?? null;
    }

    /** @param array<mixed> $definition
     * @return array<string, array<string, mixed>>
     */
    private function propertyDefinitions(array $definition): array
    {
        $rules = $definition['properties'] ?? [];

        if (! is_array($rules)) {
            throw new InvalidArgumentException('Invalid Signals property declarations.');
        }

        $result = [];

        foreach ($rules as $key => $rule) {
            if (! is_string($key) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $key) !== 1 || ! is_array($rule)) {
                throw new InvalidArgumentException('Invalid Signals property declaration.');
            }

            $result[$key] = array_filter($rule, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        return $result;
    }

    private function validType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            'object' => is_array($value) && ! array_is_list($value),
            'array' => is_array($value) && array_is_list($value),
            default => false,
        };
    }
}
