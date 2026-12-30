<?php

declare(strict_types=1);

namespace Store\Controller;

use Store\Logs\LogStore;
use Store\Logs\Upload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

final class LogsController
{
    #[Route('/v1/logs')]
    public function __invoke(Request $request, LogStore $store, RateLimiterFactoryInterface $logsLimiter): ApiResponse
    {
        // The web service overwrites X-Real-IP before forwarding to this private service.
        $address = $request->headers->get('X-Real-IP') ?? $request->getClientIp();
        if (!$logsLimiter->create(hash('sha256', (string) $address))->consume()->isAccepted()) {
            return new ApiResponse(['error' => 'Too many uploads'], 429);
        }
        if (!$request->isMethod('POST')) {
            return new ApiResponse(['error' => 'Use POST'], 405, ['Allow' => 'POST']);
        }
        try {
            return new ApiResponse(['id' => $store->save(Upload::fromRequest($request))]);
        } catch (HttpException $e) {
            return new ApiResponse(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            error_log('Log storage: '.$e->getMessage());

            return new ApiResponse(['error' => 'Cannot store the logs'], 503);
        }
    }
}
