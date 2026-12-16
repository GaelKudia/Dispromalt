<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Agent;
use App\Entity\JourCalendrier;
use App\Entity\ValidationPeriode;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Le coordonnateur voit les présences (sans montants) et valide la période ;
 * une période soumise ou validée n'est plus modifiable. Lundi 28/12/2026, 09:00 à Kinshasa.
 */
class PresenceValidationTest extends WebTestCase
{
    use OutilsBaseDeDonnees;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private Agent $agent;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        self::mockTime(new \DateTimeImmutable('2026-12-28 09:00:00', new \DateTimeZone('Africa/Kinshasa')));

        $this->agent = (new Agent('KUDIA TEST', '026'))->setSalaireMensuel('150');
        (new \ReflectionProperty(Agent::class, 'createdAt'))->setValue($this->agent, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($this->agent);
        $this->em()->flush();
    }

    private const DECEMBRE = '?mois=12&annee=2026';

    private function commeComptable(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));
    }

    private function commeCoordon(): void
    {
        $this->client->loginUser($this->creerUtilisateur('coordon@test.local', ['ROLE_COORDON']));
    }

    private function cliquer(string $bouton, array $champs = []): void
    {
        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);
        $this->client->submitForm($bouton, $champs);
        self::assertResponseRedirects();
    }

    private function statut(): ?string
    {
        $this->em()->clear();

        return $this->em()->getRepository(ValidationPeriode::class)->findOneBy(['mois' => 12, 'annee' => 2026])?->getStatut();
    }

    // ── Le coordonnateur : présences seulement ───────────────────────

    public function testLeCoordonnateurVoitLesPresencesSansLesMontants(): void
    {
        $this->commeCoordon();

        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#grille', 'KUDIA TEST');
        self::assertSame('0', $this->client->getCrawler()->filter('#grille')->attr('data-modifiable'));
        self::assertSelectorNotExists('a[href^="/presences/retenues"]');
        self::assertSelectorNotExists('a[href^="/presences/agents"]');

        foreach (['/presences/bilan-general', '/presences/bilan-individuel'] as $url) {
            $this->client->request('GET', $url . self::DECEMBRE);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('150,00', $this->client->getResponse()->getContent(), "$url : pas de salaire");
            self::assertStringNotContainsString('Retenue', $this->client->getResponse()->getContent(), "$url : pas de retenue");
        }
    }

    public function testLeCoordonnateurNePeutRienModifier(): void
    {
        $this->commeCoordon();

        foreach (['/presences/retenues', '/presences/agents', '/presences/calendrier'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $this->client->request('POST', '/presences/grille/case', ['agent' => $this->agent->getId(), 'jour' => '2026-12-14', 'statut' => 'E']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/presences/periode/soumettre', ['mois' => 12, 'annee' => 2026]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testExportDuCoordonnateurSansMontants(): void
    {
        $this->commeCoordon();

        ob_start();
        $this->client->request('GET', '/presences/export.xlsx' . self::DECEMBRE);
        $contenu = ob_get_clean() ?: $this->client->getInternalResponse()->getContent();
        $fichier = tempnam(sys_get_temp_dir(), 'export') . '.xlsx';
        file_put_contents($fichier, $contenu);
        try {
            $classeur = IOFactory::load($fichier);
        } finally {
            @unlink($fichier);
        }

        self::assertSame(['Bilan général', 'Pointage', '1 KUDIA TEST'], $classeur->getSheetNames(), 'Pas de feuille Retenues');
        self::assertSame('Présence %', $classeur->getSheetByName('Bilan général')->getCell('M3')->getValue());
        self::assertNull($classeur->getSheetByName('Bilan général')->getCell('N3')->getValue(), 'Ni salaire, ni retenue, ni net');
    }

    public function testLeComptableNeVoitPasLeBoutonValider(): void
    {
        $this->commeComptable();
        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);

        self::assertSelectorExists('button:contains("Soumettre au coordonnateur")');
        self::assertSelectorNotExists('button:contains("Valider la période")');
        $this->client->request('POST', '/presences/periode/valider', ['mois' => 12, 'annee' => 2026]);
        self::assertResponseStatusCodeSame(403);
    }

    // ── Circuit complet ──────────────────────────────────────────────

    public function testSoumissionRenvoiPuisValidation(): void
    {
        // 1. Le comptable soumet : la grille devient en lecture seule
        $this->commeComptable();
        $this->cliquer('Soumettre au coordonnateur');
        self::assertSame(ValidationPeriode::SOUMISE, $this->statut());

        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);
        self::assertSame('0', $this->client->getCrawler()->filter('#grille')->attr('data-modifiable'));
        self::assertSelectorTextContains('#validation-periode', 'En attente du coordonnateur');

        $this->client->request('POST', '/presences/calendrier/enregistrer', [
            '_token' => 'x', 'date' => '2026-12-14', 'type' => 'chome',
        ]);
        self::assertCount(0, $this->em()->getRepository(JourCalendrier::class)->findAll());

        // 2. Le coordonnateur renvoie avec un motif
        $this->commeCoordon();
        $this->cliquer('Confirmer le renvoi', ['motif' => 'Vérifier le 14/12']);
        self::assertSame(ValidationPeriode::RENVOYEE, $this->statut());

        // 3. Le comptable voit le motif, corrige et resoumet
        $this->client->loginUser($this->em()->getRepository(\App\Entity\User::class)->findOneBy(['email' => 'gestion@test.local']));
        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);
        self::assertSelectorTextContains('#validation-periode', 'Vérifier le 14/12');
        $jeton = $this->client->getCrawler()->filter('#grille')->attr('data-jeton');
        $this->client->request('POST', '/presences/grille/case', ['_token' => $jeton, 'agent' => $this->agent->getId(), 'jour' => '2026-12-14', 'statut' => 'E']);
        self::assertResponseIsSuccessful();
        $this->cliquer('Soumettre au coordonnateur');

        // 4. Le coordonnateur valide : verrouillage définitif
        $this->client->loginUser($this->em()->getRepository(\App\Entity\User::class)->findOneBy(['email' => 'coordon@test.local']));
        $this->cliquer('Valider la période');
        self::assertSame(ValidationPeriode::VALIDEE, $this->statut());

        $this->client->loginUser($this->em()->getRepository(\App\Entity\User::class)->findOneBy(['email' => 'gestion@test.local']));
        $this->client->request('GET', '/presences/grille' . self::DECEMBRE);
        self::assertSelectorTextContains('#validation-periode', 'Période validée');
        self::assertSelectorNotExists('button:contains("Soumettre au coordonnateur")');
        $this->client->request('POST', '/presences/grille/case', ['_token' => $jeton, 'agent' => $this->agent->getId(), 'jour' => '2026-12-15', 'statut' => 'E']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testLAdminRouvreUnePeriodeValidee(): void
    {
        $this->commeComptable();
        $this->cliquer('Soumettre au coordonnateur');
        $this->commeCoordon();
        $this->cliquer('Valider la période');

        $this->client->loginUser($this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']));
        $this->cliquer('Rouvrir la période', ['motif' => 'Congé oublié']);

        self::assertSame(ValidationPeriode::ROUVERTE, $this->statut());
    }
}
