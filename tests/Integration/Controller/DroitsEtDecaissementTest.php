<?php

namespace App\Tests\Integration\Controller;

use App\Entity\BonSortie;
use App\Entity\Devis;
use App\Entity\MouvementCaisse;
use App\Entity\Service;
use App\Entity\User;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Correctifs de droits :
 *  - catégories et rapport de stock réservés aux rôles concernés ;
 *  - recherche d'article réservée aux utilisateurs connectés ;
 *  - un bon transmis à un chef de service ne concerne que ce chef ;
 *  - un devis n'est décaissé qu'une fois.
 */
class DroitsEtDecaissementTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();

        $impression = (new Service())->setNom('Impression');
        $reliure    = (new Service())->setNom('Reliure');
        $this->em()->persist($impression);
        $this->em()->persist($reliure);
        $this->creerUtilisateur('agent@test.local', [])->setService($impression);
        $this->creerUtilisateur('chef@test.local', [])->setService($impression)->setIsChefService(true);
        $this->creerUtilisateur('autrechef@test.local', [])->setService($reliure)->setIsChefService(true);
        $this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']);
        $this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']);
        $this->creerUtilisateur('dg@test.local', ['ROLE_DG']);
        $this->creerUtilisateur('caisse@test.local', ['ROLE_CAISSIER']);
        // La caisse ne paie que si elle a de quoi
        $this->em()->persist((new MouvementCaisse())->setType(MouvementCaisse::TYPE_ENTREE)->setMontant('10000')
            ->setDevise(MouvementCaisse::DEVISE_USD)->setProvenance('Fonds de caisse')->setDateMouvement(new \DateTime()));
        $this->em()->flush();
    }

    private function utilisateur(string $nom): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']);
    }

    private function connecter(?string $nom): void
    {
        if ($nom !== null) {
            $this->client->loginUser($this->utilisateur($nom));
        }
    }

    public static function pagesProtegees(): array
    {
        return [
            'catégories sans connexion'      => [null, '/category', 'connexion'],
            'catégories pour un agent'       => ['agent', '/category', 403],
            'catégories pour la compta'      => ['compta', '/category', 403],
            'catégories pour le magasin'     => ['stock', '/category', 200],
            'nouvelle catégorie, agent'      => ['agent', '/category/new', 403],
            'rapport sans connexion'         => [null, '/rapport', 'connexion'],
            'rapport pour un agent'          => ['agent', '/rapport', 403],
            'rapport pour la caisse'         => ['caisse', '/rapport', 403],
            'rapport pour le magasin'        => ['stock', '/rapport', 200],
            'rapport pour la compta'         => ['compta', '/rapport', 200],
            'rapport pour la direction'      => ['dg', '/rapport', 200],
            'recherche sans connexion'       => [null, '/api/recherche-article?nom=papier', 'connexion'],
            'recherche pour un agent'        => ['agent', '/api/recherche-article?nom=papier', 200],
        ];
    }

    #[DataProvider('pagesProtegees')]
    public function testAccesAuxPages(?string $qui, string $url, int|string $attendu): void
    {
        $this->connecter($qui);
        $this->client->request('GET', $url);

        if ($attendu === 'connexion') {
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        } else {
            self::assertResponseStatusCodeSame($attendu);
        }
    }

    private function bonPourChef(string $chef, string $departement = 'Impression'): int
    {
        $bon = (new BonSortie())
            ->setNomEmploye('agent-bon-test@test.local')
            ->setDepartement($departement)
            ->setRaison('Sortie de matériel | Délégué à : ' . $chef . '@test.local')
            ->setDateCreation(new \DateTime())
            ->setStatut('ATTENTE_CHEF_SERVICE')
            ->setChefDesigne($this->utilisateur($chef));
        $this->em()->persist($bon);
        $this->em()->flush();

        return $bon->getId();
    }

    public function testUnChefNePeutPasValiderLeBonDunAutreChef(): void
    {
        $id = $this->bonPourChef('chef');

        $this->connecter('autrechef');
        $this->client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('agent-bon-test@test.local', $this->client->getResponse()->getContent());

        $this->client->request('POST', "/dashboard/chef-service/bon/valider/$id");
        $this->client->request('POST', "/dashboard/chef-service/bon/rejeter/$id", ['motif' => 'essai']);
        $this->em()->clear();
        self::assertSame('ATTENTE_CHEF_SERVICE', $this->relire(BonSortie::class, $id)->getStatut());
    }

    public function testLeChefDesigneVoitEtValideSonBon(): void
    {
        $id = $this->bonPourChef('chef');

        $this->connecter('chef');
        $this->client->request('GET', '/dashboard');
        self::assertStringContainsString('agent-bon-test@test.local', $this->client->getResponse()->getContent());

        $this->client->request('POST', "/dashboard/chef-service/bon/valider/$id");
        $this->em()->clear();
        self::assertSame('Validé Chef Service', $this->relire(BonSortie::class, $id)->getStatut());
    }

    public function testBonAncienSansChefDesigneReserveAuServiceEmetteur(): void
    {
        $id = $this->bonPourChef('chef');
        $bon = $this->relire(BonSortie::class, $id)->setChefDesigne(null);
        $this->em()->flush();

        $this->connecter('autrechef');
        $this->client->request('POST', "/dashboard/chef-service/bon/valider/$id");
        $this->em()->clear();
        self::assertSame('ATTENTE_CHEF_SERVICE', $this->relire(BonSortie::class, $id)->getStatut());

        $this->connecter('chef');
        $this->client->request('POST', "/dashboard/chef-service/bon/valider/$id");
        $this->em()->clear();
        self::assertSame('Validé Chef Service', $this->relire(BonSortie::class, $id)->getStatut());
    }

    public static function decaissements(): array
    {
        return [
            'comptabilité' => ['compta', Devis::STATUT_ATTENTE_DECAISSEMENT, '/dashboard/devis/decaisser-compta/%d'],
            'caisse'       => ['caisse', Devis::STATUT_ATTENTE_CAISSE, '/dashboard/devis/decaisser-caisse/%d'],
        ];
    }

    #[DataProvider('decaissements')]
    public function testUnDevisNestDecaisseQuUneFois(string $qui, string $statut, string $url): void
    {
        $devis = (new Devis())->setEntete('Lames du massicot')->setDescription('Lames du massicot')->setMontant(250)
            ->setCreatedBy('agent@test.local')->setUser($this->utilisateur('agent'))
            ->setCreatedAt(new \DateTime())->setStatut($statut);
        $this->em()->persist($devis);
        $this->em()->flush();
        $id = $devis->getId();

        $this->connecter($qui);
        $this->client->request('POST', sprintf($url, $id));
        $this->client->request('POST', sprintf($url, $id));

        $this->em()->clear();
        self::assertSame(Devis::STATUT_DECAISSE, $this->relire(Devis::class, $id)->getStatut());
        self::assertCount(1, $this->em()->getRepository(MouvementCaisse::class)->findBy(['devis' => $id]));
    }
}
