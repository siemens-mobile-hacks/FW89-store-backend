<?php

declare(strict_types=1);

namespace Store\Publishing;

final class Installer
{
    private const FILES = [
        'full' => ['_Full_From_0008', 0x80000],
        'firmware' => ['_Firmware_From_0084', 0x840000],
        'apps' => ['_(?:Apps|Agave-FFmpeg)-only_([A-Z0-9-]+)_From_(?:0100|00E0)', null],
    ];

    public static function build(string $base, Firmware $firmware, ?string $number, string $work): array
    {
        $models = $firmware->update['models'];
        $files = [];
        $folder = dirname($base);
        $prefix = preg_quote(basename($base), '~');
        $bins = glob("$folder/*.bin");
        foreach (self::FILES as $kind => [$pattern, $part]) {
            foreach ($bins as $path) {
                if (!preg_match("~^$prefix$pattern\\.bin$~D", basename($path), $m)) {
                    continue;
                }
                $phones = isset($m[1]) ? explode('-', strtolower($m[1])) : $models;
                if (array_diff($phones, $models)) {
                    throw new \RuntimeException("$path: unknown phones");
                }
                $files[$path] = compact('kind', 'part', 'phones');
            }
        }
        if (!$files) {
            return [[], null];
        }
        if ($firmware->update['build'] === 'sgold') {
            $starts = preg_grep('~/FW89_SGOLD_Start-\d+_From_0008\.bin$~D', $bins);
            if (count($starts) !== 1) {
                throw new \RuntimeException('Expected one SGOLD Start file');
            }
            $files[reset($starts)] = ['kind' => 'start', 'part' => 0x80000, 'phones' => $models];
            foreach ($models as $model) {
                $mine = array_filter($files, fn ($f) => in_array($model, $f['phones'], true));
                if (array_column($mine, 'kind') !== ['firmware', 'apps', 'start']) {
                    throw new \RuntimeException("$model needs firmware, apps and Start files");
                }
            }
        }
        $zip = new \ZipArchive();
        $archive = "$work/upload.zip";
        if ($zip->open($archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create installer');
        }
        $entries = [];
        foreach ($files as $path => ['kind' => $kind, 'part' => $part, 'phones' => $phones]) {
            $address = hexdec(substr($path, -8, 4)) << 16;
            $size = filesize($path);
            if (is_link($path) || !$size || $size % 65536 || $address + $size > 64 << 20) {
                throw new \RuntimeException("$path: expected whole 64 KiB blocks that fit the flash");
            }
            $data = file_get_contents($path);
            if ($part !== null && !str_starts_with($data, $firmware->archive->read($firmware->parts[$part]))) {
                throw new \RuntimeException("$path: different firmware build");
            }
            $name = $firmware->publicName(basename($path), $number);
            $entries[] = compact('kind', 'name', 'address', 'size', 'phones');
            // Fixed timestamps keep the download URL stable on republish.
            if (
                !$zip->addFromString($name, $data)
                || !$zip->setMtimeName($name, 1767225600)
                || !$zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0644 << 16)
            ) {
                throw new \RuntimeException("Cannot package $name");
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot write installer');
        }
        $name = $firmware->publicName(basename($base).'_Install.zip', $number);

        return [$entries, Downloads::named('install', $name, Downloads::keep($archive))];
    }
}
