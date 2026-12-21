<?php

namespace App\Tests\Unit\Service\Presence;

use App\Entity\JourCalendrier;
use App\Repository\JourCalendrierRepository;
use App\Service\Presence\CalendrierPresence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Calendrier de travail et période de paie (26 → 25), sans base de données.
 */
class CalendrierPresenceTest extends TestCase
{
    /**
     * @param JourCalendrier[] $exceptions
     */
    private function calendrier(array $exceptions = []): CalendrierPresence
    {
        $repo = $this->createStub(JourCalendrierRepository::class);
        $repo->method('entre')->willReturnCallback(function (\DateTimeImmutable $debut, \DateTimeImmutable $fin) use ($exceptions) {
            $index = [];
            foreach ($exceptions as $e) {
                $cle = $e->getJour()->format('Y-m-d');
                if ($cle >= $debut->format('Y-m-d') && $cle <= $fin->format('Y-m-d')) {
                    $index[$cle] = $e;
                }
            }
            return $index;
        });

        return new CalendrierPresence($repo);
    }

    private static function jour(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    public function testPeriodeVaDu26DuMoisPrecedentAu25(): void
    {
        $p = $this->calendrier()->periode(12, 2026);

        self::assertSame('2026-11-26', $p['debut']->format('Y-m-d'));
        self::assertSame('2026-12-25', $p['fin']->format('Y-m-d'));
    }

    public function testPeriodeDeJanvierCommenceEnDecembreDeLAnneePrecedente(): void
    {
        $p = $this->calendrier()->periode(1, 2027);

        self::assertSame('2026-12-26', $p['debut']->format('Y-m-d'));
        self::assertSame('2027-01-25', $p['fin']->format('Y-m-d'));
    }

    public function testPeriodeDeMarsApresUnFevrierCourt(): void
    {
        $p = $this->calendrier()->periode(3, 2027);

        self::assertSame('2027-02-26', $p['debut']->format('Y-m-d'));
        self::assertSame('2027-03-25', $p['fin']->format('Y-m-d'));
    }

    public function testMoisInvalideRefuse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calendrier()->periode(13, 2026);
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function joursEtPeriodes(): iterable
    {
        yield 'le 25 reste dans la période du mois'      => ['2026-12-25', 12, 2026];
        yield 'le 26 ouvre la période du mois suivant'   => ['2026-12-26', 1, 2027];
        yield 'le 1er appartient à la période du mois'   => ['2027-01-01', 1, 2027];
        yield 'le 26 novembre ouvre la période de déc.'  => ['2026-11-26', 12, 2026];
    }

    #[DataProvider('joursEtPeriodes')]
    public function testPeriodeContenant(string $date, int $moisAttendu, int $anneeAttendue): void
    {
        $p = $this->calendrier()->periodeContenant(self::jour($date));

        self::assertSame($moisAttendu, $p['mois']);
        self::assertSame($anneeAttendue, $p['annee']);
        self::assertTrue($p['debut'] <= self::jour($date) && self::jour($date) <= $p['fin']);
    }

    public function testLundiAuVendrediOuvrablesWeekEndNon(): void
    {
        $cal = $this->calendrier();

        self::assertTrue($cal->estOuvrable(self::jour('2026-12-14')));  // lundi
        self::assertTrue($cal->estOuvrable(self::jour('2026-12-18')));  // vendredi
        self::assertFalse($cal->estOuvrable(self::jour('2026-12-19'))); // samedi
        self::assertFalse($cal->estOuvrable(self::jour('2026-12-20'))); // dimanche
    }

    public function testFerieLegalNonOuvrable(): void
    {
        $cal = $this->calendrier();

        // 30 juin 2026 : mardi, fête de l'Indépendance
        self::assertFalse($cal->estOuvrable(self::jour('2026-06-30')));
        self::assertSame('Indépendance', $cal->libelleFerie(self::jour('2026-06-30')));
    }

    public function testLeComptablePeutChomerUnJourDeSemaine(): void
    {
        $cal = $this->calendrier([new JourCalendrier(self::jour('2026-12-24'), false, 'Veille de Noël')]);

        self::assertFalse($cal->estOuvrable(self::jour('2026-12-24'))); // jeudi
        self::assertSame('Veille de Noël', $cal->libelleFerie(self::jour('2026-12-24')));
    }

    public function testLeComptablePeutOuvrirUnSamediOuMaintenirUnFerie(): void
    {
        $cal = $this->calendrier([
            new JourCalendrier(self::jour('2026-12-19'), true, 'Inventaire de fin d\'année'),
            new JourCalendrier(self::jour('2026-06-30'), true, 'Commande urgente'),
        ]);

        self::assertTrue($cal->estOuvrable(self::jour('2026-12-19')));
        self::assertTrue($cal->estOuvrable(self::jour('2026-06-30')));
        self::assertNull($cal->libelleFerie(self::jour('2026-06-30')));
    }

    public function testJoursOuvrablesDeLaPeriodeDeDecembre2026(): void
    {
        $cal   = $this->calendrier();
        $p     = $cal->periode(12, 2026);
        $jours = array_map(fn (\DateTimeImmutable $j) => $j->format('Y-m-d'), $cal->joursOuvrables($p['debut'], $p['fin']));

        // Du jeudi 26/11 au vendredi 25/12 (Noël) : 22 jours de semaine, Noël exclu → 21.
        self::assertCount(21, $jours);
        self::assertSame('2026-11-26', $jours[0]);
        self::assertSame('2026-12-24', end($jours));
        self::assertNotContains('2026-11-28', $jours); // samedi
    }
}
