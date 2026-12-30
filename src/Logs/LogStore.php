<?php

declare(strict_types=1);

namespace Store\Logs;

use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class LogStore
{
    public function __construct(
        private string $directory,
        private int $days = 30,
        private int $capacity = 524288000,
    ) {
    }

    public function save(Upload $upload): string
    {
        // Serialize quota checks and commits across FrankenPHP threads.
        $lock = @fopen($this->directory, 'r');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock log directory');
        }
        $now = time();
        $this->reserve(strlen($upload->data) + strlen($upload->description), $now);
        $id = gmdate('Ymd-His', $now).'-'.bin2hex(random_bytes(6));
        $path = $this->directory.'/'.$id;
        try {
            $this->write("$path.part", $upload->data);
            if ($upload->description !== '') {
                $this->write("$path.txt", $upload->description);
            }
            if (!rename("$path.part", "$path.zip")) {
                throw new \RuntimeException('Cannot commit ZIP');
            }
        } catch (\Throwable $e) {
            @unlink("$path.part");
            @unlink("$path.txt");
            throw $e;
        }

        return $id;
    }

    private function reserve(int $total, int $now): void
    {
        foreach (new \DirectoryIterator($this->directory) as $file) {
            if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}\.(zip|txt|part)$/D', $file->getFilename())) {
                continue;
            }
            if ($file->getMTime() < $now - 86400 * $this->days) {
                if (!unlink($file->getPathname())) {
                    throw new \RuntimeException('Cannot prune logs');
                }
            } else {
                $total += $file->getSize();
            }
        }
        if ($total > $this->capacity) {
            throw new HttpException(507, 'No room for more logs');
        }
    }

    private function write(string $path, string $data): void
    {
        $file = fopen($path, 'xb');
        if (!$file || !chmod($path, 0600) || fwrite($file, $data) !== strlen($data) || !fsync($file)) {
            throw new \RuntimeException('Cannot write logs');
        }
    }
}
