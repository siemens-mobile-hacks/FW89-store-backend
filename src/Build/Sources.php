<?php

declare(strict_types=1);

namespace Store\Build;

/** Trusted repositories selected by the store maintainer. */
final readonly class Sources
{
    private function __construct(public array $firmware, public array $apps)
    {
    }

    public static function read(string $path): self
    {
        $data = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        if (!is_object($data) || !is_object($data->apps ?? null) || !isset($data->fw89)
            || array_diff(array_keys((array) $data), ['fw89', 'apps'])) {
            throw new \RuntimeException("Expected fw89 and apps in $path");
        }
        $source = static function ($entry) use ($path) {
            if (!is_object($entry) || !is_string($entry->repository ?? null) || !is_string($entry->ref ?? null)
                || count((array) $entry) !== 2 || trim($entry->repository) === '' || trim($entry->ref) === ''
                || str_starts_with($entry->repository, '-') || str_starts_with($entry->ref, '-')) {
                throw new \RuntimeException("Expected repository and ref in $path");
            }
            $repository = $entry->repository;
            if (str_starts_with($repository, '.')) {
                $repository = realpath(dirname($path)."/$repository")
                    ?: throw new \RuntimeException("Missing repository $repository");
            }

            return ['repository' => $repository, 'ref' => $entry->ref];
        };
        $apps = [];
        foreach ($data->apps as $id => $entry) {
            if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $id)) {
                throw new \RuntimeException("Invalid app ID $id");
            }
            $apps[$id] = $source($entry);
        }

        return new self($source($data->fw89), $apps);
    }
}
