<?php

declare(strict_types=1);

namespace Store\Tests;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class WebTest extends StoreTestCase
{
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->servers) as $server) {
            $server->stop();
        }
        parent::tearDown();
    }

    private function serve(string $role, array $env): string
    {
        $binary = new ExecutableFinder()->find('frankenphp');
        if (!$binary) {
            self::markTestSkipped('Run the Docker test image for the FrankenPHP integration test.');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $tmp = "$this->root/$role-tmp";
        mkdir($tmp);
        $server = new Process([$binary, 'run', '--config', 'Caddyfile'], dirname(__DIR__), $env + [
            'STORE_ROLE' => $role,
            'HTTP_LISTEN' => $address,
            'HTTP_ROOT' => dirname(__DIR__).'/http',
            'TMPDIR' => $tmp,
            'XDG_CONFIG_HOME' => $tmp,
            'XDG_DATA_HOME' => $tmp,
            'GOMAXPROCS' => '2',
            'ACCESS_LOG' => "$tmp/access.log",
        ]);
        $this->servers[] = $server;
        $server->start();
        for ($i = 0; $i < 200 && $server->isRunning(); ++$i) {
            if ($socket = @stream_socket_client("tcp://$address", timeout: 0.1)) {
                fclose($socket);

                return $address;
            }
            usleep(25000);
        }
        self::fail($server->getErrorOutput());
    }

    private function request(string $url, int $status, array $headers = [], ?string $body = null): array
    {
        $context = stream_context_create(['http' => [
            'ignore_errors' => true,
            'timeout' => 5,
            'method' => $body === null ? 'GET' : 'POST',
            'header' => $headers,
            'content' => $body ?? '',
        ]]);
        $data = file_get_contents("http://$url", context: $context);
        $response = http_get_last_response_headers();
        self::assertStringContainsString(" $status ", $response[0], $url);

        return [$data, implode("\n", $response)];
    }

    public function testPublicRoutes(): void
    {
        $this->publish();
        $web = $this->serve('web', [
            'PUBLIC_ROOT' => $this->public,
            'APP_INDEX' => "$this->public/v1/apps.json",
        ]);

        $pages = ['/' => 'index', '/apps/chat' => 'app', '/ru/apps/chat' => 'ru/app', '/install' => 'install'];
        foreach ($pages as $path => $page) {
            [$html, $headers] = $this->request($web.$path, 200);
            self::assertStringEqualsFile("$this->public/site/$page.html", $html);
            self::assertStringContainsString('Content-Security-Policy:', $headers);
        }
        self::assertStringEqualsFile("$this->public/site/ru/404.html", $this->request("$web/ru/missing", 404)[0]);
        [$css, $headers] = $this->request("$web/static/style.css", 200, ['Accept-Encoding: gzip']);
        self::assertStringEqualsFile("$this->public/site/static/style.css", gzdecode($css));
        self::assertStringContainsString('max-age=3600', $headers);

        $this->request("$web/v1/apps", 200);
        $this->request("$web/v1/apps.json?page=0", 400);
        $this->request("$web/v1/other.json", 404);
        $this->request("$web/.lock", 404);
        foreach (['firmware', 'sgold/channels', 'sgold/stable/latest', 'sgold2-132x176/testing/history', 'sgold2-240x320/one-offs'] as $feed) {
            [$data, $headers] = $this->request("$web/v1/$feed.json", 200, ['If-None-Match: *']);
            self::assertStringEqualsFile("$this->public/v1/$feed.json", $data);
            self::assertStringContainsString('Cache-Control: no-store', $headers);
        }
        file_put_contents("$this->public/v1/sgold/stable/release.json", '{}');
        [, $headers] = $this->request("$web/v1/sgold/stable/release.json", 200);
        self::assertStringContainsString('Cache-Control: no-cache', $headers);

        $file = '/files/'.hash('sha256', 'sample').'.pkg89';
        [, $headers] = $this->request($web.$file, 404);
        self::assertStringNotContainsString('immutable', $headers);
        file_put_contents($this->public.$file, 'sample');
        [$data, $headers] = $this->request("$web$file/App.pkg89", 206, ['Range: bytes=2-']);
        self::assertSame('mple', $data);
        self::assertStringContainsString('Content-Disposition: attachment', $headers);
        self::assertStringContainsString('immutable', $headers);
        self::assertSame('sample', $this->request($web.$file, 200)[0]);
    }

    public function testAccessLog(): void
    {
        $this->publish();
        $web = $this->serve('web', [
            'PUBLIC_ROOT' => $this->public,
            'APP_INDEX' => "$this->public/v1/apps.json",
            'TRUSTED_PROXIES' => '127.0.0.1',
        ]);
        $agent = 'FW89/aea5a04+ (EL71)';
        $paths = ['/v1/apps?platform=sgold2-240x320&sdk=0.103', '/v1/sgold/channels.json', '/missing'];
        foreach ($paths as $path) {
            $this->request($web.$path, $path === '/missing' ? 404 : 200, ["User-Agent: $agent", 'X-Real-IP: 192.0.2.1']);
        }
        $file = "$this->root/web-tmp/access.log";
        for ($i = 0; $i < 200 && substr_count((string) @file_get_contents($file), "\n") < count($paths); ++$i) {
            usleep(25000);
        }
        $entries = array_map(json_decode(...), file($file));
        self::assertSame($paths, array_map(static fn ($e) => $e->request->uri, $entries));
        foreach ($entries as $entry) {
            self::assertSame([$agent], $entry->request->headers->{'User-Agent'});
            self::assertSame('192.0.2.1', $entry->request->client_ip);
        }
        self::assertSame(0600, fileperms($file) & 0777);
    }

    public function testPrivateUploads(): void
    {
        $this->publish();
        mkdir("$this->root/logs");
        $logs = $this->serve('logs', ['LOGS' => "$this->root/logs"]);
        $web = $this->serve('web', [
            'PUBLIC_ROOT' => $this->public,
            'LOGS_UPSTREAM' => $logs,
            'TRUSTED_PROXIES' => '127.0.0.1',
        ]);
        $this->request("$logs/v1/apps", 404);
        $zip = $this->zip("$this->root/test.zip", ['logs/test' => 'line']);
        $headers = ['Content-Type: application/zip', 'X-Real-IP: 192.0.2.1'];
        [$result] = $this->request("$web/v1/logs", 200, $headers, $zip);
        $id = json_decode($result, true)['id'];
        self::assertStringEqualsFile("$this->root/logs/$id.zip", $zip);
        $this->request("$web/logs/$id.zip", 404);
        for ($i = 0; $i < 4; ++$i) {
            $this->request("$web/v1/logs", 400, $headers, 'bad');
        }
        $this->request("$web/v1/logs", 429, $headers, 'bad');
        $this->request("$web/v1/logs", 405, ['X-Real-IP: 192.0.2.2']);
    }
}
