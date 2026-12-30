<?php

declare(strict_types=1);

namespace Store\Build;

use Store\Platform;

/** Store fields from the same source revision that produced the package. */
final readonly class AppManifest
{
    private function __construct(public string $name, private array $data, private string $root)
    {
    }

    public static function read(string $directory, ?string $root = null): self
    {
        $path = "$directory/fw89.json";
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException("Missing regular file $path");
        }
        $data = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $name = $data['name'] ?? '';
        if (
            ($data['schema'] ?? null) !== 1 || !is_string($name)
            || !preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $name)
            || !is_string($data['version'] ?? null)
        ) {
            throw new \RuntimeException("Invalid project identity in $path");
        }
        $platforms = $data['platforms'] ?? [];
        if (!is_array($platforms) || array_diff($platforms, array_keys(Platform::MODELS))) {
            throw new \RuntimeException("Invalid platforms in $path");
        }

        $base = ($data['build']['firmware'] ?? false) ? ($root ?? $directory) : $directory;

        return new self($name, $data, realpath($base));
    }

    public static function fromInventory(string $fw89, string $manifest): self
    {
        $file = realpath("$fw89/$manifest");
        if (!$file || basename($manifest) !== 'fw89.json' || $file !== "$fw89/$manifest") {
            throw new \RuntimeException("Invalid or missing firmware manifest $manifest");
        }

        return self::read(dirname($file), $fw89);
    }

    public function supports(string $platform): bool
    {
        return empty($this->data['platforms']) || in_array($platform, $this->data['platforms'], true);
    }

    public function listing(array $app, string $screen): array
    {
        if ($this->name !== $app['name'] || $this->data['version'] !== $app['version']) {
            throw new \RuntimeException("Package identity differs from fw89.json for $this->name");
        }
        $metadata = array_intersect_key($this->data, array_flip([
            'icon', 'screens', 'authors', 'license', 'homepage', 'categories',
        ]));
        foreach (['title', 'description'] as $key) {
            $value = $this->data[$key] ?? '';
            if ($key === 'description') {
                $metadata[$key] = is_array($value) ? $value['en'] : $value;
            }
            if (is_array($value) && isset($value['ru'])) {
                $metadata['translations']['ru'][$key] = $value['ru'];
            }
        }
        $paths = $this->data['screenshots'] ?? [];
        if (!array_is_list($paths)) {
            $paths = $paths[$screen] ?? $paths['all'] ?? [];
        }
        $shots = [];
        foreach ($paths as $path) {
            $file = realpath("$this->root/$path");
            if (
                str_starts_with($path, '/') || in_array('..', explode('/', $path), true)
                || !$file || !str_starts_with($file, $this->root.'/') || !is_file($file)
                || !str_starts_with($bytes = file_get_contents($file), "\x89PNG\r\n\x1a\n")
            ) {
                throw new \RuntimeException("Invalid screenshot for $this->name: $path");
            }
            $shots[] = $bytes;
        }

        return [$metadata, $shots];
    }
}
