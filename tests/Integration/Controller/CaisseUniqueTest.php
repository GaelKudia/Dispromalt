<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Devis;
use App\Entity\MouvementCaisse;
use App\Entity\PushSubscription;
use App\Entity\User;
use App\Repository\MouvementCaisseRepository;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Une seule caisse : même solde pour tous, quel que soit celui qui encaisse ou décaisse ;
 * la comptabilité suit l'état de chaque bon envoyé à la caisse.
 * Et l'abonnement aux notifications push, côté serveur.
 */
class CaisseUniqueTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        $this->creerUtilisateur('agent@test.local', []);
        $this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']);
        $this->creerUtilisateur('caisse@test.local', ['ROLE_CAISSIER']);
        $this->creerUtilisateur('dg@test.local', ['ROLE_DG']);
        $this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']);
    }

    private function connecter(string $nom): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']);
        $this->client->loginUser($user);

        return $user;
    }

    private function page(string $nom, string $url = '/dashboard'): Crawler
    {
        $this->connecter($nom);
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function texte(Crawler $noeud): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $noeud->text()));
    }

    private function creerDevis(string $entete, float $montant, string $statut): int
    {
        $devis = (new Devis())->setEntete($entete)->setDescription($entete)->setMontant($montant)
            ->setCreatedBy('agent@test.local')
            ->setUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'agent@test.local']))
            ->setCreatedAt(new \DateTime())->setStatut($statut);
        $this->em()->persist($devis);
        $this->em()->flush();

        return $devis->getId();
    }

    private function creerEntree(string $nom, string $montant): void
    {
        $this->em()->persist((new MouvementCaisse())->setType(MouvementCaisse::TYPE_ENTREE)->setMontant($montant)
            ->setDevise(MouvementCaisse::DEVISE_USD)->setProvenance('Vente ' . $nom)->setHorsCaisse($nom === 'compta')
            ->setEffectuePar($this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']))
            ->setDateMouvement(new \DateTime()));
        $this->em()->flush();
    }

    public function testLaComptabiliteVoitTousLesBonsEnvoyesEtLeurEtat(): void
    {
        $ids = [];
        foreach (['Encre', 'Papier', 'Lames'] as $entete) {
            $ids[$entete] = $this->creerDevis($entete, 100, Devis::STATUT_ATTENTE_COMPTA);
        }
        $jamaisEnvoye = $this->creerDevis('Colle', 100, Devis::STATUT_ATTENTE_COMPTA);

        $this->connecter('compta');
        foreach ($ids as $id) {
            $this->client->request('POST', "/dashboard/compta/devis/aiguiller/$id", ['choix_procedure' => 'bon_caisse']);
        }
        $this->creerEntree('caisse', '1000');
        $this->connecter('caisse');
        $this->client->request('POST', '/dashboard/devis/decaisser-caisse/' . $ids['Papier']);
        $this->client->request('POST', '/caisse/devis/rejeter/' . $ids['Lames'], ['motif_rejet' => 'Facture manquante']);

        $page   = $this->page('compta');
        $lignes = $page->filter('#bons-caisse-pane tbody tr')->each(fn (Crawler $l) => $this->texte($l));
        self::assertCount(3, $lignes);
        self::assertStringContainsString('Encre', $lignes[0], 'Les bons en attente passent en premier');
        self::assertStringContainsString('En attente à la caisse', $lignes[0]);
        self::assertStringContainsString('compta', $lignes[0]);

        $tout = implode(' | ', $lignes);
        self::assertMatchesRegularExpression('/Papier[^|]*Payé[^|]*par caisse/u', $tout);
        self::assertMatchesRegularExpression('/Lames[^|]*Rejeté[^|]*Facture manquante/u', $tout);
        self::assertStringNotContainsString('#' . $jamaisEnvoye . ' ', $tout);

        self::assertStringContainsString('Papier', $this->texte($page->filter('#decaissements-pane tbody')));
        self::assertCount(1, $page->filter('[data-pg-onglet="bons-caisse-pane"]'));
    }

    public function testUnSeulSoldePourLaCaisseLaDirectionEtLAdministration(): void
    {
        $this->creerEntree('caisse', '1000');
        $this->creerEntree('compta', '500');
        $id = $this->creerDevis('Encre', 250, Devis::STATUT_ATTENTE_DECAISSEMENT);
        $this->connecter('compta');
        $this->client->request('POST', "/dashboard/devis/decaisser-compta/$id");

        $caisse = $this->texte($this->page('caisse', '/caisse/mouvements')->filter('body'));
        self::assertStringContainsString('1 000,00 $', $caisse);
        self::assertStringNotContainsString('Vente compta', $caisse);
        self::assertStringNotContainsString('Décaissement compta', $caisse);
        self::assertStringContainsString('1 000,00 $', $this->texte($this->page('caisse', '/caisse/entree')->filter('.soldes-grid')));

        $dg = $this->page('dg');
        self::assertStringContainsString('1 000,00 $', $this->texte($dg->filter('#synthese-pane')));
        $tresorerie = $this->texte($dg->filter('#caisse-pane'));
        self::assertStringContainsString('1 000,00 $', $tresorerie);
        self::assertStringContainsString('1 000,00 $ Entrées USD', $tresorerie);
        self::assertStringContainsString('0,00 $ Sorties USD', $tresorerie);
        self::assertStringNotContainsString('Décaissement compta', $tresorerie);

        $admin = $this->page('admin', '/admin');
        self::assertStringContainsString('1 000,00 $', $this->texte($admin->filter('#pane-360')));

        self::assertStringContainsString('↑ Entrées : 1 000,00 $ • ↓ Sorties : 0,00 $', $this->texte($admin->filter('body')));

        foreach ([$dg, $admin] as $page) {
            $texte = $this->texte($page->filter('body'));
            self::assertStringNotContainsString('Solde Comptabilité', $texte);
            self::assertStringNotContainsString('hors caisse', $texte);
            self::assertStringNotContainsString("Décaissement compta — devis #$id", $texte);
            self::assertStringNotContainsString('Compta + Caisse', $texte);
            self::assertStringNotContainsString('Argent géré par la Comptabilité', $texte);
        }
    }

    public function testLaCaisseNePaiePasPlusQueSonSolde(): void
    {
        $this->creerEntree('caisse', '100');
        $trop  = $this->creerDevis('Machine', 100.5, Devis::STATUT_ATTENTE_CAISSE);
        $juste = $this->creerDevis('Encre', 100, Devis::STATUT_ATTENTE_CAISSE);

        $this->connecter('caisse');
        $this->client->request('POST', "/dashboard/devis/decaisser-caisse/$trop");
        self::assertStringContainsString('Solde insuffisant : 100,00 USD en caisse, 100,50 USD demandés.',
            $this->texte($this->client->followRedirect()->filter('body')));
        self::assertSame(Devis::STATUT_ATTENTE_CAISSE, $this->relire(Devis::class, $trop)->getStatut());

        $this->client->request('POST', "/dashboard/devis/decaisser-caisse/$juste");
        self::assertSame(Devis::STATUT_DECAISSE, $this->relire(Devis::class, $juste)->getStatut());
        self::assertSame(1, $this->em()->getRepository(MouvementCaisse::class)->count(['type' => MouvementCaisse::TYPE_SORTIE]));
    }

    public function testLaComptabiliteDecaisseSansDependreDuSolde(): void
    {
        $direct = $this->creerDevis('Encre', 100, Devis::STATUT_ATTENTE_COMPTA);
        $retour = $this->creerDevis('Papier', 100, Devis::STATUT_ATTENTE_DECAISSEMENT);

        $this->connecter('compta');
        // Deux envois du décaissement direct : une seule sortie d'argent
        for ($i = 0; $i < 2; $i++) {
            $this->client->request('POST', "/dashboard/compta/devis/aiguiller/$direct", ['choix_procedure' => 'decaisser_direct']);
        }
        $this->client->request('POST', "/dashboard/devis/decaisser-compta/$retour");

        foreach ([$direct, $retour] as $id) {
            self::assertSame(Devis::STATUT_DECAISSE, $this->relire(Devis::class, $id)->getStatut());
            self::assertSame(1, $this->em()->getRepository(MouvementCaisse::class)->count(['devis' => $id]));
        }
        self::assertFalse($this->relire(Devis::class, $direct)->isPassageDG());
    }

    public function testAucunPaiementPendantUnAutreDecaissement(): void
    {
        $this->creerEntree('caisse', '500');
        $envois = [
            ['caisse', '/dashboard/devis/decaisser-caisse/', Devis::STATUT_ATTENTE_CAISSE, []],
            ['compta', '/dashboard/compta/devis/aiguiller/', Devis::STATUT_ATTENTE_COMPTA, ['choix_procedure' => 'decaisser_direct']],
            ['compta', '/dashboard/devis/decaisser-compta/', Devis::STATUT_ATTENTE_DECAISSEMENT, []],
        ];

        // Une autre connexion tient le verrou de la caisse, comme un décaissement en cours
        $autre = DriverManager::getConnection($this->em()->getConnection()->getParams());
        self::assertSame(1, (int) $autre->fetchOne("SELECT GET_LOCK('dispromalt_caisse', 0)"));
        try {
            foreach ($envois as $i => [$nom, $url, $statut, $donnees]) {
                $envois[$i][] = $id = $this->creerDevis('Encre ' . $i, 100, $statut);
                $this->connecter($nom);
                $this->client->request('POST', $url . $id, $donnees);
                self::assertStringContainsString('Un autre décaissement est en cours',
                    $this->texte($this->client->followRedirect()->filter('body')));
                self::assertSame($statut, $this->relire(Devis::class, $id)->getStatut());
                self::assertSame(0, $this->em()->getRepository(MouvementCaisse::class)->count(['devis' => $id]));
            }
        } finally {
            $autre->fetchOne("SELECT RELEASE_LOCK('dispromalt_caisse')");
            $autre->close();
        }

        // Verrou libéré : les mêmes envois passent
        foreach ($envois as [$nom, $url, , $donnees, $id]) {
            $this->connecter($nom);
            $this->client->request('POST', $url . $id, $donnees);
            self::assertSame(Devis::STATUT_DECAISSE, $this->relire(Devis::class, $id)->getStatut());
        }
    }

    public function testLArgentDeLaComptabiliteNeChangePasLeSoldeDeLaCaisse(): void
    {
        $solde = fn (): float => static::getContainer()->get(MouvementCaisseRepository::class)->getSolde('USD');
        $this->creerEntree('caisse', '1000');
        $direct = $this->creerDevis('Machine', 1500, Devis::STATUT_ATTENTE_COMPTA);
        $retour = $this->creerDevis('Papier', 1500, Devis::STATUT_ATTENTE_DECAISSEMENT);
        $caisse = $this->creerDevis('Encre', 1000, Devis::STATUT_ATTENTE_CAISSE);

        $this->connecter('compta');
        $this->client->request('POST', "/dashboard/compta/devis/aiguiller/$direct", ['choix_procedure' => 'decaisser_direct']);
        $this->client->request('POST', "/dashboard/devis/decaisser-compta/$retour");
        self::assertSame(1000.0, $solde());

        // La caisse a toujours son argent : elle peut payer, et son paiement, lui, est compté
        $this->connecter('caisse');
        $this->client->request('POST', "/dashboard/devis/decaisser-caisse/$caisse");
        self::assertSame(0.0, $solde());

        foreach ([$direct => true, $retour => true, $caisse => false] as $id => $horsCaisse) {
            self::assertSame(Devis::STATUT_DECAISSE, $this->relire(Devis::class, $id)->getStatut());
            self::assertSame($horsCaisse, $this->em()->getRepository(MouvementCaisse::class)->findOneBy(['devis' => $id])->isHorsCaisse());
        }
    }

    public function testLeRapportDeCaisseSImprime(): void
    {
        $this->creerEntree('compta', '500');
        $this->page('caisse', '/caisse/rapport-imprimer');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    public static function comptes(): array
    {
        return [['agent'], ['compta'], ['caisse'], ['dg']];
    }

    #[DataProvider('comptes')]
    public function testChaqueEspaceUtiliseLeMemeBoutonDActivation(string $nom): void
    {
        $page = $this->page($nom);
        self::assertCount(2, $page->filter('[data-pg-activer]'));
        self::assertCount(1, $page->filter('[data-pg-desactiver]'));
        self::assertCount(1, $page->filter('script[src*="js/push.js"]'));
        self::assertCount(0, $page->filter('#pushToggleBtn'));
    }

    public function testLAbonnementPushEstEnregistreUneSeuleFoisPuisRetire(): void
    {
        $user  = $this->connecter('agent');
        $corps = ['endpoint' => 'https://push.example/abc', 'keys' => ['p256dh' => 'cle', 'auth' => 'jeton']];

        $this->client->jsonRequest('POST', '/api/push/subscribe', $corps);
        self::assertResponseStatusCodeSame(201);
        $this->client->jsonRequest('POST', '/api/push/subscribe', $corps);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->em()->getRepository(PushSubscription::class)->count(['user' => $user->getId()]));

        $this->client->jsonRequest('POST', '/api/push/subscribe', ['endpoint' => 'https://push.example/x']);
        self::assertResponseStatusCodeSame(400);

        $this->client->jsonRequest('DELETE', '/api/push/unsubscribe', ['endpoint' => $corps['endpoint']]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->em()->getRepository(PushSubscription::class)->count([]));
    }
}
