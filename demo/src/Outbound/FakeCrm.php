<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Loopline, the fake CRM the shop calls through Signalbox, as difficult as the real ones: OAuth2 client credentials
 * with one-minute tokens, a new token revokes the previous one, tokens revoked early now and then,
 * contacts refused with the reason in a list of errors, HTML error pages, slow answers.
 */
final readonly class FakeCrm
{
    public const string CLIENT_ID = 'ember-shop';
    public const string CLIENT_SECRET = 'ember-shop-secret';
    private const string TOKEN = 'fake_crm.token';

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function token(Request $request): Response
    {
        if (self::CLIENT_ID !== $request->request->get('client_id') || self::CLIENT_SECRET !== $request->request->get('client_secret')) {
            return new JsonResponse(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401);
        }

        if (random_int(1, 100) <= 10) {
            return $this->htmlError(503, 'Service Temporarily Unavailable');
        }

        // Only the latest token is valid: issuing one revokes the previous one.
        $token = bin2hex(random_bytes(12));
        $item = $this->cache->getItem(self::TOKEN);
        $item->set($token)->expiresAfter(60);
        $this->cache->save($item);

        return new JsonResponse(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 60]);
    }

    public function contact(Request $request, string $id): Response
    {
        return $this->authorized($request) ?? new JsonResponse(['Id' => $id, 'Email' => 'customer'.$id.'@example.com', 'LoyaltyTier' => ['bean', 'roast', 'ember'][(int) $id % 3]]);
    }

    public function createContact(Request $request): Response
    {
        if (null !== $refused = $this->authorized($request)) {
            return $refused;
        }

        $email = $request->toArray()['Email'] ?? '';
        if (!\is_string($email) || !filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse([['message' => 'Email: invalid email address: '.(\is_string($email) ? $email : '?'), 'errorCode' => 'INVALID_EMAIL_ADDRESS', 'fields' => ['Email']]], 400);
        }

        $roll = random_int(1, 100);
        if ($roll <= 5) {
            return $this->htmlError(500, 'Internal Server Error');
        }
        if ($roll <= 8) {
            sleep(3);
        }

        return new JsonResponse(['id' => '003'.bin2hex(random_bytes(6)), 'success' => true], 201);
    }

    private function authorized(Request $request): ?Response
    {
        $item = $this->cache->getItem(self::TOKEN);
        $sent = substr((string) $request->headers->get('Authorization'), 7);

        if (!$item->isHit() || $item->get() !== $sent) {
            return new JsonResponse(['error' => 'invalid_token', 'error_description' => 'Session expired or invalid'], 401);
        }

        if (random_int(1, 100) <= 5) {
            $this->cache->deleteItem(self::TOKEN);

            return new JsonResponse(['error' => 'invalid_token', 'error_description' => 'Session expired or invalid'], 401);
        }

        return null;
    }

    private function htmlError(int $status, string $title): Response
    {
        return new Response('<!doctype html><html><head><title>'.$status.' '.$title.'</title></head><body><h1>'.$title.'</h1><p>nginx</p></body></html>', $status, ['Content-Type' => 'text/html']);
    }
}
