<?php

declare(strict_types=1);

namespace Switchyard\Demo;

/**
 * Ember Roastery's range: what the shop sells, by SKU. Every part of the demo takes its SKUs from here,
 * so the API, the workflows, the warehouse's stock files and the carrier's shipment files all talk about
 * the same coffees.
 */
final class Catalog
{
    public const array CATEGORIES = ['single-origin', 'blend', 'decaf', 'gear'];

    /** @var array<string, array{string, string, int}> code => name, category, price of 250 g in cents */
    private const array COFFEES = [
        'GUJI' => ['Ethiopia Guji Hambela', 'single-origin', 1450],
        'YIRG' => ['Ethiopia Yirgacheffe Konga', 'single-origin', 1390],
        'NYER' => ['Kenya Nyeri Gatomboya', 'single-origin', 1590],
        'HUIL' => ['Colombia Huila El Paraíso', 'single-origin', 1290],
        'CERR' => ['Brazil Cerrado Mineiro', 'single-origin', 990],
        'HUEH' => ['Guatemala Huehuetenango', 'single-origin', 1190],
        'TARR' => ['Costa Rica Tarrazú', 'single-origin', 1250],
        'NYAM' => ['Rwanda Nyamasheke', 'single-origin', 1350],
        'GAYO' => ['Sumatra Gayo', 'single-origin', 1150],
        'CAJA' => ['Peru Cajamarca', 'single-origin', 1090],
        'HOUS' => ['Ember House Espresso', 'blend', 1050],
        'HRTH' => ['Hearth Filter Blend', 'blend', 1090],
        'NGHT' => ['Night Shift Dark Roast', 'blend', 990],
        'MORN' => ['Morning Ember', 'blend', 1020],
        'SWDC' => ['Colombia Swiss Water Decaf', 'decaf', 1190],
        'MXDC' => ['Mexico Mountain Water Decaf', 'decaf', 1150],
    ];

    /** @var array<string, array{string, int}> SKU => name, price in cents */
    private const array GEAR = [
        'ER-DRIP-01' => ['Ceramic Dripper', 2400],
        'ER-FILT-01' => ['Paper Filters (100)', 650],
        'ER-GRND-01' => ['Hand Grinder', 8900],
        'ER-KETL-01' => ['Gooseneck Kettle', 5400],
    ];

    /**
     * @return array<string, array{name: string, category: string, price_cents: int}> by SKU
     */
    public static function products(): array
    {
        $products = [];
        foreach (self::COFFEES as $code => [$name, $category, $price]) {
            $products['ER-'.$code.'-250'] = ['name' => $name.', 250 g', 'category' => $category, 'price_cents' => $price];
            // A kilo costs about 3.4 bags: the usual roaster's discount.
            $products['ER-'.$code.'-1K'] = ['name' => $name.', 1 kg', 'category' => $category, 'price_cents' => (int) (round($price * 3.4 / 10) * 10)];
        }
        foreach (self::GEAR as $sku => [$name, $price]) {
            $products[$sku] = ['name' => $name, 'category' => 'gear', 'price_cents' => $price];
        }

        return $products;
    }

    /**
     * @return list<string>
     */
    public static function skus(): array
    {
        return array_keys(self::products());
    }

    public static function randomSku(): string
    {
        $skus = self::skus();

        return $skus[array_rand($skus)];
    }

    /**
     * The origins of the green coffee the roastery buys, for the importer's lots and offers.
     *
     * @return list<string>
     */
    public static function origins(): array
    {
        return ['Ethiopia', 'Kenya', 'Colombia', 'Brazil', 'Guatemala', 'Costa Rica', 'Rwanda', 'Sumatra', 'Peru', 'Mexico'];
    }
}
