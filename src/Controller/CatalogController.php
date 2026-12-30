<?php

declare(strict_types=1);

namespace Store\Controller;

use Store\Catalog\Search;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CatalogController
{
    #[Route('/v1/apps')]
    #[Route('/v1/apps.json')]
    public function __invoke(Request $request, string $index): ApiResponse
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return new ApiResponse(['error' => 'Use GET or HEAD'], 405, ['Allow' => 'GET, HEAD']);
        }
        try {
            $data = json_decode((string) @file_get_contents($index), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data['platforms'] ?? null) || !is_array($data['apps'] ?? null)) {
                throw new \UnexpectedValueException();
            }

            return new ApiResponse(Search::search($data, $request->server->get('QUERY_STRING', '')));
        } catch (\InvalidArgumentException $e) {
            return new ApiResponse(['error' => $e->getMessage()], 400);
        } catch (\Throwable) {
            return new ApiResponse(['error' => 'Catalog unavailable'], 503);
        }
    }
}
