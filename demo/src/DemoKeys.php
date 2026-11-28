<?php

declare(strict_types=1);

namespace Switchyard\Demo;

use Tollbooth\Auth\ApiKey\ApiKeyFormat;

/**
 * The demo API's consumers. Their keys are derived from their names so the README can print them.
 */
final class DemoKeys
{
    /** @var array<string, array{id: string, plan: string, expires_at?: string}> */
    public const array CONSUMERS = [
        'web-shop' => ['id' => 'webshop00001', 'plan' => 'pro'],
        'mobile-app' => ['id' => 'mobileapp001', 'plan' => 'free'],
        'erp-connector' => ['id' => 'erpconnect01', 'plan' => 'partner', 'expires_at' => '2027-01-15'],
        'fluxx-sync' => ['id' => 'fluxxsync001', 'plan' => 'partner'],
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
        return substr(str_repeat(preg_replace('/[^a-z]/', '', $consumer).'Demo2026', 4), 0, 32);
    }
}
