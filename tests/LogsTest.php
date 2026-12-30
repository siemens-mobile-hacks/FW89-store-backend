<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Controller\LogsController;
use Store\Logs\LogStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class LogsTest extends StoreTestCase
{
    private function send(
        string $data,
        string $type = 'application/zip',
        ?string $length = null,
        string $method = 'POST',
        int $capacity = 524288000,
    ): int {
        $request = Request::create(
            '/v1/logs',
            $method,
            server: ['CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => $length ?? (string) strlen($data)],
            content: $data,
        );
        $limiter = new RateLimiterFactory(['id' => 'logs', 'policy' => 'no_limit'], new InMemoryStorage());
        $response = new LogsController()($request, new LogStore("$this->root/logs", 30, $capacity), $limiter);
        self::assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));

        return $response->getStatusCode();
    }

    private function form(array $fields): int
    {
        $body = '';
        foreach ($fields as [$key, $value]) {
            $body .= "--test\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
        }

        return $this->send($body."--test--\r\n", 'multipart/form-data; boundary=test');
    }

    public function testPrivateStorageExpiryAndQuota(): void
    {
        $dir = "$this->root/logs";
        mkdir($dir);
        $zip = $this->zip("$this->root/data", ['logs/sub/a' => 'line']);
        self::assertSame(200, $this->send($zip));
        $path = glob("$dir/*.zip")[0];
        self::assertMatchesRegularExpression('/^\d{8}-\d{6}-[0-9a-f]{12}\.zip$/', basename($path));
        self::assertSame($zip, file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(507, $this->send($zip, capacity: strlen($zip) + 1));
        touch($path, 1);
        touch("$dir/notes.txt", 1);
        self::assertSame(200, $this->send($zip));
        self::assertFileDoesNotExist($path);
        self::assertFileExists("$dir/notes.txt");
        self::assertCount(1, glob("$dir/*.zip"));
    }

    public function testInvalidRequests(): void
    {
        mkdir("$this->root/logs");
        self::assertSame(405, $this->send('', method: 'GET'));
        self::assertSame(415, $this->send('', 'text/plain'));
        self::assertSame(411, $this->send('', length: '-1'));
        self::assertSame(413, $this->send('', length: '2097153'));
        self::assertSame(400, $this->send('', length: '1'));
        self::assertSame(400, $this->send('invalid'));
        foreach (['logs/', 'other', 'logs/../escape', 'logs/a\b'] as $name) {
            self::assertSame(400, $this->send($this->zip("$this->root/data", [$name => 'line'])));
        }
        self::assertSame([], glob("$this->root/logs/*"));
    }

    public function testForm(): void
    {
        mkdir("$this->root/logs");
        $zip = $this->zip("$this->root/data", [
            'logs/a' => random_bytes(10000)."\r\n--te\0",
            '__MACOSX/logs/b' => 'x',
        ]);
        $log = ['logs', $zip];
        $text = ['description', "It froze\r\nЗависло "];
        self::assertSame(400, $this->send($zip));
        foreach (
            [
                [$log],
                [$text],
                [$log, $text, $text],
                [$log, ['other', 'x']],
                [$log, ['Description', 'x']],
                [$log, ['description', "\xff"]],
                [$log, ['description', ' ']],
            ] as $fields
        ) {
            self::assertSame(400, $this->form($fields));
        }
        self::assertSame(413, $this->form([$log, ['description', str_repeat('Я', 2001)]]));
        self::assertSame(200, $this->form([$text, $log]));
        $path = glob("$this->root/logs/*.zip")[0];
        self::assertSame($zip, file_get_contents($path));
        $note = substr($path, 0, -4).'.txt';
        self::assertSame("It froze\nЗависло", file_get_contents($note));
        self::assertSame(0600, fileperms($note) & 0777);
    }
}
