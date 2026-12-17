<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\JourCalendrier;
use App\Entity\Pointage;
use App\Repository\JourCalendrierRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\CalendrierPresence;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Socle des présences sur une vraie base : contraintes et lectures par période.
 */
class PresenceDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function agent(string $nom = 'AGENT TEST', string $matricule = 'T001'): Agent
    {
        $agent = new Agent($nom, $matricule);
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    public function testUnSeulPointageParAgentEtParJour(): void
    {
        $agent = $this->agent();
        $jour  = new \DateTimeImmutable('2026-12-15');

        $this->em()->persist(new Pointage($agent, $jour, Pointage::PRESENT, Pointage::SOURCE_QR));
        $this->em()->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em()->persist(new Pointage($agent, $jour, Pointage::RETARD, Pointage::SOURCE_GUERITE));
        $this->em()->flush();
    }

    public function testMatriculeUnique(): void
    {
        $this->agent('PREMIER', 'M042');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->agent('SECOND', 'M042');
    }

    public function testPointagesDeLaPeriodeIndexesParAgentEtJour(): void
    {
        $a = $this->agent('A', 'A1');
        $b = $this->agent('B', 'B1');

        $heure = new \DateTimeImmutable('2026-12-15 07:50:00', new \DateTimeZone('Africa/Kinshasa'));
        $this->em()->persist((new Pointage($a, new \DateTimeImmutable('2026-12-15'), Pointage::RETARD, Pointage::SOURCE_QR))->setHeureArrivee($heure));
        $this->em()->persist(new Pointage($b, new \DateTimeImmutable('2026-11-26'), Pointage::PRESENT, Pointage::SOURCE_GUERITE));
        $this->em()->persist(new Pointage($b, new \DateTimeImmutable('2026-11-25'), Pointage::PRESENT, Pointage::SOURCE_GUERITE)); // hors période
        $this->em()->flush();
        $this->em()->clear();

        $repo  = static::getContainer()->get(PointageRepository::class);
        $index = $repo->pourPeriode(new \DateTimeImmutable('2026-11-26'), new \DateTimeImmutable('2026-12-25'));

        self::assertCount(2, $index);
        self::assertSame(Pointage::RETARD, $index[$a->getId() . '|2026-12-15']->getStatut());
        self::assertArrayHasKey($b->getId() . '|2026-11-26', $index);
        // L'heure murale de Kinshasa est conservée telle quelle en base.
        self::assertSame('07:50', $index[$a->getId() . '|2026-12-15']->getHeureArrivee()->format('H:i'));
    }

    public function testExceptionsDuComptableLuesParLeCalendrier(): void
    {
        $this->em()->persist(new JourCalendrier(new \DateTimeImmutable('2026-12-24'), false, 'Veille de Noël'));
        $this->em()->persist(new JourCalendrier(new \DateTimeImmutable('2026-12-19'), true, 'Samedi travaillé'));
        $this->em()->flush();

        $calendrier = new CalendrierPresence(static::getContainer()->get(JourCalendrierRepository::class));
        $jours = array_map(
            fn (\DateTimeImmutable $j) => $j->format('Y-m-d'),
            $calendrier->joursOuvrables(new \DateTimeImmutable('2026-12-19'), new \DateTimeImmutable('2026-12-25'))
        );

        self::assertSame(['2026-12-19', '2026-12-21', '2026-12-22', '2026-12-23'], $jours);
    }
}
