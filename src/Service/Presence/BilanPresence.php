<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Repository\AgentRepository;
use App\Repository\PointageRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Grille, bilans et retenues d'une période de paie (du 26 au 25), comme la maquette :
 *  - une case par agent et par jour ouvrable : statut du pointage, ou « A » déduit
 *    pour un jour passé sans pointage, ou vide (jour à venir, ou avant l'arrivée de l'agent) ;
 *  - taux de présence = (P + R) / jours ouvrables de la période ;
 *  - retenue = absences × tarif + tranches complètes de retards × tarif ;
 *  - net = salaire − retenue (jamais négatif).
 * Les montants sont calculés en centimes pour éviter les erreurs d'arrondi.
 */
class BilanPresence
{
    public const CODES = ['P', 'R', 'A', 'E', 'C', 'M'];

    public function __construct(
        private readonly CalendrierPresence $calendrier,
        private readonly HorairePointage $horaire,
        private readonly AgentRepository $agents,
        private readonly PointageRepository $pointages,
        #[Autowire(param: 'presence.retenue_absence_centimes')]
        private readonly int $retenueAbsence,
        #[Autowire(param: 'presence.retards_par_tranche')]
        private readonly int $retardsParTranche,
        #[Autowire(param: 'presence.retenue_tranche_retards_centimes')]
        private readonly int $retenueTranche,
    ) {
        if ($retardsParTranche < 1 || $retenueAbsence < 0 || $retenueTranche < 0) {
            throw new \InvalidArgumentException('Règles de retenue invalides.');
        }
    }

    /** @return array{absenceCentimes: int, retardsParTranche: int, trancheCentimes: int} */
    public function regles(): array
    {
        return ['absenceCentimes' => $this->retenueAbsence, 'retardsParTranche' => $this->retardsParTranche, 'trancheCentimes' => $this->retenueTranche];
    }

    /**
     * Période de paie en cours (celle qui contient aujourd'hui).
     *
     * @return array{mois: int, annee: int}
     */
    public function periodeCourante(): array
    {
        $p = $this->calendrier->periodeContenant($this->horaire->aujourdhui());

        return ['mois' => $p['mois'], 'annee' => $p['annee']];
    }

    /**
     * @return array<string, mixed> voir la structure en fin de méthode
     */
    public function calculer(int $mois, int $annee, ?Agent $seul = null): array
    {
        $periode   = $this->calendrier->periode($mois, $annee);
        $jours     = $this->calendrier->joursOuvrables($periode['debut'], $periode['fin']);
        $pointages = $this->pointages->pourPeriode($periode['debut'], $periode['fin']);

        // Agents actifs, plus ceux désactivés depuis mais pointés sur la période.
        $agents = [];
        if ($seul !== null) {
            $agents[$seul->getId()] = $seul;
        } else {
            foreach ($this->agents->actifs() as $a) {
                $agents[$a->getId()] = $a;
            }
            foreach ($pointages as $p) {
                $agents[$p->getAgent()->getId()] ??= $p->getAgent();
            }
            uasort($agents, static fn (Agent $a, Agent $b) => strcmp($a->getNom(), $b->getNom()));
        }

        $lignes = [];
        $total  = self::totauxVides() + ['salaireCentimes' => 0, 'retenueCentimes' => 0, 'netCentimes' => 0, 'retenueAbsencesCentimes' => 0, 'retenueRetardsCentimes' => 0];
        $parService = [];

        foreach ($agents as $agent) {
            $cases   = [];
            $totaux  = self::totauxVides();
            foreach ($jours as $jour) {
                $cle      = $jour->format('Y-m-d');
                $pointage = $pointages[$agent->getId() . '|' . $cle] ?? null;
                $deduit   = false;

                if ($pointage !== null) {
                    $statut = $pointage->getStatut();
                } elseif ($cle < $agent->getDebutSuivi()) {
                    $statut = null; // l'agent n'était pas encore suivi
                } else {
                    $statut = $this->horaire->statutDuJour(null, $jour, true);
                    $deduit = $statut !== null;
                }

                ++$totaux[$statut ?? 'N'];
                $cases[$cle] = ['statut' => $statut, 'deduit' => $deduit, 'pointage' => $pointage];
            }

            $ligne = ['agent' => $agent, 'cases' => $cases] + $this->montants($agent, $totaux, count($jours));
            $lignes[] = $ligne;

            foreach (array_keys(self::totauxVides()) as $k) {
                $total[$k] += $totaux[$k];
            }
            foreach (['salaireCentimes', 'retenueCentimes', 'netCentimes', 'retenueAbsencesCentimes', 'retenueRetardsCentimes'] as $k) {
                $total[$k] += $ligne[$k];
            }

            $service = $agent->getService()?->getNom() ?? 'Sans département';
            $parService[$service] ??= ['agents' => 0, 'A' => 0, 'R' => 0, 'retenueCentimes' => 0];
            ++$parService[$service]['agents'];
            $parService[$service]['A'] += $totaux['A'];
            $parService[$service]['R'] += $totaux['R'];
            $parService[$service]['retenueCentimes'] += $ligne['retenueCentimes'];
        }
        ksort($parService);

        return [
            'mois'       => $mois,
            'annee'      => $annee,
            'debut'      => $periode['debut'],
            'fin'        => $periode['fin'],
            'jours'      => $jours,
            'lignes'     => $lignes,
            'total'      => $total,
            'parService' => $parService,
            'regles'     => $this->regles(),
            'aujourdhui' => $this->horaire->aujourdhui()->format('Y-m-d'),
        ];
    }

    /**
     * @param array<string, int> $totaux
     *
     * @return array<string, mixed>
     */
    private function montants(Agent $agent, array $totaux, int $nbJours): array
    {
        $tranches         = intdiv($totaux['R'], $this->retardsParTranche);
        $retenueAbsences  = $totaux['A'] * $this->retenueAbsence;
        $retenueRetards   = $tranches * $this->retenueTranche;
        $retenue          = $retenueAbsences + $retenueRetards;
        $salaire          = $agent->getSalaireCentimes();

        return [
            'totaux'                  => $totaux,
            'nbJours'                 => $nbJours,
            'taux'                    => $nbJours > 0 ? ($totaux['P'] + $totaux['R']) / $nbJours * 100 : 0.0,
            'tranchesRetard'          => $tranches,
            'retenueAbsencesCentimes' => $retenueAbsences,
            'retenueRetardsCentimes'  => $retenueRetards,
            'retenueCentimes'         => $retenue,
            'salaireCentimes'         => $salaire,
            'netCentimes'             => max(0, $salaire - $retenue),
        ];
    }

    /** @return array<string, int> */
    private static function totauxVides(): array
    {
        return ['P' => 0, 'R' => 0, 'A' => 0, 'E' => 0, 'C' => 0, 'M' => 0, 'N' => 0];
    }

    /** Libellé d'un code de statut, « Non pointé » pour une case vide. */
    public static function libelle(?string $statut): string
    {
        return $statut !== null ? Pointage::STATUTS[$statut] : 'Non pointé';
    }
}
