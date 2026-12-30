<?php

declare(strict_types=1);

namespace Store\Publishing;

use Store\Catalog\Listing;
use Store\Catalog\Search;
use Store\Package\Archive;
use Store\Platform;
use Store\Release\Plan;
use Symfony\Component\Finder\Finder;

final readonly class Scanner
{
    public function __construct(private string $uploads, private string $work)
    {
    }

    public function scan(string $channel, ?array $selected = null): array
    {
        $folder = "$this->uploads/$channel";
        $packages = $updates = [];
        if ($selected === null) {
            $paths = Finder::create()
                ->in($folder)
                ->ignoreDotFiles(false)
                ->name('/\.(pkg89|upd89)$/D')
                ->sortByName();
        } else {
            $paths = [];
            foreach ($selected as $path) {
                $dir = dirname($path);
                if (
                    $channel !== 'apps' || dirname($dir) !== $folder || is_link($dir)
                    || in_array(basename($dir), ['.', '..'], true) || !str_ends_with($path, '.pkg89')
                ) {
                    throw new \RuntimeException("Expected an app upload in $folder");
                }
                $paths[] = new \SplFileInfo($path);
            }
        }
        foreach ($paths as $file) {
            $path = $file->getPathname();
            if (
                in_array($channel, Publisher::CHANNELS, true)
                && preg_match('~/packages/[a-f0-9]{64}\.pkg89$~D', $path)
            ) {
                continue;
            }
            if ($file->isLink() || !$file->isFile()) {
                throw new \RuntimeException("$path: expected regular file");
            }
            try {
                $tmp = "$this->work/upload.".$file->getExtension();
                copy($path, $tmp);
                $archive = new Archive($tmp);
                $download = Downloads::keep($tmp);
                if ($file->getExtension() === 'upd89') {
                    if ($channel === 'apps') {
                        throw new \RuntimeException('Put firmware under a firmware feed');
                    }
                    $updates[$path] = [$download, new Firmware($archive)];
                } else {
                    $packages[$path] = $archive->package() + $download;
                    if ($channel === 'apps') {
                        if (dirname($path) !== $folder && dirname($path) !== "$folder/{$packages[$path]['name']}") {
                            throw new \RuntimeException('App folder must match the package name');
                        }
                        $packages[$path] += Listing::enrich($archive, $path, $this->work);
                    }
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException("$path: ".$e->getMessage(), 0, $e);
            }
        }
        $results = [];
        foreach ($updates as $path => [$download, $firmware]) {
            $results[] = $this->release($firmware, $path, $download, $channel, $packages);
        }
        foreach ($packages as $path => $package) {
            if (str_ends_with($path, '_Apps.pkg89')) {
                throw new \RuntimeException("$path: missing matching .upd89");
            }
            if ($channel !== 'apps') {
                throw new \RuntimeException("$path: put standalone packages in apps/");
            }
        }
        if ($channel === 'apps') {
            usort($packages, Search::byTitle(...));

            return $packages;
        }
        usort($results, fn ($a, $b) => strcmp($b['release'], $a['release']));

        return $results;
    }

    private function release(
        Firmware $firmware,
        string $path,
        array $download,
        string $channel,
        array &$packages,
    ): array {
        $base = substr($path, 0, -6);
        $dir = dirname($path);
        $folder = "$this->uploads/$channel";
        $label = basename($dir);
        $number = null;
        if ($channel === 'one-offs' && $dir === $folder) {
            $label = basename($base);
        } elseif (dirname($dir) !== $folder) {
            throw new \RuntimeException("$path: expected one release folder");
        }
        if ($channel !== 'one-offs') {
            if (
                !preg_match('/^(\d{4})-(\d\d)-(\d\d)-\d\d$/D', $label, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ) {
                throw new \RuntimeException("$path: expected YYYY-MM-DD-NN");
            }
            if (file_exists("$dir/VERSION")) {
                $number = trim(file_get_contents("$dir/VERSION"));
                if (!preg_match('/^\d+\.\d+\.\d+$/D', $number)) {
                    throw new \RuntimeException("$dir/VERSION: expected MAJOR.MINOR.PATCH");
                }
            }
        }
        $update = $firmware->update + $download + ['release' => $label];
        if ($channel === 'one-offs') {
            $update['filename'] = basename($path);
        }
        $plan = null;
        if (file_exists("$base.release.json")) {
            if ($channel === 'one-offs' || $update['models'] !== Platform::MODELS[$update['build']]) {
                throw new \RuntimeException("$path: expected full platform release");
            }
            $plan = Plan::stage($base, $update, $channel, $this->work);
        }
        [$files, $zip] = Installer::build($base, $firmware, $number, $this->work);
        $extras = [];
        foreach (['apps' => '_Apps', 'java' => '_Java'] as $kind => $suffix) {
            $key = $base.$suffix.'.pkg89';
            if (!isset($packages[$key])) {
                continue;
            }
            if ($kind === 'apps') {
                $update['apps'] = $packages[$key];
            }
            $extras[] = Downloads::named(
                $kind,
                $firmware->publicName(basename($key), $number),
                $packages[$key],
            );
            unset($packages[$key]);
        }
        unset($packages[$base.'_SSH_server.pkg89'], $packages[$base.'_Extra_video_codecs.pkg89']);
        $site = compact('channel', 'number', 'files', 'zip') + [
            'release' => $label,
            'platform' => $update['build'],
            'models' => $update['models'],
            'version' => $update['version'],
            'description' => $update['description'],
            'packages' => $extras,
            'update' => Downloads::named('update', $firmware->publicName(basename($path), $number), $download),
        ];
        $update['release'] = $number ?? $label;

        return ['release' => $label, 'phone' => $update, 'site' => $site, 'plan' => $plan];
    }
}
