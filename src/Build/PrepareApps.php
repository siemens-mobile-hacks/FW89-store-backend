<?php

declare(strict_types=1);

namespace Store\Build;

use Store\Catalog\Listing;
use Store\Package\Archive;
use Store\Package\Elf;
use Store\Version;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

final class PrepareApps
{
    public private(set) array $prepared = [];

    private const SCREENS = [
        'sgold2-240x320' => '240x320',
        'sgold2-132x176' => '132x176',
        'sgold' => '132x176',
    ];

    public function __construct(
        private OutputInterface $output,
        private array $screens = self::SCREENS,
    ) {
    }

    /** A null selection means the complete firmware set. Explicit packages take precedence. */
    public function update(
        string $fw89,
        array $extra,
        string $out,
        bool $dryRun,
        ?array $only = null,
        array $commits = [],
    ): int {
        $fs = new Filesystem();
        $this->prepared = [];
        $writes = [];
        $changed = $same = 0;
        $work = sys_get_temp_dir().'/prepare-'.bin2hex(random_bytes(8));
        $fs->mkdir($work, 0700);
        try {
            foreach ($this->sources($fw89, $extra, $only) as $platform => $sources) {
                $fs->mkdir("$work/$platform");
                $offered = [];
                foreach ($sources as $stem => [$source, $project]) {
                    if (!$project->supports($platform)) {
                        continue;
                    }
                    $path = Toolchain::pack($fw89, $source, "$work/$platform");
                    $package = new Archive($path);
                    $app = $package->package();
                    if ($app['name'] !== (string) $stem) {
                        throw new \RuntimeException("Expected package $stem in $source");
                    }
                    $offered[] = $app['name'];
                    [$data, $shots] = $project->listing($app, $this->screens[$platform]);
                    $data['platforms'] = [$platform];
                    $origin = in_array($source, $extra, true)
                        ? ($commits[$source] ?? [])
                        : ($commits['firmware'] ?? []);
                    $change = $this->prepare($package, $path, $app, $platform, $data, $shots, $out, $origin, $writes);
                    if ($change) {
                        ++$changed;
                        $this->output->writeln("$platform: $stem: $change");
                    } else {
                        ++$same;
                    }
                }
                if ($only !== null) {
                    continue;
                }
                $gone = [];
                foreach (glob("$out/*/*-$platform-sdk*.pkg89") as $path) {
                    $name = basename(dirname($path));
                    if (!in_array($name, $offered, true)) {
                        $gone[$name] = true;
                    }
                }
                if ($gone) {
                    $this->output->writeln(
                        "$platform: not built now, left as they are: ".implode(', ', array_keys($gone)),
                    );
                }
            }
            if (!$dryRun) {
                foreach ($writes as $write) {
                    $write();
                }
            }
        } finally {
            $fs->remove($work);
        }
        $this->output->writeln($changed.($dryRun ? ' to change' : ' changed').", $same up to date");

        return $changed;
    }

    private function sources(string $fw89, array $extra, ?array $only): array
    {
        $external = [];
        foreach ($extra as $path) {
            $name = new Archive($path)->package()['name'];
            if (isset($external[$name])) {
                throw new \RuntimeException("Duplicate package $name");
            }
            $external[$name] = [$path, AppManifest::read(dirname($path))];
        }
        $wanted = $only === null ? null : array_diff($only, array_keys($external));
        $missing = $wanted ?? [];
        $all = [];
        foreach (array_keys($this->screens) as $platform) {
            $sources = $external;
            $built = "$fw89/build/$platform/packages";
            $inventory = "$built/store.json";
            if ($wanted !== [] && ($only === null || is_file($inventory))) {
                if (!is_file($inventory)) {
                    throw new \RuntimeException("Missing $inventory. Rebuild FW89 first");
                }
                $files = json_decode(file_get_contents($inventory), flags: JSON_THROW_ON_ERROR);
                if (!is_object($files) || !(array) $files) {
                    throw new \RuntimeException("Invalid inventory $inventory");
                }
                foreach ($files as $file => $manifest) {
                    if (!preg_match('/^([a-z0-9][a-z0-9._-]{0,30})\.(elf|so|pkg89)$/D', $file, $match)) {
                        throw new \RuntimeException("Invalid package file in $inventory");
                    }
                    $id = $match[1];
                    if ($wanted !== null && !in_array($id, $wanted, true)) {
                        continue;
                    }
                    if (isset($sources[$id])) {
                        throw new \RuntimeException("Duplicate package $id for $platform");
                    }
                    $sources[$id] = ["$built/$file", AppManifest::fromInventory($fw89, $manifest)];
                }
                $missing = array_diff($missing, array_keys($sources));
            }
            ksort($sources);
            $all[$platform] = $sources;
        }
        if ($missing) {
            throw new \RuntimeException('No built firmware package for '.implode(', ', $missing)
                .'. For a standalone app, pass --app ./path/to/repo');
        }

        return $all;
    }

    private function prepare(
        Archive $package,
        string $path,
        array $app,
        string $platform,
        array $data,
        array $shots,
        string $out,
        array $origin,
        array &$writes,
    ): ?string {
        $fs = new Filesystem();
        ['name' => $name, 'version' => $version] = $app;
        $sdk = Listing::embedded($package)['sdk_min'] ?? '0.0';
        $dir = "$out/$name";
        if (is_link($dir)) {
            throw new \RuntimeException("Expected an app directory at $dir");
        }
        $base = "$dir/$name-$version-$platform-sdk$sdk";
        $baseline = self::baseline($base, $name, $version, $platform);
        $previous = $baseline['version'] ?? null;
        $change = null;
        if (
            $baseline && !self::legacy($baseline['path'])
            && self::contents(new Archive($baseline['path'])) === self::contents($package)
        ) {
            $base = substr($baseline['path'], 0, -6);
            if ($previous !== $version) {
                $this->output->writeln(
                    "$platform: $name: version $version is the same as $previous but for the number, not published",
                );
            }
        } else {
            if (file_exists("$base.pkg89")) {
                throw new \RuntimeException("$base.pkg89: package contents changed. Increase the application version");
            }
            $change = !$baseline
                ? "new app, version $version"
                : ($previous === $version
                    ? "changed, but still version $version"
                    : "updated from version $previous to $version");
            $writes[] = static fn () => $fs->copy($path, "$base.pkg89");
        }
        $this->prepared[] = "$base.pkg89";
        if ($origin && !is_file("$base.source.json")) {
            $hash = hash_file('sha256', $path);
            if ($change || hash_file('sha256', "$base.pkg89") === $hash) {
                $record = json_encode($origin + ['sha256' => $hash], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                $writes[] = static fn () => $fs->dumpFile("$base.source.json", $record."\n");
            }
        }
        $folder = "$base.screenshots";
        $old = is_file("$base.json") ? json_decode(file_get_contents("$base.json"), true) : null;
        if (is_array($old)) {
            ksort($old);
        }
        ksort($data);
        if ($old !== $data || array_map(file_get_contents(...), glob("$folder/*.png")) !== $shots) {
            $change ??= 'new listing';
            $writes[] = static function () use ($fs, $base, $data, $folder, $shots) {
                $fs->dumpFile(
                    "$base.json",
                    json_encode(
                        $data,
                        JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES |
                            JSON_PRETTY_PRINT |
                            JSON_THROW_ON_ERROR,
                    )."\n",
                );
                $fs->remove($folder);
                foreach ($shots as $i => $shot) {
                    $fs->dumpFile(sprintf('%s/%02d.png', $folder, $i + 1), $shot);
                }
            };
        }

        return $change;
    }

    /** Compare a rebuilt revision with its own upload when available, otherwise with the newest build. */
    private static function baseline(string $base, string $name, string $version, string $platform): ?array
    {
        if (is_file("$base.pkg89")) {
            return ['path' => "$base.pkg89", 'version' => $version];
        }
        $dir = dirname($base);
        $best = null;
        $rank = null;
        $pattern = '/^'.preg_quote($name, '/').'-([0-9.]+)-'.$platform.'-sdk([0-9.]+)\.pkg89$/D';
        foreach (glob("$dir/$name-*-$platform-sdk*.pkg89") as $file) {
            if (!preg_match($pattern, basename($file), $match)) {
                continue;
            }
            $candidate = [Version::number($match[1]), Version::sdk($match[2])];
            if ($rank === null || $candidate > $rank) {
                $rank = $candidate;
                $best = ['path' => $file, 'version' => $match[1]];
            }
        }

        return $best;
    }

    /** Old uploads remain available through the existing catalog. Never import them as new builds. */
    private static function legacy(string $path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException("Invalid ZIP $path");
        }

        return str_starts_with((string) $zip->getFromName('manifest', 32), "fw89-package=1\n");
    }

    private static function contents(Archive $archive, int $depth = 0): array
    {
        if ($depth > 16) {
            throw new \RuntimeException('Excessive package nesting');
        }
        $result = [];
        for ($i = 0; $i < $archive->zip->numFiles; ++$i) {
            $name = $archive->zip->getNameIndex($i);
            $data = $archive->read($name);
            $result[$name] = match (true) {
                str_ends_with($name, '.pkg89') => self::contents(new Archive($data, true), $depth + 1),
                str_starts_with($data, "\x7fELF") => new Elf($data)->fingerprint(),
                $name === 'manifest' => hash('sha256', preg_replace('/^version=.*$/m', 'version=', $data)),
                default => hash('sha256', $data),
            };
        }
        ksort($result);

        return $result;
    }
}
