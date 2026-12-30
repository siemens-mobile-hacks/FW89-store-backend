<?php

declare(strict_types=1);

namespace Store\Build;

use Devium\Toml\Toml;
use Store\Catalog\Listing;
use Store\Package\Archive;
use Store\Package\Elf;
use Store\Version;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

final readonly class PrepareApps
{
    private const BOARDS = [
        'sgold2-240x320' => ['el71', '240x320'],
        'sgold2-132x176' => ['s75', '132x176'],
        'sgold' => ['s75', '132x176'],
    ];

    public function __construct(
        private string $listings,
        private OutputInterface $output,
        private array $boards = self::BOARDS,
    ) {
    }

    public function update(string $fw89, array $extra, string $out, bool $dryRun): int
    {
        $fs = new Filesystem();
        $listings = Toml::decode(file_get_contents("$this->listings/apps.toml"), asArray: true);
        $changed = $same = 0;
        $work = sys_get_temp_dir().'/prepare-'.bin2hex(random_bytes(8));
        $fs->mkdir($work, 0700);
        try {
            foreach ($this->boards as $platform => $board) {
                $built = "$fw89/build/$platform/packages";
                $names = preg_split('/\s+/', file_get_contents("$built/packages.txt"), -1, PREG_SPLIT_NO_EMPTY);
                if ($platform === 'sgold') {
                    array_push($names, 'cjkfont.so', 'ffmpeg-extra.pkg89', 'ssh.pkg89');
                }
                $sources = array_unique([...array_map(fn ($name) => "$built/$name", $names), ...$extra]);
                sort($sources);
                $others = array_diff(glob("$built/*.{elf,so,pkg89}", GLOB_BRACE), $sources);
                if ($others) {
                    $this->output->writeln(
                        "$platform: built but left out: ".implode(', ', array_map('basename', $others)),
                    );
                }
                $offered = [];
                foreach ($sources as $source) {
                    $stem = pathinfo($source, PATHINFO_FILENAME);
                    $listing =
                        $listings[$stem] ??
                        throw new \RuntimeException("No listing in listings/apps.toml for $source");
                    if (in_array($platform, $listing['not_on'] ?? [], true)) {
                        continue;
                    }
                    $path = Toolchain::pack($fw89, $source, $work);
                    $package = new Archive($path);
                    $app = $package->package();
                    $offered[] = $app['name'];
                    $shots = $this->screenshots($listing['screenshots'] ?? [], $board, $fw89);
                    $change = $this->prepare($package, $path, $app, $platform, $listing, $shots, $out, $dryRun);
                    if ($change) {
                        ++$changed;
                        $this->output->writeln("$platform: $stem: $change");
                    } else {
                        ++$same;
                    }
                }
                $gone = [];
                foreach (glob("$out/*-$platform-sdk*.pkg89") as $path) {
                    if (
                        preg_match("/^(.+)-[0-9.]+-$platform-sdk/", basename($path), $m)
                        && !in_array($m[1], $offered, true)
                    ) {
                        $gone[$m[1]] = true;
                    }
                }
                if ($gone) {
                    $this->output->writeln(
                        "$platform: not built now, left as they are: ".implode(', ', array_keys($gone)),
                    );
                }
            }
        } finally {
            $fs->remove($work);
        }
        $this->output->writeln($changed.($dryRun ? ' to change' : ' changed').", $same up to date");

        return $changed;
    }

    private function screenshots(array $patterns, array $board, string $fw89): array
    {
        $shots = [];
        foreach ($patterns as $pattern) {
            $name = str_replace(['{b}', '{s}'], $board, $pattern);
            foreach (["$this->listings/screenshots/$name", "$fw89/$name"] as $path) {
                if (is_file($path)) {
                    $shots[] = file_get_contents($path);
                    break;
                }
            }
        }

        return $shots;
    }

    private function prepare(
        Archive $package,
        string $path,
        array $app,
        string $platform,
        array $listing,
        array $shots,
        string $out,
        bool $dryRun,
    ): ?string {
        $fs = new Filesystem();
        ['name' => $name, 'version' => $version] = $app;
        $sdk = Listing::embedded($package)['sdk_min'] ?? '0.0';
        $base = "$out/$name-$version-$platform-sdk$sdk";
        $present = [];
        foreach (glob("$out/$name-*-$platform-sdk*.pkg89") as $file) {
            if (
                preg_match(
                    '/^'.preg_quote($name, '/').'-([0-9.]+)-'.$platform.'-sdk([0-9.]+)\.pkg89$/D',
                    basename($file),
                    $m,
                )
            ) {
                $present[] = [Version::number($m[1]), Version::sdk($m[2]), $file, $m[1]];
            }
        }
        sort($present);
        $last = end($present);
        $change = null;
        if ($last && self::contents(new Archive($last[2])) === self::contents($package)) {
            $base = substr($last[2], 0, -6);
            if ($last[3] !== $version) {
                $this->output->writeln(
                    "$platform: $name: version $version is the same as $last[3] but for the number, not published",
                );
            }
        } else {
            if (file_exists("$base.pkg89")) {
                throw new \RuntimeException("$base.pkg89: package contents changed. Increase the application version");
            }
            $change = !$last
                ? "new app, version $version"
                : ($last[3] === $version
                    ? "changed, but still version $version"
                    : "updated from version $last[3] to $version");
            if (!$dryRun) {
                $fs->copy($path, "$base.pkg89");
            }
        }
        $data = [
            'description' => $listing['en'],
            'platforms' => [$platform],
            'translations' => ['ru' => ['title' => $listing['ru_title'], 'description' => $listing['ru']]],
        ];
        if (isset($listing['icon'])) {
            $data['icon'] = $listing['icon'];
        }
        $folder = "$base.screenshots";
        $old = is_file("$base.json") ? json_decode(file_get_contents("$base.json"), true) : null;
        if ($old !== $data || array_map(file_get_contents(...), glob("$folder/*.png")) !== $shots) {
            $change ??= 'new listing';
            if (!$dryRun) {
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
            }
        }

        return $change;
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
