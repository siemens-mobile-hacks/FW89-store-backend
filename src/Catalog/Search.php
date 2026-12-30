<?php

declare(strict_types=1);

namespace Store\Catalog;

use Store\Platform;
use Store\Version;

final class Search
{
    private const FIELDS = ['q', 'name', 'lang', 'platform', 'screen', 'sdk', 'page', 'limit'];

    private static function parameters(array $index, string $query): array
    {
        // PHP's parsed query silently overwrites repeated fields.
        $args = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']);
            if (
                !in_array($key, self::FIELDS, true)
                || isset($args[$key])
                || !mb_check_encoding($value, 'UTF-8')
            ) {
                throw new \InvalidArgumentException('Use q, name, lang, platform, screen, sdk, page and limit at most once each');
            }
            $args[$key] = $value;
        }
        $page = $args['page'] ?? '1';
        $limit = $args['limit'] ?? '10';
        if (
            !ctype_digit($page)
            || $page < 1
            || $page > 1000000
            || !ctype_digit($limit)
            || $limit < 1
            || $limit > 50
        ) {
            throw new \InvalidArgumentException('Expected page 1-1000000 and limit 1-50');
        }
        $platform = $args['platform'] ?? null;
        $screen = $args['screen'] ?? null;
        $lang = $args['lang'] ?? null;
        if ($platform !== null && !in_array($platform, $index['platforms'], true)) {
            throw new \InvalidArgumentException('Unknown platform');
        }
        if ($screen !== null && !in_array($screen, Platform::SCREENS, true)) {
            throw new \InvalidArgumentException('Unknown screen size');
        }
        if ($lang !== null && !in_array($lang, ['en', 'ru'], true)) {
            throw new \InvalidArgumentException('Unknown language');
        }

        return $args + compact('page', 'limit', 'platform', 'screen', 'lang');
    }

    public static function search(array $index, string $query): array
    {
        $args = self::parameters($index, $query);
        ['platform' => $platform, 'screen' => $screen, 'lang' => $lang] = $args;
        $page = (int) $args['page'];
        $limit = (int) $args['limit'];
        $sdk = isset($args['sdk']) ? Version::sdk($args['sdk']) : null;
        $term = mb_convert_case(mb_trim($args['q'] ?? ''), MB_CASE_FOLD);
        $newer = [];
        if ($sdk && $platform) {
            foreach (self::available($index['apps'], $platform, $screen, null) as $app) {
                if (Version::number($app['sdk_min'] ?? '0') > $sdk) {
                    $newer[$app['name']] = $app;
                }
            }
        }
        $matches = [];
        foreach (self::available($index['apps'], $platform, $screen, $sdk) as $app) {
            $name = $app['name'];
            if (isset($args['name']) && $name !== $args['name']) {
                continue;
            }
            $entry = array_replace($app, $app['translations'][$lang ?? 'en'] ?? []);
            unset($entry['translations']);
            $texts = [$name, $app['title'], $app['description'], $entry['title'], $entry['description']];
            if (
                $term !== ''
                && !array_any($texts, fn ($s) => str_contains(mb_convert_case($s, MB_CASE_FOLD), $term))
            ) {
                continue;
            }
            $future = $newer[$name] ?? null;
            if ($future && Version::number($future['version']) > Version::number($app['version'])) {
                $entry['newer_sdk'] = $future['sdk_min'];
                $entry['newer_version'] = $future['version'];
            }
            $matches[] = $entry;
        }
        if ($lang) {
            usort($matches, AppIndex::byTitle(...));
        }

        $response = [
            'schema' => 1,
            'page' => $page,
            'limit' => $limit,
            'total' => count($matches),
            'apps' => array_slice($matches, ($page - 1) * $limit, $limit),
        ];
        // A detail page needs all supported devices even when this phone has no build.
        if (isset($args['name'])) {
            $targets = [];
            foreach ($index['apps'] as $app) {
                if ($app['name'] === $args['name']) {
                    $targets[AppIndex::targetKey($app)] = [
                        'platforms' => $app['platforms'],
                        'screens' => $app['screens'],
                    ];
                }
            }
            $response['targets'] = array_values($targets);
        }

        return $response;
    }

    private static function available(array $apps, ?string $platform, ?string $screen, ?array $sdk): array
    {
        $best = [];
        foreach ($apps as $i => $app) {
            $targets = $app['platforms'];
            if ($platform && $targets && !in_array($platform, $targets, true)) {
                continue;
            }
            if ($screen && !empty($app['screens']) && !in_array($screen, $app['screens'], true)) {
                continue;
            }
            $min = Version::number($app['sdk_min'] ?? '0');
            if ($sdk && ($sdk < $min || (isset($app['sdk_max']) && $sdk > Version::number($app['sdk_max'])))) {
                continue;
            }
            $key = $platform ? $app['name'] : AppIndex::targetKey($app);
            $rank = [Version::number($app['version']), $min];
            if (!isset($best[$key]) || $rank > $best[$key][0]) {
                $best[$key] = [$rank, $i];
            }
        }

        // Keep the index's title order after replacing older versions.
        return array_intersect_key($apps, array_flip(array_column($best, 1)));
    }
}
