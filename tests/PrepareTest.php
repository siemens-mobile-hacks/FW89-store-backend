<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Build\PrepareApps;
use Symfony\Component\Console\Output\BufferedOutput;

final class PrepareTest extends StoreTestCase
{
    public function testPreparationAndVersionHistory(): void
    {
        $platform = 'sgold2-240x320';
        $built = "$this->root/build/$platform/packages";
        $app = "$built/chat.pkg89";
        $this->app($app);
        file_put_contents("$built/packages.txt", "chat.pkg89\n");
        file_put_contents("$this->root/shot.png", 'first');
        $toml = "[chat]\nen=\"Chats\"\nru=\"Чаты\"\nru_title=\"Чат\"\nscreenshots=[\"shot.png\"]\n";
        file_put_contents("$this->root/apps.toml", $toml);
        $out = "$this->uploads/apps";
        $output = new BufferedOutput();
        $tools = new PrepareApps($this->root, $output, [$platform => ['el71', '240x320']]);
        $run = fn ($dry = false) => $tools->update($this->root, [], $out, $dry);
        self::assertSame(1, $run(true));
        self::assertDirectoryDoesNotExist($out);
        self::assertSame(1, $run());
        $base = "$out/chat-1-$platform-sdk0.90";
        $hash = hash_file('sha256', "$base.pkg89");
        self::assertSame('Чат', json_decode(file_get_contents("$base.json"))->translations->ru->title);
        $this->app($app, '1.10', '0.104');
        self::assertSame(0, $run());
        self::assertStringContainsString('but for the number', $output->fetch());
        file_put_contents("$this->root/shot.png", 'second');
        self::assertSame(1, $run());
        self::assertSame('second', file_get_contents("$base.screenshots/01.png"));
        self::assertSame($hash, hash_file('sha256', "$base.pkg89"));
        $this->app($app, '1', '0.90', '', 'b');
        try {
            $run();
            self::fail('Overwrote existing package');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Increase the application version', $e->getMessage());
        }
        $this->app($app, '1', '0.104', '', 'b');
        self::assertSame(1, $run());
        $this->app($app, '1.10', '0.104', '', 'c');
        self::assertSame(1, $run());
        self::assertCount(3, glob("$out/*.pkg89"));
        self::assertSame(0, $run());
        file_put_contents("$this->root/apps.toml", $toml."not_on=[\"$platform\"]\n");
        self::assertSame(0, $run());
        self::assertStringContainsString('not built now', $output->fetch());
        file_put_contents("$built/packages.txt", "other.elf\n");
        $this->expectExceptionMessage('No listing');
        $run();
    }
}
