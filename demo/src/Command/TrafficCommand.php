<?php

declare(strict_types=1);

namespace Switchyard\Demo\Command;

use Switchyard\Demo\DemoKeys;
use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * Calls the demo API as its consumers would, through the kernel (no network), so Tollbooth records
 * every call: successes, 404s, 409s, 422s, 401s without a key, and 429s from the mobile app's bursts.
 */
#[AsCommand('demo:traffic', 'Send live calls to the demo API, as its consumers would, until stopped')]
final readonly class TrafficCommand
{
    public function __construct(
        private KernelInterface $kernel,
        private Store $store,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Calls per second')] float $rate = 1.0,
        #[Option('Seconds to run, 0 for ever')] int $duration = 0,
    ): int {
        $end = $duration > 0 ? time() + $duration : \PHP_INT_MAX;
        $sent = 0;
        $statuses = [];

        $io->writeln(\sprintf('Sending about %.1f calls per second. Ctrl+C to stop.', $rate));

        while (time() < $end) {
            foreach ($this->nextCalls() as [$consumer, $method, $path, $body]) {
                $status = $this->send($consumer, $method, $path, $body);
                $statuses[$status] = ($statuses[$status] ?? 0) + 1;

                if (0 === ++$sent % 100) {
                    ksort($statuses);
                    $io->writeln(\sprintf('%s  %d calls · %s', date('H:i:s'), $sent, implode(' · ', array_map(static fn (int $code, int $count): string => $code.'×'.$count, array_keys($statuses), $statuses))));
                }
            }

            usleep((int) (1_000_000 / max(0.1, $rate) * (0.5 + mt_rand() / mt_getrandmax())));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<array{?string, string, string, ?array<string, mixed>}> consumer (null: no key), method, path, body
     */
    private function nextCalls(): array
    {
        $product = \sprintf('p_%03d', random_int(1, 40));
        $roll = random_int(1, 100);

        // About every ten minutes at one call per second, the ERP asks for a stock sync: an API call that
        // starts a Fluxx run, linked both ways (Tollbooth → Fluxx).
        if (1 === random_int(1, 600)) {
            return [['erp-connector', 'POST', '/catalog/stock-syncs', null]];
        }

        return match (true) {
            $roll <= 18 => [['web-shop', 'GET', '/catalog/products?page='.random_int(1, 2), null]],
            $roll <= 34 => [['web-shop', 'GET', '/catalog/products/'.(random_int(1, 20) > 1 ? $product : 'p_999'), null]],
            $roll <= 48 => [['web-shop', 'POST', '/catalog/orders', random_int(1, 12) > 1
                ? ['product_id' => $product, 'quantity' => random_int(1, 6)]
                : ['product_id' => $product, 'quantity' => 0]]],
            $roll <= 54 => [['web-shop', 'GET', '/catalog/orders/'.(random_int(1, 6) > 1 ? ($this->store->recentOrderId() ?? 'o_missing') : 'o_missing'), null]],
            $roll <= 70 => [['mobile-app', 'GET', '/catalog/products?category='.['books', 'games', 'music', 'films'][random_int(0, 3)], null]],
            // A burst: more calls in a few seconds than the free plan allows, so some get a 429.
            $roll <= 74 => array_fill(0, 8, ['mobile-app', 'GET', '/catalog/products/'.$product, null]),
            $roll <= 84 => [['erp-connector', 'GET', '/catalog/reports/sales', null]],
            $roll <= 94 => [['erp-connector', 'GET', '/partner/stock', null]],
            default => [[null, 'GET', '/catalog/products', null]],
        };
    }

    /**
     * @param ?array<string, mixed> $body
     */
    private function send(?string $consumer, string $method, string $path, ?array $body): int
    {
        $server = [
            'REMOTE_ADDR' => null === $consumer ? '198.51.100.'.random_int(2, 250) : '203.0.113.'.(crc32($consumer) % 200 + 10),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => ($consumer ?? 'curl').'/1.0',
        ];

        if (null !== $consumer) {
            $server['HTTP_X_API_KEY'] = DemoKeys::key($consumer);
        }

        $request = Request::create('/api'.$path, $method, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $response = $this->kernel->handle($request);

        if ($this->kernel instanceof TerminableInterface) {
            $this->kernel->terminate($request, $response);
        }

        return $response->getStatusCode();
    }
}
