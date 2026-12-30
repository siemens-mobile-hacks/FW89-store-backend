<?php

declare(strict_types=1);

namespace Store\Package;

final class Archive
{
    public readonly \ZipArchive $zip;
    public readonly array $fields;
    private $temporary;

    public function __construct(string $path, bool $embedded = false)
    {
        if ($embedded) {
            $this->temporary = tmpfile();
            if (fwrite($this->temporary, $path) !== strlen($path) || !fflush($this->temporary)) {
                throw new \RuntimeException('Cannot stage nested package');
            }
            $path = stream_get_meta_data($this->temporary)['uri'];
        }
        $firmware = str_ends_with($path, '.upd89');
        if (!$firmware && filesize($path) > 8 << 20) {
            throw new \RuntimeException('Package exceeds 8 MiB');
        }
        $z = $this->zip = new \ZipArchive();
        if ($z->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Invalid ZIP');
        }
        $total = 0;
        $seen = [];
        for ($i = 0; $i < $z->numFiles; ++$i) {
            $stat = $z->statIndex($i);
            $name = $stat['name'];
            if (isset($seen[$name])) {
                throw new \RuntimeException("Duplicate ZIP member $name");
            }
            $seen[$name] = true;
            if ($stat['encryption_method'] || !in_array($stat['comp_method'], [0, 8], true)) {
                throw new \RuntimeException('Encrypted or unsupported ZIP member');
            }
            $total += $stat['size'];
            if ($total > 128 << 20 || ($name === 'manifest' && $stat['size'] > 8192)) {
                throw new \RuntimeException('Archive or manifest too large');
            }
            $stream = $z->getStreamIndex($i);
            $hash = hash_init('crc32b');
            if (
                !$stream
                || hash_update_stream($hash, $stream) !== $stat['size']
                || hexdec(hash_final($hash)) !== $stat['crc']
            ) {
                throw new \RuntimeException("Corrupt member $name");
            }
            fclose($stream);
        }
        $text = preg_replace('/^\xef\xbb\xbf/', '', $this->read('manifest'));
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException('Invalid manifest encoding');
        }
        if (!$firmware && !str_starts_with($text, "fw89-package=2\n")) {
            throw new \RuntimeException('unsupported fw89-package');
        }
        $fields = [];
        $lines = preg_split('/\r\n?|\n/', $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        foreach ($lines as $line) {
            if ($firmware && (trim($line) === '' || str_starts_with(ltrim($line), '#'))) {
                continue;
            }
            $pair = explode($firmware ? ':' : '=', $line, 2);
            if (count($pair) !== 2) {
                throw new \RuntimeException('Invalid manifest record');
            }
            [$key, $value] = $pair;
            if ($firmware) {
                $key = strtolower(trim($key));
                $value = trim($value);
            }
            $fields[$key][] = $value;
        }
        $this->fields = $fields;
        if (!$firmware) {
            if ($embedded && isset($fields['pkg'])) {
                throw new \RuntimeException('Nested collections are unsupported');
            }
            PackagePayload::verify($this, $path);
        }
    }

    public function read(string $member): string
    {
        $data = $this->zip->getFromName($member);
        if ($data === false) {
            throw new \RuntimeException("Cannot read member $member");
        }

        return $data;
    }

    public function size(string $member): int
    {
        return $this->zip->statName($member)['size'] ?? throw new \RuntimeException("Missing member $member");
    }

    public function required(string $key): string
    {
        $values = $this->fields[$key] ?? [];
        if (count($values) !== 1 || trim($values[0]) === '') {
            throw new \RuntimeException("Expected one nonempty $key");
        }

        return $values[0];
    }

    public function package(): array
    {
        $f = $this->fields;
        $name = $this->required('name');
        $version = $this->required('version');
        if ($this->required('fw89-package') !== '2' || !preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $name)) {
            throw new \RuntimeException('Invalid package name or format');
        }
        \Store\Version::number($version);
        $members = array_merge($f['elf'] ?? [], $f['bin'] ?? [], $f['pkg'] ?? []);
        if ((!$members && empty($f['res'])) || array_any($members, fn ($member) => !$this->size($member))) {
            throw new \RuntimeException('Missing or empty package contents');
        }

        return [
            'name' => $name,
            'version' => $version,
            'title' => isset($f['title']) ? $this->required('title') : $name,
            'collection' => isset($f['pkg']),
        ];
    }
}
