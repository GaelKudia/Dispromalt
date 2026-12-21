<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\PointageRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Enregistre l'arrivée d'un agent, par scan du QR (téléphone) ou par la guérite.
 *
 * Toujours à l'heure du serveur dans le fuseau de la société, uniquement pendant
 * la fenêtre de pointage d'un jour ouvrable ; un agent déjà pointé n'est jamais modifié
 * (seul le comptable corrige, depuis la grille).
 */
class EnregistrementPointage
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PointageRepository $pointages,
        private readonly HorairePointage $horaire,
    ) {
    }

    /** Message à afficher quand la fenêtre de pointage n'est pas ouverte, null si elle l'est. */
    public function messageFenetre(?string $etat = null): ?string
    {
        return match ($etat ?? $this->horaire->etatFenetre()) {
            HorairePointage::FENETRE_OUVERTE      => null,
            HorairePointage::FENETRE_NON_OUVRABLE => 'Pas de pointage aujourd\'hui : jour non ouvrable.',
            HorairePointage::FENETRE_PAS_OUVERTE  => sprintf('Le pointage ouvre à %s.', $this->horaire->getHeureOuverture()),
            default                               => sprintf('Le pointage est fermé depuis %s. Adressez-vous au comptable.', $this->horaire->getHeureFermeture()),
        };
    }

    /**
     * @return array{pointage: Pointage, nouveau: bool} nouveau = false si l'agent avait déjà pointé
     */
    public function arrivee(Agent $agent, string $source, ?User $saisiPar = null): array
    {
        $maintenant = $this->horaire->maintenant();

        $message = $this->messageFenetre($this->horaire->etatFenetre($maintenant));
        if ($message !== null) {
            throw new PresenceException($message);
        }
        if (!$agent->isActif()) {
            throw new PresenceException(sprintf('L\'agent %s est désactivé.', $agent->getNom()));
        }

        $existant = $this->pointages->pourAgentEtJour($agent, $maintenant);
        if ($existant !== null) {
            return ['pointage' => $existant, 'nouveau' => false];
        }

        $statut = $this->horaire->statutPourArrivee($maintenant);
        if ($statut === null) { // ne peut arriver que si l'heure bascule entre les deux lectures
            throw new PresenceException((string) $this->messageFenetre(HorairePointage::FENETRE_FERMEE));
        }

        $pointage = (new Pointage($agent, $maintenant, $statut, $source))
            ->setHeureArrivee($maintenant)
            ->setSaisiPar($saisiPar);

        $this->em->persist($pointage);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux scans à la même seconde : le premier a gagné.
            throw new PresenceException(sprintf('%s a déjà pointé aujourd\'hui.', $agent->getNom()));
        }

        return ['pointage' => $pointage, 'nouveau' => true];
    }

    /**
     * Annulation d'une erreur de la guérite : seulement sa propre saisie du jour,
     * tant que la fenêtre de pointage est ouverte. Au-delà, c'est au comptable de corriger.
     */
    public function annulerSaisieGuerite(Pointage $pointage, User $utilisateur): void
    {
        $maintenant = $this->horaire->maintenant();

        if ($pointage->getSource() !== Pointage::SOURCE_GUERITE
            || $pointage->getSaisiPar() !== $utilisateur
            || $pointage->getJour()->format('Y-m-d') !== $maintenant->format('Y-m-d')
            || $this->horaire->etatFenetre($maintenant) !== HorairePointage::FENETRE_OUVERTE
        ) {
            throw new PresenceException('Cette arrivée ne peut plus être annulée ici : demandez au comptable de la corriger.');
        }

        $this->em->remove($pointage);
        $this->em->flush();
    }
}
