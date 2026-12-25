<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;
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

    /**
     * @param  list<string>  $sources
     * @param  array<string, array<string, array{type: string, sensitivity: string, required?: bool}>>  $events
     * @param  array<string, array{type: string, sensitivity: string, required?: bool}>  $contextProperties
     */
    public function register(string $producer, array $sources, array $events, array $contextProperties = []): void
    {
        if ($producer === '' || $sources === [] || array_diff($sources, ['browser', 'trusted']) !== []) {
            throw new InvalidArgumentException('Invalid Signals event producer or sources.');
        }

        $sources = array_values(array_unique($sources));
        sort($sources, SORT_STRING);
        $definitions = $this->definitions();

        foreach ($events as $name => $properties) {
            if (preg_match('/\\A[a-zA-Z0-9._-]{1,255}\\z/', $name) !== 1 || array_intersect_key($properties, $contextProperties) !== []) {
                throw new InvalidArgumentException('Invalid Signals event name or overlapping context properties.');
            }

            $rules = $this->normalizeRules([...$contextProperties, ...$properties]);

            $definition = [
                'producer' => $producer,
                'sources' => $sources,
                'properties' => $rules,
                'closed' => true,
            ];
            $this->propertyDefinitions($definition);

            if (array_key_exists($name, $definitions)) {
                $previous = $definitions[$name];

                if (! is_array($previous) || ! is_array($previous['sources'] ?? null)
                    || array_filter($previous['sources'], 'is_string') !== $previous['sources']) {
                    throw new InvalidArgumentException('Conflicting Signals event declaration: ' . $name);
                }

                $previousSources = array_values(array_unique($previous['sources']));
                sort($previousSources, SORT_STRING);
                $previousDefinition = [
                    'producer' => $previous['producer'] ?? null,
                    'sources' => $previousSources,
                    'properties' => $this->normalizeRules($this->propertyDefinitions($previous)),
                    'closed' => $previous['closed'] ?? false,
                ];

                if ($previousDefinition !== $definition) {
                    throw new InvalidArgumentException('Conflicting Signals event declaration: ' . $name);
                }
            }

            $definitions[$name] = $definition;
        }

        config(['signals.ingestion.event_definitions' => $definitions]);
    }

    /** @return list<string> */
    public function propertyKeys(string $name): array
    {
        $definition = $this->definitionFor($name);

        return is_array($definition) ? array_keys($this->propertyDefinitions($definition)) : [];
    }

    public function clientTypes(): string
    {
        $definitions = $this->definitions();
        ksort($definitions, SORT_STRING);
        $lines = ['export interface SignalsClientEvents {'];
        $mobileLines = ['export interface SignalsMobileClientEvents {'];

        foreach ($definitions as $name => $definition) {
            if (! is_array($definition) || ! is_array($definition['sources'] ?? null) || ! in_array('browser', $definition['sources'], true)) {
                continue;
            }

            $fields = [];
            $rules = $this->propertyDefinitions($definition);
            ksort($rules, SORT_STRING);
            foreach ($rules as $key => $rule) {
                $this->assertRule($rule);
                if (($rule['sensitivity'] ?? null) === 'prohibited') {
                    continue;
                }

                $type = match ($rule['type'] ?? null) {
                    'string' => 'string',
                    'integer', 'number' => 'number',
                    'boolean' => 'boolean',
                    'object' => 'Record<string, unknown>',
                    'array' => 'unknown[]',
                    default => throw new InvalidArgumentException('Invalid Signals property type.'),
                };
                $fields[] = json_encode($key, JSON_THROW_ON_ERROR) . (($rule['required'] ?? false) === true ? ': ' : '?: ') . $type;
            }

            $fieldsType = $fields === [] ? 'Record<string, never>' : '{ ' . implode('; ', $fields) . ' }';
            if (($definition['closed'] ?? false) !== true) {
                $fieldsType = $fields === [] ? 'Record<string, unknown>' : $fieldsType . ' & Record<string, unknown>';
            }

            $lines[] = '    ' . json_encode($name, JSON_THROW_ON_ERROR) . ': ' . $fieldsType . ';';

            if (($definition['closed'] ?? false) === true) {
                $mobileType = $this->mobileClientType($name, $rules);
                if ($mobileType !== null) {
                    $mobileLines[] = '    ' . json_encode($name, JSON_THROW_ON_ERROR) . ': ' . $mobileType . ';';
                }
            }
        }

        $lines[] = '}';
        $lines[] = 'export type SignalsClientEventName = keyof SignalsClientEvents;';
        $mobileLines[] = '}';
        $mobileLines[] = 'export type SignalsMobileClientEventName = keyof SignalsMobileClientEvents;';

        return implode("\n", [...$lines, ...$mobileLines]) . "\n";
    }

    /** @param array<string, array<string, mixed>> $rules */
    private function mobileClientType(string $name, array $rules): ?string
    {
        if (preg_match('/\Acustom\.[a-zA-Z0-9._-]{1,128}\z/', $name) !== 1
            || str_starts_with($name, 'custom.mobile.') || str_starts_with($name, 'custom.engagement.') || str_starts_with($name, 'custom.performance.')) {
            return null;
        }

        $fields = [];
        $requiredCount = 0;

        foreach ($rules as $key => $rule) {
            $required = ($rule['required'] ?? false) === true;
            if (in_array($key, ['client_origin', 'client_platform', 'client_family', 'client_transport', 'app_version', 'app_build'], true)) {
                if (($rule['type'] ?? null) !== 'string' || ($rule['sensitivity'] ?? null) !== 'analytics') {
                    return null;
                }

                continue;
            }

            $type = match ($rule['type'] ?? null) {
                'string' => 'string',
                'integer', 'number' => 'number',
                'boolean' => 'boolean',
                default => null,
            };

            if ($type === null || ($rule['sensitivity'] ?? null) === 'prohibited'
                || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $key) !== 1
                || preg_match('/(?:password|secret|token|credential|email|phone|address|latitude|longitude|authorization|cookie|user.?id|account.?id|device.?id|advertis|search.?term|query|url)/i', $key) === 1) {
                if ($required) {
                    return null;
                }

                continue;
            }

            $requiredCount += $required ? 1 : 0;
            $fields[] = json_encode($key, JSON_THROW_ON_ERROR) . ($required ? ': ' : '?: ') . $type;
        }

        if ($requiredCount > 16) {
            return null;
        }

        return $fields === [] ? 'Record<string, never>' : '{ ' . implode('; ', $fields) . ' }';
    }

    /** @param array<string, mixed> $properties */
    public function assertPayload(string $name, string $source, array $properties): void
    {
        HeatmapObservation::assertEventName($name);
        HeatmapObservation::assertNoSpatialPropertiesForOtherEvents($name, $properties);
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

        $rules = $this->propertyDefinitions($definition);
        if (($definition['closed'] ?? false) === true) {
            $undeclared = array_diff_key($properties, $rules);
            if ($source === 'browser' && ($properties['client_origin'] ?? null) === 'mobile') {
                $undeclared = array_diff_key($undeclared, self::mobileMetadata($properties));
            }

            if ($undeclared !== []) {
                throw new InvalidArgumentException('Undeclared Signals event property.');
            }
        }

        foreach ($rules as $key => $rule) {
            $this->assertRule($rule);
            $type = $rule['type'] ?? null;
            $sensitivity = $rule['sensitivity'] ?? null;
            $required = ($rule['required'] ?? false) === true;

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

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, string>
     */
    public static function mobileMetadata(array $properties): array
    {
        $platform = $properties['client_platform'] ?? null;
        $version = $properties['app_version'] ?? null;
        $build = $properties['app_build'] ?? null;

        if (($properties['client_origin'] ?? null) !== 'mobile' || ! in_array($platform, ['ios', 'ipados', 'android'], true)
            || ! is_string($version) || preg_match('/\\A[A-Za-z0-9._-]{1,64}\\z/', $version) !== 1
            || ! is_string($build) || preg_match('/\\A[A-Za-z0-9._-]{1,64}\\z/', $build) !== 1) {
            throw new InvalidArgumentException('Invalid mobile telemetry metadata.');
        }

        return ['client_origin' => 'mobile', 'client_platform' => $platform, 'client_family' => 'mobile', 'client_transport' => 'api', 'app_version' => $version, 'app_build' => $build];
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

    /**
     * @param  array<string, array<string, mixed>>  $rules
     * @return array<string, array<string, mixed>>
     */
    private function normalizeRules(array $rules): array
    {
        ksort($rules, SORT_STRING);

        foreach ($rules as $key => $rule) {
            $this->assertRule($rule);
            $rules[$key] = [
                'type' => $rule['type'],
                'sensitivity' => $rule['sensitivity'],
                'required' => $rule['required'] ?? false,
            ];
        }

        return $rules;
    }

    /** @param array<string, mixed> $rule */
    private function assertRule(array $rule): void
    {
        $type = $rule['type'] ?? null;
        $sensitivity = $rule['sensitivity'] ?? null;
        $required = $rule['required'] ?? false;

        if (! in_array($type, ['string', 'integer', 'number', 'boolean', 'object', 'array'], true)
            || ! in_array($sensitivity, ['analytics', 'marketing', 'prohibited'], true)
            || ! is_bool($required) || ($required && $sensitivity !== 'analytics')) {
            throw new InvalidArgumentException('Invalid Signals property declaration.');
        }
    }

    private function validType(mixed $value, mixed $type): bool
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
