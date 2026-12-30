<?php

declare(strict_types=1);

namespace Store\Package;

/** Sections and global symbols of little-endian ARM ELF32 modules. */
final class Elf
{
    private array $sections = [];

    public function __construct(string $data)
    {
        if (
            strlen($data) < 52
            || !str_starts_with($data, "\x7fELF\x01\x01")
            || unpack('v', $data, 18)[1] !== 40
        ) {
            throw new \RuntimeException('Expected ARM ELF32');
        }
        $offset = unpack('V', $data, 32)[1];
        [$size, $count, $names] = array_values(unpack('v3', $data, 46));
        if ($size !== 40 || $offset + 40 * $count > strlen($data) || $names >= $count) {
            throw new \RuntimeException('Invalid section table');
        }
        for ($i = 0; $i < $count; ++$i) {
            $s = unpack(
                'Vname/Vtype/Vflags/Vaddress/Voffset/Vsize/Vlink/Vinfo/Valign/Vstride',
                $data,
                $offset + 40 * $i,
            );
            if ($s['type'] !== 8 && $s['offset'] + $s['size'] > strlen($data)) {
                throw new \RuntimeException('Invalid section length');
            }
            $s['data'] = $s['type'] === 8 ? '' : substr($data, $s['offset'], $s['size']);
            $this->sections[] = $s;
        }
        $table = $this->sections[$names]['data'];
        foreach ($this->sections as &$s) {
            $s['name'] = self::cstring($table, $s['name']);
        }
    }

    private static function cstring(string $data, int $at): string
    {
        return substr($data, $at, strcspn($data, "\0", $at));
    }

    public function manifest(): string
    {
        foreach ($this->sections as $s) {
            if ($s['name'] === '.fw89.manifest') {
                return $s['data'];
            }
        }

        return '';
    }

    public function icon(string $entry): ?int
    {
        foreach ($this->sections as $s) {
            if ($s['type'] !== 2) {
                continue;
            }
            $names = $this->sections[$s['link']]['data'];
            for ($i = 0; $i + 16 <= $s['size']; $i += 16) {
                $symbol = unpack('Vname/Voffset/Vsize/Cinfo/x/vsection', $s['data'], $i);
                if (
                    !$symbol['section']
                    || $symbol['size'] < 14
                    || !in_array($symbol['info'] >> 4, [1, 2], true)
                    || self::cstring($names, $symbol['name']) !== $entry
                ) {
                    continue;
                }

                return unpack('v', $this->sections[$symbol['section']]['data'], $symbol['offset'] + 12)[1] &
                    1023;
            }
        }

        return null;
    }

    /** Ignore file offsets, which change with the length of the version record. */
    public function fingerprint(): string
    {
        $parts = [];
        foreach ($this->sections as $s) {
            $body = $s['data'];
            if ($s['name'] === '.fw89.manifest') {
                $body = preg_replace('/(^|\x00)(sdk|version)=[0-9.]+(?=\x00)/', '$1$2=', $body);
            }
            $parts[] = [
                $s['name'],
                $s['type'],
                $s['flags'],
                $s['align'],
                $s['link'],
                $s['info'],
                $body === '' ? $s['size'] : hash('sha256', $body),
            ];
        }

        return hash('sha256', serialize($parts));
    }
}
