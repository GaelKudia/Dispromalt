<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Bat;
use App\Entity\BatVisuel;
use App\Entity\BonSortie;
use App\Entity\Demande;
use App\Entity\Devis;
use App\Entity\Service;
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
            || $entity instanceof Visite
            || $entity instanceof Bat;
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
            $entity instanceof Bat       => $this->bat($entity, $statut, $actor, $ancien),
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
    // FICHES BAT (voir App\Service\Bat\CircuitBat)
    // ─────────────────────────────────────────────────────────────
    private function bat(Bat $b, string $statut, ?User $actor, ?string $ancien): void
    {
        $fiche   = $this->libelleBat($b);
        $details = sprintf('%s, %s, quantité %d%s', $b->getTaille(), $b->getMediaLibelle(), $b->getQuantite(), $b->isSoudure() ? ', BÂCHE À SOUDER' : '');

        switch ($statut) {
            case Bat::STATUT_A_TRAITER:
                $this->versBat($b, $this->membresBat(Service::BAT_INFOGRAPHIE), '🎨 Nouvelle fiche BAT', $fiche . ' : visuel à préparer.', 'info', $actor);
                break;

            case Bat::STATUT_EN_COURS:
                if ($ancien === Bat::STATUT_A_TRAITER) {
                    break; // simple prise en charge
                }
                if ($b->getSuivis()->last()?->getAction() === Bat::TRACE_REPRISE) {
                    $this->batRepris($b, $ancien, $actor);
                    break;
                }
                $this->versBat($b, [...$this->infographeDe($b), ...$this->commercialDe($b)],
                    $actor === null && $ancien === Bat::STATUT_ATTENTE_CLIENT ? '↩️ Le client demande une modification' : '↩️ BAT à corriger',
                    $fiche . ' — ' . $b->getMotifRejet(), 'danger', $actor);
                break;

            case Bat::STATUT_ATTENTE_CHEF:
                $this->versBat($b, $this->membresBat(Service::BAT_INFOGRAPHIE, true), '🎨 BAT à contrôler', $fiche . ' : visuel déposé.', 'info', $actor);
                break;

            case Bat::STATUT_ATTENTE_CLIENT:
                $this->versBat($b, $this->commercialDe($b), '✍️ BAT à faire valider par le client', $fiche . ' : le visuel est prêt.', 'warning', $actor);
                break;

            case Bat::STATUT_ATTENTE_COORDON:
                $this->notifications->notifyRoles(['ROLE_COORDON'], '🧾 BAT à certifier',
                    $fiche . ' — accepté par le client.', 'info', self::urlBat($b), true, $actor);
                if ($b->getVisuel()?->getAccordMode() === BatVisuel::ACCORD_LIEN) {
                    $this->versBat($b, $this->commercialDe($b), '✅ Le client a validé le BAT en ligne',
                        sprintf('%s — signé par %s. La fiche part au coordonnateur.', $fiche, $b->getVisuel()->getAccordNom()), 'success', $actor);
                }
                break;

            case Bat::STATUT_ATTENTE_COMPTA:
                $this->notifications->notifyRoles(['ROLE_COMPTA'], '🧾 BAT à viser',
                    sprintf('%s — facture %s, certifié par le coordonnateur.', $fiche, $b->getNumeroFacture()), 'info', self::urlBat($b), true, $actor);
                break;

            case Bat::STATUT_ATTENTE_IMPRESSION:
                $this->versBat($b, $this->membresAtelier($b), '🖨️ Bon pour impression', $fiche . ' — ' . $details . $this->chezAtelier($b) . '.', 'warning', $actor);
                break;

            case Bat::STATUT_ATTENTE_LIVRAISON:
                $this->versBat($b, [...$this->membresBat(Service::BAT_DECO_PUB), ...$this->commercialDe($b)], '🚚 Imprimé, à livrer',
                    $fiche . ' — ' . $details . '.', 'info', $actor);
                break;

            case Bat::STATUT_LIVRE:
                $this->versBat($b, $this->commercialDe($b), '✅ BAT livré', $fiche . ' a été livré par Déco-Pub.', 'success', $actor);
                break;

            case Bat::STATUT_ANNULE:
                $this->versBat($b, [...$this->infographeDe($b), ...$this->commercialDe($b)], '❌ BAT annulé', $fiche . ' — ' . $b->getMotifRejet(), 'danger', $actor);
                break;
        }
    }

    /** Le coordonnateur a confié la fiche à un autre atelier : s'il est déjà temps d'imprimer, le nouvel atelier est prévenu. */
    public function batAtelierChange(Bat $b, User $actor): void
    {
        if ($b->getStatut() === Bat::STATUT_ATTENTE_IMPRESSION) {
            $this->versBat($b, $this->membresAtelier($b), '🖨️ Bon pour impression', $this->libelleBat($b) . ' — confié' . $this->chezAtelier($b) . ' par le coordonnateur.', 'warning', $actor);
        }
    }

    /**
     * L'atelier choisi et son service principal (Digital 1 et le Numérique), ou tout le service
     * d'impression si la fiche n'a pas d'atelier.
     *
     * @return User[]
     */
    private function membresAtelier(Bat $b): array
    {
        $atelier = $b->getAtelier();
        if ($atelier === null) {
            return $this->membresBat(Service::BAT_IMPRESSION);
        }

        $membres = [];
        foreach ([$atelier, $atelier->getParent()] as $service) {
            foreach ($service?->getUsers() ?? [] as $user) {
                if ($user->isActif()) {
                    $membres[$user->getId()] = $user;
                }
            }
        }

        return array_values($membres);
    }

    private function chezAtelier(Bat $b): string
    {
        return $b->getAtelier() !== null ? ' à ' . $b->getAtelier()->getNom() : '';
    }

    /** L'infographie a repris sa version : ceux qui l'attendaient sont prévenus. */
    private function batRepris(Bat $b, ?string $ancien, ?User $actor): void
    {
        $message = $this->libelleBat($b) . ' — repris par l\'infographie pour modification : ' . $b->getMotifRejet();
        if (in_array($ancien, [Bat::STATUT_ATTENTE_CLIENT, Bat::STATUT_ATTENTE_COORDON], true)) {
            $this->versBat($b, $this->commercialDe($b), '✏️ BAT repris par l\'infographie', $message . '. Le client devra signer la nouvelle version.', 'warning', $actor);
        }
        if ($ancien === Bat::STATUT_ATTENTE_COORDON) {
            $this->notifications->notifyRoles(['ROLE_COORDON'], '✏️ BAT repris par l\'infographie', $message . '. Rien à certifier pour l\'instant.', 'info', self::urlBat($b), true, $actor);
        }
    }

    /** Problème de paiement signalé par la comptabilité : la fiche ne change pas d'étape. */
    public function batSignale(Bat $b, string $motif, User $actor): void
    {
        $this->versBat($b, $this->commercialDe($b), '⚠️ BAT bloqué à la comptabilité', $this->libelleBat($b) . ' — ' . $motif, 'warning', $actor);
    }

    /**
     * Comptes actifs du ou des services chargés d'une étape du circuit BAT.
     *
     * @return User[]
     */
    public function membresBat(string $fonction, bool $chefsSeulement = false): array
    {
        $qb = $this->userRepository->createQueryBuilder('u')
            ->join('u.service', 's')
            ->where('u.actif = true')
            ->andWhere('s.fonctionBat = :fonction')
            ->setParameter('fonction', $fonction);
        if ($chefsSeulement) {
            $qb->andWhere('u.isChefService = true');
        }

        return $qb->getQuery()->getResult();
    }

    /** @param User[] $users */
    private function versBat(Bat $b, array $users, string $title, string $message, string $type, ?User $actor): void
    {
        $this->notifications->notifyUsers($users, $title, $message, $type, self::urlBat($b), true, $actor);
    }

    /** Le commercial de la fiche, ou tout le service si son compte n'est plus actif. @return User[] */
    private function commercialDe(Bat $b): array
    {
        return $b->getCommercial()?->isActif() ? [$b->getCommercial()] : $this->membresBat(Service::BAT_COMMERCIAL);
    }

    /** @return User[] */
    private function infographeDe(Bat $b): array
    {
        return $b->getInfographe()?->isActif() ? [$b->getInfographe()] : $this->membresBat(Service::BAT_INFOGRAPHIE);
    }

    private function libelleBat(Bat $b): string
    {
        return sprintf('BAT %s (%s)', $b->getNumero(), $b->getClient());
    }

    private static function urlBat(Bat $b): string
    {
        return self::URL . '/bat/' . $b->getId();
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
