<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Critères de l'historique et du rapport des visiteurs reçus : période, nom, société.
 * Sans aucun critère : la journée en cours. Un nom ou une société sans date : tout l'historique.
 */
final class FiltreVisiteurs
{
    private function __construct(
        public readonly ?\DateTimeImmutable $du,
        public readonly ?\DateTimeImmutable $au,
        public readonly string $nom = '',
        public readonly string $societe = '',
    ) {
    }

    public static function aujourdhui(): self
    {
        $jour = new \DateTimeImmutable('today');

        return new self($jour, $jour);
    }

    public static function depuis(ParameterBag $q): self
    {
        $du      = self::date($q->get('du'));
        $au      = self::date($q->get('au'));
        $nom     = trim((string) $q->get('nom'));
        $societe = trim((string) $q->get('societe'));

        if ($du && $au && $au < $du) {
            [$du, $au] = [$au, $du];
        }
        if (!$du && !$au && $nom === '' && $societe === '') {
            return self::aujourdhui();
        }

        return new self($du, $au, $nom, $societe);
    }

    /** Le total envoyé au DG porte sur la période, jamais sur un nom ou une société. */
    public function pourEnvoi(): self
    {
        return $this->du || $this->au ? new self($this->du, $this->au) : self::aujourdhui();
    }

    /** @return array<string, string> paramètres d'URL */
    public function parametres(): array
    {
        return array_filter([
            'du'      => $this->du?->format('Y-m-d') ?? '',
            'au'      => $this->au?->format('Y-m-d') ?? '',
            'nom'     => $this->nom,
            'societe' => $this->societe,
        ], static fn (string $v): bool => $v !== '');
    }

    public function periode(): string
    {
        return match (true) {
            $this->du && $this->au && $this->du == $this->au => 'le ' . $this->du->format('d/m/Y'),
            $this->du && $this->au => 'du ' . $this->du->format('d/m/Y') . ' au ' . $this->au->format('d/m/Y'),
            (bool) $this->du => 'depuis le ' . $this->du->format('d/m/Y'),
            (bool) $this->au => 'jusqu\'au ' . $this->au->format('d/m/Y'),
            default => 'toutes les dates',
        };
    }

    public function criteres(): string
    {
        $criteres = [];
        if ($this->nom !== '') {
            $criteres[] = 'Nom contient « ' . $this->nom . ' »';
        }
        if ($this->societe !== '') {
            $criteres[] = 'Société contient « ' . $this->societe . ' »';
        }

        return $criteres ? implode(' · ', $criteres) : 'Aucun (tous les visiteurs reçus)';
    }

    private static function date(mixed $valeur): ?\DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $valeur) ?: null;
    }
}
