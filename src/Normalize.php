<?php

declare(strict_types=1);

namespace onOrg\OnlineProxyApi;

/**
 * Client-side normalisation of server quirks and request encoding shared by the sections.
 *
 * @internal
 */
final class Normalize
{
    /** Filter keys of the SDK → wire keys. */
    private const FILTER_KEYS = [
        'geoCountry' => 'geo_country',
        'geoRegion' => 'geo_region',
        'geoCity' => 'geo_city',
        'geoOperator' => 'geo_operator',
        'type' => 'type',
        'protocol' => 'protocol',
    ];

    /**
     * A list that may arrive as an object with numeric keys (`{"0":"RU","2":"BG"}`): its values, in order.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * Filters (`geoCountry`, …, `cityRotation`) → wire keys (`geo_country`, …, `city_rotation`). Empty lists are
     * dropped. An unknown key or a list that is not a list of strings is a programming error.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<string, list<string>|bool>
     *
     * @throws \InvalidArgumentException
     */
    public static function filters(array $filter): array
    {
        $out = [];
        foreach ($filter as $key => $value) {
            if ($key === 'cityRotation') {
                if ($value !== null) {
                    $out['city_rotation'] = is_bool($value) ? $value : throw new \InvalidArgumentException('Filter cityRotation must be a bool');
                }
                continue;
            }
            $wire = self::FILTER_KEYS[$key] ?? throw new \InvalidArgumentException("Unknown filter key {$key}; expected one of geoCountry, geoRegion, geoCity, geoOperator, type, protocol, cityRotation");
            if ($value === null || $value === []) {
                continue;
            }
            if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn (mixed $v) => !is_string($v)) !== []) {
                throw new \InvalidArgumentException("Filter {$key} must be a list of strings");
            }
            /** @var list<string> $value */
            $out[$wire] = $value;
        }
        // Keep the wire order independent of the caller's key order (city_rotation last).
        uksort($out, static fn (string $a, string $b): int => self::rank($a) <=> self::rank($b));

        return $out;
    }

    /** The `data` of an `api/v1` answer (`{"data": …}`). */
    public static function data(mixed $res): mixed
    {
        return is_array($res) ? ($res['data'] ?? null) : null;
    }

    /**
     * Drop `null` values: unset optional parameters are never sent.
     *
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    public static function compact(array $value): array
    {
        return array_filter($value, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * A path id: a positive integer, else `InvalidArgumentException` (never sent to the server).
     *
     * @throws \InvalidArgumentException
     */
    public static function pathId(int $value): int
    {
        return $value >= 1 ? $value : throw new \InvalidArgumentException("Expected a positive integer id, got {$value}");
    }

    private static function rank(string $wire): int
    {
        $i = array_search($wire, array_values(self::FILTER_KEYS), true);

        return $i === false ? 99 : $i;
    }
}
