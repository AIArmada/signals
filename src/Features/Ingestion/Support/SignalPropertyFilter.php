<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use Throwable;

/**
 * Privacy filter shared by event properties and identity traits.
 *
 * The PII blocklist applies recursively to every nested map and to maps
 * inside lists, so a blocked key cannot survive by nesting it. The
 * allowlist only gates top-level keys: an allowed container does not
 * exempt its descendants from the blocklist. Lists keep their shape and
 * drop entries that collapse to empty containers; maps drop keys that
 * collapse the same way. Traversal is bounded fail-closed: subtrees past
 * the depth bound are dropped, and keys past the node budget are dropped
 * without throwing. Invalid regex pattern configs fail closed.
 */
final class SignalPropertyFilter
{
    public const int MAX_CUSTOM_PATTERNS = 32;

    public const int MAX_PATTERN_BYTES = 256;

    /** @var array<string, true> */
    private const array CORE_BLOCKED_KEYS = [
        'email' => true,
        'phone' => true,
        'name' => true,
        'firstname' => true,
        'lastname' => true,
        'customeremail' => true,
        'customerphone' => true,
        'customername' => true,
        'metadata' => true,
        'cartmetadata' => true,
        'password' => true,
        'passwd' => true,
        'passphrase' => true,
        'secret' => true,
        'clientsecret' => true,
        'apikey' => true,
        'accesstoken' => true,
        'refreshtoken' => true,
        'token' => true,
        'authorization' => true,
        'cookie' => true,
        'setcookie' => true,
        'sessioncookie' => true,
        'creditcard' => true,
        'cardnumber' => true,
        'cvv' => true,
        'cvc' => true,
        'pin' => true,
        'formvalue' => true,
        'formvalues' => true,
        'inputvalue' => true,
        'inputvalues' => true,
        'address' => true,
        'streetaddress' => true,
        'latitude' => true,
        'longitude' => true,
        'ipaddress' => true,
        'useragent' => true,
        'refundreason' => true,
        'fieldvalue' => true,
        'consenttoken' => true,
        'consentrevision' => true,
        'writekey' => true,
        'authorizationheader' => true,
        'elementtext' => true,
        'cookievalue' => true,
        'sessiontoken' => true,
        'csrf' => true,
        'csrftoken' => true,
    ];

    private ?string $configHash = null;

    /** @var array{keyPatterns: list<string>|null, valuePatterns: list<string>|null, allowedKeyMap: array<string, int>, allowAllConfig: bool, trustedEnforceAllowlist: bool, blockedKeys: array<string, true>, maxDepth: int, maxNodes: int, blockEmails: bool, blockSecrets: bool}|null */
    private ?array $compiledConfig = null;

    /**
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>|null
     */
    public function filter(?array $properties, bool $trusted = false): ?array
    {
        if ($properties === null) {
            return null;
        }

        $config = $this->resolvedConfig();

        if ($config['keyPatterns'] === null || $config['valuePatterns'] === null) {
            return null;
        }

        $allowAll = ($trusted && ! $config['trustedEnforceAllowlist']) || $config['allowAllConfig'];
        $nodes = 0;

        $filtered = $this->filterMap(
            $properties,
            1,
            $allowAll,
            $config['allowedKeyMap'],
            $config['blockedKeys'],
            $config['keyPatterns'],
            $config['valuePatterns'],
            $config['blockEmails'],
            $config['blockSecrets'],
            $config['maxDepth'],
            $config['maxNodes'],
            $nodes,
        );

        return $filtered === [] ? null : $filtered;
    }

    /**
     * @param  array<mixed>  $map
     * @param  array<string, int>  $allowedKeyMap
     * @param  array<string, true>  $blockedKeys
     * @param  list<string>  $keyPatterns
     * @param  list<string>  $valuePatterns
     * @return array<string, mixed>
     */
    private function filterMap(
        array $map,
        int $depth,
        bool $allowAll,
        array $allowedKeyMap,
        array $blockedKeys,
        array $keyPatterns,
        array $valuePatterns,
        bool $blockEmails,
        bool $blockSecrets,
        int $maxDepth,
        int $maxNodes,
        int &$nodes,
    ): array {
        $filtered = [];

        foreach ($map as $key => $value) {
            if ($nodes >= $maxNodes) {
                break;
            }

            $nodes++;

            if (! is_string($key)) {
                continue;
            }

            if ($depth === 1 && ! $allowAll && ! isset($allowedKeyMap[$key])) {
                continue;
            }

            $normalized = $this->normalizeKey($key);

            if (isset($blockedKeys[$normalized]) || $this->matchesAnyPattern($key, $keyPatterns)) {
                continue;
            }

            if (is_array($value)) {
                if ($depth + 1 > $maxDepth) {
                    continue;
                }

                $filteredValue = array_is_list($value)
                    ? $this->filterList($value, $depth + 1, $blockedKeys, $keyPatterns, $valuePatterns, $blockEmails, $blockSecrets, $maxDepth, $maxNodes, $nodes)
                    : $this->filterMap($value, $depth + 1, false, [], $blockedKeys, $keyPatterns, $valuePatterns, $blockEmails, $blockSecrets, $maxDepth, $maxNodes, $nodes);

                if ($filteredValue === []) {
                    continue;
                }

                $filtered[$key] = $filteredValue;

                continue;
            }

            if (is_string($value)) {
                $value = $this->sanitizeString($value, $blockEmails, $blockSecrets, $valuePatterns);

                if ($value === null) {
                    continue;
                }
            }

            if (is_scalar($value) || $value === null) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    public function safeText(mixed $value): ?string
    {
        $config = $this->resolvedConfig();

        if ($config['valuePatterns'] === null) {
            return null;
        }

        return $this->sanitizeString($value, $config['blockEmails'], $config['blockSecrets'], $config['valuePatterns']);
    }

    public function safeUrl(mixed $value): ?string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || ! in_array(mb_strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return mb_substr(mb_strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''), 0, 2048);
    }

    public function safePath(mixed $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, '/') || str_starts_with($value, '//') || preg_match('/[\\x00-\\x1f\\x7f]/', $value) === 1) {
            return null;
        }

        return mb_substr(explode('#', explode('?', $value, 2)[0], 2)[0], 0, 255);
    }

    /**
     * @param  array<mixed>  $list
     * @param  array<string, true>  $blockedKeys
     * @param  list<string>  $keyPatterns
     * @param  list<string>  $valuePatterns
     * @return list<mixed>
     */
    private function filterList(
        array $list,
        int $depth,
        array $blockedKeys,
        array $keyPatterns,
        array $valuePatterns,
        bool $blockEmails,
        bool $blockSecrets,
        int $maxDepth,
        int $maxNodes,
        int &$nodes,
    ): array {
        $filtered = [];

        foreach ($list as $item) {
            if ($nodes >= $maxNodes) {
                break;
            }

            $nodes++;

            if (! is_array($item)) {
                if (is_string($item)) {
                    $item = $this->sanitizeString($item, $blockEmails, $blockSecrets, $valuePatterns);

                    if ($item === null) {
                        continue;
                    }
                }

                if (is_scalar($item) || $item === null) {
                    $filtered[] = $item;
                }

                continue;
            }

            if ($depth + 1 > $maxDepth) {
                continue;
            }

            $filteredItem = array_is_list($item)
                ? $this->filterList($item, $depth + 1, $blockedKeys, $keyPatterns, $valuePatterns, $blockEmails, $blockSecrets, $maxDepth, $maxNodes, $nodes)
                : $this->filterMap($item, $depth + 1, false, [], $blockedKeys, $keyPatterns, $valuePatterns, $blockEmails, $blockSecrets, $maxDepth, $maxNodes, $nodes);

            if ($filteredItem === []) {
                continue;
            }

            $filtered[] = $filteredItem;
        }

        return $filtered;
    }

    /** @param list<string> $valuePatterns */
    private function sanitizeString(mixed $value, bool $blockEmails, bool $blockSecrets, array $valuePatterns): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\\x00-\\x1f\\x7f]/', $value) === 1) {
            return null;
        }

        if ($blockEmails && preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i', $value) === 1) {
            return null;
        }

        if ($blockSecrets && preg_match('/(?:Bearer\\s+\\S+|sk-[A-Za-z0-9_-]{12,}|(?:password|secret|token|api[_-]?key)=)/i', $value) === 1) {
            return null;
        }

        if ($this->matchesAnyPattern($value, $valuePatterns)) {
            return null;
        }

        if (preg_match('~^https?://~i', $value) === 1) {
            return $this->safeUrl($value);
        }

        if (str_starts_with($value, '/')) {
            return $this->safePath($value);
        }

        return mb_substr($value, 0, 1024);
    }

    /**
     * @return array{keyPatterns: list<string>|null, valuePatterns: list<string>|null, allowedKeyMap: array<string, int>, allowAllConfig: bool, trustedEnforceAllowlist: bool, blockedKeys: array<string, true>, maxDepth: int, maxNodes: int, blockEmails: bool, blockSecrets: bool}
     */
    private function resolvedConfig(): array
    {
        $inputs = [
            config('signals.features.privacy.properties.extra_blocked_patterns', []),
            config('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', []),
            config('signals.features.privacy.properties.allowlist', []),
            config('signals.features.privacy.properties.trusted_enforce_allowlist', false),
            config('signals.features.privacy.properties.extra_blocked_keys', []),
            config('signals.features.privacy.properties.max_depth', 10),
            config('signals.features.privacy.properties.max_nodes', 1000),
            config('signals.features.privacy.properties.value_redaction.block_emails', true),
            config('signals.features.privacy.properties.value_redaction.block_secrets', true),
        ];

        $hash = null;

        try {
            $hash = hash('xxh128', serialize($inputs));
        } catch (Throwable) {
            $hash = null;
        }

        if ($hash !== null && $this->configHash === $hash && $this->compiledConfig !== null) {
            return $this->compiledConfig;
        }

        $allowlist = $inputs[2];
        $allowedKeys = is_array($allowlist) ? array_values(array_filter($allowlist, 'is_string')) : [];

        $compiled = [
            'keyPatterns' => $this->compilePatterns($inputs[0]),
            'valuePatterns' => $this->compilePatterns($inputs[1]),
            'allowedKeyMap' => array_flip($allowedKeys),
            'allowAllConfig' => in_array('*', $allowedKeys, true),
            'trustedEnforceAllowlist' => (bool) $inputs[3],
            'blockedKeys' => $this->resolveBlockedKeys($inputs[4]),
            'maxDepth' => $this->boundedInt($inputs[5], 10, 1, 32),
            'maxNodes' => $this->boundedInt($inputs[6], 1000, 1, 10000),
            'blockEmails' => (bool) $inputs[7],
            'blockSecrets' => (bool) $inputs[8],
        ];

        if ($hash !== null) {
            $this->configHash = $hash;
            $this->compiledConfig = $compiled;
        }

        return $compiled;
    }

    /** @return array<string, true> */
    private function resolveBlockedKeys(mixed $extra): array
    {
        $blocked = self::CORE_BLOCKED_KEYS;

        if (is_array($extra)) {
            foreach ($extra as $key) {
                if (is_string($key) && $key !== '') {
                    $blocked[$this->normalizeKey($key)] = true;
                }
            }
        }

        return $blocked;
    }

    /** @return list<string>|null */
    private function compilePatterns(mixed $raw): ?array
    {

        if (! is_array($raw) || count($raw) > self::MAX_CUSTOM_PATTERNS) {
            return null;
        }

        $patterns = [];

        foreach ($raw as $pattern) {
            if (! is_string($pattern) || mb_strlen($pattern, '8bit') > self::MAX_PATTERN_BYTES || @preg_match($pattern, '') === false) {
                return null;
            }

            $patterns[] = $pattern;
        }

        return $patterns;
    }

    /** @param list<string> $patterns */
    private function matchesAnyPattern(string $subject, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $match = @preg_match($pattern, $subject);

            if ($match === 1 || $match === false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeKey(string $key): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $key) ?? $key);
    }

    private function boundedInt(mixed $raw, int $default, int $min, int $max): int
    {

        if (! is_int($raw)) {
            return $default;
        }

        return max($min, min($max, $raw));
    }
}
