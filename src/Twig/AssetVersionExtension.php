<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\Asset\Packages;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * asset_v('js/notifications.js') → /js/notifications.js?v=1765104671
 *
 * Ajoute la date de modification du fichier à l'URL : dès qu'un fichier de public/
 * change, le navigateur télécharge la nouvelle version au lieu de réutiliser
 * l'ancienne gardée en cache.
 */
class AssetVersionExtension extends AbstractExtension
{
    public function __construct(
        private readonly Packages $packages,
        #[Autowire('%kernel.project_dir%/public')]
        private readonly string $publicDir
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('asset_v', $this->versionedAsset(...))];
    }

    public function versionedAsset(string $path): string
    {
        $url  = $this->packages->getUrl($path);
        $file = $this->publicDir . '/' . ltrim($path, '/');

        if (!is_file($file)) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . filemtime($file);
    }
}
