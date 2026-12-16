<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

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
 * without throwing.
 */
final class SignalPropertyFilter
{
    /** @var array<string, true> */
    private const BLOCKED_KEYS = [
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

    private const MAX_DEPTH = 10;

    private const MAX_NODES = 1000;

    /**
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>|null
     */
    public function filter(?array $properties, bool $trusted = false): ?array
    {
        if ($properties === null) {
            return null;
        }

        $allowlist = config('signals.features.privacy.property_allowlist', []);
        $allowedKeys = is_array($allowlist) ? array_values(array_filter($allowlist, 'is_string')) : [];
        $allowAll = $trusted || in_array('*', $allowedKeys, true);
        $allowedKeyMap = array_flip($allowedKeys);
        $nodes = 0;

        $filtered = $this->filterMap($properties, 1, $allowAll, $allowedKeyMap, $nodes);

        return $filtered === [] ? null : $filtered;
    }

    /**
     * @param  array<mixed>  $map
     * @param  array<string, int>  $allowedKeyMap
     * @return array<string, mixed>
     */
    private function filterMap(array $map, int $depth, bool $allowAll, array $allowedKeyMap, int &$nodes): array
    {
        $filtered = [];

        foreach ($map as $key => $value) {
            if ($nodes >= self::MAX_NODES) {
                break;
            }

            $nodes++;

            if (! is_string($key)) {
                continue;
            }

            if ($depth === 1 && ! $allowAll && ! isset($allowedKeyMap[$key])) {
                continue;
            }

            $normalized = mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $key) ?? $key);

            if (isset(self::BLOCKED_KEYS[$normalized])) {
                continue;
            }

            if (is_array($value)) {
                if ($depth + 1 > self::MAX_DEPTH) {
                    continue;
                }

                $filteredValue = array_is_list($value)
                    ? $this->filterList($value, $depth + 1, $nodes)
                    : $this->filterMap($value, $depth + 1, false, [], $nodes);

                if ($filteredValue === []) {
                    continue;
                }

                $filtered[$key] = $filteredValue;

                continue;
            }

            if (is_string($value)) {
                $value = $this->safeText($value);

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
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\\x00-\\x1f\\x7f]/', $value) === 1) {
            return null;
        }

        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i', $value) === 1 || preg_match('/(?:Bearer\\s+\\S+|sk-[A-Za-z0-9_-]{12,}|(?:password|secret|token|api[_-]?key)=)/i', $value) === 1) {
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
     * @return list<mixed>
     */
    private function filterList(array $list, int $depth, int &$nodes): array
    {
        $filtered = [];

        foreach ($list as $item) {
            if ($nodes >= self::MAX_NODES) {
                break;
            }

            $nodes++;

            if (! is_array($item)) {
                if (is_string($item)) {
                    $item = $this->safeText($item);

                    if ($item === null) {
                        continue;
                    }
                }

                if (is_scalar($item) || $item === null) {
                    $filtered[] = $item;
                }

                continue;
            }

            if ($depth + 1 > self::MAX_DEPTH) {
                continue;
            }

            $filteredItem = array_is_list($item)
                ? $this->filterList($item, $depth + 1, $nodes)
                : $this->filterMap($item, $depth + 1, false, [], $nodes);

            if ($filteredItem === []) {
                continue;
            }

            $filtered[] = $filteredItem;
        }

        return $filtered;
    }
}
