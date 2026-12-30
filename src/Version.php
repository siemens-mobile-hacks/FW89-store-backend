<?php

declare(strict_types=1);

namespace Store;

final class Version
{
    public static function number(string $version): array
    {
        if (!preg_match('/^\d+(?:\.\d+){0,2}$/D', $version)) {
            throw new \InvalidArgumentException("Invalid version $version");
        }

        return array_pad(array_map('intval', explode('.', $version)), 3, 0);
    }

    public static function sdk(mixed $version): array
    {
        if (!is_string($version) || !preg_match('/^\d{1,5}\.\d{1,5}$/D', $version)) {
            throw new \InvalidArgumentException('Expected sdk as MAJOR.MINOR');
        }

        return self::number($version);
    }
}
