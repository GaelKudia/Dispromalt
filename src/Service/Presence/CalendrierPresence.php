<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\JourCalendrier;
use App\Repository\JourCalendrierRepository;

/**
 * Calendrier de travail de la gestion des présences.
 *
 * Règle par défaut : lundi au vendredi, hors jours fériés légaux de la RDC.
 * Le comptable gestionnaire la corrige jour par jour (JourCalendrier) :
 * un jour chômé de plus, ou un jour travaillé exceptionnel.
 *
 * Période de paie : du 26 du mois précédent au 25 du mois.
 *
 * Les dates sont comparées par leur chaîne « Y-m-d » : le fuseau horaire
 * des objets DateTime n'intervient donc jamais dans le calcul.
 */
class CalendrierPresence
{
    /** Jour de début de période (le 26 du mois précédent). */
    public const JOUR_DEBUT_PERIODE = 26;

    /**
     * Jours fériés légaux (MM-JJ), repris de la maquette validée.
     * À revérifier chaque année ; le comptable ajoute les jours décrétés en plus.
     */
    public const FERIES_LEGAUX = [
        '01-01' => 'Nouvel An',
        '01-04' => 'Martyrs de l\'indépendance',
        '01-16' => 'Anniversaire de la mort de L.-D. Kabila',
        '01-17' => 'Mort de Patrice Lumumba',
        '05-01' => 'Fête du Travail',
        '05-17' => 'Libération',
        '06-30' => 'Indépendance',
        '08-01' => 'Fête des parents',
        '12-25' => 'Noël',
    ];

    public function __construct(private readonly JourCalendrierRepository $jours)
    {
    }

    /**
     * Période de paie du mois donné : du 26 du mois précédent au 25 du mois.
     *
     * @return array{debut: \DateTimeImmutable, fin: \DateTimeImmutable}
     */
    public function periode(int $mois, int $annee): array
    {
        if ($mois < 1 || $mois > 12) {
            throw new \InvalidArgumentException(sprintf('Mois invalide : %d.', $mois));
        }

        $fin       = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $annee, $mois, self::JOUR_DEBUT_PERIODE - 1));
        $precedent = $fin->modify('first day of previous month');
        $debut     = $precedent->setDate((int) $precedent->format('Y'), (int) $precedent->format('n'), self::JOUR_DEBUT_PERIODE);

        return ['debut' => $debut, 'fin' => $fin];
    }

    /**
     * Période de paie à laquelle appartient un jour (le 26 ouvre la période du mois suivant).
     *
     * @return array{debut: \DateTimeImmutable, fin: \DateTimeImmutable, mois: int, annee: int}
     */
    public function periodeContenant(\DateTimeImmutable $jour): array
    {
        $mois  = (int) $jour->format('n');
        $annee = (int) $jour->format('Y');

        if ((int) $jour->format('j') >= self::JOUR_DEBUT_PERIODE) {
            ++$mois;
            if ($mois === 13) {
                $mois = 1;
                ++$annee;
            }
        }

        return $this->periode($mois, $annee) + ['mois' => $mois, 'annee' => $annee];
    }

    /**
     * Libellé du jour férié (exception du comptable ou férié légal), null si ce n'en est pas un.
     *
     * @param array<string, JourCalendrier>|null $exceptions exceptions déjà chargées (sinon lues en base)
     */
    public function libelleFerie(\DateTimeImmutable $jour, ?array $exceptions = null): ?string
    {
        $cle = $jour->format('Y-m-d');
        $exceptions ??= $this->jours->entre($jour, $jour);

        if (isset($exceptions[$cle])) {
            return $exceptions[$cle]->isOuvrable() ? null : $exceptions[$cle]->getLibelle();
        }

        return self::FERIES_LEGAUX[$jour->format('m-d')] ?? null;
    }

    /**
     * @param array<string, JourCalendrier>|null $exceptions exceptions déjà chargées (sinon lues en base)
     */
    public function estOuvrable(\DateTimeImmutable $jour, ?array $exceptions = null): bool
    {
        $exceptions ??= $this->jours->entre($jour, $jour);
        $cle = $jour->format('Y-m-d');

        if (isset($exceptions[$cle])) {
            return $exceptions[$cle]->isOuvrable();
        }

        $jourSemaine = (int) $jour->format('N'); // 1 = lundi … 7 = dimanche

        return $jourSemaine <= 5 && !isset(self::FERIES_LEGAUX[$jour->format('m-d')]);
    }

    /**
     * Jours ouvrables entre deux dates incluses (une seule requête pour les exceptions).
     *
     * @return list<\DateTimeImmutable>
     */
    public function joursOuvrables(\DateTimeImmutable $debut, \DateTimeImmutable $fin): array
    {
        $debut      = $debut->setTime(0, 0);
        $fin        = $fin->setTime(0, 0);
        $exceptions = $this->jours->entre($debut, $fin);

        $jours = [];
        for ($j = $debut; $j <= $fin; $j = $j->modify('+1 day')) {
            if ($this->estOuvrable($j, $exceptions)) {
                $jours[] = $j;
            }
        }

        return $jours;
    }
}
