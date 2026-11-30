<?php

declare(strict_types=1);

namespace Switchyard\Demo;

use Doctrine\DBAL\Connection;
use Switchyard\Demo\Model\OrderView;
use Switchyard\Demo\Model\ProductView;
use Switchyard\Demo\Model\StockView;

/**
 * Ember Roastery's own data: the shop's coffees and their orders (behind the shop API), the stock the
 * wholesale portal shows the cafés (written by the fake portal when the wholesale_stock_sync
 * workflow publishes to it, read through the wholesale API), and the state of the demo workflows.
 */
final readonly class Store
{
    public function __construct(private Connection $db)
    {
    }

    public function createTables(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS demo_product (
                sku VARCHAR(16) PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                category VARCHAR(16) NOT NULL,
                price_cents INT NOT NULL,
                stock INT NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_order (
                id VARCHAR(16) PRIMARY KEY,
                sku VARCHAR(16) NOT NULL REFERENCES demo_product (sku),
                quantity INT NOT NULL,
                total_cents INT NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_wholesale_stock (
                sku VARCHAR(16) PRIMARY KEY,
                stock INT NOT NULL,
                synced_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_state (
                id INT PRIMARY KEY,
                attempts INT NOT NULL DEFAULT 0,
                newsletter_fails BOOLEAN NOT NULL DEFAULT FALSE
            );
            CREATE TABLE IF NOT EXISTS demo_lot_queue (id SERIAL PRIMARY KEY, lot INT NOT NULL);
            CREATE TABLE IF NOT EXISTS demo_lot_imported (id SERIAL PRIMARY KEY, lot INT NOT NULL);
            INSERT INTO demo_state (id) VALUES (1) ON CONFLICT DO NOTHING;
            SQL);
    }

    public function seedCatalog(): int
    {
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM demo_product') > 0) {
            return 0;
        }

        $i = 0;
        foreach (Catalog::products() as $sku => $product) {
            $this->db->insert('demo_product', $product + ['sku' => $sku, 'stock' => 20 + (++$i * 7) % 60]);
        }

        return $i;
    }

    /**
     * @return list<ProductView>
     */
    public function products(?string $category, int $limit, int $offset): array
    {
        $rows = null === $category
            ? $this->db->fetchAllAssociative('SELECT * FROM demo_product ORDER BY sku LIMIT ? OFFSET ?', [$limit, $offset])
            : $this->db->fetchAllAssociative('SELECT * FROM demo_product WHERE category = ? ORDER BY sku LIMIT ? OFFSET ?', [$category, $limit, $offset]);

        return array_map(self::toProduct(...), $rows);
    }

    public function product(string $sku): ?ProductView
    {
        $row = $this->db->fetchAssociative('SELECT * FROM demo_product WHERE sku = ?', [$sku]);

        return false === $row ? null : self::toProduct($row);
    }

    /**
     * Places an order and takes its quantity from the stock; null when the stock is too low.
     */
    public function order(string $sku, int $quantity): ?OrderView
    {
        return $this->db->transactional(function () use ($sku, $quantity): ?OrderView {
            $row = $this->db->fetchAssociative('SELECT * FROM demo_product WHERE sku = ? FOR UPDATE', [$sku]);

            if (false === $row || (int) $row['stock'] < $quantity) {
                return null;
            }

            $id = 'ord_'.bin2hex(random_bytes(5));
            $total = (int) $row['price_cents'] * $quantity;
            $this->db->executeStatement('UPDATE demo_product SET stock = stock - ?, updated_at = now() WHERE sku = ?', [$quantity, $sku]);
            $this->db->insert('demo_order', ['id' => $id, 'sku' => $sku, 'quantity' => $quantity, 'total_cents' => $total]);

            return new OrderView($id, $sku, $quantity, $total / 100, new \DateTimeImmutable());
        });
    }

    public function findOrder(string $id): ?OrderView
    {
        $row = $this->db->fetchAssociative('SELECT * FROM demo_order WHERE id = ?', [$id]);

        return false === $row ? null : new OrderView($row['id'], $row['sku'], (int) $row['quantity'], (int) $row['total_cents'] / 100, new \DateTimeImmutable($row['created_at']));
    }

    public function recentOrderId(): ?string
    {
        $id = $this->db->fetchOne('SELECT id FROM demo_order ORDER BY created_at DESC LIMIT 1');

        return false === $id ? null : (string) $id;
    }

    /**
     * The orders placed in the last minutes, oldest first: what the carrier ships and the payments are about.
     *
     * @return list<array{id: string, sku: string, quantity: int, total_cents: int}>
     */
    public function recentOrders(int $minutes, int $limit = 60): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'sku' => (string) $row['sku'], 'quantity' => (int) $row['quantity'], 'total_cents' => (int) $row['total_cents']],
            $this->db->fetchAllAssociative(
                \sprintf("SELECT id, sku, quantity, total_cents FROM demo_order WHERE created_at > now() - interval '%d minutes' ORDER BY created_at LIMIT %d", $minutes, $limit),
            ),
        );
    }

    /**
     * @return array{orders: int, revenue: float, top_product: ?string}
     */
    public function sales(): array
    {
        $totals = $this->db->fetchAssociative("SELECT COUNT(*) AS orders, COALESCE(SUM(total_cents), 0) AS revenue FROM demo_order WHERE created_at > now() - interval '1 day'");
        $top = $this->db->fetchOne("SELECT sku FROM demo_order WHERE created_at > now() - interval '1 day' GROUP BY sku ORDER BY SUM(quantity) DESC LIMIT 1");

        return ['orders' => (int) $totals['orders'], 'revenue' => (int) $totals['revenue'] / 100, 'top_product' => false === $top ? null : (string) $top];
    }

    /**
     * @return array<string, int> stock per SKU, in the shop
     */
    public function shopStock(): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue('SELECT sku, stock FROM demo_product ORDER BY sku'));
    }

    /**
     * Sets the shop's stock to what the warehouse counted. Unknown SKUs are left out and returned.
     *
     * @param array<string, int> $counts stock per SKU
     *
     * @return array{updated: int, unknown: list<string>}
     */
    public function applyWarehouseCounts(array $counts): array
    {
        $known = $this->shopStock();
        $updated = 0;
        $unknown = [];
        foreach ($counts as $sku => $count) {
            if (!\array_key_exists($sku, $known)) {
                $unknown[] = $sku;
                continue;
            }
            if ($known[$sku] !== $count) {
                $this->db->executeStatement('UPDATE demo_product SET stock = ?, updated_at = now() WHERE sku = ?', [$count, $sku]);
                ++$updated;
            }
        }

        return ['updated' => $updated, 'unknown' => $unknown];
    }

    /**
     * @return array<string, int> stock per SKU, as the wholesale portal last received it
     */
    public function wholesaleStock(): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue('SELECT sku, stock FROM demo_wholesale_stock ORDER BY sku'));
    }

    public function saveWholesaleStock(string $sku, int $stock): StockView
    {
        $this->db->executeStatement(
            'INSERT INTO demo_wholesale_stock (sku, stock, synced_at) VALUES (?, ?, now())
             ON CONFLICT (sku) DO UPDATE SET stock = EXCLUDED.stock, synced_at = now()',
            [$sku, $stock],
        );

        return new StockView($sku, $stock, new \DateTimeImmutable());
    }

    /**
     * @return list<StockView>
     */
    public function listWholesaleStock(): array
    {
        return array_map(
            static fn (array $row): StockView => new StockView($row['sku'], (int) $row['stock'], new \DateTimeImmutable($row['synced_at'])),
            $this->db->fetchAllAssociative('SELECT * FROM demo_wholesale_stock ORDER BY sku'),
        );
    }

    public function setNewsletterFails(bool $fails): void
    {
        $this->db->executeStatement('UPDATE demo_state SET newsletter_fails = ? WHERE id = 1', [$fails], ['boolean']);
    }

    public function newsletterFails(): bool
    {
        return (bool) $this->db->fetchOne('SELECT newsletter_fails FROM demo_state WHERE id = 1');
    }

    public function connection(): Connection
    {
        return $this->db;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toProduct(array $row): ProductView
    {
        return new ProductView($row['sku'], $row['name'], $row['category'], (int) $row['price_cents'] / 100, (int) $row['stock']);
    }
}
