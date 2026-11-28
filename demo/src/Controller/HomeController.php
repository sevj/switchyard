<?php

declare(strict_types=1);

namespace Switchyard\Demo\Controller;

use Switchyard\Demo\Command\SetupCommand;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo's home page: where each back office lives and how to log in.
 */
final readonly class HomeController
{
    public function __invoke(): Response
    {
        $email = SetupCommand::ADMIN_EMAIL;
        $password = SetupCommand::ADMIN_PASSWORD;

        return new Response(<<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Switchyard demo</title>
            <style>
            body { font: 15px/1.5 system-ui, sans-serif; max-width: 44rem; margin: 3rem auto; padding: 0 1rem; color: #222; }
            a { color: #b45309; } code { background: #f3f3f3; padding: 0 .3em; border-radius: 3px; }
            li { margin: .4rem 0; }
            </style>
            </head>
            <body>
            <h1>Switchyard demo</h1>
            <p>Fluxx and Tollbooth installed side by side in one Symfony application, with workers, live traffic and workflows on a timetable.</p>
            <ul>
            <li><a href="/switchyard/fluxx">Fluxx</a>: workflows, runs, live runs, runtime and health</li>
            <li><a href="/switchyard/tollbooth">Tollbooth</a>: the demo API's map, endpoints, requests, consumers and health</li>
            <li><a href="/_tollbooth/docs/catalog">API documentation</a> (public)</li>
            </ul>
            <p>One login for both: <code>{$email}</code> / <code>{$password}</code>.</p>
            </body>
            </html>
            HTML);
    }
}
