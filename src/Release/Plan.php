<?php

declare(strict_types=1);

namespace Store\Release;

use Store\Version;

final class Plan
{
    public static function stage(string $base, array $update, string $channel, string $work): string
    {
        [, $plan] = self::read("$base.release.json");
        self::fields($plan, 'format platform channel commit sdk firmware packages migrations');
        $fw = $plan->firmware;
        self::fields($fw, 'bytes sha256 exportsSha256');
        if (
            $plan->format !== 'FW89/2'
            || $plan->platform !== $update['build']
            || $plan->channel !== null
            || $plan->commit !== $update['version']
            || $fw->bytes !== $update['size']
            || $fw->sha256 !== $update['sha256']
            || !preg_match('/^[a-f0-9]{7,15}$/D', $plan->commit)
            || !preg_match('/^\d+\.\d+$/D', $plan->sdk)
        ) {
            throw new \RuntimeException("$base: metadata does not match platform or firmware");
        }
        self::exports("$base.exports.json", $fw->exportsSha256, $work);
        if (
            !is_array($plan->packages)
            || !$plan->packages
            || !is_array($plan->migrations)
            || count($plan->migrations) > 96
        ) {
            throw new \RuntimeException('Invalid inventory');
        }
        $groups = $seen = $retired = [];
        foreach ($plan->packages as $pkg) {
            self::fields($pkg, 'id sha256 bytes indexSha256 parts');
            if (
                !preg_match('/^[a-z0-9._-]{1,31}$/D', $pkg->id)
                || isset($groups[$pkg->id])
                || !is_array($pkg->parts)
                || !$pkg->parts
                || !is_int($pkg->bytes)
                || $pkg->bytes < 1
                || $pkg->bytes > 8 << 20
                || !preg_match('/^[a-f0-9]{64}$/D', $pkg->sha256)
                || !preg_match('/^[a-f0-9]{64}$/D', $pkg->indexSha256)
            ) {
                throw new \RuntimeException('Invalid package');
            }
            $groups[$pkg->id] = true;
            foreach ($pkg->parts as $part) {
                self::part($part, Version::number($plan->sdk));
                $key = $part->name.'/'.(int) ($part->kind === 4);
                if (isset($seen[$key]) || count($seen) >= 96) {
                    throw new \RuntimeException('Duplicate or excessive package records');
                }
                $seen[$key] = true;
            }
            SystemPackage::stage($pkg, dirname($base), $work);
        }
        foreach ($plan->migrations as $rule) {
            if (
                !is_array($rule)
                || count($rule) !== 2
                || !preg_match('/^[a-z0-9._-]{1,31}$/D', $rule[0])
                || isset($retired[$rule[0]])
                || isset($groups[$rule[0]])
                || ($rule[1] !== null && (!is_string($rule[1]) || !isset($groups[$rule[1]])))
            ) {
                throw new \RuntimeException('Invalid migration');
            }
            $retired[$rule[0]] = true;
        }
        $plan->channel = $channel;
        $data = json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        if (strlen($data) > 65536) {
            throw new \RuntimeException('Oversized release');
        }
        file_put_contents($work.'/'.hash('sha256', $data).'.json', $data);

        return $data;
    }

    private static function part(object $part, array $sdk): void
    {
        self::fields($part, 'name version kind flash hot data metadata receipt sdkMin sdkMax requires');
        if (
            !preg_match('/^[a-z0-9._-]{1,31}$/D', $part->name)
            || strlen($part->version) > 15
            || !in_array($part->kind, [1, 2, 3, 4], true)
            || !preg_match('/^[a-f0-9]{32}$/D', $part->receipt)
        ) {
            throw new \RuntimeException('Invalid package part');
        }
        Version::number($part->version);
        foreach ([$part->flash, $part->hot, $part->data, $part->metadata] as $n) {
            self::integer($n, 0xFFFFFFFF);
        }
        if (
            $part->metadata < 4096
            || $part->metadata > $part->flash
            || $part->flash > 32 << 20
            || $part->metadata % 4096
            || $part->flash % 4096
        ) {
            throw new \RuntimeException('Invalid allocation');
        }
        if (
            Version::number($part->sdkMin) > $sdk
            || ($part->sdkMax !== null && Version::number($part->sdkMax) < $sdk)
        ) {
            throw new \RuntimeException('Incompatible SDK in plan');
        }
        if (
            !is_array($part->requires)
            || array_any(
                $part->requires,
                fn ($dep) => !is_string($dep) || $dep === '' || strpbrk($dep, ",\0") !== false,
            )
            || strlen(implode(',', $part->requires)) >= 768
        ) {
            throw new \RuntimeException('Invalid dependencies');
        }
    }

    private static function read(string $path): array
    {
        if (is_link($path) || !is_file($path) || filesize($path) > 65536) {
            throw new \RuntimeException("$path: invalid release file");
        }
        $data = file_get_contents($path);
        $obj = json_decode($data, flags: JSON_THROW_ON_ERROR);
        // Every colon outside strings represents one key. A duplicate disappears on decode.
        $tokens = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $data);
        if ($tokens === null || substr_count($tokens, ':') !== self::keys($obj)) {
            throw new \RuntimeException("$path: duplicate JSON key");
        }

        return [$data, $obj];
    }

    private static function keys(mixed $value): int
    {
        if (!is_array($value) && !is_object($value)) {
            return 0;
        }
        $count = is_object($value) ? count((array) $value) : 0;
        foreach ($value as $item) {
            $count += self::keys($item);
        }

        return $count;
    }

    private static function fields(object $obj, string $keys): void
    {
        $names = explode(' ', $keys);
        if (count((array) $obj) !== count($names) || array_diff($names, array_keys((array) $obj))) {
            throw new \RuntimeException("Expected fields $keys");
        }
    }

    private static function integer(mixed $n, int $max): void
    {
        if (!is_int($n) || $n < 0 || $n > $max) {
            throw new \RuntimeException('Integer exceeds device limit');
        }
    }

    private static function exports(string $path, string $digest, string $work): void
    {
        [$data, $table] = self::read($path);
        if (hash('sha256', $data) !== $digest) {
            throw new \RuntimeException('Wrong export table digest');
        }
        self::fields($table, 'structures exports internalExports');
        if (
            !is_array($table->structures)
            || !is_array($table->exports)
            || !is_array($table->internalExports)
            || count($table->structures) > 64
        ) {
            throw new \RuntimeException('Invalid export table');
        }
        $rows = array_merge($table->exports, $table->internalExports);
        if (!$rows || count($rows) > 1536) {
            throw new \RuntimeException('Invalid export counts');
        }
        $invalid = fn ($v) => !is_string($v) || $v === '' || str_contains($v, "\0");
        foreach ($table->structures as $row) {
            if (!is_array($row) || count($row) !== 3 || $invalid($row[0])) {
                throw new \RuntimeException('Invalid structure');
            }
            self::integer($row[1], 65535);
            self::integer($row[2], 65535);
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !in_array(count($row), [3, 4], true) || array_any($row, $invalid)) {
                throw new \RuntimeException('Invalid export');
            }
            foreach ([1, 3] as $i) {
                if (!isset($row[$i])) {
                    continue;
                }
                if (
                    !preg_match('/^(0|[1-9]\d*|0x[0-9a-fA-F]+)$/D', $row[$i])
                    || intval($row[$i], 0) > 0xFFFFFFFF
                ) {
                    throw new \RuntimeException('Invalid address');
                }
            }
            // The unsigned 64-bit value may not fit in a PHP integer.
            if (
                !preg_match('/^(0|[1-9]\d{0,19})$/D', $row[2])
                || (strlen($row[2]) === 20 && strcmp($row[2], '18446744073709551615') > 0)
            ) {
                throw new \RuntimeException('Invalid export ID');
            }
        }
        file_put_contents("$work/$digest.exports.json", $data);
    }
}
