<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Platform;
use Store\Publishing\Website;

final class PublishTest extends StoreTestCase
{
    public function testLatestPerPhoneAndKit(): void
    {
        $old = $this->firmware();
        $base = $this->firmware('stable/2026-12-02-01', 'el71', 'bbb1234');
        $this->app($base.'_Apps.pkg89');
        $this->app($base.'_Java.pkg89');
        $this->app($base.'_SSH_server.pkg89');
        file_put_contents(dirname($base).'/VERSION', "0.2.0\n");
        file_put_contents($base.'_Full_From_0008.bin', str_pad($this->image(), 65536, "\xff"));
        $this->firmware('testing/2026-12-03-01');
        $one = $this->firmware('one-offs');
        self::assertSame([4, 0], $this->publish());
        $prefix = 'sgold2-240x320';
        $rows = $this->feed("$prefix/stable/latest")['updates'];
        self::assertSame([['el71'], ['e71']], array_column($rows, 'models'));
        self::assertSame('0.2.0', $rows[0]['release']);
        self::assertSame('bbb1234', $rows[0]['version']);
        self::assertSame('chat', $rows[0]['apps']['name']);
        self::assertSame("One\nTwo", $rows[1]['description']);
        self::assertSame(['e71', 'el71'], $this->feed("$prefix/stable/history")['updates'][1]['models']);
        self::assertSame(basename($one).'.upd89', $this->feed("$prefix/one-offs")['updates'][0]['filename']);
        self::assertCount(1, $this->feed("$prefix/testing/latest")['updates']);
        $channels = $this->feed("$prefix/channels")['channels'];
        self::assertContains('stable', $channels['el71']);
        self::assertNotContains('stable-plan', $channels['el71']);
        self::assertNotContains('testing-plan', $channels['el71']);
        $site = $this->feed('firmware')['releases'][1];
        self::assertSame(['apps', 'java'], array_column($site['packages'], 'kind'));
        self::assertSame('FW89-0.2.0_E71_EL71_Install.zip', $site['zip']['name']);
        self::assertSame(0x80000, $site['files'][0]['address']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->public.$site['zip']['url']));
        self::assertSame('FW89-0.2.0_E71_EL71_Full_From_0008.bin', $zip->getNameIndex(0));
        $this->publish();
        self::assertSame($site, $this->feed('firmware')['releases'][1]);
        file_put_contents($base.'_Full_From_0008.bin', str_repeat('x', 65536));
        $this->refused('different firmware');
        self::assertSame($rows, $this->feed("$prefix/stable/latest")['updates']);
    }

    public function testSgoldInstall(): void
    {
        $dir = "$this->uploads/stable/2026-12-01-01";
        $base = "$dir/FW89-abcdef1_SGOLD";
        $image = $this->image('s66full');
        $this->zip("$base.upd89", [
            'manifest' => "Name: FW89\nVersion: abcdef1\nLayout: a b\nFile: 0x80000 start\nFile: 0x840000 core\n",
            'start' => $image,
            'core' => $image,
        ]);
        $block = str_pad($image, 65536, "\xff");
        file_put_contents($base.'_Firmware_From_0084.bin', $block);
        $this->refused('Start');
        file_put_contents("$dir/FW89_SGOLD_Start-1_From_0008.bin", $block);
        file_put_contents(
            $base.'_Apps-only_S66-S65-SP65-CX65-CX70-M65-C65-C6V-C72-SL65_From_0100.bin',
            $block,
        );
        $this->refused('apps');
        file_put_contents($base.'_Agave-FFmpeg-only_C75-ME75-CF75-CX75-M75-SK65_From_00E0.bin', $block);
        $this->publish();
        self::assertSame(Platform::MODELS['sgold'], $this->feed('sgold/stable/latest')['updates'][0]['models']);
        self::assertSame(
            ['firmware', 'apps', 'apps', 'start'],
            array_column($this->feed('firmware')['releases'][0]['files'], 'kind'),
        );
    }

    public function testBadFolderDuplicateAndOrphan(): void
    {
        $bad = $this->firmware('stable/2026-02-30-01');
        $this->refused('YYYY-MM-DD-NN');
        unlink("$bad.upd89");
        $this->firmware();
        $other = $this->firmware(commit: 'bbbbbbb');
        $this->refused('Duplicate');
        unlink("$other.upd89");
        $this->app($other.'_Apps.pkg89');
        $this->refused('missing matching');
    }

    public function testWebsite(): void
    {
        $this->publish();
        $used = [];
        $source = dirname(__DIR__).'/website';
        foreach (Website::PAGES as $page) {
            foreach (['', 'ru/'] as $lang) {
                $text = file_get_contents("$this->public/site/$lang$page.html");
                self::assertStringNotContainsString('{{', $text);
                self::assertDoesNotMatchRegularExpression('/<[^>]+ (style|on[a-z]+)=/', $text);
            }
            $used[] = "title.$page";
            $used[] = "about.$page";
        }
        foreach (["$source/layout.html", ...glob("$source/pages/*.html")] as $path) {
            preg_match_all('/\{\{\s*([a-z0-9_.]+)\s*\}\}/', file_get_contents($path), $matches);
            array_push($used, ...$matches[1]);
        }
        $strings = Website::strings('en');
        self::assertSame(array_keys($strings), array_keys(Website::strings('ru')));
        $script = file_get_contents("$source/static/site.js");
        preg_match_all("/\\bt\\('(\w+)'/", $script, $matches);
        foreach ($matches[1] as $key) {
            self::assertArrayHasKey("js.$key", $strings);
        }
        foreach (array_diff(array_keys($strings), $used) as $key) {
            self::assertStringStartsWith('js.', $key);
            $name = substr($key, 3);
            self::assertTrue(
                str_contains($script, "'$name'")
                    || str_contains($script, 't('.chr(96).explode('_', $name)[0].'_'),
                $key,
            );
        }
        $phones = json_decode(file_get_contents("$source/phones.json"), true);
        foreach (Platform::MODELS as $platform => $models) {
            $matching = array_filter($phones, fn ($p) => $p['platform'] === $platform);
            self::assertEqualsCanonicalizing($models, array_map('strtolower', array_column($matching, 'name')));
        }
    }
}
