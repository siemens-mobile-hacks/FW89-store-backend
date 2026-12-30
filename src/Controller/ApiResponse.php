<?php

declare(strict_types=1);

namespace Store\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;

final class ApiResponse extends JsonResponse
{
    public function __construct(array $data, int $status = 200, array $headers = [])
    {
        parent::__construct(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            $headers + ['Cache-Control' => 'no-store'],
            true,
        );
        $this->headers->set('Content-Length', (string) strlen($this->getContent()));
    }
}
