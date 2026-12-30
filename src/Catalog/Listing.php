<?php

declare(strict_types=1);

namespace Store\Catalog;

use Store\Package\Archive;
use Store\Package\Module;
use Store\Platform;
use Store\Version;

final class Listing
{
    /** Combine SDK bounds across every module, including packages inside collections. */
    public static function embedded(Archive $package, int $depth = 0): array
    {
        if ($depth > 16) {
            throw new \RuntimeException('Excessive package nesting');
        }
        $fields = $package->fields;
        $low = $fields['sdk-min'] ?? [];
        // Prelinked modules need the v2 installer, even if every API they call is older.
        if (isset($fields['bin'])) {
            $low[] = '0.104';
        }
        $high = $fields['sdk-max'] ?? [];
        $info = [];
        foreach ($fields['pkg'] ?? [] as $member) {
            $child = self::embedded(new Archive($package->read($member), true), $depth + 1);
            $low[] = $child['sdk_min'];
            $high[] = $child['sdk_max'];
        }
        foreach (['elf', 'bin'] as $type) {
            foreach ($fields[$type] ?? [] as $member) {
                $data = $package->read($member);
                $module = $type === 'bin' ? Module::binary($data) : Module::elf($data);
                $m = $module->fields;
                if (!$info && ($m['kind'][0] ?? null) === 'ui') {
                    $info = $module->info();
                }
                $needs = [];
                foreach ($m['requires'] ?? [] as $dep) {
                    if (!str_starts_with($dep, 'core>=')) {
                        continue;
                    }
                    $v = substr($dep, 6);
                    $needs[] = str_contains($v, '.')
                        ? preg_replace('/^(\d+\.\d+)\.0+$/D', '$1', $v)
                        : $v.'.0';
                }
                if (!$needs && !isset($fields['sdk-min']) && !isset($m['sdk-min'])) {
                    $needs = $m['sdk'] ?? [];
                }
                array_push($low, ...$needs, ...$m['sdk-min'] ?? []);
                array_push($high, ...$m['sdk-max'] ?? []);
            }
        }
        foreach (['icon', 'description', 'platforms', 'platform', 'screens'] as $key) {
            if (isset($fields[$key])) {
                $info[$key] = implode($key === 'description' ? "\n" : ',', $fields[$key]);
            }
        }
        $icon = $info['icon'] ?? 62;
        if (!ctype_digit((string) $icon)) {
            throw new \RuntimeException('Invalid icon');
        }
        $split = fn ($value) => $value === '' ? [] : array_map('trim', explode(',', $value));

        return [
            'screens' => $split($info['screens'] ?? ''),
            'icon' => (int) $icon,
            'description' => $info['description'] ?? '',
            'platforms' => $split($info['platforms'] ?? ($info['platform'] ?? '')),
            'sdk_min' => self::bound($low, true),
            'sdk_max' => self::bound($high, false),
        ];
    }

    private static function bound(array $versions, bool $minimum): ?string
    {
        $bound = null;
        foreach ($versions as $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $n = Version::sdk($v);
            if ($bound === null || ($minimum ? $n > Version::sdk($bound) : $n < Version::sdk($bound))) {
                $bound = $v;
            }
        }

        return $bound;
    }

    public static function enrich(Archive $package, string $source, string $work): array
    {
        $info = self::embedded($package);
        if ($package->zip->locateName('catalog.json') !== false) {
            $info = self::override($info, $package->read('catalog.json'));
            self::validate($info);
        }
        $info['translations'] = new \stdClass();
        $base = substr($source, 0, -6);
        if (is_file("$base.json")) {
            $info = self::override($info, file_get_contents("$base.json"));
        }
        self::validate($info);
        $folder = "$base.screenshots";
        if (is_link($folder)) {
            throw new \RuntimeException("Expected regular directory $folder");
        }
        $info['screenshots'] = [];
        foreach (glob("$folder/*.png") as $path) {
            if (is_link($path) || !is_file($path)) {
                throw new \RuntimeException("Invalid screenshot $path");
            }
            $data = file_get_contents($path);
            if (!str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
                throw new \RuntimeException("Expected PNG $path");
            }
            $file = hash('sha256', $data).'.png';
            file_put_contents("$work/$file", $data);
            $info['screenshots'][] = '/files/'.$file;
        }

        return $info;
    }

    private static function override(array $info, string $json): array
    {
        $data = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $allowed = $info;
        if (isset($info['translations'])) {
            $allowed += array_fill_keys(['authors', 'license', 'categories', 'homepage'], true);
        }
        if (!is_object($data) || array_diff_key((array) $data, $allowed)) {
            throw new \RuntimeException('Expected only '.implode(', ', array_keys($allowed)));
        }
        foreach (['license', 'homepage'] as $key) {
            if (property_exists($data, $key) && !is_string($data->$key)) {
                throw new \RuntimeException("Invalid $key");
            }
        }
        if (property_exists($data, 'categories') && (!is_array($data->categories)
            || array_any($data->categories, fn ($value) => !is_string($value)))) {
            throw new \RuntimeException('Invalid categories');
        }
        if (property_exists($data, 'authors')) {
            if (!is_array($data->authors)) {
                throw new \RuntimeException('Invalid authors');
            }
            foreach ($data->authors as $author) {
                if (!is_object($author) || !isset($author->name)
                    || array_diff(array_keys((array) $author), ['name', 'email', 'homepage'])
                    || array_any((array) $author, fn ($value) => !is_string($value) || mb_trim($value) === '')) {
                    throw new \RuntimeException('Invalid author');
                }
            }
        }

        return array_replace($info, (array) $data);
    }

    private static function validate(array $info): void
    {
        foreach (
            ['platforms' => array_keys(Platform::MODELS), 'screens' => Platform::SCREENS] as $key => $allowed
        ) {
            if (
                !is_array($info[$key])
                || array_any($info[$key], fn ($item) => !in_array($item, $allowed, true))
            ) {
                throw new \RuntimeException("Unsupported $key");
            }
        }
        if (
            !is_int($info['icon'])
            || $info['icon'] < 0
            || $info['icon'] > 99
            || !is_string($info['description'])
        ) {
            throw new \RuntimeException('Invalid icon or description');
        }
        $low = $info['sdk_min'] === null ? null : Version::sdk($info['sdk_min']);
        $high = $info['sdk_max'] === null ? null : Version::sdk($info['sdk_max']);
        if ($low && $high && $low > $high) {
            throw new \RuntimeException('sdk_min is newer than sdk_max');
        }
        if (!array_key_exists('translations', $info)) {
            return;
        }
        if (!is_object($info['translations'])) {
            throw new \RuntimeException('Invalid translations');
        }
        foreach ($info['translations'] as $lang => $texts) {
            if (
                $lang !== 'ru'
                || !is_object($texts)
                || array_diff(array_keys((array) $texts), ['title', 'description'])
                || array_any((array) $texts, fn ($s) => !is_string($s) || mb_trim($s) === '')
            ) {
                throw new \RuntimeException('Invalid translations');
            }
        }
    }
}
