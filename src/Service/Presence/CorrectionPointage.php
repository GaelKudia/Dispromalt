<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Agent;
use App\Entity\ModificationPointage;
use App\Entity\Pointage;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\PointageRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Corrections du comptable dans la grille, impossibles une fois la période soumise ou validée.
 * Chaque changement est inscrit au journal
 * (ModificationPointage). L'heure d'arrivée d'un scan ou de la guérite est conservée.
 */
class CorrectionPointage
{
    /** Statuts qui constatent un fait : impossibles pour un jour à venir. */
    private const STATUTS_CONSTATES = [Pointage::PRESENT, Pointage::RETARD, Pointage::ABSENT];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PointageRepository $pointages,
        private readonly AgentRepository $agents,
        private readonly CalendrierPresence $calendrier,
        private readonly HorairePointage $horaire,
        private readonly ValidationPresence $validation,
    ) {
    }

    /**
     * Fixe le statut d'une case ; null vide la case (le jour redevient « déduit »).
     */
    public function definir(Agent $agent, \DateTimeImmutable $jour, ?string $statut, ?User $par): ?Pointage
    {
        $jour = $jour->setTime(0, 0);

        if ($statut !== null && !isset(Pointage::STATUTS[$statut])) {
            throw new PresenceException(sprintf('Statut inconnu : « %s ».', $statut));
        }
        $this->validation->verifierModifiable($jour);
        if (!$this->calendrier->estOuvrable($jour)) {
            throw new PresenceException(sprintf('Le %s n\'est pas un jour ouvrable.', $jour->format('d/m/Y')));
        }
        if (in_array($statut, self::STATUTS_CONSTATES, true) && $jour->format('Y-m-d') > $this->horaire->aujourdhui()->format('Y-m-d')) {
            throw new PresenceException('Présent, retard ou absent ne peuvent pas être saisis pour un jour à venir (excusé, congé ou malade oui).');
        }

        $pointage = $this->pointages->pourAgentEtJour($agent, $jour);
        $ancien   = $pointage?->getStatut();
        if ($ancien === $statut) {
            return $pointage;
        }

        if ($statut === null) {
            $this->em->remove($pointage);
            $pointage = null;
        } elseif ($pointage !== null) {
            $pointage->setStatut($statut)->setSaisiPar($par);
        } else {
            $pointage = (new Pointage($agent, $jour, $statut, Pointage::SOURCE_MANUEL))->setSaisiPar($par);
            $this->em->persist($pointage);
        }

        $this->em->persist(new ModificationPointage($agent, $jour, $ancien, $statut, $par));
        $this->em->flush();

        return $pointage;
    }

    /**
     * « Tous présents » pour un jour (clic sur la date dans la maquette) :
     * seuls les agents actifs sans aucun pointage ce jour-là sont marqués P.
     *
     * @return int nombre d'agents marqués
     */
    public function marquerPresents(\DateTimeImmutable $jour, ?User $par): int
    {
        $jour = $jour->setTime(0, 0);
        $cle  = $jour->format('Y-m-d');

        $this->validation->verifierModifiable($jour);
        if (!$this->calendrier->estOuvrable($jour)) {
            throw new PresenceException(sprintf('Le %s n\'est pas un jour ouvrable.', $jour->format('d/m/Y')));
        }
        if ($cle > $this->horaire->aujourdhui()->format('Y-m-d')) {
            throw new PresenceException('Impossible de marquer présent un jour à venir.');
        }

        $dejaPointes = [];
        foreach ($this->pointages->findBy(['jour' => $jour]) as $p) {
            $dejaPointes[$p->getAgent()->getId()] = true;
        }

        $n = 0;
        foreach ($this->agents->actifs() as $agent) {
            if (isset($dejaPointes[$agent->getId()]) || $cle < $agent->getDebutSuivi()) {
                continue;
            }
            $this->em->persist((new Pointage($agent, $jour, Pointage::PRESENT, Pointage::SOURCE_MANUEL))->setSaisiPar($par));
            $this->em->persist(new ModificationPointage($agent, $jour, null, Pointage::PRESENT, $par));
            ++$n;
        }
        $this->em->flush();

        return $n;
    }
}
