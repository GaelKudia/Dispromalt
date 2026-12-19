<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Jeton du bouton « Marquer comme lu » d'une notification push.
 *
 * Le service worker n'a pas accès au jeton CSRF de la page : chaque notification
 * push emporte donc un jeton propre, lié à la notification et à son destinataire,
 * que seul le serveur sait calculer.
 */
final class NotificationJeton
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public function pour(int $notificationId, int $userId): string
    {
        return hash_hmac('sha256', 'notification-lue|' . $notificationId . '|' . $userId, $this->secret);
    }

    public function valide(string $jeton, int $notificationId, int $userId): bool
    {
        return $jeton !== '' && hash_equals($this->pour($notificationId, $userId), $jeton);
    }
}
