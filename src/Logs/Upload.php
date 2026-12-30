<?php

declare(strict_types=1);

namespace Store\Logs;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class Upload
{
    private const LIMIT = 2097152;

    private function __construct(public string $data, public string $description)
    {
    }

    public static function fromRequest(Request $request): self
    {
        $type = $request->headers->get('Content-Type', '');
        $kind = strtolower(trim(explode(';', $type, 2)[0]));
        $web = $kind === 'multipart/form-data';
        if (!$web && $kind !== 'application/zip') {
            throw new HttpException(415, 'Expected application/zip');
        }
        $length = $request->headers->get('Content-Length', '');
        if (!ctype_digit($length)) {
            throw new HttpException(411, 'Expected Content-Length');
        }
        if (strlen($length) > 9 || (int) $length > self::LIMIT + ($web ? 16384 : 0)) {
            throw new HttpException(413, 'Larger than 2 MiB');
        }
        $body = $request->getContent();
        if (strlen($body) !== (int) $length) {
            throw new HttpException(400, 'Incomplete');
        }
        [$data, $text] = $web ? self::form($type, $body) : [$body, ''];
        if (strlen($data) > self::LIMIT) {
            throw new HttpException(413, 'Larger than 2 MiB');
        }
        self::checkZip($data, $web);

        return new self($data, $text);
    }

    // Read the two fields directly so that duplicate names are rejected, including file fields.
    private static function form(string $type, string $body): array
    {
        if (!preg_match('/;\s*boundary=("[^"\r\n]{1,70}"|[^";\s]{1,70})\s*(?:;|$)/i', $type, $m)) {
            throw new HttpException(400, 'Bad Content-Type');
        }
        $boundary = preg_quote(trim($m[1], '"'), '~');
        $parts = preg_split('~(?:^|\r\n)--'.$boundary.'(?:--(?:\r\n)?$|\r\n)~D', $body, 5);
        if (count($parts) !== 4 || $parts[0] !== '' || $parts[3] !== '') {
            throw new HttpException(400, 'Expected logs and description once each');
        }
        $fields = [];
        foreach ([$parts[1], $parts[2]] as $part) {
            $pair = explode("\r\n\r\n", $part, 2);
            if (
                count($pair) !== 2
                || !preg_match(
                    '/^Content-Disposition:\s*form-data;[^\r\n]*?\bname="([^"\r\n]+)"/im',
                    $pair[0],
                    $m,
                )
                || !in_array($m[1], ['logs', 'description'], true)
                || isset($fields[$m[1]])
            ) {
                throw new HttpException(400, 'Expected logs and description once each');
            }
            $fields[$m[1]] = $pair[1];
        }
        if (!mb_check_encoding($fields['description'], 'UTF-8')) {
            throw new HttpException(400, 'Expected UTF-8');
        }
        $text = mb_trim(str_replace("\r\n", "\n", $fields['description']));
        if ($text === '') {
            throw new HttpException(400, 'Expected a description');
        }
        if (mb_strlen($text) > 2000) {
            throw new HttpException(413, 'Description longer than 2000 characters');
        }

        return [$fields['logs'], $text];
    }

    private static function checkZip(string $data, bool $web): void
    {
        $temp = tmpfile();
        if (!$temp || fwrite($temp, $data) !== strlen($data) || !fflush($temp)) {
            throw new \RuntimeException('Temporary file unavailable');
        }
        $zip = new \ZipArchive();
        if ($zip->open(stream_get_meta_data($temp)['uri'], \ZipArchive::RDONLY) !== true) {
            throw new HttpException(400, 'Expected a ZIP');
        }
        if ($zip->numFiles > 1000) {
            throw new HttpException(400, 'Too many files in the ZIP');
        }
        $hasFile = false;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if ($web && str_starts_with($name, '__MACOSX/')) {
                continue;
            }
            if (
                !str_starts_with($name, 'logs/')
                || str_contains($name, '\\')
                || in_array('..', explode('/', $name), true)
            ) {
                throw new HttpException(400, 'Expected files under logs/');
            }
            if (!str_ends_with($name, '/')) {
                $hasFile = true;
            }
        }
        if (!$hasFile) {
            throw new HttpException(400, 'Expected files under logs/');
        }
    }
}
