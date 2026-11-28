<?php

declare(strict_types=1);

namespace Switchyard\Demo;

use Doctrine\DBAL\Connection;
use Switchyard\Demo\Model\OrderView;
use Switchyard\Demo\Model\ProductView;
use Switchyard\Demo\Model\StockView;

/**
 * The demo's own data: a small catalog with orders (behind the catalog API), the partner's copy of the
 * stock (behind the partner API, written by the catalog_sync workflow), and the state of the demo
 * workflows.
 */
final readonly class Store
{
    private const array CATEGORIES = ['books', 'games', 'music', 'films'];

    public function __construct(private Connection $db)
    {
    }

    public function createTables(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS demo_product (
                id VARCHAR(16) PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                category VARCHAR(16) NOT NULL,
                price_cents INT NOT NULL,
                stock INT NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_order (
                id VARCHAR(16) PRIMARY KEY,
                product_id VARCHAR(16) NOT NULL REFERENCES demo_product (id),
                quantity INT NOT NULL,
                total_cents INT NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_partner_stock (
                product_id VARCHAR(16) PRIMARY KEY,
                stock INT NOT NULL,
                synced_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT now()
            );
            CREATE TABLE IF NOT EXISTS demo_state (
                id INT PRIMARY KEY,
                attempts INT NOT NULL DEFAULT 0,
                fail_pages BOOLEAN NOT NULL DEFAULT FALSE
            );
            CREATE TABLE IF NOT EXISTS demo_queue (id SERIAL PRIMARY KEY, item INT NOT NULL);
            CREATE TABLE IF NOT EXISTS demo_written (id SERIAL PRIMARY KEY, item INT NOT NULL);
            INSERT INTO demo_state (id) VALUES (1) ON CONFLICT DO NOTHING;
            SQL);
    }

    public function seedCatalog(): int
    {
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM demo_product') > 0) {
            return 0;
        }

        $words = ['Signal', 'Junction', 'Night', 'Express', 'Harbour', 'Atlas', 'Copper', 'Meridian', 'Lantern', 'Orchard'];

        for ($i = 1; $i <= 40; ++$i) {
            $this->db->insert('demo_product', [
                'id' => \sprintf('p_%03d', $i),
                'name' => $words[$i % 10].' '.$words[intdiv($i, 4) % 10].' '.$i,
                'category' => self::CATEGORIES[$i % 4],
                'price_cents' => 500 + ($i * 137) % 4500,
                'stock' => 20 + ($i * 7) % 60,
            ]);
        }

        return 40;
    }

    /**
     * @return list<ProductView>
     */
    public function products(?string $category, int $limit, int $offset): array
    {
        $rows = null === $category
            ? $this->db->fetchAllAssociative('SELECT * FROM demo_product ORDER BY id LIMIT ? OFFSET ?', [$limit, $offset])
            : $this->db->fetchAllAssociative('SELECT * FROM demo_product WHERE category = ? ORDER BY id LIMIT ? OFFSET ?', [$category, $limit, $offset]);

        return array_map(self::toProduct(...), $rows);
    }

    public function product(string $id): ?ProductView
    {
        $row = $this->db->fetchAssociative('SELECT * FROM demo_product WHERE id = ?', [$id]);

        return false === $row ? null : self::toProduct($row);
    }

    /**
     * Places an order and takes its quantity from the stock; null when the stock is too low.
     */
    public function order(string $productId, int $quantity): ?OrderView
    {
        return $this->db->transactional(function () use ($productId, $quantity): ?OrderView {
            $row = $this->db->fetchAssociative('SELECT * FROM demo_product WHERE id = ? FOR UPDATE', [$productId]);

            if (false === $row || (int) $row['stock'] < $quantity) {
                return null;
            }

            $id = 'o_'.bin2hex(random_bytes(6));
            $total = (int) $row['price_cents'] * $quantity;
            $this->db->executeStatement('UPDATE demo_product SET stock = stock - ?, updated_at = now() WHERE id = ?', [$quantity, $productId]);
            $this->db->insert('demo_order', ['id' => $id, 'product_id' => $productId, 'quantity' => $quantity, 'total_cents' => $total]);

            return new OrderView($id, $productId, $quantity, $total / 100, new \DateTimeImmutable());
        });
    }

    public function findOrder(string $id): ?OrderView
    {
        $row = $this->db->fetchAssociative('SELECT * FROM demo_order WHERE id = ?', [$id]);

        return false === $row ? null : new OrderView($row['id'], $row['product_id'], (int) $row['quantity'], (int) $row['total_cents'] / 100, new \DateTimeImmutable($row['created_at']));
    }

    public function recentOrderId(): ?string
    {
        $id = $this->db->fetchOne('SELECT id FROM demo_order ORDER BY created_at DESC LIMIT 1');

        return false === $id ? null : (string) $id;
    }

    /**
     * @return array{orders: int, revenue: float, top_product: ?string}
     */
    public function sales(): array
    {
        $totals = $this->db->fetchAssociative("SELECT COUNT(*) AS orders, COALESCE(SUM(total_cents), 0) AS revenue FROM demo_order WHERE created_at > now() - interval '1 day'");
        $top = $this->db->fetchOne("SELECT product_id FROM demo_order WHERE created_at > now() - interval '1 day' GROUP BY product_id ORDER BY SUM(quantity) DESC LIMIT 1");

        return ['orders' => (int) $totals['orders'], 'revenue' => (int) $totals['revenue'] / 100, 'top_product' => false === $top ? null : (string) $top];
    }

    /**
     * Brings stock back, as a delivery would, so the catalog never runs dry.
     */
    public function restock(): int
    {
        return (int) $this->db->executeStatement('UPDATE demo_product SET stock = stock + 30, updated_at = now() WHERE stock < 10');
    }

    /**
     * @return array<string, int> stock per product id
     */
    public function catalogStock(): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue('SELECT id, stock FROM demo_product ORDER BY id'));
    }

    /**
     * @return array<string, int> stock per product id, as the partner last received it
     */
    public function partnerStock(): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue('SELECT product_id, stock FROM demo_partner_stock ORDER BY product_id'));
    }

    public function savePartnerStock(string $productId, int $stock): StockView
    {
        $this->db->executeStatement(
            'INSERT INTO demo_partner_stock (product_id, stock, synced_at) VALUES (?, ?, now())
             ON CONFLICT (product_id) DO UPDATE SET stock = EXCLUDED.stock, synced_at = now()',
            [$productId, $stock],
        );

        return new StockView($productId, $stock, new \DateTimeImmutable());
    }

    /**
     * @return list<StockView>
     */
    public function listPartnerStock(): array
    {
        return array_map(
            static fn (array $row): StockView => new StockView($row['product_id'], (int) $row['stock'], new \DateTimeImmutable($row['synced_at'])),
            $this->db->fetchAllAssociative('SELECT * FROM demo_partner_stock ORDER BY product_id'),
        );
    }

    public function setFailingPages(bool $failing): void
    {
        $this->db->executeStatement('UPDATE demo_state SET fail_pages = ? WHERE id = 1', [$failing], ['boolean']);
    }

    public function failingPages(): bool
    {
        return (bool) $this->db->fetchOne('SELECT fail_pages FROM demo_state WHERE id = 1');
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
        return new ProductView($row['id'], $row['name'], $row['category'], (int) $row['price_cents'] / 100, (int) $row['stock']);
    }
}
