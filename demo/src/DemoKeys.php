<?php

declare(strict_types=1);

namespace Switchyard\Demo;

use Tollbooth\Auth\ApiKey\ApiKeyFormat;

/**
 * Who calls Ember Roastery's API. Their keys are derived from their names so the README can print them.
 */
final class DemoKeys
{
    /** @var array<string, array{id: string, plan: string, expires_at?: string}> */
    public const array CONSUMERS = [
        // The online shop's storefront.
        'web-shop' => ['id' => 'webshop00001', 'plan' => 'pro'],
        // The phone app: its bursts go over the free plan's limits.
        'mobile-app' => ['id' => 'mobileapp001', 'plan' => 'free'],
        // The cafés' ordering portal: what can be ordered wholesale.
        'cafe-portal' => ['id' => 'cafeportal01', 'plan' => 'pro'],
        // The roastery's ERP: sales reports and wholesale syncs after a roast. Its key expires soon.
        'roastery-erp' => ['id' => 'roasteryerp1', 'plan' => 'partner', 'expires_at' => '2027-01-15'],
        // Fluxx's wholesale_stock_sync workflow, through the Signalbox client "wholesale_portal".
        'wholesale-sync' => ['id' => 'wholesync001', 'plan' => 'partner'],
    ];

    public static function key(string $consumer): string
    {
        $config = self::CONSUMERS[$consumer] ?? throw new \InvalidArgumentException(\sprintf('Unknown demo consumer "%s".', $consumer));

        return \sprintf('tb_live_%s_%s', $config['id'], self::secret($consumer));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function config(): array
    {
        $keys = [];
        foreach (self::CONSUMERS as $name => $consumer) {
            $keys[$name] = array_filter([
                'id' => $consumer['id'],
                'hash' => ApiKeyFormat::hash(self::secret($name)),
                'plan' => $consumer['plan'],
                'expires_at' => $consumer['expires_at'] ?? null,
            ], static fn (mixed $value): bool => null !== $value);
        }

        return $keys;
    }

    private static function secret(string $consumer): string
    {
        return substr(str_repeat(preg_replace('/[^a-z]/', '', $consumer).'Ember2026', 4), 0, 32);
    }
}
