<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Switchyard\Demo\Store;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mailcrest, the fake mailing platform the newsletter export sends its subscribers to through Signalbox: an API
 * key in a header, a page of subscribers per call. When the store's flag is on, it refuses page 3 for an
 * invalid address, the way the real ones answer: a 422 with the faulty row.
 */
final readonly class FakeMailcrest
{
    public const string API_KEY = 'mc_ember_newsletter';

    public function __construct(private Store $store)
    {
    }

    public function subscribers(Request $request): Response
    {
        if (self::API_KEY !== $request->headers->get('X-Mailcrest-Key')) {
            return new JsonResponse(['error' => 'unauthorized', 'message' => 'Unknown API key'], 401);
        }

        $page = (int) ($request->toArray()['page'] ?? 0);
        if (3 === $page && $this->store->newsletterFails()) {
            return new JsonResponse(['error' => 'invalid_subscriber', 'message' => '"anna.k@@example.com" in row 57 is not an email address', 'row' => 57], 422);
        }

        return new JsonResponse(['page' => $page, 'accepted' => \count($request->toArray()['subscribers'] ?? [])], 202);
    }
}
