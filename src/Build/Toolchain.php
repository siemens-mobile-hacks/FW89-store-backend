<?php

declare(strict_types=1);

namespace Store\Build;

use Store\Platform;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Adapter for the sibling firmware project's SDK and build image. */
final readonly class Toolchain
{
    public function __construct(private string $cache, private int $jobs)
    {
    }

    private static function run(string $dir, array $command): string
    {
        return trim(new Process($command, $dir, timeout: null)->mustRun()->getOutput());
    }

    // Prefer an executable SDK tool. Source checkouts ship scripts with
    // shebangs but without the executable bit, run by the toolchain image.
    private static function tool(string $name): array
    {
        if (is_executable($name)) {
            return [$name];
        }
        $scripts = glob("$name.*");
        if (count($scripts) !== 1 || !is_file($scripts[0])) {
            throw new \RuntimeException("Expected one SDK tool at $name");
        }
        $file = $scripts[0];
        $line = trim(fgets(fopen($file, 'r')));
        if (!str_starts_with($line, '#!')) {
            throw new \RuntimeException("Missing SDK interpreter in $file");
        }

        return [...preg_split('/\s+/', substr($line, 2)), $file];
    }

    public static function pack(string $fw89, string $source, string $work): string
    {
        if (str_ends_with($source, '.pkg89')) {
            return $source;
        }
        $tool = self::tool("$fw89/tools/sdk/fw89pkg");
        $info = self::run($fw89, [...$tool, 'info', $source]);
        if (
            !preg_match('/^name: (.+)$/m', $info, $name)
            || !preg_match('/^version: (.+)$/m', $info, $version)
        ) {
            throw new \RuntimeException("Missing name/version for $source");
        }
        $path = $work.'/'.pathinfo($source, PATHINFO_FILENAME).'.pkg89';
        self::run($fw89, [...$tool, 'pkg', '-o', $path, '--name', $name[1], '--version', $version[1], $source]);

        return $path;
    }

    public static function commit(string $tree): string
    {
        return self::run($tree, ['git', 'rev-parse', '--verify', 'HEAD']);
    }

    private function fetch(string $source, string $ref, string $tree): void
    {
        if (!is_dir("$tree/.git")) {
            self::run($this->cache, ['git', 'init', '-q', $tree]);
        } elseif (self::run($tree, ['git', 'status', '--porcelain', '--untracked-files=no']) !== '') {
            throw new \RuntimeException("$tree has local changes");
        }
        self::run($tree, ['git', 'config', 'remote.origin.url', $source]);
        self::run($tree, ['git', 'fetch', '--quiet', '--no-tags', '--depth=1', 'origin', $ref]);
        self::run($tree, ['git', 'checkout', '--quiet', '--detach', 'FETCH_HEAD']);
        if (!is_file("$tree/.gitmodules")) {
            return;
        }

        self::run($tree, ['git', 'submodule', 'sync']);
        $git = ['git'];
        if (is_dir($source)) {
            // Use the local mirror's pinned submodules, including unpublished commits.
            $paths = self::run($tree, ['git', 'config', '-f', '.gitmodules', '--get-regexp', '^submodule\..*\.path$']);
            foreach (explode("\n", $paths) as $line) {
                [$key, $path] = explode(' ', $line, 2);
                if (!file_exists("$source/$path/.git")) {
                    throw new \RuntimeException("Initialize $path in $source first");
                }
                self::run($tree, ['git', 'config', substr($key, 0, -4).'url', "$source/$path"]);
            }
            array_push($git, '-c', 'protocol.file.allow=always');
        }
        self::run($tree, [...$git, 'submodule', 'update', '--init', '--jobs', (string) $this->jobs]);
    }

    public function checkout(string $source, string $ref): string
    {
        $tree = "$this->cache/FW89";
        $this->fetch($source, $ref, $tree);
        $fs = new Filesystem();
        $fs->mkdir("$tree/tmp");
        // Node resolves modules next to the scripts. Use the builder image or a native toolchain.
        foreach (['tools/fonts/node_modules', 'tools/fw89img/node_modules'] as $dep) {
            foreach (['/fw89', $source, dirname(__DIR__, 3).'/FW89'] as $base) {
                if (is_dir("$base/$dep")) {
                    $fs->symlink(realpath("$base/$dep"), "$tree/$dep");
                    break;
                }
            }
        }

        $osmocom = 'build/osmocom-src';
        if (is_dir("$source/$osmocom") && !is_dir("$tree/$osmocom")) {
            $fs->mirror("$source/$osmocom", "$tree/$osmocom");
        }
        self::run($tree, [...self::tool("$tree/tools/telephony/fetch_osmocom")]);

        return $tree;
    }

    public function build(string $tree): void
    {
        $jobs = [];
        foreach (array_keys(Platform::MODELS) as $platform) {
            $command = [
                ...self::tool("$tree/tools/fw89"),
                'build',
                '--board',
                $platform,
                '-j',
                (string) max(1, intdiv($this->jobs, count(Platform::MODELS))),
            ];
            $log = fopen("$this->cache/$platform.log", 'wb');
            $job = new Process($command, $tree, timeout: null);
            $job->start(static fn ($type, $buffer) => fwrite($log, $buffer));
            $jobs[$platform] = $job;
        }
        do {
            foreach ($jobs as $platform => $job) {
                if ($job->isRunning()) {
                    continue;
                }
                if (!$job->isSuccessful()) {
                    throw new \RuntimeException("Build failed, see $this->cache/$platform.log");
                }
                unset($jobs[$platform]);
            }
            usleep(100000);
        } while ($jobs);
    }

    public function app(
        string $source,
        string $fw89,
        string $tree,
        bool $withEnv,
        string $ref = 'HEAD',
        ?string $expected = null,
    ): string
    {
        $fs = new Filesystem();
        $fs->mkdir(dirname($tree), 0700);
        $this->fetch($source, $ref, $tree);
        $project = AppManifest::read($tree);
        if ($expected !== null && $project->name !== $expected) {
            throw new \RuntimeException("Expected $expected in $source, got $project->name");
        }
        if ($withEnv) {
            if (!is_file("$source/.env") || file_exists("$tree/.env") || is_link("$tree/.env")) {
                throw new \RuntimeException('--with-env requires an untracked .env in the source checkout');
            }
            $fs->copy("$source/.env", "$tree/.env");
        }
        try {
            self::run($tree, [...self::tool("$fw89/tools/sdk/fw89pkg"), 'build', '.']);
        } finally {
            if ($withEnv) {
                $fs->remove("$tree/.env");
            }
        }

        return "$tree/$project->name.pkg89";
    }
}
