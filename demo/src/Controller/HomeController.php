<?php

declare(strict_types=1);

namespace Switchyard\Demo\Controller;

use Composer\InstalledVersions;
use Switchyard\Demo\Command\SetupCommand;
use Switchyard\Kit\Product\ProductInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The demo's home page: what the suite is, what each product does and where to see it in the demo.
 * Versions and marks come from the products the kit has registered, so they follow the installed ones.
 */
final readonly class HomeController
{
    /**
     * @param iterable<ProductInterface> $products
     */
    public function __construct(
        private Environment $twig,
        #[AutowireIterator('switchyard.product')]
        private iterable $products,
    ) {
    }

    public function __invoke(): Response
    {
        $installed = [];
        foreach ($this->products as $product) {
            $mark = trim($product->mark());
            $installed[$product->id()] = [
                'name' => $product->name(),
                // Shown as 2.4.0: products report "v2.4.0", some with the commit after it.
                'version' => ltrim(explode(' ', $product->version())[0], 'v'),
                'home' => $product->homeRoute(),
                'mark' => str_starts_with($mark, '<') ? $mark : trim($this->twig->render($mark)),
            ];
        }

        return new Response($this->twig->render('home.html.twig', [
            'installed' => $installed,
            'foundation' => array_map(
                static fn (string $package): string => InstalledVersions::isInstalled($package) ? ltrim(InstalledVersions::getPrettyVersion($package) ?? '?', 'v') : '?',
                ['kit' => 'sevj/switchyard-kit', 'ui' => 'sevj/switchyard-ui', 'contracts' => 'sevj/switchyard-contracts'],
            ),
            'accounts' => [
                'admin' => SetupCommand::ADMIN_EMAIL,
                'viewer' => SetupCommand::VIEWER_EMAIL,
                'password' => SetupCommand::ADMIN_PASSWORD,
            ],
        ]));
    }
}
