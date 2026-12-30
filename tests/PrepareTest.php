<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Build\PrepareApps;
use Symfony\Component\Console\Output\BufferedOutput;

final class PrepareTest extends StoreTestCase
{
    private function inventory(string $dir, string $version = '1', array $extra = []): void
    {
        if (!is_dir("$this->root/packages/chat")) {
            mkdir("$this->root/packages/chat", 0700, true);
        }
        file_put_contents("$dir/store.json", '{"chat.pkg89":"packages/chat/fw89.json"}');
        file_put_contents("$this->root/packages/chat/fw89.json", json_encode($extra + [
            'schema' => 1, 'name' => 'chat', 'version' => $version, 'build' => ['firmware' => true],
            'description' => ['en' => 'Chats', 'ru' => 'Чаты'], 'title' => ['en' => 'Chat', 'ru' => 'Чат'],
        ]));
    }

    public function testSelectedFirmwareAppSkipsOtherPackagesAndUsesManifest(): void
    {
        $platform = 'sgold2-240x320';
        $built = "$this->root/build/$platform/packages";
        $this->app("$built/chat.pkg89");
        file_put_contents("$built/store.json", json_encode([
            'missing.elf' => 'apps/missing/fw89.json', 'chat.pkg89' => 'apps/chat/fw89.json',
        ]));
        mkdir("$this->root/apps/chat", 0700, true);
        file_put_contents("$this->root/apps/chat/fw89.json", json_encode([
            'schema' => 1, 'name' => 'chat', 'version' => '1',
            'title' => ['en' => 'Chat', 'ru' => 'Чат'],
            'description' => ['en' => 'Chats', 'ru' => 'Чаты'],
            'build' => ['firmware' => true], 'license' => 'MIT', 'authors' => [['name' => 'Alice']],
            'categories' => ['Social'], 'homepage' => 'https://example.org/',
            'screenshots' => ['240x320' => ['large.png'], '132x176' => ['small.png']],
        ]));
        file_put_contents("$this->root/large.png", "\x89PNG\r\n\x1a\nlarge");
        $out = "$this->uploads/apps";
        mkdir("$out/other", 0700, true);
        file_put_contents("$out/other/other.json", 'unchanged');
        $tools = new PrepareApps(new BufferedOutput());
        self::assertSame(1, $tools->update($this->root, [], $out, true, ['chat']));
        self::assertDirectoryDoesNotExist("$out/chat");
        self::assertSame(1, $tools->update($this->root, [], $out, false, ['chat']));
        self::assertSame(0, $tools->update($this->root, [], $out, false, ['chat']));
        self::assertSame('unchanged', file_get_contents("$out/other/other.json"));
        self::assertSame([0, 1], $this->publish());
        $entry = $this->feed('apps')['apps'][0];
        self::assertSame([$platform], $entry['platforms']);
        self::assertSame('Чат', $entry['translations']['ru']['title']);
        self::assertSame('MIT', $entry['license']);
        self::assertSame('Alice', $entry['authors'][0]['name']);
        self::assertSame(['Social'], $entry['categories']);
        self::assertSame('https://example.org/', $entry['homepage']);
        self::assertSame("\x89PNG\r\n\x1a\nlarge", file_get_contents($this->public.$entry['screenshots'][0]));
    }

    public function testMissingSelectionFailsBeforeWriting(): void
    {
        $built = "$this->root/build/sgold2-240x320/packages";
        $this->app("$built/chat.pkg89");
        $this->inventory($built);
        $tools = new PrepareApps(new BufferedOutput());
        try {
            $tools->update($this->root, [], "$this->uploads/apps", false, ['chat', 'typo']);
            self::fail('Accepted an unknown app');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('typo', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist("$this->uploads/apps");
    }

    public function testStandaloneAppNeedsNoFirmwarePackageList(): void
    {
        $path = "$this->root/repo/chat.pkg89";
        $this->app($path);
        $manifest = [
            'schema' => 1, 'name' => 'chat', 'version' => '1', 'title' => 'Chat',
            'platforms' => ['sgold2-132x176'], 'description' => 'Only this app',
        ];
        $save = fn ($fields) => file_put_contents("$this->root/repo/fw89.json", json_encode($fields + $manifest));
        $tools = new PrepareApps(new BufferedOutput());
        $run = fn () => $tools->update($this->root, [$path], "$this->uploads/apps", false, []);
        $save([]);
        self::assertSame(1, $run());
        self::assertSame(0, $run());
        self::assertSame([0, 1], $this->publish());
        $entry = $this->feed('apps')['apps'][0];
        self::assertSame(['sgold2-132x176'], $entry['platforms']);
        self::assertSame('Only this app', $entry['description']);
        file_put_contents("$this->root/outside.png", "\x89PNG\r\n\x1a\n");
        foreach ([
            'identity' => ['version' => '2'],
            'Invalid screenshot' => ['screenshots' => ['../outside.png']],
            'Invalid project' => ['schema' => 2],
        ] as $message => $fields) {
            $save($fields);
            try {
                $run();
                self::fail('Accepted invalid project metadata');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testTargetedPublishRetainsOldCatalogAndFirmwareWithoutRescanning(): void
    {
        $platform = 'sgold2-240x320';
        $out = "$this->uploads/apps";
        $old = "$out/chat/chat-1-$platform-sdk0.90.pkg89";
        $this->app($old, '1', '0.90', "platforms=$platform\n");
        $this->publish();
        $previous = $this->feed('apps')['apps'][0];
        // Old uploads cannot be ingested by the v2 publisher. The previous download remains public.
        $this->zip($old, ['manifest' => "fw89-package=1\nname=chat\nversion=1\n"]);
        $plan = "$this->public/v1/$platform/stable/release.json";
        file_put_contents($plan, 'keep');
        file_put_contents("$this->uploads/stable/pending.upd89", 'not ready');
        $built = "$this->root/build/$platform/packages";
        $this->app("$built/chat.pkg89", '1', '0.104');
        $this->inventory($built);
        $tools = new PrepareApps(new BufferedOutput());
        $run = fn () => $tools->update($this->root, [], $out, false, ['chat']);
        self::assertSame(1, $run());
        self::assertSame(0, $run());
        $publisher = new \Store\Publishing\Publisher();
        self::assertSame([0, 2], $publisher->publish($this->root, $tools->prepared));
        self::assertSame([0, 2], $publisher->publish($this->root, $tools->prepared));
        self::assertSame('keep', file_get_contents($plan));
        self::assertContains($previous, $this->feed('apps')['apps']);
        self::assertFileExists($this->public.$previous['url']);
        $this->refused('unsupported fw89-package');
    }

    public function testSelectedPackageMustBelongToAppDirectory(): void
    {
        $wrong = "$this->uploads/apps/other/chat.pkg89";
        $this->app($wrong);
        $this->expectExceptionMessage('App folder must match');
        (new \Store\Publishing\Publisher())->publish($this->root, [$wrong]);
    }

    public function testPreparationAndVersionHistory(): void
    {
        $platform = 'sgold2-240x320';
        $built = "$this->root/build/$platform/packages";
        $app = "$built/chat.pkg89";
        $this->app($app);
        $this->inventory($built);
        file_put_contents("$this->root/shot.png", "\x89PNG\r\n\x1a\nfirst");
        $save = fn ($version) => $this->inventory($built, $version, ['screenshots' => ['shot.png']]);
        $save('1');
        $out = "$this->uploads/apps";
        $output = new BufferedOutput();
        $tools = new PrepareApps($output, [$platform => '240x320']);
        $run = fn ($dry = false) => $tools->update($this->root, [], $out, $dry);
        self::assertSame(1, $run(true));
        self::assertDirectoryDoesNotExist($out);
        self::assertSame(1, $run());
        $base = "$out/chat/chat-1-$platform-sdk0.90";
        $hash = hash_file('sha256', "$base.pkg89");
        self::assertSame('Чат', json_decode(file_get_contents("$base.json"))->translations->ru->title);
        $save('1.10');
        $this->app($app, '1.10', '0.104');
        self::assertSame(0, $run());
        self::assertStringContainsString('but for the number', $output->fetch());
        file_put_contents("$this->root/shot.png", "\x89PNG\r\n\x1a\nsecond");
        self::assertSame(1, $run());
        self::assertSame("\x89PNG\r\n\x1a\nsecond", file_get_contents("$base.screenshots/01.png"));
        self::assertSame($hash, hash_file('sha256', "$base.pkg89"));
        $save('1');
        $this->app($app, '1', '0.90', '', 'b');
        try {
            $run();
            self::fail('Overwrote existing package');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Increase the application version', $e->getMessage());
        }
        $save('1');
        $this->app($app, '1', '0.104', '', 'b');
        self::assertSame(1, $run());
        $save('1.10');
        $this->app($app, '1.10', '0.104', '', 'c');
        self::assertSame(1, $run());
        self::assertCount(3, glob("$out/chat/*.pkg89"));
        self::assertSame(0, $run());
        $save('1');
        $this->app($app, '1', '0.104', '', 'b');
        self::assertSame(0, $run());
        $this->app($app, '1.10', '0.104', '', 'c');
        $this->inventory($built, '1.10', ['platforms' => ['sgold']]);
        self::assertSame(0, $run());
        self::assertStringContainsString('not built now', $output->fetch());
        file_put_contents("$built/store.json", '{"other.elf":"packages/other/fw89.json"}');
        $this->expectExceptionMessage('missing firmware manifest');
        $run();
    }
}
