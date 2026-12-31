<?php

declare(strict_types=1);

namespace Store\Tests;

final class ReleaseTest extends StoreTestCase
{
    private const FEED = 'sgold2-240x320/stable/release';

    private function plan(string $record, string $member, string $payload, array $part): array
    {
        $base = $this->firmware();
        $manifest = "fw89-package=2\nname=chat\nversion=1\n$record\nlength=".strlen($payload)."\n";
        $checks = '';
        foreach (str_split($payload, 32768) as $chunk) {
            $checks .= hash('sha256', $chunk, true);
        }
        $pkg = $this->zip("$this->root/chat.pkg89", [
            'manifest' => $manifest,
            'checksums' => $checks,
            $member => $payload,
        ]);
        $sha = hash('sha256', $pkg);
        mkdir("$this->uploads/packages");
        $path = "$this->uploads/packages/$sha.pkg89";
        rename("$this->root/chat.pkg89", $path);
        chmod($path, 0644);
        $exports =
            '{"structures":[["abi",1,0]],"exports":[["demo","0x100","18446744073709551615"]],"internalExports":[]}';
        file_put_contents("$base.exports.json", $exports);
        $fw = [
            'bytes' => filesize("$base.upd89"),
            'sha256' => hash_file('sha256', "$base.upd89"),
            'exportsSha256' => hash('sha256', $exports),
        ];
        $package = [
            'id' => 'chat',
            'bytes' => strlen($pkg),
            'sha256' => $sha,
            'indexSha256' => hash('sha256', $manifest.$checks),
            'parts' => [$part],
        ];
        $plan = [
            'format' => 'FW89/2',
            'platform' => 'sgold2-240x320',
            'channel' => null,
            'commit' => 'abcdef1',
            'sdk' => '0.104',
            'firmware' => $fw,
            'packages' => [$package],
            'migrations' => [['old', 'chat']],
        ];
        file_put_contents("$base.release.json", json_encode($plan));
        $this->publish();
        $channels = $this->feed('sgold2-240x320/channels')['channels'];
        self::assertSame(['stable', 'stable-plan'], $channels['el71']);
        self::assertSame([], $this->feed('sgold2-132x176/channels')['channels']['s75']);
        self::assertSame(array_replace($plan, ['channel' => 'stable']), $this->feed(self::FEED));
        self::assertSame(
            $exports,
            file_get_contents($this->public.'/files/'.$fw['exportsSha256'].'.exports.json'),
        );

        return [$base, $plan, $path];
    }

    public function testResourcePlanAndPinnedDownloads(): void
    {
        $payload = str_repeat('example', 6000);
        $receipt = substr(hash('sha256', "hello\0".hash('sha256', $payload, true)), 0, 32);
        $part = [
            'name' => 'chat',
            'version' => '1',
            'kind' => 4,
            'flash' => 49152,
            'hot' => 0,
            'data' => 0,
            'metadata' => 4096,
            'receipt' => $receipt,
            'sdkMin' => '0',
            'sdkMax' => null,
            'requires' => [],
        ];
        [$base, $plan, $upload] = $this->plan('res=hello', 'share/hello', $payload, $part);
        $stored = $this->public.'/files/'.basename($upload);
        self::assertSame(fileinode($stored), fileinode($upload));
        $feed = "$this->public/v1/".self::FEED.'.json';
        $expected = file_get_contents($feed);
        unlink($upload);
        $this->publish();
        self::assertFileExists($stored);
        $sidecar = "$base.release.json";
        $bad = [];
        foreach ([[['chat', null]], [['old', 'none']], [['old', null], ['old', 'chat']]] as $rules) {
            $bad[] = array_replace($plan, ['migrations' => $rules]);
        }
        foreach (
            [['flash' => 0], ['flash' => 45056], ['receipt' => str_repeat('0', 32)], ['metadata' => 8192]] as $change
        ) {
            $bad[] = array_replace_recursive($plan, ['packages' => [['parts' => [$change]]]]);
        }
        $bad[] = array_replace_recursive($plan, ['packages' => [['indexSha256' => str_repeat('0', 64)]]]);
        $bad[] = array_replace_recursive($plan, ['firmware' => ['bytes' => 1]]);
        foreach ($bad as $invalid) {
            file_put_contents($sidecar, json_encode($invalid));
            $this->refused();
            self::assertSame($expected, file_get_contents($feed));
        }
        file_put_contents($sidecar, '{"sdk":"0.104",'.substr(json_encode($plan), 1));
        $this->refused('duplicate JSON key');
        file_put_contents($sidecar, json_encode($plan));
        unlink("$base.exports.json");
        $this->refused('invalid release file');
        unlink($sidecar);
        $this->publish();
        self::assertFileDoesNotExist($feed);
        self::assertFileExists($this->public.'/files/'.hash('sha256', $expected).'.json');
    }

    public function testBinaryMetadataAndDependencies(): void
    {
        $identity = implode("\0", ['chat', '1', 'chat', '']);
        $text =
            "name=chat\0version=1\0kind=library\0sdk=0.104\0sdk-min=0.90\0sdk-max=0.105\0requires=core>=0.100\0requires=helper>=1\0";
        $h = array_fill(0, 49, 0);
        $h[1] = $h[2] = $h[13] = 4096;
        $h[4] = 3;
        $h[20] = 1280;
        $h[21] = strlen($identity);
        $h[22] = 1280 + strlen($identity);
        $h[23] = strlen($text);
        $header = 'FW89APP3'.substr(pack('V*', ...$h), 0, 192);
        $binary = str_pad(
            str_pad("\0\0\0\0".$header.pack('V', crc32($header)), 260, "\0").$identity.$text,
            3076,
            "\0",
        );
        $part = [
            'name' => 'chat',
            'version' => '1',
            'kind' => 3,
            'flash' => 4096,
            'hot' => 0,
            'data' => 0,
            'metadata' => 4096,
            'receipt' => str_repeat('0', 32),
            'sdkMin' => '0.100',
            'sdkMax' => '0.105',
            'requires' => ['helper>=1'],
        ];
        [$base, $plan] = $this->plan('bin=modules/chat.bin', 'modules/chat.bin', $binary, $part);
        foreach ([['sdkMin' => '0.90'], ['sdkMax' => '0.106'], ['requires' => []]] as $wrong) {
            $plan['packages'][0]['parts'][0] = array_replace($part, $wrong);
            file_put_contents("$base.release.json", json_encode($plan));
            $this->refused('metadata mismatch');
        }
    }
}
