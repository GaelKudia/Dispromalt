<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Demande;
use App\Entity\Devis;
use App\Entity\Inventaire;
use App\Entity\LigneInventaire;
use App\Entity\MouvementCaisse;
use App\Entity\MouvementStock;
use App\Entity\User;
use App\Repository\MouvementCaisseRepository;
use App\Service\StockEtatService;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Les fichiers PDF et Excel : qui y a droit, et ce qu'ils contiennent. */
class ExportsTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        foreach (['agent' => [], 'stock' => ['ROLE_STOCK'], 'compta' => ['ROLE_COMPTA'], 'dg' => ['ROLE_DG'], 'caisse' => ['ROLE_CAISSIER']] as $nom => $roles) {
            $this->creerUtilisateur($nom . '@test.local', $roles);
        }
    }

    private function utilisateur(string $nom): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']);
    }

    private function demander(string $nom, string $url): int
    {
        $this->client->loginUser($this->utilisateur($nom));
        $this->client->request('GET', $url);

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<int, array<int, mixed>> valeurs brutes de la première feuille */
    private function classeur(string $nom, string $url): array
    {
        self::assertSame(200, $this->demander($nom, $url));
        $fichier = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($fichier, $this->client->getInternalResponse()->getContent());
        $lignes = IOFactory::load($fichier)->getSheet(0)->toArray(null, true, false, false);
        unlink($fichier);

        return $lignes;
    }

    private function creerDevis(float $montant, string $statut, string $date): void
    {
        $devis = (new Devis())->setEntete('Devis')->setDescription('Devis')->setMontant($montant)->setCreatedBy('agent@test.local')
            ->setUser($this->utilisateur('agent'))->setCreatedAt(new \DateTime($date))->setStatut($statut);
        if ($statut === Devis::STATUT_DECAISSE) {
            $devis->setDateDecaissement(new \DateTime($date));
        }
        $this->em()->persist($devis);
        $this->em()->flush();
    }

    public static function droits(): iterable
    {
        yield 'stock, demandes' => ['stock', '', 200];
        yield 'direction, demandes' => ['dg', '', 200];
        yield 'comptabilité, demandes' => ['compta', '', 200];
        yield 'direction, décaissements' => ['dg', '?type=decaissements', 200];
        yield 'comptabilité, devis' => ['compta', '?type=devis', 200];
        yield 'stock, devis' => ['stock', '?type=devis', 403];
        yield 'stock, décaissements' => ['stock', '?type=decaissements', 403];
        yield 'agent' => ['agent', '', 403];
        yield 'caisse' => ['caisse', '', 403];
        yield 'type inconnu' => ['compta', '?type=autre', 404];
    }

    #[DataProvider('droits')]
    public function testDroitsDesRapports(string $nom, string $parametres, int $code): void
    {
        self::assertSame($code, $this->demander($nom, '/rapport/pdf' . $parametres));
        if ($code === 200) {
            self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
        }
        self::assertSame($code, $this->demander($nom, '/rapport/excel' . $parametres));
    }

    public function testLesBoutonsVisiblesFonctionnent(): void
    {
        foreach (['stock' => 2, 'dg' => 1, 'compta' => 3] as $nom => $nombre) {
            self::assertSame(200, $this->demander($nom, '/dashboard'));
            $liens = array_unique($this->client->getCrawler()->filter('a[href^="/rapport/pdf"], a[href^="/rapport/excel"]')->extract(['href']));
            self::assertCount($nombre, $liens, $nom);
            foreach ($liens as $lien) {
                self::assertSame(200, $this->demander($nom, $lien), $nom . ' ' . $lien);
            }
            self::assertSame($nom === 'compta', in_array('/rapport/excel?type=decaissements&periode=toutes', $liens, true));
        }
    }

    public function testDevisEtDecaissementsEnExcel(): void
    {
        $this->creerDevis(1234.5, Devis::STATUT_ATTENTE_CHEF, 'today');
        $this->creerDevis(50, Devis::STATUT_DECAISSE, '2020-03-04 10:30');

        $lignes = $this->classeur('compta', '/rapport/excel?type=devis');
        $devis  = array_values(array_filter($lignes, fn ($l) => str_starts_with((string) $l[0], '#')));
        self::assertCount(1, $devis, 'sans date : le mois en cours seulement');
        self::assertSame(1234.5, $devis[0][3], 'un montant est un nombre, pas un texte');
        self::assertSame('Chez le chef de service', $devis[0][5]);

        $lignes = $this->classeur('compta', '/rapport/excel?type=decaissements&periode=toutes');
        $devis  = array_values(array_filter($lignes, fn ($l) => str_starts_with((string) $l[0], '#')));
        self::assertCount(1, $devis);
        self::assertEquals(50, $devis[0][3]);
    }

    public function testDemandesAvecDateEtDestination(): void
    {
        $demande = (new Demande())->setDepartement('numérique')->setMateriel('gilet')->setQuantite(3)->setStatut('En attente')
            ->setDestination('Lemba');
        $demande->setCreatedAt(new \DateTimeImmutable('today 09:00'));
        $this->em()->persist($demande);
        $this->em()->flush();

        $lignes = array_values(array_filter($this->classeur('stock', '/rapport/excel'), fn ($l) => str_starts_with((string) $l[0], '#DEM')));
        self::assertCount(1, $lignes);
        self::assertGreaterThan(40000, $lignes[0][1], 'une vraie date Excel');
        self::assertSame('Lemba', $lignes[0][6]);
    }

    public function testInventaireEcartDesSeulesLignesComptees(): void
    {
        $article    = $this->creerArticle('Encre', ['Noir' => 10, 'Cyan' => 100]);
        $inventaire = (new Inventaire())->setNumero('INV-T')->setType(Inventaire::TYPE_OUVERTURE)->setStatut(Inventaire::STATUT_ANNULE);
        foreach ([8, null] as $i => $compte) {
            $variante = $article->getAttributs()->get($i);
            $inventaire->addLigne((new LigneInventaire())->setPosition($i + 1)->setAttribut($variante)->setDesignation('Encre')
                ->setVariante($variante->getCouleur())->setQuantiteSysteme($variante->getQuantite())->setQuantiteComptee($compte));
        }
        $this->em()->persist($inventaire);
        $this->em()->flush();
        self::assertSame(-2, $inventaire->getEcartTotal());

        $texte = json_encode($this->classeur('compta', '/dashboard/inventaire/' . $inventaire->getId() . '/excel'), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('INVENTAIRE ANNULÉ', $texte);
        self::assertStringNotContainsString('PROJET', $texte);
        foreach (['proces-verbal', 'feuille-comptage'] as $document) {
            self::assertSame(200, $this->demander('compta', '/dashboard/inventaire/' . $inventaire->getId() . '/' . $document));
        }
    }

    public function testFicheDeStockEgaleAuJournal(): void
    {
        $article = $this->creerArticle('Yellow', ['Standard' => 5]);
        foreach ([[$article->getAttributs()->first(), MouvementStock::TYPE_ENTREE, 5], [null, MouvementStock::TYPE_SORTIE, 3]] as [$variante, $type, $quantite]) {
            $this->em()->persist((new MouvementStock())->setArticle($article)->setAttribut($variante)->setType($type)
                ->setMotif($type === MouvementStock::TYPE_ENTREE ? 'SAISIE_INITIALE' : 'DEMANDE')->setQuantite($quantite)
                ->setQuantiteAvant(0)->setQuantiteApres(0)->setDateMouvement(new \DateTime('today 08:00')));
        }
        $this->em()->flush();

        $etat  = static::getContainer()->get(StockEtatService::class);
        $fiche = $etat->ficheStock($article->getAttributs()->toArray(), new \DateTime('yesterday'), new \DateTime('tomorrow'), true);
        self::assertCount(2, $fiche);
        self::assertSame(3, array_sum(array_column($fiche, 'sorties')));
        self::assertNull($fiche[1]['attribut']);

        foreach (['/dashboard', '/dashboard/stock/mouvements?onglet=fiche', '/dashboard/stock/mouvements/export/pdf', '/dashboard/stock/mouvements/export/excel'] as $url) {
            self::assertSame(200, $this->demander('compta', $url), $url);
        }
    }

    public function testSoldesDuRapportDeCaisse(): void
    {
        foreach ([['2026-01-10', MouvementCaisse::TYPE_ENTREE, '100'], ['2026-02-01', MouvementCaisse::TYPE_SORTIE, '30'], ['2026-02-28', MouvementCaisse::TYPE_ENTREE, '5'], ['2026-03-01', MouvementCaisse::TYPE_ENTREE, '900']] as [$date, $type, $montant]) {
            $this->em()->persist((new MouvementCaisse())->setType($type)->setMontant($montant)->setDevise(MouvementCaisse::DEVISE_USD)
                ->setProvenance('Essai')->setEffectuePar($this->utilisateur('caisse'))->setDateMouvement(new \DateTime($date)));
        }
        $this->em()->flush();

        $depot = static::getContainer()->get(MouvementCaisseRepository::class);
        $debut = new \DateTime('2026-02-01');
        self::assertSame(['entrees' => 100.0, 'sorties' => 0.0], $depot->getTotaux('USD', null, null, $debut));
        self::assertSame(['entrees' => 5.0, 'sorties' => 30.0], $depot->getTotaux('USD', $debut, new \DateTime('2026-02-28')));

        foreach (['', '?date_debut=2026-02-01&date_fin=2026-02-28', '?date_debut=nimporte'] as $parametres) {
            self::assertSame(200, $this->demander('caisse', '/caisse/rapport-imprimer' . $parametres));
            self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
        }
    }
}
