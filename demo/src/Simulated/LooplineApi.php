<?php

declare(strict_types=1);

namespace Switchyard\Demo\Simulated;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Testtrack\Api;
use Testtrack\ApiDefinition;
use Testtrack\ApiError;
use Testtrack\Auth\Auth;
use Testtrack\Ids;
use Testtrack\Storage\Database;

/**
 * Loopline, the CRM the shop calls through Signalbox, as difficult as the real ones: OAuth2 client credentials with
 * one-minute tokens, a new token revokes the previous one, contacts refused with the reason in a list of errors.
 * What goes wrong now and then is not here: docker/testtrack.sh asks Testtrack for it.
 */
final class LooplineApi implements ApiDefinition
{
    public function define(Api $api): void
    {
        $format = new LooplineFormat();

        $api->auth(Auth::clientCredentials('/oauth/token', 'ember-shop', 'ember-shop-secret', ttl: 60, onlyLatest: true));
        $api->format($format);

        $api->resource('contacts', '/contacts')
            ->only('get')
            ->ids(Ids::random('003', 12))
            ->check(static function (array $fields): void {
                $email = $fields['Email'] ?? null;
                if (!\is_string($email) || !filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                    throw new ApiError(400, 'INVALID_EMAIL_ADDRESS', 'Email: invalid email address: '.(\is_string($email) ? $email : '?'), ['Email']);
                }
            });

        // Loopline knows its contacts by email: sending one again updates it.
        $api->route('POST', '/contacts', static function (Request $request, Database $db) use ($format): Response {
            $fields = $format->read($request);
            $contacts = $db->records('contacts');
            $existing = isset($fields['Email']) ? $contacts->findOneBy('Email', $fields['Email']) : null;

            return new JsonResponse($format->created(null === $existing ? $contacts->insert($fields) : $contacts->update($existing->id, $fields)), 201);
        });
    }
}
