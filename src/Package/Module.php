<?php

declare(strict_types=1);

namespace Store\Package;

final readonly class Module
{
    private function __construct(public array $fields, public array $header = [], public ?int $icon = null)
    {
    }

    private static function records(string $data): array
    {
        if (!mb_check_encoding($data, 'UTF-8')) {
            throw new \RuntimeException('Invalid module text');
        }
        $fields = [];
        foreach (explode("\0", $data) as $record) {
            if ($record === '') {
                continue;
            }
            if (!strpos($record, '=')) {
                throw new \RuntimeException('Invalid module record');
            }
            [$key, $value] = explode('=', $record, 2);
            $fields[$key][] = $value;
        }

        return $fields;
    }

    public static function elf(string $data): self
    {
        if (!str_starts_with($data, "\x7fELF")) {
            return new self([]);
        }
        $elf = new Elf($data);
        $fields = self::records($elf->manifest());
        $icon = isset($fields['entry']) ? $elf->icon($fields['entry'][0]) : null;

        return new self($fields, [], $icon);
    }

    public static function binary(string $data): self
    {
        if (strlen($data) < 208 || substr($data, 4, 8) !== 'FW89APP3') {
            throw new \RuntimeException('Invalid binary header');
        }
        $h = array_values(unpack('V49', $data, 12));
        if (
            crc32(substr($data, 4, 200)) !== $h[48]
            || $h[13] < 4096
            || $h[13] > $h[2]
            || $h[2] > $h[1]
            || $h[1] > 8 << 20
            || strlen($data) !== $h[2] - 1020 + $h[19] * 8
            || $h[22] < 1280
            || $h[22] + $h[23] > $h[13]
        ) {
            throw new \RuntimeException('Invalid binary metadata');
        }
        $fields = self::records(substr($data, $h[22] - 1020, $h[23]));
        $icon = null;
        // The app definition starts with three pointers before the 10-bit icon.
        if ($h[10] < 3) {
            $at = $h[[13, 15, 16][$h[10]]] - 1020 + $h[19] * 8 + $h[11] + 12;
            if ($at >= 0 && $at + 2 <= strlen($data)) {
                $icon = unpack('v', $data, $at)[1] & 1023;
            }
        }

        return new self($fields, $h, $icon);
    }

    public function info(): array
    {
        $info = array_map(fn ($values) => end($values), $this->fields);
        if (
            $this->icon !== null
            && $this->icon < 100
            && in_array('fw89_app_def:1', explode(',', $info['abi'] ?? ''), true)
        ) {
            $info['icon'] ??= $this->icon;
        }

        return $info;
    }
}
