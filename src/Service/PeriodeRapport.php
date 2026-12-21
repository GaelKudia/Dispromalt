<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\ParameterBag;

/** Période d'un rapport, lue dans « date_debut » et « date_fin » ; une date illisible est ignorée. */
final class PeriodeRapport
{
    private function __construct(
        public readonly ?\DateTimeImmutable $du,
        public readonly ?\DateTimeImmutable $au,
    ) {
    }

    /**
     * Sans aucune date : le mois en cours si $moisParDefaut, sinon toutes les dates.
     * « periode=toutes » demande explicitement toutes les dates.
     */
    public static function depuis(ParameterBag $q, bool $moisParDefaut = true): self
    {
        $du = self::date($q->get('date_debut'));
        $au = self::date($q->get('date_fin'));

        if ($q->get('periode') === 'toutes') {
            return new self(null, null);
        }
        if (!$du && !$au && $moisParDefaut) {
            return new self(new \DateTimeImmutable('first day of this month midnight'), new \DateTimeImmutable('today'));
        }
        if ($du && $au && $au < $du) {
            [$du, $au] = [$au, $du];
        }

        return new self($du, $au);
    }

    public function libelle(): string
    {
        return match (true) {
            $this->du && $this->au => 'du ' . $this->du->format('d/m/Y') . ' au ' . $this->au->format('d/m/Y'),
            (bool) $this->du       => 'depuis le ' . $this->du->format('d/m/Y'),
            (bool) $this->au       => 'jusqu\'au ' . $this->au->format('d/m/Y'),
            default                => 'toutes les dates',
        };
    }

    /** Pour le nom du fichier. */
    public function suffixe(): string
    {
        $dates = array_filter([$this->du?->format('Y-m-d'), $this->au?->format('Y-m-d')]);

        return $dates ? implode('_', $dates) : 'toutes_dates';
    }

    private static function date(mixed $valeur): ?\DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $valeur) ?: null;
    }
}
