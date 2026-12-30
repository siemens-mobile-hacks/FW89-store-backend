<?php

declare(strict_types=1);

namespace Store\Release;

use Store\Package\Archive;
use Store\Package\Module;
use Store\Version;

final class SystemPackage
{
    public static function stage(object $pkg, string $dir, string $work): void
    {
        $name = $pkg->sha256.'.pkg89';
        $target = "$work/$name";
        $public = dirname($work)."/files/$name";
        $sources = ["$dir/packages/$name", dirname($dir, 2)."/packages/$name", $target, $public];
        $path = array_find($sources, fn ($file) => file_exists($file));
        if (
            !$path
            || is_link($path)
            || !is_file($path)
            || filesize($path) !== $pkg->bytes
            || hash_file('sha256', $path) !== $pkg->sha256
        ) {
            throw new \RuntimeException("$name: missing or wrong size/hash");
        }
        self::verify($pkg, new Archive($path), $path);
        if (
            $path === $public
            || is_file($target)
            || (is_file($public) && hash_file('sha256', $public) === $pkg->sha256)
        ) {
            return;
        }
        if ((fileperms($path) & 0777) !== 0644 || !@link($path, $target)) {
            copy($path, $target);
        }
    }

    private static function verify(object $pkg, Archive $archive, string $path): void
    {
        if ($archive->package()['name'] !== $pkg->id) {
            throw new \RuntimeException('Package name mismatch');
        }
        $fields = $archive->fields;
        $modules = $fields['bin'] ?? [];
        $files = array_map(fn ($name) => 'share/'.$name, $fields['res'] ?? []);
        $members = array_merge($modules, $files);
        $parts = $pkg->parts;
        $lengths = $fields['length'] ?? [];
        if (
            count($parts) !== count($modules) + (int) (bool) $files
            || ($files && end($parts)->kind !== 4)
            || count($lengths) !== count($members)
            || $archive->zip->numFiles !== 2 + count($members)
        ) {
            throw new \RuntimeException('Package inventory mismatch');
        }
        self::sequential($archive, $path, ['manifest', 'checksums', ...$members]);
        $checks = $archive->read('checksums');
        if (
            strlen($checks) > 16384
            || hash('sha256', $archive->read('manifest').$checks) !== $pkg->indexSha256
        ) {
            throw new \RuntimeException('Package index mismatch');
        }
        $actual = '';
        $receipt = hash_init('sha256');
        $padded = 0;
        foreach ($members as $i => $member) {
            $length = $archive->size($member);
            if ($length > 8 << 20 || (string) $length !== $lengths[$i]) {
                throw new \RuntimeException('Member size mismatch');
            }
            $data = $archive->read($member);
            if ($i < count($modules)) {
                if ($member !== 'modules/'.$parts[$i]->name.'.bin' || $parts[$i]->kind === 4) {
                    throw new \RuntimeException('Unexpected module');
                }
                self::module($pkg->id, $parts[$i], $data);
            } else {
                $name = substr($member, 6);
                if ($name === '' || str_contains($name, '/')) {
                    throw new \RuntimeException('Invalid resource name');
                }
                hash_update($receipt, $name."\0".hash('sha256', $data, true));
                $padded += ($length + 3) & ~3;
            }
            for ($offset = 0; $offset < $length; $offset += 32768) {
                $actual .= hash('sha256', substr($data, $offset, 32768), true);
            }
        }
        if ($checks !== $actual) {
            throw new \RuntimeException('Block checksum mismatch');
        }
        if ($files) {
            self::resources(
                $pkg->id,
                end($parts),
                $fields['res'],
                $padded,
                substr(hash_final($receipt), 0, 32),
            );
        }
    }

    // Phones consume the local ZIP records in order without seeking to the central directory.
    private static function sequential(Archive $archive, string $path, array $names): void
    {
        $stream = fopen($path, 'rb');
        foreach ($names as $i => $name) {
            $stat = $archive->zip->statIndex($i);
            $header = unpack(
                'Vsignature/vversion/vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vlength/vextra',
                fread($stream, 30),
            );
            if (
                $header['signature'] !== 0x04034B50
                || $header['flags'] & ~2048
                || $header['extra']
                || $header['length'] > 95
                || $stat['name'] !== $name
                || $header['length'] !== strlen($name)
                || fread($stream, strlen($name)) !== $name
                || $header['method'] !== $stat['comp_method']
                || ($i < 2 && $header['method'])
                || $header['packed'] !== $stat['comp_size']
                || $header['size'] !== $stat['size']
                || $header['crc'] !== $stat['crc']
                || fseek($stream, $header['packed'], SEEK_CUR) !== 0
            ) {
                throw new \RuntimeException('Expected sequential ZIP');
            }
        }
    }

    private static function module(string $bundle, object $part, string $data): void
    {
        $module = Module::binary($data);
        $h = $module->header;
        $info = $module->info();
        if (
            $h[20] < 1280
            || $h[20] + $h[21] > $h[13]
            || array_slice(explode("\0", substr($data, $h[20] - 1020, $h[21])), 0, 3) !== [
                $info['name'],
                $info['version'],
                $bundle,
            ]
        ) {
            throw new \RuntimeException('Binary identity mismatch');
        }
        $deps = [];
        $low = $module->fields['sdk-min'] ?? [];
        foreach ($module->fields['requires'] ?? [] as $dep) {
            if (str_starts_with($dep, 'core>=')) {
                $low[] = substr($dep, 6);
            } elseif ($dep !== 'core') {
                $deps[] = $dep;
            }
        }
        if (!$low) {
            $low[] = $info['sdk'];
        }
        usort($low, fn ($a, $b) => Version::number($b) <=> Version::number($a));
        $expected = [
            $info['name'],
            $info['version'],
            $h[4],
            $h[1],
            $h[9],
            $h[7],
            $h[13],
            bin2hex(substr($data, 188, 16)),
            $low[0],
            $info['sdk-max'] ?? null,
            $deps,
        ];
        if (
            $expected !== [
                $part->name,
                $part->version,
                $part->kind,
                $part->flash,
                $part->hot,
                $part->data,
                $part->metadata,
                $part->receipt,
                $part->sdkMin,
                $part->sdkMax,
                $part->requires,
            ]
        ) {
            throw new \RuntimeException('Binary metadata mismatch');
        }
    }

    private static function resources(
        string $bundle,
        object $part,
        array $files,
        int $padded,
        string $receipt,
    ): void {
        // Match the firmware's factory resource record and flash page alignment.
        $strings = 2 * strlen($bundle) + 4 + array_sum(array_map(fn ($file) => strlen($file) + 1, $files));
        $header = 1280 + (($strings + 3) & ~3) + 16 * 36 + 12 * count($files);
        $meta = ($header + ($padded >= 65536 ? 1024 : 0) + 4095) & ~4095;
        $size = $meta + (($padded + 4095) & ~4095);
        if (
            count($files) > 32
            || [
                $part->name,
                $part->version,
                $part->flash,
                $part->hot,
                $part->data,
                $part->metadata,
                $part->receipt,
                $part->sdkMin,
                $part->sdkMax,
                $part->requires,
            ] !== [$bundle, '1', $size, 0, 0, $meta, $receipt, '0', null, []]
        ) {
            throw new \RuntimeException('Resource metadata mismatch');
        }
    }
}
