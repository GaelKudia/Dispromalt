<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Agent;
use App\Entity\AppareilPointage;
use App\Entity\JourCalendrier;
use App\Entity\User;
use App\Service\Presence\ActivationTelephone;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Écrans des présences : droits d'accès, fiches agents, calendrier, désignation
 * du gestionnaire et parcours d'activation d'un téléphone de bout en bout.
 */
class PresenceAccesTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
    }

    private function agent(string $matricule = '001', string $mode = Agent::MODE_SMARTPHONE): Agent
    {
        $agent = (new Agent('AGENT ' . $matricule, $matricule))->setModePointage($mode);
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /** Jeton CSRF lu dans le champ caché d'une page déjà affichée. */
    private function jeton(string $selecteurFormulaire): string
    {
        return (string) $this->client->getCrawler()->filter($selecteurFormulaire . ' input[name="_token"]')->attr('value');
    }

    // ── Droits d'accès ───────────────────────────────────────────────

    public function testAnonymeRedirigeVersLaConnexion(): void
    {
        $this->client->request('GET', '/presences/agents');
        self::assertResponseRedirects('/login');
    }

    public function testComptableNonDesigneRefuse(): void
    {
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));

        $this->client->request('GET', '/presences/agents');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/presences/calendrier');
        self::assertResponseStatusCodeSame(403);
    }

    public function testComptableDesigneAccede(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));

        $this->client->request('GET', '/presences/agents');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/presences/calendrier');
        self::assertResponseIsSuccessful();
    }

    public function testLeComptableDesigneNAccedePasAuxTelephones(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));

        $this->client->request('GET', '/admin/presences');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/presences/agents/' . $this->agent()->getId() . '/activer');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminAccedeAuxTelephones(): void
    {
        $this->client->loginUser($this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']));

        $this->client->request('GET', '/admin/presences');
        self::assertResponseIsSuccessful();
    }

    // ── Fiches agents et calendrier ──────────────────────────────────

    public function testCreationDUnAgentEtMatriculeEnDouble(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));

        $this->client->request('GET', '/presences/agents/nouveau');
        $this->client->submitForm('Enregistrer', [
            'agent[nom]' => 'KAKOLO TEST', 'agent[matricule]' => '071', 'agent[modePointage]' => Agent::MODE_GUERITE,
        ]);
        self::assertResponseRedirects('/presences/agents');

        $agent = $this->em()->getRepository(Agent::class)->findOneBy(['matricule' => '071']);
        self::assertNotNull($agent);
        self::assertSame(Agent::MODE_GUERITE, $agent->getModePointage());

        $this->client->request('GET', '/presences/agents/nouveau');
        $this->client->submitForm('Enregistrer', ['agent[nom]' => 'AUTRE', 'agent[matricule]' => '071']);
        self::assertResponseIsSuccessful(); // formulaire réaffiché avec le message d'erreur
        self::assertCount(1, $this->em()->getRepository(Agent::class)->findBy(['matricule' => '071']));
    }

    public function testDesactiverUnAgentCoupeSonTelephone(): void
    {
        $agent = $this->agent();
        $activation = static::getContainer()->get(ActivationTelephone::class);
        $jeton = $activation->activer($activation->genererCode($agent, null)['code'], null, null)['jeton'];

        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));
        $this->client->request('GET', '/presences/agents');
        $this->client->request('POST', '/presences/agents/' . $agent->getId() . '/basculer-actif', [
            '_token' => $this->jeton('form[action$="/basculer-actif"]'),
        ]);
        self::assertResponseRedirects('/presences/agents');

        $this->em()->clear();
        self::assertFalse($this->em()->find(Agent::class, $agent->getId())->isActif());
        self::assertNull(static::getContainer()->get(ActivationTelephone::class)->appareilPourJeton($jeton));
    }

    public function testBasculerSansJetonCsrfRefuse(): void
    {
        $agent = $this->agent();
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));

        $this->client->request('POST', '/presences/agents/' . $agent->getId() . '/basculer-actif');

        $this->em()->clear();
        self::assertTrue($this->em()->find(Agent::class, $agent->getId())->isActif());
    }

    public function testLeComptableFixeUnJourChome(): void
    {
        $this->client->loginUser($this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));
        $this->client->request('GET', '/presences/calendrier');

        $this->client->request('POST', '/presences/calendrier/enregistrer', [
            '_token' => $this->jeton('form[action$="/enregistrer"]'),
            'date' => '2026-12-24', 'type' => 'chome', 'libelle' => 'Veille de Noël',
        ]);
        self::assertResponseRedirects();

        $jour = $this->em()->getRepository(JourCalendrier::class)->findAll();
        self::assertCount(1, $jour);
        self::assertFalse($jour[0]->isOuvrable());
        self::assertSame('Veille de Noël', $jour[0]->getLibelle());
    }

    // ── Admin : gestionnaire et activation ───────────────────────────

    public function testLAdminDesigneEtRetireLeGestionnaire(): void
    {
        $compta = $this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']);
        $this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']);
        $this->client->loginUser($this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']));

        $this->client->request('GET', '/admin/presences');
        self::assertSelectorTextNotContains('select[name="user_id"]', 'stock@test.local');
        $this->client->submitForm('Désigner', ['user_id' => (string) $compta->getId()]);
        self::assertResponseRedirects('/admin/presences');
        self::assertContains('ROLE_GESTION_PRESENCE', $this->relire(User::class, $compta->getId())->getRoles());

        $this->client->request('GET', '/admin/presences');
        $this->client->submitForm('Retirer');
        self::assertNotContains('ROLE_GESTION_PRESENCE', $this->relire(User::class, $compta->getId())->getRoles());
        self::assertContains('ROLE_COMPTA', $this->relire(User::class, $compta->getId())->getRoles());
    }

    public function testLeNomDUnAgentNEstJamaisInterpreteCommeDuHtml(): void
    {
        $agent = $this->agent()->setNom('<img src=x>');
        $this->em()->flush();
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']));
        $this->client->request('GET', '/presences/agents');
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/' . $agent->getId() . '/basculer-actif"]')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-success', '<img src=x>');
        self::assertSelectorNotExists('img[src="x"]');
    }

    public function testParcoursDActivationDeBoutEnBout(): void
    {
        $agent = $this->agent();
        $this->client->loginUser($this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']));

        // 1. L'admin génère le QR
        $this->client->request('GET', '/admin/presences');
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/activer"]')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorExists('img[alt="QR code d\'activation"]');

        $urlEtat = $this->client->getCrawler()->filter('#activation')->attr('data-url-etat');
        $this->client->request('GET', $urlEtat);
        self::assertSame('en_attente', json_decode($this->client->getResponse()->getContent(), true)['etat']);

        // Le lien du QR n'est connu que de la page : on le régénère depuis la session de l'admin.
        $codes = $this->client->getRequest()->getSession()->get('presence_codes_activation');
        $code = end($codes);

        // 2. Le téléphone ouvre le lien : le GET n'active rien
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/pointage/activer/' . $code);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'AGENT 001');
        self::assertCount(0, $this->em()->getRepository(AppareilPointage::class)->findAll());

        // 3. L'agent confirme : cookie posé, téléphone enregistré
        $this->client->submitForm('Activer ce téléphone');
        self::assertResponseIsSuccessful();
        $cookie = $this->client->getCookieJar()->get(ActivationTelephone::COOKIE, '/pointage');
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());

        $this->client->request('GET', '/pointage/mon-telephone');
        self::assertSelectorTextContains('body', 'AGENT 001');

        // 4. Le lien ne resservira pas
        $this->client->request('GET', '/pointage/activer/' . $code);
        self::assertResponseStatusCodeSame(410);
    }

    public function testCodeDActivationMalFormeIntrouvable(): void
    {
        $this->client->request('GET', '/pointage/activer/abc');
        self::assertResponseStatusCodeSame(404);
    }
}
