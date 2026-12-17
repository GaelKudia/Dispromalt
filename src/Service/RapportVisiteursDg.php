<?php

namespace App\Service;

use App\Repository\VisiteRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Envoie au DG le nombre de visiteurs reçus (bouton de l'accueil et envoi automatique du soir). */
final class RapportVisiteursDg
{
    public function __construct(
        private readonly VisiteRepository $visites,
        private readonly NotificationService $notifications,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** @return array{message: string, destinataires: int} */
    public function envoyer(FiltreVisiteurs $filtre): array
    {
        $total   = $this->visites->compterRecus($filtre);
        $message = ucfirst($filtre->periode()) . ' : ' . ($total['recus'] === 0
            ? 'aucun visiteur reçu.'
            : sprintf(
                '%1$d visiteur%2$s reçu%2$s, %3$d société%4$s représentée%4$s.',
                $total['recus'],
                $total['recus'] > 1 ? 's' : '',
                $total['societes'],
                $total['societes'] > 1 ? 's' : ''
            ));

        return [
            'message'       => $message,
            'destinataires' => $this->notifications->notifyRoles(
                ['ROLE_DG'],
                '👥 Visiteurs reçus',
                $message,
                'info',
                $this->urls->generate('app_visiteurs_rapport', $filtre->parametres())
            ),
        ];
    }
}
