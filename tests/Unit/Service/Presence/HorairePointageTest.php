<?php

namespace App\Tests\Unit\Service\Presence;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Repository\JourCalendrierRepository;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\HorairePointage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Règle horaire du pointage (06:00 / 07:46 / 08:00, heure de Kinshasa), sans base de données.
 */
class HorairePointageTest extends TestCase
{
    private const KINSHASA = 'Africa/Kinshasa';

    /**
     * @param string $maintenant heure murale de Kinshasa, « Y-m-d H:i:s »
     */
    private function horaire(string $maintenant = '2026-12-15 07:00:00'): HorairePointage
    {
        $repo = $this->createStub(JourCalendrierRepository::class);
        $repo->method('entre')->willReturn([]);

        $horloge = new MockClock(new \DateTimeImmutable($maintenant, new \DateTimeZone(self::KINSHASA)));

        return new HorairePointage($horloge, new CalendrierPresence($repo), self::KINSHASA, '06:00', '07:46', '08:00');
    }

    private static function kin(string $dateHeure): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateHeure, new \DateTimeZone(self::KINSHASA));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function heuresEtStatuts(): iterable
    {
        yield '05:59 pas encore ouvert'  => ['05:59:59', null];
        yield '06:00 présent'            => ['06:00:00', Pointage::PRESENT];
        yield '07:45:59 présent'         => ['07:45:59', Pointage::PRESENT];
        yield '07:46 retard'             => ['07:46:00', Pointage::RETARD];
        yield '08:00:59 encore retard'   => ['08:00:59', Pointage::RETARD];
        yield '08:01 fermé'              => ['08:01:00', null];
        yield '14:00 fermé'              => ['14:00:00', null];
    }

    #[DataProvider('heuresEtStatuts')]
    public function testStatutPourArrivee(string $heure, ?string $attendu): void
    {
        self::assertSame($attendu, $this->horaire()->statutPourArrivee(self::kin('2026-12-15 ' . $heure)));
    }

    public function testLHeureDuServeurEnUtcEstConvertieEnHeureDeKinshasa(): void
    {
        // 06:50 UTC = 07:50 à Kinshasa (UTC+1) : retard, et non présent.
        $utc = new \DateTimeImmutable('2026-12-15 06:50:00', new \DateTimeZone('UTC'));

        self::assertSame(Pointage::RETARD, $this->horaire()->statutPourArrivee($utc));
    }

    public function testMaintenantEstDansLeFuseauDeLaSociete(): void
    {
        self::assertSame(self::KINSHASA, $this->horaire()->maintenant()->getTimezone()->getName());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function instantsEtFenetres(): iterable
    {
        yield 'mardi 05:30'     => ['2026-12-15 05:30:00', HorairePointage::FENETRE_PAS_OUVERTE];
        yield 'mardi 06:00'     => ['2026-12-15 06:00:00', HorairePointage::FENETRE_OUVERTE];
        yield 'mardi 08:00'     => ['2026-12-15 08:00:30', HorairePointage::FENETRE_OUVERTE];
        yield 'mardi 08:01'     => ['2026-12-15 08:01:00', HorairePointage::FENETRE_FERMEE];
        yield 'samedi 07:00'    => ['2026-12-19 07:00:00', HorairePointage::FENETRE_NON_OUVRABLE];
        yield 'Noël 07:00'      => ['2026-12-25 07:00:00', HorairePointage::FENETRE_NON_OUVRABLE];
    }

    #[DataProvider('instantsEtFenetres')]
    public function testEtatFenetre(string $instant, string $attendu): void
    {
        self::assertSame($attendu, $this->horaire()->etatFenetre(self::kin($instant)));
    }

    public function testStatutDuJourRepriseDuPointage(): void
    {
        $pointage = new Pointage(new Agent('KUDIA TEST', 'T01'), self::kin('2026-12-14'), Pointage::CONGE, Pointage::SOURCE_MANUEL);

        self::assertSame(Pointage::CONGE, $this->horaire()->statutDuJour($pointage, self::kin('2026-12-14')));
    }

    public function testJourOuvrablePasseSansPointageVautAbsent(): void
    {
        self::assertSame(Pointage::ABSENT, $this->horaire('2026-12-15 07:00:00')->statutDuJour(null, self::kin('2026-12-14')));
    }

    public function testAujourdhuiSansPointageAvantLaFermetureNAffichePasEncoreAbsent(): void
    {
        self::assertNull($this->horaire('2026-12-15 07:59:00')->statutDuJour(null, self::kin('2026-12-15')));
    }

    public function testAujourdhuiSansPointageApresLaFermetureVautAbsent(): void
    {
        self::assertSame(Pointage::ABSENT, $this->horaire('2026-12-15 08:01:00')->statutDuJour(null, self::kin('2026-12-15')));
    }

    public function testJourNonOuvrableOuFuturSansStatut(): void
    {
        $h = $this->horaire('2026-12-21 10:00:00');

        self::assertNull($h->statutDuJour(null, self::kin('2026-12-19'))); // samedi passé
        self::assertNull($h->statutDuJour(null, self::kin('2026-12-22'))); // demain
    }

    public function testHeuresIncoherentesRefusees(): void
    {
        $repo = $this->createStub(JourCalendrierRepository::class);

        $this->expectException(\InvalidArgumentException::class);
        new HorairePointage(new MockClock(), new CalendrierPresence($repo), self::KINSHASA, '08:00', '07:46', '08:30');
    }

    public function testFormatDHeureInvalideRefuse(): void
    {
        $repo = $this->createStub(JourCalendrierRepository::class);

        $this->expectException(\InvalidArgumentException::class);
        new HorairePointage(new MockClock(), new CalendrierPresence($repo), self::KINSHASA, '6h00', '07:46', '08:00');
    }
}
