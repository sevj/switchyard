<?php

declare(strict_types=1);

use Switchyard\Demo\DemoKernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

$kernel = new DemoKernel(getenv('DEMO_ENV') ?: 'prod', '1' === getenv('DEMO_DEBUG'));
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
