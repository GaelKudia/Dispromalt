<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Repository\BatRepository;
use App\Service\Bat\DroitsBat;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** menu_bat() : ce que le menu latéral affiche des BAT, ou null si l'utilisateur n'est pas concerné. */
class BatExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly DroitsBat $droits,
        private readonly BatRepository $bats,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('menu_bat', $this->menu(...))];
    }

    /** @return array{creer: bool, a_traiter: int}|null */
    public function menu(): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->droits->aAcces($user)) {
            return null;
        }

        $statuts = $this->droits->statutsATraiter($user);

        return [
            'creer'     => $this->droits->peutCreer($user),
            'a_traiter' => $statuts === [] ? 0 : array_sum(array_intersect_key(
                $this->bats->compterParStatut($user, $statuts, $this->droits->atelierDe($user)),
                array_flip($statuts)
            )),
        ];
    }
}
