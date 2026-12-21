<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\BonSortie;
use App\Entity\Demande;
use App\Entity\Devis;
use App\Entity\User;
use App\Entity\Visite;
use App\Repository\UserRepository;

/**
 * Traduit un changement de statut (demande, devis, bon de sortie, visite)
 * en notifications vers les personnes qui doivent agir ou être informées.
 *
 * Appelé automatiquement par App\EventListener\WorkflowNotificationListener :
 * aucun contrôleur n'a besoin d'appeler ce service lui-même.
 */
class WorkflowNotifier
{
    private const URL = '/dashboard';

    public const REFUS_SANS_SERVICE = '❌ Envoi impossible : votre compte n\'est rattaché à aucun service, donc à aucun chef de service. Demandez à l\'administrateur de vous rattacher à votre service.';

    public const AVERTISSEMENT_SANS_CHEF = '⚠️ Aucun chef de service actif n\'est enregistré pour votre service : personne ne peut encore valider. Prévenez l\'administrateur.';

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly UserRepository $userRepository
    ) {
    }

    public function supports(object $entity): bool
    {
        return $entity instanceof Demande
            || $entity instanceof Devis
            || $entity instanceof BonSortie
            || $entity instanceof Visite;
    }

    public function onStatusChanged(object $entity, ?string $statut, ?User $actor, ?string $ancien = null): void
    {
        if ($statut === null || $statut === '') {
            return;
        }

        match (true) {
            $entity instanceof Demande   => $this->demande($entity, $statut, $actor),
            $entity instanceof Devis     => $this->devis($entity, $statut, $actor, $ancien),
            $entity instanceof BonSortie => $this->bon($entity, $statut, $actor),
            $entity instanceof Visite    => $this->visite($entity, $statut, $actor),
            default                      => null,
        };
    }

    // ─────────────────────────────────────────────────────────────
    // DEMANDES DE MATÉRIEL
    // En attente → Validé Chef → Validé Compta → Livré par le Stock
    // Le coordonnateur est seulement informé : il ne valide pas les demandes.
    // ─────────────────────────────────────────────────────────────
    private function demande(Demande $d, string $statut, ?User $actor): void
    {
        $ref      = 'Demande #' . $d->getId();
        $objet    = sprintf('%d × %s', $d->getQuantite() ?? 1, (string) $d->getMateriel());
        $auteur   = $d->getDemandeur()?->getUserIdentifier() ?? 'Un agent';
        $demandeur = $d->getDemandeur();

        switch ($statut) {
            case 'En attente':
                $this->notifications->notifyUsers(
                    $this->chefsDuService($demandeur?->getService()?->getNom() ?? $d->getDepartement()),
                    '📝 Nouvelle demande de matériel',
                    sprintf('%s — %s demande %s.', $ref, $auteur, $objet),
                    'info', self::URL, true, $actor
                );
                break;

            case 'Validé Chef':
                $message = sprintf('%s (%s) validée par le chef de service : %s.', $ref, $d->getDepartement(), $objet);
                $this->notifications->notifyRoles(['ROLE_COMPTA'], '📝 Demande à valider',
                    $message, 'info', self::URL, true, $actor);
                $this->notifications->notifyRoles(['ROLE_COORDON'], 'ℹ️ Demande de matériel (pour information)',
                    $message, 'info', self::URL, true, $actor);
                break;

            case 'Validé Compta':
                $this->notifications->notifyRoles(['ROLE_STOCK'], '📦 Matériel à livrer',
                    sprintf('%s validée par la comptabilité : %s à livrer (%s).', $ref, $objet, $d->getDepartement()),
                    'warning', self::URL, true, $actor);
                break;

            case 'Livré par le Stock':
                $this->toUser($demandeur, '✅ Matériel livré',
                    sprintf('%s : %s a été livré par le stock.', $ref, $objet), 'success', $actor);
                break;

            case 'Rejeté Chef':
            case 'Rejeté Coordon':
                $par = $statut === 'Rejeté Chef' ? 'le chef de service' : 'le coordonnateur';
                $this->toUser($demandeur, '❌ Demande rejetée',
                    sprintf('%s (%s) a été rejetée par %s.', $ref, $objet, $par), 'danger', $actor);
                break;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // DEVIS
    // ─────────────────────────────────────────────────────────────
    private function devis(Devis $d, string $statut, ?User $actor, ?string $ancien): void
    {
        $ref     = 'Devis #' . $d->getId();
        $montant = number_format((float) $d->getMontant(), 2, ',', ' ') . ' ' . $d->getDevise();
        $libelle = sprintf('%s — %s (%s)', $ref, $d->getEntete() ?: 'sans titre', $montant);
        $auteur  = $d->getUser();
        $libelleCourt = $d->getEntete() ? $ref . ' (' . $d->getEntete() . ')' : $ref;

        switch ($statut) {
            case Devis::STATUT_ATTENTE_CHEF:
                $this->notifications->notifyUsers(
                    $this->chefsDuService($auteur?->getService()?->getNom()),
                    '🧾 Nouveau devis à valider', $libelle . ' — soumis par ' . ($auteur?->getUserIdentifier() ?? $d->getCreatedBy() ?? 'un agent') . '.',
                    'info', self::URL, true, $actor
                );
                break;

            case Devis::STATUT_VALIDE_CHEF:
                $this->notifications->notifyRoles(['ROLE_COORDON'], '🧾 Devis à valider',
                    $libelle . ($ancien === null ? ' — émis par un chef de service.' : ' — validé par le chef de service.'), 'info', self::URL, true, $actor);
                break;

            case Devis::STATUT_ATTENTE_COMPTA:
                $this->notifications->notifyRoles(['ROLE_COMPTA'], '🧾 Devis à aiguiller',
                    $libelle . ' — validé par le coordonnateur.', 'info', self::URL, true, $actor);
                break;

            case Devis::STATUT_ATTENTE_CHEF_COMPTABLE:
                $this->notifications->notifyRoles(['ROLE_CHEF_COMPTA', 'ROLE_ADJOINT_CHEF_COMPTA'],
                    '🧾 Devis à valider', $libelle . ' — transmis par la comptabilité.', 'info', self::URL, true, $actor);
                break;

            case Devis::STATUT_ATTENTE_DIR:
                $this->notifications->notifyRoles(['ROLE_DG'], '🧾 Devis à approuver',
                    $libelle . ' — validé par le chef comptable.', 'warning', self::URL, true, $actor);
                break;

            case Devis::STATUT_ATTENTE_DECAISSEMENT:
                $this->notifications->notifyRoles(['ROLE_COMPTA'], '💵 Devis prêt à décaisser',
                    $libelle . ' — approuvé par la direction.', 'warning', self::URL, true, $actor);
                break;

            case Devis::STATUT_ATTENTE_CAISSE:
                $this->notifications->notifyRoles(['ROLE_CAISSIER'], '💵 Devis à décaisser',
                    $libelle . ' — transmis à la caisse.', 'warning', self::URL, true, $actor);
                break;

            case Devis::STATUT_DECAISSE:
                $this->toUser($auteur, '💰 Votre devis a été décaissé',
                    sprintf('%s — %s. Vous pouvez venir retirer l\'argent à la %s.', $libelleCourt, $montant,
                        $ancien === Devis::STATUT_ATTENTE_CAISSE ? 'caisse' : 'comptabilité'),
                    'success', $actor);
                break;

            case Devis::STATUT_REJETE:
                $this->toUser($auteur, '❌ Devis rejeté', $libelle . ' a été rejeté.' . ($d->getMotifRejet() ? ' Motif : ' . $d->getMotifRejet() : ''), 'danger', $actor);
                break;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // BONS DE SORTIE
    // ─────────────────────────────────────────────────────────────
    private function bon(BonSortie $b, string $statut, ?User $actor): void
    {
        $ref     = 'Bon de sortie #' . $b->getId();
        $detail  = sprintf('%s (%s) — %s', $ref, $b->getDepartement() ?? '—', $b->getNomEmploye() ?? '—');
        $auteur  = $this->userParIdentifiant($b->getNomEmploye());

        switch ($statut) {
            case 'Créé':
                $this->notifications->notifyRoles(['ROLE_COORDON'], '📄 Bon de sortie à valider',
                    $detail . '.', 'info', self::URL, true, $actor);
                break;

            case 'ATTENTE_CHEF_SERVICE':
                $chefs = $b->getChefDesigne() !== null ? [$b->getChefDesigne()] : $this->chefsDuService($b->getDepartement());
                if ($chefs === []) {
                    $chefs = $this->userRepository->findBy(['isChefService' => true, 'actif' => true]);
                }
                $this->notifications->notifyUsers($chefs, '📄 Bon de sortie à valider',
                    $detail . '.', 'info', self::URL, true, $actor);
                break;

            case 'ATTENTE_CAISSE':
                $this->notifications->notifyRoles(['ROLE_CAISSIER'], '📄 Bon de sortie à traiter',
                    $detail . '.', 'info', self::URL, true, $actor);
                break;

            case 'Validé Coordon':
            case 'Validé Chef Service':
                $this->notifications->notifyRoles(['ROLE_GUERITE'], '🚪 Sortie autorisée',
                    $detail . ' — à contrôler à la guérite.', 'info', self::URL, true, $actor);
                break;

            case 'Sortie effective':
                $this->toUser($auteur, '🚪 Sortie effectuée', $ref . ' : la sortie a été enregistrée à la guérite.', 'success', $actor);
                break;

            case 'Rejeté Coordon':
            case 'Rejeté Chef Service':
                $this->toUser($auteur, '❌ Bon de sortie rejeté', $ref . ' a été rejeté.', 'danger', $actor);
                break;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // VISITES
    // ─────────────────────────────────────────────────────────────
    private function visite(Visite $v, string $statut, ?User $actor): void
    {
        if ($statut === 'A_L_ACCUEIL') {
            $this->notifications->notifyRoles(['ROLE_ACCUEIL', 'ROLE_RECEPTION'], '👤 Visiteur à l\'accueil',
                sprintf('%s — %s.', $v->getNomVisiteur() ?? 'Visiteur', $v->getMotif() ?? 'motif non précisé'),
                'info', self::URL, true, $actor);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // OUTILS
    // ─────────────────────────────────────────────────────────────
    private function toUser(?User $user, string $title, string $message, string $type, ?User $actor): void
    {
        if ($user !== null) {
            $this->notifications->notifyUsers([$user], $title, $message, $type, self::URL, true, $actor);
        }
    }

    /**
     * Chefs de service actifs, donc ceux qui peuvent valider les demandes et devis du service.
     *
     * @return User[]
     */
    public function chefsDuService(?string $nomService): array
    {
        $nomService = trim((string) $nomService);
        if ($nomService === '') {
            return [];
        }

        return $this->userRepository->createQueryBuilder('u')
            ->join('u.service', 's')
            ->where('u.isChefService = true')
            ->andWhere('u.actif = true')
            ->andWhere('LOWER(s.nom) = LOWER(:nom)')
            ->setParameter('nom', $nomService)
            ->getQuery()
            ->getResult();
    }

    private function userParIdentifiant(?string $identifiant): ?User
    {
        $identifiant = trim((string) $identifiant);

        return $identifiant === '' ? null : $this->userRepository->findOneBy(['email' => $identifiant]);
    }
}
