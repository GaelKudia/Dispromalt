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
        $url     = $this->packages->getUrl($path);
        $version = $this->version($path);

        return $version === null ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . $version;
    }

    /** Version actuelle d'un fichier de public/ ; null s'il n'existe pas. */
    public function version(string $path): ?string
    {
        $file = $this->publicDir . '/' . ltrim($path, '/');

        return is_file($file) ? (string) filemtime($file) : null;
    }
}
