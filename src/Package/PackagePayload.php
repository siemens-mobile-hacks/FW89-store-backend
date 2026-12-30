<?php

declare(strict_types=1);

namespace Store\Package;

/** The v2 installer reads the index first, then verifies each decompressed block. */
final class PackagePayload
{
    public static function verify(Archive $archive, string $path): void
    {
        $fields = $archive->fields;
        $modules = $fields['bin'] ?? [];
        $resources = $fields['res'] ?? [];
        $members = [...$modules, ...array_map(fn ($name) => 'share/'.$name, $resources)];
        if (isset($fields['pkg'])) {
            if ($members || isset($fields['elf'])) {
                throw new \RuntimeException('A collection can only hold packages');
            }
            self::sequential($archive, $path, ['manifest', ...$fields['pkg']], 1);

            return;
        }
        // Older catalog entries may have an ELF and embedded catalog.json.
        if (isset($fields['elf']) && !$modules && !isset($fields['length'])) {
            foreach ($resources as $name) {
                $archive->size('share/'.$name);
            }
            return;
        }
        $lengths = $fields['length'] ?? [];
        if (!$members || isset($fields['elf']) || count($modules) > 8 || count($resources) > 32
            || count($members) !== count($lengths)) {
            throw new \RuntimeException('Package inventory mismatch');
        }
        self::sequential($archive, $path, ['manifest', 'checksums', ...$members], 2);
        if ($archive->size('checksums') > 16384) {
            throw new \RuntimeException('Package checksum index too large');
        }
        $checks = $archive->read('checksums');
        $offset = 0;
        foreach ($members as $i => $member) {
            $length = $archive->size($member);
            if ((string) $length !== $lengths[$i]) {
                throw new \RuntimeException('Member size mismatch');
            }
            $data = $archive->read($member);
            for ($start = 0; $start < $length; $start += 32768) {
                if (hash('sha256', substr($data, $start, 32768), true) !== substr($checks, $offset, 32)) {
                    throw new \RuntimeException('Block checksum mismatch');
                }
                $offset += 32;
            }
        }
        if ($offset !== strlen($checks)) {
            throw new \RuntimeException('Unexpected extra block checksums');
        }
    }

    // Phones consume the local ZIP records in order without seeking to the central directory.
    private static function sequential(Archive $archive, string $path, array $names, int $stored): void
    {
        if ($archive->zip->numFiles !== count($names)) {
            throw new \RuntimeException('Package inventory mismatch');
        }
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
                || $header['size'] > 8 << 20
                || $header['length'] > 95
                || $stat['name'] !== $name
                || $header['length'] !== strlen($name)
                || fread($stream, strlen($name)) !== $name
                || $header['method'] !== $stat['comp_method']
                || ($i < $stored && $header['method'])
                || $header['packed'] !== $stat['comp_size']
                || $header['size'] !== $stat['size']
                || $header['crc'] !== $stat['crc']
                || fseek($stream, $header['packed'], SEEK_CUR) !== 0
            ) {
                throw new \RuntimeException('Expected sequential ZIP');
            }
        }
    }
}
