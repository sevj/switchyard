<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Switchyard\Demo\Store;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cafés' wholesale portal, a fake partner the demo serves under /fake/wholesale-portal: Fluxx's
 * wholesale_stock_sync workflow publishes the shop's stock to it through Signalbox. One call in 400 is
 * refused as if the portal were busy: now and then a run shows a refusal and a deviation.
 */
final readonly class FakeWholesalePortal
{
    public const string API_KEY = 'wp_ember_stock_sync';

    public function __construct(private Store $store)
    {
    }

    public function stock(Request $request, string $sku): Response
    {
        if (self::API_KEY !== $request->headers->get('X-Portal-Key')) {
            return new JsonResponse(['error' => 'unauthorized', 'message' => 'Unknown API key'], 401);
        }

        if (0 === random_int(0, 399)) {
            return new JsonResponse(['error' => 'busy', 'message' => 'The wholesale portal is busy, retry later.'], 503, ['Retry-After' => '5']);
        }

        $stock = $request->toArray()['stock'] ?? null;
        if (!\is_int($stock) || $stock < 0) {
            return new JsonResponse(['error' => 'invalid_stock', 'message' => 'The stock must be a positive integer.'], 422);
        }

        return new JsonResponse($this->store->saveWholesaleStock($sku, $stock));
    }
}
