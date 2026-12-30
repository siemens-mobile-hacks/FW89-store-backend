<?php

declare(strict_types=1);

namespace Store\Catalog;

use Store\Version;

final class AppIndex
{
    /** Build a full index, or merge a selected set into an existing publication. */
    public static function merge(array $incoming, array $published = []): array
    {
        $builds = self::index($published);
        foreach (self::index($incoming) as $id => $app) {
            if (isset($builds[$id]) && $builds[$id]['sha256'] !== $app['sha256']) {
                throw new \RuntimeException('Published package contents changed. Increase the application version');
            }
            $builds[$id] = $app;
        }
        usort($builds, self::byTitle(...));

        return $builds;
    }

    private static function index(array $apps): array
    {
        $builds = [];
        foreach ($apps as $app) {
            $id = self::targetKey($app).'/'.implode('.', Version::number($app['version']))
                .'/'.implode('.', Version::number($app['sdk_min'] ?? '0'));
            if (isset($builds[$id])) {
                throw new \RuntimeException("Duplicate app build $id");
            }
            $builds[$id] = $app;
        }

        return $builds;
    }

    public static function targetKey(array $app): string
    {
        $key = $app['name'];
        foreach (['platforms', 'screens'] as $field) {
            $values = array_unique($app[$field]);
            sort($values);
            $key .= '/'.implode(',', $values);
        }

        return $key;
    }

    public static function byTitle(array $a, array $b): int
    {
        return strcmp(mb_convert_case($a['title'], MB_CASE_FOLD), mb_convert_case($b['title'], MB_CASE_FOLD))
            ?: strcmp($a['name'], $b['name'])
            ?: strcmp($a['sha256'], $b['sha256']);
    }
}
