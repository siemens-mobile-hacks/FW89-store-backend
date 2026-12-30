<?php

declare(strict_types=1);

namespace Store\Publishing;

use Store\Package\Archive;
use Store\Platform;

final readonly class Firmware
{
    public array $parts;
    public array $update;

    public function __construct(public Archive $archive)
    {
        $f = $archive->fields;
        foreach (['name' => 63, 'version' => 31, 'image' => 63, 'description' => 511] as $field => $limit) {
            if (strlen(implode(' ', $f[$field] ?? [])) > $limit) {
                throw new \RuntimeException("$field exceeds $limit bytes");
            }
        }
        $parts = [];
        foreach ($f['file'] ?? [] as $line) {
            if (!preg_match('/^(0[xX][0-9a-fA-F]+|[0-9]+)\s+(.+)$/D', $line, $m)) {
                throw new \RuntimeException('Invalid File record');
            }
            $offset = intval($m[1], 0);
            if (isset($parts[$offset])) {
                throw new \RuntimeException('Duplicate offset');
            }
            $parts[$offset] = $m[2];
        }
        if (!$parts || count($parts) > 16) {
            throw new \RuntimeException('Expected 1 to 16 File entries');
        }
        ksort($parts);
        $end = 0x80000;
        foreach ($parts as $offset => $member) {
            $size = $archive->size($member);
            if (!$size || $offset < $end || $offset % 2) {
                throw new \RuntimeException('Overlapping, unaligned or empty firmware part');
            }
            $end = $offset + $size;
        }
        $this->parts = $parts;
        $sgold = trim(implode(' ', $f['layout'] ?? [])) !== '';
        $core = $parts[$sgold ? 0x840000 : 0x80000] ?? throw new \RuntimeException('Missing firmware core');
        $header = $archive->zip->getFromName($core, 256);
        if (
            strlen($header) < 256
            || substr($header, 60, 8) !== 'CJKTFW89'
            || unpack('V', $header, 92)[1] > $archive->size($core)
        ) {
            throw new \RuntimeException('Invalid FW89 image header');
        }
        $id = rtrim(substr($header, 84, 8), "\0");
        $images = preg_split('/[\s,]+/', strtolower(implode(' ', $f['image'] ?? [])), -1, PREG_SPLIT_NO_EMPTY);
        [$build, $models] = self::identify($id, $images, $sgold);
        $this->update = [
            'name' => $archive->required('name'),
            'version' => $archive->required('version'),
            'description' => implode("\n", $f['description'] ?? []),
            'images' => $images,
            'header_id' => $id,
            'build' => $build,
            'models' => $models,
        ];
    }

    private static function identify(string $id, array $images, bool $sgold): array
    {
        if ($sgold && $id === 's66full') {
            return ['sgold', Platform::MODELS['sgold']];
        }
        foreach (Platform::MODELS as $build => $phones) {
            if ($sgold || $build === 'sgold') {
                continue;
            }
            $models = [];
            foreach ($phones as $phone) {
                $valid = [$phone, explode('-', $build)[1]];
                if (in_array($id, $valid, true) && (!$images || array_intersect($images, $valid))) {
                    $models[] = $phone;
                }
            }
            if ($models) {
                return [$build, $models];
            }
        }
        throw new \RuntimeException('Unsupported or conflicting image targets');
    }

    public function publicName(string $name, ?string $number): string
    {
        if ($number === null) {
            return $name;
        }
        $prefix = 'FW89-'.$this->update['version'];

        return str_starts_with($name, $prefix) ? 'FW89-'.$number.substr($name, strlen($prefix)) : $name;
    }
}
