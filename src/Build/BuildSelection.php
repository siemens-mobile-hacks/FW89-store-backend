<?php

declare(strict_types=1);

namespace Store\Build;

use Store\Package\Archive;

/** Resolve explicit packages before consulting Git, and leave firmware IDs for the inventory. */
final readonly class BuildSelection
{
    private function __construct(
        public ?array $ids,
        public array $projects,
        public array $packages,
    ) {
    }

    public static function resolve(
        SourceRegistry $sources,
        array $selected,
        array $files,
        bool $rebuild,
        bool $withEnv,
    ): self
    {
        $projects = $names = $packages = [];
        foreach ($selected as $app) {
            if (str_contains($app, '/') || $app === '.') {
                $projects[] = ['repository' => self::local($app), 'ref' => 'HEAD'];
            } elseif (preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $app)) {
                $names[] = $app;
            } else {
                throw new \RuntimeException("Expected an app ID or project path, got $app");
            }
        }
        foreach ($files as $file) {
            $path = self::local($file);
            $name = new Archive($path)->package()['name'];
            if ($selected && !in_array($name, $names, true)) {
                throw new \RuntimeException("Unselected package $name. Add --app $name");
            }
            if (isset($packages[$name])) {
                throw new \RuntimeException("Duplicate package $name");
            }
            $packages[$name] = $path;
        }
        foreach ($sources->apps as $id => $source) {
            if (!isset($packages[$id]) && ((!$selected && $rebuild) || in_array((string) $id, $names, true))) {
                $projects[] = $source + ['id' => (string) $id];
            }
        }
        if ($withEnv && (count($projects) !== 1 || !is_dir($projects[0]['repository']) || !$selected)) {
            throw new \RuntimeException('--with-env requires one selected local repository');
        }

        return new self($selected ? array_unique($names) : null, $projects, $packages);
    }

    private static function local(string $path): string
    {
        return realpath($path) ?: throw new \RuntimeException("Missing path $path");
    }
}
