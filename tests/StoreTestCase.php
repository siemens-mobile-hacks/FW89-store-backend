<?php

declare(strict_types=1);

namespace Store\Tests;

use PHPUnit\Framework\TestCase;
use Store\Publishing\Publisher;
use Symfony\Component\Filesystem\Filesystem;

abstract class StoreTestCase extends TestCase
{
    protected string $root;
    protected string $uploads;
    protected string $public;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/store-test-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->uploads = "$this->root/uploads";
        $this->public = "$this->root/public";
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    protected function publish(): array
    {
        return new Publisher()->publish($this->root);
    }

    protected function feed(string $name): array
    {
        return json_decode(file_get_contents("$this->public/v1/$name.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function refused(string $message = ''): void
    {
        try {
            $this->publish();
            self::fail('Expected publication to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    protected function zip(string $path, array $files): string
    {
        new Filesystem()->mkdir(dirname($path));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($files as $name => $data) {
            $zip->addFromString($name, $data);
            if (in_array($name, ['manifest', 'checksums'], true)) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            } else {
                $zip->setCompressionName($name, \ZipArchive::CM_DEFLATE, 6);
            }
        }
        self::assertTrue($zip->close());
        clearstatcache();

        return file_get_contents($path);
    }

    protected function app(
        string $file,
        string $version = '1',
        string $sdk = '0.90',
        string $listing = '',
        string $code = 'a',
    ): string {
        $manifest = "fw89-package=2\nname=chat\nversion=$version\n".$listing."elf=a.elf\n";
        $fields = "kind=ui\0version=$version\0sdk=$sdk\0code=$code\0";
        $names = "\0.fw89.manifest\0.shstrtab\0";
        $head = 52 + strlen($fields) + strlen($names);
        $elf =
            str_pad("\x7fELF\x01\x01\x01", 16, "\0").
            pack('v2V5v6', 1, 40, 1, 0, 0, $head, 0, 52, 0, 0, 40, 3, 2);
        $elf .=
            $fields.
            $names.
            str_repeat("\0", 40).
            pack('V10', 1, 1, 0, 0, 52, strlen($fields), 0, 0, 1, 0).
            pack('V10', 16, 3, 0, 0, 52 + strlen($fields), strlen($names), 0, 0, 1, 0);

        return $this->zip($file, ['manifest' => $manifest, 'a.elf' => $elf]);
    }

    protected function image(string $target = '240x320'): string
    {
        $image = str_repeat("\0", 256);
        $image = substr_replace($image, 'CJKTFW89', 60, 8);

        return substr_replace($image, $target, 84, strlen($target));
    }

    protected function firmware(
        string $dir = 'stable/2026-12-01-01',
        string $image = '240x320',
        string $commit = 'abcdef1',
    ): string {
        $base = "$this->uploads/$dir/FW89-".$commit.'_E71_EL71';
        $this->zip("$base.upd89", [
            'manifest' => "Name: FW89\nVersion: $commit\nImage: $image\nDescription: One\nDescription: Two\nFile: 0x80000 core.bin\n",
            'core.bin' => $this->image(),
        ]);

        return $base;
    }
}
