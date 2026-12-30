<?php

declare(strict_types=1);

namespace App\Service\Bat;

use App\Entity\Bat;
use App\Entity\Service;
use App\Entity\User;
use App\Repository\ServiceRepository;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Qui voit et qui agit sur les fiches BAT.
 *  - les responsables voient toutes les fiches, à toutes les étapes (voir voitTout) ;
 *  - les autres voient ce qui concerne leur étape ;
 *  - voir ne donne pas le droit d'agir : chacun ne traite que son étape (voir peutTraiter).
 */
class DroitsBat
{
    private const AVANT_IMPRESSION = [
        Bat::STATUT_A_TRAITER, Bat::STATUT_EN_COURS, Bat::STATUT_ATTENTE_CHEF,
        Bat::STATUT_ATTENTE_CLIENT, Bat::STATUT_ATTENTE_COORDON, Bat::STATUT_ATTENTE_COMPTA,
    ];

    /** Étapes où l'infographie peut reprendre sa version envoyée, tant que le coordonnateur n'a pas certifié. */
    public const REPRISES = [
        Bat::STATUT_ATTENTE_CHEF, Bat::STATUT_ATTENTE_CLIENT, Bat::STATUT_ATTENTE_COORDON,
    ];

    /** Avant l'accord du client : après, il a accepté une taille et une quantité précises. */
    private const MODIFIABLE = [
        Bat::STATUT_A_TRAITER, Bat::STATUT_EN_COURS, Bat::STATUT_ATTENTE_CHEF, Bat::STATUT_ATTENTE_CLIENT,
    ];

    /** Statuts où une fiche a un atelier d'impression et où le coordonnateur peut encore le changer. */
    public const ATELIER_MODIFIABLE = [Bat::STATUT_ATTENTE_COMPTA, Bat::STATUT_ATTENTE_IMPRESSION];

    public function __construct(
        private readonly RoleHierarchyInterface $hierarchie,
        private readonly ServiceRepository $services,
    ) {
    }

    /** @return list<Service> ateliers proposés au coordonnateur (Digital 1, Digital 2…) */
    public function ateliers(): array
    {
        return $this->services->ateliersImpression();
    }

    /**
     * Atelier auquel l'utilisateur est limité : un sous-service de l'impression (Digital 1) ne voit que
     * ses fiches ; null pour tous les autres, dont le Numérique, qui voit celles de ses sous-services.
     */
    public function atelierDe(User $user): ?Service
    {
        $service = $user->getService();

        return $service !== null && $service->getParent() !== null && $this->estDuService($user, Service::BAT_IMPRESSION) ? $service : null;
    }

    public function peutChangerAtelier(User $user, Bat $bat): bool
    {
        return $this->aLeRole($user, 'ROLE_COORDON') && in_array($bat->getStatut(), self::ATELIER_MODIFIABLE, true);
    }

    public function aLeRole(User $user, string $role): bool
    {
        return in_array($role, $this->hierarchie->getReachableRoleNames($user->getRoles()), true);
    }

    public function estDuService(User $user, string $fonction): bool
    {
        return $user->getService()?->getFonctionBat() === $fonction;
    }

    /** Responsable : chef de service (quel que soit le service), chef comptable ou adjoint, coordonnateur, DG, PDG, administrateur. */
    public function voitTout(User $user): bool
    {
        if ($user->isPDG() || $user->isChefService()) {
            return true;
        }
        foreach (['ROLE_COORDON', 'ROLE_DG', 'ROLE_CHEF_COMPTA', 'ROLE_ADJOINT_CHEF_COMPTA'] as $role) {
            if ($this->aLeRole($user, $role)) {
                return true;
            }
        }

        return false;
    }

    public function peutCreer(User $user): bool
    {
        return $this->estDuService($user, Service::BAT_COMMERCIAL);
    }

    /**
     * Statuts visibles en dehors de ses propres fiches ; null = tous.
     *
     * @return list<string>|null
     */
    public function statutsVisibles(User $user): ?array
    {
        if ($this->voitTout($user)
            || $this->estDuService($user, Service::BAT_COMMERCIAL)
            || $this->estDuService($user, Service::BAT_INFOGRAPHIE)) {
            return null;
        }

        $statuts = [];
        if ($this->aLeRole($user, 'ROLE_COMPTA')) {
            $statuts = [Bat::STATUT_ATTENTE_COMPTA, Bat::STATUT_ATTENTE_IMPRESSION, Bat::STATUT_ATTENTE_LIVRAISON, Bat::STATUT_LIVRE];
        } elseif ($this->estDuService($user, Service::BAT_IMPRESSION)) {
            $statuts = [Bat::STATUT_ATTENTE_IMPRESSION, Bat::STATUT_ATTENTE_LIVRAISON, Bat::STATUT_LIVRE];
        } elseif ($this->estDuService($user, Service::BAT_DECO_PUB)) {
            $statuts = [Bat::STATUT_ATTENTE_LIVRAISON, Bat::STATUT_LIVRE];
        }

        return $statuts;
    }

    public function aAcces(User $user): bool
    {
        return $this->statutsVisibles($user) !== [];
    }

    public function peutVoir(User $user, Bat $bat): bool
    {
        $statuts = $this->statutsVisibles($user);

        return $statuts === null
            || (in_array($bat->getStatut(), $statuts, true) && $this->estDeLAtelier($user, $bat))
            || $this->estAuteur($user, $bat);
    }

    /** Vrai sauf pour un atelier (Digital 1) devant la fiche confiée à un autre atelier. */
    private function estDeLAtelier(User $user, Bat $bat): bool
    {
        $atelier = $this->atelierDe($user);

        return $atelier === null || $bat->getAtelier() === null || $bat->getAtelier()->getId() === $atelier->getId();
    }

    /**
     * Statuts dont la prochaine action revient à cet utilisateur (sa liste « à traiter »).
     *
     * @return list<string>
     */
    public function statutsATraiter(User $user): array
    {
        return array_values(array_filter(
            array_keys(Bat::STATUTS_LIBELLES),
            fn (string $statut): bool => $this->peutTraiter($user, $statut)
        ));
    }

    /**
     * Peut faire avancer une fiche arrivée à cette étape. Sans fiche (compteurs du menu), l'atelier
     * n'est pas contrôlé : la liste de l'utilisateur est déjà limitée à ses fiches.
     */
    public function peutTraiter(User $user, string $statut, ?Bat $bat = null): bool
    {
        if ($statut === Bat::STATUT_ATTENTE_IMPRESSION) {
            return $this->peutImprimer($user, $bat);
        }

        return match ($statut) {
            Bat::STATUT_A_TRAITER, Bat::STATUT_EN_COURS => $this->estDuService($user, Service::BAT_INFOGRAPHIE),
            Bat::STATUT_ATTENTE_CHEF       => $this->estChefInfographie($user),
            Bat::STATUT_ATTENTE_CLIENT     => $this->estDuService($user, Service::BAT_COMMERCIAL),
            Bat::STATUT_ATTENTE_COORDON    => $this->aLeRole($user, 'ROLE_COORDON'),
            Bat::STATUT_ATTENTE_COMPTA     => $this->aLeRole($user, 'ROLE_COMPTA'),
            Bat::STATUT_ATTENTE_LIVRAISON  => $this->estDuService($user, Service::BAT_DECO_PUB),
            default                        => false,
        };
    }

    /** L'infographie reprend sa version pour la modifier : elle repassera chef et client. */
    public function peutReprendre(User $user, string $statut): bool
    {
        return in_array($statut, self::REPRISES, true) && $this->estDuService($user, Service::BAT_INFOGRAPHIE);
    }

    /** L'atelier choisi par le coordonnateur ; le Numérique, qui a des sous-services, suit sans agir. */
    private function peutImprimer(User $user, ?Bat $bat): bool
    {
        $service = $user->getService();
        if ($service === null || !$this->estDuService($user, Service::BAT_IMPRESSION) || $service->aDesSousServices()) {
            return false;
        }

        return $bat === null || $bat->getAtelier() === null || $bat->getAtelier()->getId() === $service->getId();
    }

    public function estChefInfographie(User $user): bool
    {
        return $user->isChefService() && $this->estDuService($user, Service::BAT_INFOGRAPHIE);
    }

    public function peutModifier(User $user, Bat $bat): bool
    {
        return $this->gere($user, $bat) && in_array($bat->getStatut(), self::MODIFIABLE, true);
    }

    public function peutAnnuler(User $user, Bat $bat): bool
    {
        return ($this->gere($user, $bat) || $this->aLeRole($user, 'ROLE_COORDON'))
            && in_array($bat->getStatut(), self::AVANT_IMPRESSION, true);
    }

    /** Le commercial de la fiche, ou le chef du service commercial. */
    private function gere(User $user, Bat $bat): bool
    {
        return $this->estDuService($user, Service::BAT_COMMERCIAL) && ($this->estAuteur($user, $bat) || $user->isChefService());
    }

    private function estAuteur(User $user, Bat $bat): bool
    {
        return $bat->getCommercial() !== null && $bat->getCommercial()->getId() === $user->getId();
    }
}
