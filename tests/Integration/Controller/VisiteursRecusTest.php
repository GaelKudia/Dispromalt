<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Notification;
use App\Entity\User;
use App\Entity\Visite;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Historique de l'accueil (recherche), rapport des visiteurs reçus et envoi au DG. */
class VisiteursRecusTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        $this->creerUtilisateur('accueil@test.local', ['ROLE_ACCUEIL']);
        $this->creerUtilisateur('guerite@test.local', ['ROLE_GUERITE']);
        $this->creerUtilisateur('dg@test.local', ['ROLE_DG']);
        $this->creerUtilisateur('agent@test.local', []);
    }

    private function connecter(string $nom): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']));
    }

    private function creerVisite(string $nom, ?string $societe, string $date = 'now', string $statut = 'TERMINE'): int
    {
        $visite = (new Visite())->setNomVisiteur($nom)->setSociete($societe)->setDepartement('Production')
            ->setMotif('Livraison')->setStatut($statut)->setDateArrivee(new \DateTime($date));
        $this->em()->persist($visite);
        $this->em()->flush();

        return $visite->getId();
    }

    private function historique(array $recherche = []): string
    {
        $this->connecter('accueil');
        $page = $this->client->request('GET', '/dashboard', ['tab' => 'historique'] + $recherche);
        self::assertResponseIsSuccessful();

        return $page->filter('#historique-pane tbody')->text();
    }

    public function testLaSocieteEstFacultativeALEnregistrement(): void
    {
        $saisies = [['accueil', 'Jean Kasa', 'Bralima'], ['accueil', 'Sans Societe', ''], ['guerite', 'Marie Ilunga', 'Vodacom']];
        foreach ($saisies as [$compte, $nom, $societe]) {
            $this->connecter($compte);
            $form = $this->client->request('GET', '/dashboard')->filter('form[name=visite]')->form([
                'visite[nomVisiteur]' => $nom, 'visite[societe]' => $societe,
                'visite[departement]' => 'Production', 'visite[motif]' => 'Rendez-vous',
            ]);
            $this->client->submit($form);
            self::assertResponseRedirects('/dashboard');

            $visite = $this->em()->getRepository(Visite::class)->findOneBy(['nomVisiteur' => $nom]);
            self::assertSame($societe ?: null, $visite->getSociete());
        }
    }

    public function testRechercheParNomParSocieteEtParPeriode(): void
    {
        $this->creerVisite('Jean Kasa', 'Bralima');
        $this->creerVisite('Marie Ilunga', 'Vodacom', '-40 days');
        $this->creerVisite('Paul Mbuyi', null, '-40 days');
        $this->creerVisite('Pas Encore', 'Bralima', 'now', 'A_L_ACCUEIL');

        $jour = $this->historique();
        self::assertStringContainsString('Jean Kasa', $jour);
        self::assertStringNotContainsString('Marie Ilunga', $jour, 'par défaut : aujourd\'hui');
        self::assertStringNotContainsString('Pas Encore', $jour, 'en attente : pas encore reçu');

        self::assertStringContainsString('Marie Ilunga', $this->historique(['nom' => 'ilun']));
        $societe = $this->historique(['societe' => 'voda']);
        self::assertStringContainsString('Marie Ilunga', $societe);
        self::assertStringNotContainsString('Jean Kasa', $societe);
        self::assertStringContainsString('Aucun visiteur', $this->historique(['nom' => 'Jean', 'societe' => 'Vodacom']));
        self::assertStringContainsString('Aucun visiteur', $this->historique(['nom' => '%']), '% est un caractère ordinaire');

        $date = (new \DateTime('-40 days'))->format('Y-m-d');
        $periode = $this->historique(['du' => $date, 'au' => $date]);
        self::assertStringContainsString('Paul Mbuyi', $periode);
        self::assertStringNotContainsString('Jean Kasa', $periode);
    }

    public function testLHistoriqueEstAfficheParPagesDeDix(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            $this->creerVisite('Visiteur ' . $i, null);
        }
        $this->historique();
        self::assertSelectorCount(10, '#historique-pane tbody tr');
        $this->client->clickLink('Suivant');
        self::assertSelectorCount(2, '#historique-pane tbody tr');
    }

    public function testLAccueilEnvoieLeNombreDeVisiteursAuDg(): void
    {
        $this->creerVisite('Jean Kasa', 'Bralima');
        $this->creerVisite('Luc Kasa', 'Bralima', 'now', 'VALIDE');
        $this->creerVisite('Paul Mbuyi', null);
        $this->creerVisite('Ancien', 'Vodacom', '-40 days');
        $this->creerVisite('Reserve', 'Vodacom', 'now', 'RESERVE');

        // Une recherche par nom ne doit pas réduire le total envoyé.
        $this->historique(['nom' => 'Paul']);
        $this->client->submit($this->client->getCrawler()->filter('#envoyerDg')->form());
        self::assertResponseRedirects();

        $notifications = $this->em()->getRepository(Notification::class)->findAll();
        self::assertCount(1, $notifications);
        self::assertSame('dg@test.local', $notifications[0]->getUser()->getEmail());
        self::assertStringContainsString(': 3 visiteurs reçus, 1 société représentée.', $notifications[0]->getMessage());

        $url = $notifications[0]->getUrl();
        $this->connecter('dg');
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(3, '#liste-visiteurs tbody tr');

        $this->client->request('GET', '/dashboard');
        self::assertSelectorTextContains('#visiteurs-du-jour', '3');
    }

    public function testLeRapportPartAutomatiquementAuDg(): void
    {
        $commande = new CommandTester((new Application(self::$kernel))->find('app:visiteurs:rapport-dg'));
        $this->creerVisite('Ancien', 'Vodacom', '-1 day');
        self::assertSame(0, $commande->execute([]));
        $this->creerVisite('Jean Kasa', 'Bralima');
        self::assertSame(0, $commande->execute([]));

        $envois = $this->em()->getRepository(Notification::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $envois);
        self::assertSame('dg@test.local', $envois[1]->getUser()->getEmail());
        self::assertStringEndsWith(': aucun visiteur reçu.', $envois[0]->getMessage());
        self::assertStringEndsWith(': 1 visiteur reçu, 1 société représentée.', $envois[1]->getMessage());
        self::assertStringStartsWith('/dashboard/visiteurs/rapport?du=', $envois[1]->getUrl());

        $this->em()->getRepository(User::class)->findOneBy(['email' => 'dg@test.local'])->setActif(false);
        $this->em()->flush();
        self::assertSame(1, $commande->execute([]), 'aucun DG actif : la tâche doit apparaître en échec');
    }

    public function testAucunChampDeLAccueilNApparaitApresLeBoutonDEnvoi(): void
    {
        $this->connecter('accueil');
        $page = $this->client->request('GET', '/dashboard');
        foreach (['visite' => 'responsableDelegue', 'bon_sortie' => 'raison'] as $formulaire => $champ) {
            $form = $page->filter("form[name=$formulaire]");
            self::assertCount(1, $form->filter("[name='{$formulaire}[$champ]']"));
            self::assertCount(0, $form->filterXPath("//button[@type='submit']/following::*[(self::input or self::select or self::textarea) and not(@type='hidden') and ancestor::form[@name='$formulaire']]"));
        }
    }

    public function testLEnvoiExigeLeJetonEtLeRoleAccueil(): void
    {
        $this->connecter('accueil');
        $this->client->request('POST', '/dashboard/visiteurs/envoyer-dg');
        self::assertResponseStatusCodeSame(403);
        $this->connecter('dg');
        $this->client->request('POST', '/dashboard/visiteurs/envoyer-dg');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em()->getRepository(Notification::class)->count([]));
    }

    public function testLeRapportEstReserveALAccueilEtAuDg(): void
    {
        $this->creerVisite('Jean Kasa', 'Bralima');
        $types = ['' => 'text/html; charset=UTF-8', '/pdf' => 'application/pdf', '/excel' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

        foreach ($types as $suffixe => $type) {
            foreach (['accueil', 'dg'] as $compte) {
                $this->connecter($compte);
                $this->client->request('GET', '/dashboard/visiteurs/rapport' . $suffixe);
                self::assertResponseIsSuccessful();
                self::assertResponseHeaderSame('Content-Type', $type);
            }
            $this->connecter('agent');
            $this->client->request('GET', '/dashboard/visiteurs/rapport' . $suffixe);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testUnVisiteurReserveCompteLeJourDeSonArrivee(): void
    {
        $id = $this->creerVisite('Jean Kasa', null, '-5 days', 'RESERVE');
        $this->connecter('accueil');
        $this->client->request('POST', '/dashboard/visite/accueillir/' . $id);

        self::assertSame(date('Y-m-d'), $this->relire(Visite::class, $id)->getDateArrivee()->format('Y-m-d'));
    }
}
