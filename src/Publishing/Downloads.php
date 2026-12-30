<?php

declare(strict_types=1);

namespace Store\Publishing;

final class Downloads
{
    public static function keep(string $path): array
    {
        $sha = hash_file('sha256', $path);
        $file = $sha.'.'.pathinfo($path, PATHINFO_EXTENSION);
        $size = filesize($path);
        rename($path, dirname($path).'/'.$file);

        return ['size' => $size, 'sha256' => $sha, 'url' => '/files/'.$file];
    }

    public static function named(string $kind, string $name, array $entry): array
    {
        return compact('kind', 'name') + array_intersect_key($entry, array_flip(['size', 'sha256', 'url']));
    }
}
