<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Agent;
use App\Entity\ModificationPointage;
use App\Entity\Pointage;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Grille, bilans, retenues et export du comptable désigné (mardi 15/12/2026, 10:00 à Kinshasa).
 */
class PresenceGrilleTest extends WebTestCase
{
    use OutilsBaseDeDonnees;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        self::mockTime(new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('Africa/Kinshasa')));
    }

    private function agent(string $nom = 'KUDIA TEST', ?string $salaire = '150'): Agent
    {
        $agent = (new Agent($nom, $nom))->setSalaireMensuel($salaire);
        (new \ReflectionProperty(Agent::class, 'createdAt'))->setValue($agent, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    private function connecterGestionnaire(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));
    }

    public function testGrilleDeLaPeriodeEnCours(): void
    {
        $this->agent();
        $this->connecterGestionnaire();

        $this->client->request('GET', '/presences');
        self::assertResponseRedirects('/presences/grille');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Période du 26/11/2026 au 25/12/2026 · 21 jours ouvrables');
        self::assertSelectorTextContains('#grille', 'KUDIA TEST');
        self::assertCount(21, $this->client->getCrawler()->filter('#grille tbody .case'));
        self::assertCount(14, $this->client->getCrawler()->filter('#grille tbody .case.deduit'), '14 jours passés sans pointage');
    }

    public function testModifierUneCase(): void
    {
        $agent = $this->agent();
        $this->connecterGestionnaire();
        $this->client->request('GET', '/presences/grille');
        $jeton = $this->client->getCrawler()->filter('#grille')->attr('data-jeton');

        $this->client->request('POST', '/presences/grille/case', ['_token' => $jeton, 'agent' => $agent->getId(), 'jour' => '2026-12-14', 'statut' => 'E']);
        self::assertResponseIsSuccessful();
        self::assertSame(['statut' => 'E', 'deduit' => false], json_decode($this->client->getResponse()->getContent(), true));

        // Case vidée : le jour passé redevient « A » déduit
        $this->client->request('POST', '/presences/grille/case', ['_token' => $jeton, 'agent' => $agent->getId(), 'jour' => '2026-12-14', 'statut' => '']);
        self::assertSame(['statut' => 'A', 'deduit' => true], json_decode($this->client->getResponse()->getContent(), true));
        self::assertCount(2, $this->em()->getRepository(ModificationPointage::class)->findAll());

        // Refus métier : présent un jour à venir
        $this->client->request('POST', '/presences/grille/case', ['_token' => $jeton, 'agent' => $agent->getId(), 'jour' => '2026-12-21', 'statut' => 'P']);
        self::assertResponseStatusCodeSame(422);

        // Sans jeton CSRF
        $this->client->request('POST', '/presences/grille/case', ['agent' => $agent->getId(), 'jour' => '2026-12-14', 'statut' => 'P']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTousPresentsSurUnJour(): void
    {
        $this->agent('A');
        $this->agent('B');
        $this->connecterGestionnaire();
        $this->client->request('GET', '/presences/grille');

        $this->client->submit($this->client->getCrawler()->filter('#form-tous-presents')->form(['jour' => '2026-12-14']));

        self::assertResponseRedirects();
        self::assertCount(2, $this->em()->getRepository(Pointage::class)->findBy(['statut' => 'P']));
    }

    public function testBilansEtRetenues(): void
    {
        $agent = $this->agent();
        $this->connecterGestionnaire();

        $this->client->request('GET', '/presences/bilan-individuel?agent=' . $agent->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '150,00 $');
        // 14 absences × 3 $ = 42 $ ; net 108 $
        self::assertSelectorTextContains('body', '42,00 $');
        self::assertSelectorTextContains('body', '108,00 $');

        $this->client->request('GET', '/presences/bilan-general');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tfoot', '108,00 $');

        $this->client->request('GET', '/presences/retenues');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Agents concernés (1)');
    }

    public function testAutrePeriodeChoisie(): void
    {
        $this->agent();
        $this->connecterGestionnaire();

        $this->client->request('GET', '/presences/grille?mois=1&annee=2027');

        self::assertSelectorTextContains('body', 'Période du 26/12/2026 au 25/01/2027');
    }

    public function testExportExcel(): void
    {
        $this->agent();
        $this->connecterGestionnaire();

        ob_start();
        $this->client->request('GET', '/presences/export.xlsx?mois=12&annee=2026');
        $contenu = ob_get_clean() ?: $this->client->getInternalResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('DISPRO_Presences_2026-12', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $fichier = tempnam(sys_get_temp_dir(), 'export') . '.xlsx';
        file_put_contents($fichier, $contenu);
        try {
            $classeur = IOFactory::load($fichier);
        } finally {
            @unlink($fichier);
        }
        self::assertSame(['Bilan général', 'Pointage', 'Retenues', '1 KUDIA TEST'], $classeur->getSheetNames());
        self::assertSame('KUDIA TEST', $classeur->getSheetByName('Bilan général')->getCell('A4')->getValue());
        self::assertEqualsWithDelta(108.0, $classeur->getSheetByName('Bilan général')->getCell('P4')->getValue(), 0.001);
    }

    public function testAccesReserveAuComptableDesigneEtAuCoordonnateur(): void
    {
        // Un comptable non désigné n'a accès à rien
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));
        foreach (['/presences/grille', '/presences/bilan-general', '/presences/retenues', '/presences/export.xlsx'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }

        // Le coordonnateur lit les présences, mais pas les retenues (voir PresenceValidationTest)
        $this->client->loginUser($this->creerUtilisateur('coordon@test.local', ['ROLE_COORDON']));
        $this->client->request('GET', '/presences/grille');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/presences/retenues');
        self::assertResponseStatusCodeSame(403);
    }
}
