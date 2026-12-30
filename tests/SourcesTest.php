<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Build\BuildSelection;
use Store\Build\PrepareApps;
use Store\Build\SourceRegistry;
use Store\Build\Toolchain;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

final class SourcesTest extends StoreTestCase
{
    public function testRegistryBuildsPinnedCommitAndChecksIdentity(): void
    {
        $repo = "$this->root/app";
        mkdir($repo);
        $git = static fn (...$args) => new Process(['git', ...$args], $repo)->mustRun();
        $git('init', '-q', '-b', 'main');
        $git('config', 'user.email', 'test@example.org');
        $git('config', 'user.name', 'Test');
        file_put_contents("$repo/fw89.json", json_encode([
            'schema' => 1, 'name' => 'chat', 'version' => '1',
            'platforms' => ['sgold2-240x320'], 'description' => 'Pinned version',
        ]));
        $this->app("$repo/input.pkg89");
        $git('add', '.');
        $git('commit', '-qm', 'first');
        $pin = Toolchain::commit($repo);
        file_put_contents("$repo/fw89.json", '{"schema":1,"name":"another","version":"2"}');
        $git('commit', '-qam', 'next');
        $path = "$this->root/sources.json";
        file_put_contents($path, json_encode([
            'fw89' => ['repository' => './app', 'ref' => 'main'],
            'apps' => [
                'chat' => ['repository' => './app', 'ref' => $pin],
                'unselected' => ['repository' => './offline', 'ref' => 'main'],
            ],
        ]));
        $registry = SourceRegistry::read($path);
        $source = $registry->apps['chat'];
        $selection = BuildSelection::resolve($registry, ['chat'], [], false, false);
        self::assertSame([$source + ['id' => 'chat']], $selection->projects);
        $prebuilt = BuildSelection::resolve($registry, ['chat'], ["$repo/input.pkg89"], true, false);
        self::assertSame([], $prebuilt->projects);
        self::assertSame(['chat' => "$repo/input.pkg89"], $prebuilt->packages);
        self::assertSame($repo, $source['repository']);
        $tools = new Toolchain($this->root, 1);
        mkdir("$this->root/tools/sdk", 0700, true);
        $tool = "$this->root/tools/sdk/fw89pkg";
        file_put_contents($tool, "#!/bin/sh\ncp input.pkg89 chat.pkg89\n");
        chmod($tool, 0700);
        $tree = "$this->root/checkout";
        $package = $tools->app($source['repository'], $this->root, $tree, false, $source['ref'], 'chat');
        self::assertSame($pin, Toolchain::commit($tree));
        $prepare = new PrepareApps(new BufferedOutput());
        $out = "$this->uploads/apps";
        $origin = [$package => ['app' => $pin, 'fw89' => str_repeat('a', 40)]];
        self::assertSame(1, $prepare->update($this->root, [$package], $out, false, ['chat'], $origin));
        $file = glob("$out/chat/*.source.json")[0];
        $record = json_decode(file_get_contents($file), true);
        self::assertSame($origin[$package] + ['sha256' => hash_file('sha256', $package)], $record);
        self::assertSame([0, 1], $this->publish());
        self::assertSame('Pinned version', $this->feed('apps')['apps'][0]['description']);
        $this->expectExceptionMessage('Expected chat');
        $tools->app($repo, $this->root, "$tree-next", false, 'main', 'chat');
    }

    public function testRejectsInvalidRegistryBeforeCheckout(): void
    {
        $file = "$this->root/sources.json";
        file_put_contents($file, '{"fw89":{"repository":"./","ref":"--upload-pack"},"apps":{}}');
        $this->expectExceptionMessage('Expected repository and ref');
        SourceRegistry::read($file);
    }

    public function testBadSecondPlatformDoesNotWriteFirst(): void
    {
        $out = "$this->uploads/apps";
        $pkg = "$this->root/repo/chat.pkg89";
        $this->app($pkg);
        file_put_contents("$this->root/repo/fw89.json", json_encode([
            'schema' => 1, 'name' => 'chat', 'version' => '1',
            'screenshots' => ['132x176' => ['missing.png']],
        ]));
        try {
            new PrepareApps(new BufferedOutput())->update($this->root, [$pkg], $out, false, []);
            self::fail('Accepted missing screenshot');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid screenshot', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($out);
    }
}
