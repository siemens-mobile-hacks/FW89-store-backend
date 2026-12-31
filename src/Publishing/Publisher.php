<?php

declare(strict_types=1);

namespace Store\Publishing;

use Store\Catalog\AppIndex;
use Store\Platform;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

final class Publisher
{
    public const CHANNELS = ['stable', 'testing'];

    public function publish(string $root, ?array $selected = null): array
    {
        $uploads = "$root/uploads";
        $public = "$root/public";
        $fs = new Filesystem();
        $folders = [...self::CHANNELS, 'apps', 'one-offs', 'packages'];
        foreach ($folders as $name) {
            $fs->mkdir("$uploads/$name");
        }
        foreach (new \DirectoryIterator($uploads) as $item) {
            if (
                !$item->isDot()
                && !in_array($item->getFilename(), $folders, true)
                && ($item->isDir() || in_array($item->getExtension(), ['pkg89', 'upd89'], true))
            ) {
                throw new \RuntimeException("Unexpected upload $item");
            }
        }
        $fs->mkdir("$public/files");
        $lock = fopen("$public/.lock", 'a');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock public directory');
        }
        $work = "$public/.stage-".bin2hex(random_bytes(8));
        $fs->mkdir($work, 0700);
        try {
            $scanner = new Scanner($uploads, $work);
            mkdir("$work/v1");
            $published = $selected === null ? [] : $this->publishedApps("$public/v1/apps.json");
            $apps = AppIndex::merge($scanner->scan('apps', $selected), $published);
            $this->feed("$work/v1/apps.json", ['apps' => $apps, 'platforms' => array_keys(Platform::MODELS)]);
            $releases = $selected === null ? $this->buildReleases($scanner, $work) : 0;
            $this->install($work, $public, $fs, $selected !== null);

            return [$releases, count($apps)];
        } finally {
            $fs->remove($work);
            fclose($lock);
        }
    }

    private function publishedApps(string $index): array
    {
        if (!is_file($index)) {
            return [];
        }
        $feed = json_decode(file_get_contents($index), flags: JSON_THROW_ON_ERROR);
        if (($feed->schema ?? null) !== 1 || !is_array($feed->apps ?? null)) {
            throw new \RuntimeException("Invalid current catalog $index");
        }

        // Preserve nested JSON objects such as empty translation maps.
        return array_map(fn (object $app) => (array) $app, $feed->apps);
    }

    private function buildReleases(Scanner $scanner, string $work): int
    {
        $site = [];
        $channels = [];
        foreach (['one-offs', ...self::CHANNELS] as $channel) {
            $rows = $scanner->scan($channel);
            array_push($site, ...array_column($rows, 'site'));
            foreach (Platform::MODELS as $platform => $models) {
                $dir = "$work/v1/$platform";
                $releases = array_filter($rows, fn ($row) => $row['phone']['build'] === $platform);
                $releases = array_values($releases);
                foreach ($models as $model) {
                    $channels[$platform][$model] ??= [];
                    if (array_any($releases, fn ($row) => in_array($model, $row['phone']['models'], true))) {
                        $channels[$platform][$model][] = $channel;
                        if (isset($releases[0]['plan'])) {
                            $channels[$platform][$model][] = "$channel-plan";
                        }
                    }
                }
                if ($channel === 'one-offs') {
                    mkdir($dir);
                    $this->feed("$dir/one-offs.json", ['updates' => array_column($releases, 'phone')]);
                } else {
                    $this->channel("$dir/$channel", $releases);
                }
            }
        }
        foreach ($channels as $platform => $models) {
            $this->feed("$work/v1/$platform/channels.json", ['channels' => $models]);
        }
        $this->feed("$work/v1/firmware.json", ['releases' => $site]);
        Website::build("$work/site");

        return count($site);
    }

    private function channel(string $dir, array $releases): void
    {
        $dates = $covered = $latest = [];
        foreach ($releases as $row) {
            $date = $row['release'];
            if (isset($dates[$date])) {
                throw new \RuntimeException("Duplicate release $date in $dir");
            }
            $dates[$date] = true;
            $phone = $row['phone'];
            // Each model sees its newest compatible build exactly once.
            $phone['models'] = array_values(array_diff($phone['models'], $covered));
            if (!$phone['models']) {
                continue;
            }
            $latest[] = $phone;
            array_push($covered, ...$phone['models']);
        }
        mkdir($dir);
        if (isset($releases[0]['plan'])) {
            file_put_contents("$dir/release.json", $releases[0]['plan']);
        }
        $this->feed("$dir/latest.json", ['updates' => $latest]);
        $this->feed("$dir/history.json", ['updates' => array_column($releases, 'phone')]);
    }

    private function feed(string $path, array $fields): void
    {
        file_put_contents(
            $path,
            json_encode(
                ['schema' => 1] + $fields,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )."\n",
        );
    }

    private function install(string $work, string $public, Filesystem $fs, bool $appsOnly): void
    {
        // Same-filesystem renames. Make downloads available before any reference to them.
        $fs->chmod([$public, "$public/files"], 0755);
        foreach (Finder::create()->files()->in($work)->depth(0) as $file) {
            $target = "$public/files/".$file->getFilename();
            if (
                $file->getExtension() === 'pkg89'
                && is_file($target)
                && hash_file('sha256', $target) === $file->getBasename('.pkg89')
            ) {
                continue;
            }
            chmod($file->getPathname(), 0644);
            rename($file->getPathname(), $target);
        }
        if ($appsOnly) {
            $fs->mkdir("$public/v1");
            chmod("$work/v1/apps.json", 0644);
            rename("$work/v1/apps.json", "$public/v1/apps.json");

            return;
        }
        foreach (Platform::MODELS as $platform => $phones) {
            foreach (self::CHANNELS as $channel) {
                $plan = "v1/$platform/$channel/release.json";
                if (!is_file("$work/$plan")) {
                    $fs->remove("$public/$plan");
                }
            }
        }
        foreach (['v1', 'site'] as $tree) {
            $paths = Finder::create()
                ->in("$work/$tree")
                ->files()
                ->sort(fn ($a, $b) => ($a->getExtension() === 'html') <=> ($b->getExtension() === 'html'));
            foreach ($paths as $file) {
                $target = "$public/$tree/".$file->getRelativePathname();
                $fs->mkdir(dirname($target));
                chmod($file->getPathname(), 0644);
                rename($file->getPathname(), $target);
            }
        }
    }
}
