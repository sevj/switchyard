<?php

declare(strict_types=1);

namespace Switchyard\Demo\Controller;

use Composer\InstalledVersions;
use Switchyard\Kit\Product\ProductInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;

/**
 * /hero: the suite explained, in English and French. The words and the yard plan live in content/hero.yaml,
 * read on each request so an edit shows without clearing the cache; versions and marks come from the
 * installed packages.
 */
final readonly class HeroController
{
    public const array LANGUAGES = ['en', 'fr'];

    /**
     * @param iterable<ProductInterface> $products
     */
    public function __construct(
        private Environment $twig,
        #[AutowireIterator('switchyard.product')]
        private iterable $products,
        #[Autowire('%kernel.project_dir%/content/hero.yaml')]
        private string $contentFile,
    ) {
    }

    public function __invoke(Request $request, ?string $lang = null): Response
    {
        $lang ??= $request->getPreferredLanguage(self::LANGUAGES) ?? 'en';
        $content = Yaml::parseFile($this->contentFile);
        $text = $content[$lang];

        $installed = [];
        foreach ($this->products as $product) {
            $mark = trim($product->mark());
            $installed[$product->id()] = [
                'version' => ltrim(explode(' ', $product->version())[0], 'v'),
                'mark' => str_starts_with($mark, '<') ? $mark : trim($this->twig->render($mark)),
            ];
        }

        $products = [];
        foreach ($content['products'] as $product) {
            $products[$product['id']] = $product + ($installed[$product['id']] ?? ['version' => null, 'mark' => '']);
        }
        $foundation = array_map(
            static fn (array $package): array => $package + ['version' => self::version($package['package'])],
            $content['foundation'],
        );

        return new Response($this->twig->render('hero.html.twig', [
            'lang' => $lang,
            'languages' => self::LANGUAGES,
            'suite' => $content,
            't' => $text,
            'products' => $products,
            'foundation' => $foundation,
            'plan' => $this->plan($content['plan'], $text, $products),
        ]));
    }

    private static function version(string $package): ?string
    {
        return InstalledVersions::isInstalled($package) ? ltrim(InstalledVersions::getPrettyVersion($package) ?? '', 'v') : null;
    }

    /**
     * Turns the stations and links of the content file into boxes and paths for the SVG.
     *
     * @param array{width: int, height: int, stations: list<array<string, mixed>>, links: list<array<string, mixed>>} $plan
     * @param array<string, mixed>                                                                                  $text
     * @param array<string, array<string, mixed>>                                                                   $products
     *
     * @return array<string, mixed>
     */
    private function plan(array $plan, array $text, array $products): array
    {
        $stations = [];
        foreach ($plan['stations'] as $s) {
            $s['cx'] = $s['x'] + $s['w'] / 2;
            $s['cy'] = $s['y'] + $s['h'] / 2;
            $s['partner'] ??= false;
            $s['name'] = $s['partner'] ? $text['stations'][$s['id']] : $text['products']['items'][$s['id']]['name'];
            $s['role'] = $text['roles'][$s['id']] ?? '';
            $s['mark'] = $products[$s['id']]['mark'] ?? '';
            $stations[$s['id']] = $s;
        }

        $links = [];
        foreach ($plan['links'] as $l) {
            $a = $stations[$l['from']];
            $b = $stations[$l['to']];
            if (isset($l['arc'])) {
                // Under the row, from the bottom of one station to the bottom of the other.
                $y = $a['y'] + $a['h'];
                $low = $y + $l['arc'];
                $d = \sprintf('M%s %s C %s %s, %s %s, %s %s', $a['cx'], $y, $a['cx'], $low, $b['cx'], $low, $b['cx'], $y + 6);
                [$lx, $ly] = [($a['cx'] + $b['cx']) / 2, $y + $l['arc'] * 0.75 + 4];
            } elseif ($a['cy'] === $b['cy']) {
                $d = \sprintf('M%s %s H%s', $a['x'] + $a['w'], $a['cy'], $b['x'] - 6);
                [$lx, $ly] = [($a['x'] + $a['w'] + $b['x']) / 2, $a['cy'] - 9];
            } elseif ($a['cx'] === $b['cx']) {
                $d = \sprintf('M%s %s V%s', $a['cx'], $a['y'] + $a['h'], $b['y'] - 6);
                [$lx, $ly] = [$a['cx'] + 40, ($a['y'] + $a['h'] + $b['y']) / 2 + 4];
            } else {
                // Out of the side facing the target, then up into it, off its centre to stay clear of an arc.
                $left = $b['cx'] < $a['cx'];
                $sx = $left ? $a['x'] : $a['x'] + $a['w'];
                $tx = $left ? $b['x'] + 30 : $b['x'] + $b['w'] - 30;
                $d = \sprintf('M%s %s H%s V%s', $sx, $a['cy'], $tx, $b['y'] + $b['h'] + 6);
                [$lx, $ly] = [($sx + $tx) / 2, $a['cy'] - 8];
            }
            $links[] = [
                'd' => $d,
                'soft' => $l['soft'] ?? false,
                'label' => ($l['label'] ?? true) ? $text['kinds'][$l['kind']]['label'] : null,
                'lx' => $lx,
                'ly' => $ly,
            ];
        }

        return ['width' => $plan['width'], 'height' => $plan['height'], 'stations' => $stations, 'links' => $links];
    }
}
