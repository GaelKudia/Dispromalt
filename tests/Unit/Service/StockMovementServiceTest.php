<?php

namespace App\Tests\Unit\Service;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\Inventaire;
use App\Entity\MouvementStock;
use App\Exception\StockException;
use App\Service\StockEtatService;
use App\Service\StockMovementService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Règles métier du journal de stock (StockMovementService), sans base de données :
 * l'EntityManager est simulé et hors transaction, les entités sont de vrais objets.
 */
class StockMovementServiceTest extends TestCase
{
    /** @var object[] entités passées à persist() */
    private array $persistes = [];
    private ?Inventaire $inventaireEnCours = null;
    private ?\DateTimeInterface $dateOuverture = null;

    protected function setUp(): void
    {
        $this->persistes = [];
        $this->inventaireEnCours = null;
        $this->dateOuverture = null;
    }

    private function service(): StockMovementService
    {
        $connexion = $this->createStub(Connection::class);
        $connexion->method('isTransactionActive')->willReturn(false);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connexion);
        $em->method('persist')->willReturnCallback(function (object $entite): void {
            $this->persistes[] = $entite;
        });

        $etat = $this->createStub(StockEtatService::class);
        $etat->method('inventaireEnCours')->willReturnCallback(fn () => $this->inventaireEnCours);
        $etat->method('dateOuverture')->willReturnCallback(fn () => $this->dateOuverture);

        return new StockMovementService($em, $etat);
    }

    private function article(string $nom, ?int ...$quantitesVariantes): Article
    {
        $article = (new Article())->setNom($nom);
        $total = 0;
        foreach ($quantitesVariantes as $i => $quantite) {
            $variante = (new ArticleAttribut())->setCouleur('Couleur ' . ($i + 1))->setQuantite($quantite);
            $article->addAttribut($variante);
            $total += (int) $quantite;
        }
        $article->setQuantite($total);

        return $article;
    }

    private function variante(Article $article, int $index): ArticleAttribut
    {
        return $article->getAttributs()->get($index);
    }

    /** @return MouvementStock[] */
    private function mouvements(): array
    {
        return array_values(array_filter($this->persistes, fn ($e) => $e instanceof MouvementStock));
    }

    // ------------------------------------------------------------------
    // Entrées, sorties, ajustements
    // ------------------------------------------------------------------

    public function testUneEntreeAugmenteLaVarianteEtJournaliseAvantApres(): void
    {
        $article = $this->article('Papier', 10, 3);

        $mvt = $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 5
        );

        self::assertSame(15, $this->variante($article, 0)->getQuantite());
        self::assertSame(18, $article->getQuantite(), 'Le total article = somme des variantes');
        self::assertSame(10, $mvt->getQuantiteAvant());
        self::assertSame(15, $mvt->getQuantiteApres());
        self::assertSame(5, $mvt->getQuantite());
        self::assertSame($this->variante($article, 0), $mvt->getAttribut(), 'Le mouvement porte sa variante');
        self::assertCount(1, $this->mouvements());
    }

    public function testUneSortieDiminueLaVariante(): void
    {
        $article = $this->article('Papier', 10, 3);

        $mvt = $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 4
        );

        self::assertSame(6, $this->variante($article, 0)->getQuantite());
        self::assertSame(9, $article->getQuantite());
        self::assertSame(10, $mvt->getQuantiteAvant());
        self::assertSame(6, $mvt->getQuantiteApres());
    }

    public function testUneSortieSuperieureAuStockEstRefuseeSansRienModifier(): void
    {
        $article = $this->article('Papier', 10, 3);

        try {
            $this->service()->record(
                $article, $this->variante($article, 0),
                MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 11
            );
            self::fail('Une sortie supérieure au stock doit être refusée');
        } catch (StockException $e) {
            self::assertStringContainsString('Stock insuffisant', $e->getMessage());
        }

        self::assertSame(10, $this->variante($article, 0)->getQuantite(), 'Pas de remise à 0 silencieuse');
        self::assertSame([], $this->mouvements(), 'Aucun mouvement journalisé');
    }

    public function testUnAjustementFixeLaQuantiteEtJournaliseLEcart(): void
    {
        $article = $this->article('Encre', 10);

        $mvt = $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_AJUSTEMENT, MouvementStock::MOTIF_CORRECTION, 7
        );

        self::assertSame(7, $this->variante($article, 0)->getQuantite());
        self::assertSame(3, $mvt->getQuantite(), 'La quantité du mouvement est l\'écart');
        self::assertSame(10, $mvt->getQuantiteAvant());
        self::assertSame(7, $mvt->getQuantiteApres());
    }

    public function testUnAjustementAZeroEstAutorise(): void
    {
        $article = $this->article('Encre', 4);

        $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_AJUSTEMENT, MouvementStock::MOTIF_CORRECTION, 0
        );

        self::assertSame(0, $this->variante($article, 0)->getQuantite());
    }

    /** @return iterable<string, array{string, int}> */
    public static function quantitesInvalides(): iterable
    {
        yield 'entrée nulle'      => [MouvementStock::TYPE_ENTREE, 0];
        yield 'entrée négative'   => [MouvementStock::TYPE_ENTREE, -2];
        yield 'sortie nulle'      => [MouvementStock::TYPE_SORTIE, 0];
        yield 'ajustement négatif' => [MouvementStock::TYPE_AJUSTEMENT, -1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quantitesInvalides')]
    public function testUneQuantiteInvalideEstRefusee(string $type, int $quantite): void
    {
        $article = $this->article('Encre', 10);

        $this->expectException(StockException::class);
        $this->service()->record($article, $this->variante($article, 0), $type, MouvementStock::MOTIF_CORRECTION, $quantite);
    }

    public function testUnTypeDeMouvementInconnuEstRefuse(): void
    {
        $article = $this->article('Encre', 10);

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->record($article, $this->variante($article, 0), 'VOL', MouvementStock::MOTIF_CORRECTION, 1);
    }

    // ------------------------------------------------------------------
    // Résolution de la variante
    // ------------------------------------------------------------------

    public function testSansVarianteUnArticleAPlusieursVariantesEstRefuse(): void
    {
        $article = $this->article('Papier', 10, 3);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('plusieurs variantes');
        $this->service()->record($article, null, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 1);
    }

    public function testSansVarianteLaVarianteUniqueEstUtilisee(): void
    {
        $article = $this->article('Toner', 8);

        $mvt = $this->service()->record($article, null, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 2);

        self::assertSame($this->variante($article, 0), $mvt->getAttribut());
        self::assertSame(6, $this->variante($article, 0)->getQuantite());
    }

    public function testUnArticleSansVarianteRecoitUneVarianteStandardQuiReprendSonStock(): void
    {
        $article = (new Article())->setNom('Colle')->setQuantite(12);

        $mvt = $this->service()->record($article, null, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 5);

        self::assertCount(1, $article->getAttributs());
        $standard = $this->variante($article, 0);
        self::assertSame('Couleur: Standard', $standard->getValeur());
        self::assertSame(7, $standard->getQuantite());
        self::assertSame(7, $article->getQuantite());

        $mouvements = $this->mouvements();
        self::assertCount(2, $mouvements, 'Écriture d\'ouverture puis sortie');
        self::assertSame(MouvementStock::MOTIF_SAISIE_INITIALE, $mouvements[0]->getMotif());
        self::assertSame(12, $mouvements[0]->getQuantite());
        self::assertSame($mvt, $mouvements[1]);
    }

    public function testUneVarianteDUnAutreArticleEstRefusee(): void
    {
        $papier = $this->article('Papier', 10);
        $encre  = $this->article('Encre', 5);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('n\'appartient pas');
        $this->service()->record($papier, $this->variante($encre, 0), MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 1);
    }

    // ------------------------------------------------------------------
    // Blocages : inventaire en cours, date avant l'ouverture
    // ------------------------------------------------------------------

    public function testAucunMouvementPendantUnInventaireEnCours(): void
    {
        $inventaire = $this->createStub(Inventaire::class);
        $inventaire->method('getNumero')->willReturn('INV-2026-001');
        $inventaire->method('getDateInventaire')->willReturn(new \DateTimeImmutable('2026-12-01'));
        $this->inventaireEnCours = $inventaire;

        $article = $this->article('Papier', 10);

        try {
            $this->service()->record($article, $this->variante($article, 0), MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 5);
            self::fail('Le stock doit être gelé pendant un inventaire');
        } catch (StockException $e) {
            self::assertStringContainsString('INV-2026-001', $e->getMessage());
        }

        self::assertSame(10, $this->variante($article, 0)->getQuantite());
        self::assertSame([], $this->mouvements());
    }

    public function testUnMouvementDateAvantLOuvertureDuStockEstRefuse(): void
    {
        $this->dateOuverture = new \DateTimeImmutable('2026-12-01 08:00');
        $article = $this->article('Papier', 10);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('avant l\'ouverture');
        $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 5,
            null, null, null, new \DateTimeImmutable('2026-11-30')
        );
    }

    public function testUnMouvementDateApresLOuvertureEstAccepte(): void
    {
        $this->dateOuverture = new \DateTimeImmutable('2026-12-01 08:00');
        $article = $this->article('Papier', 10);

        $mvt = $this->service()->record(
            $article, $this->variante($article, 0),
            MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 5,
            null, null, null, new \DateTimeImmutable('2026-12-02')
        );

        self::assertSame('2026-12-02', $mvt->getDateMouvement()->format('Y-m-d'));
    }

    // ------------------------------------------------------------------
    // Quantités disponibles
    // ------------------------------------------------------------------

    public function testUneDemandeSansVarianteNEstPossibleQuePourUnArticleSansAttribut(): void
    {
        $service = $this->service();

        // Enregistré sans attribut : aucune variante, ou la seule variante « Standard » automatique
        self::assertFalse($service->exigeVariante((new Article())->setNom('Colle')->setQuantite(1)));
        $standard = (new Article())->setNom('Agrafes')->setQuantite(4);
        $standard->addAttribut((new ArticleAttribut())->setCouleur('Standard')->setQuantite(4));
        self::assertFalse($service->exigeVariante($standard));

        // Enregistré avec des attributs : la variante est obligatoire, même s'il n'y en a qu'une
        self::assertTrue($service->exigeVariante($this->article('Toner', 8)));
        $dimension = (new Article())->setNom('Bâche')->setQuantite(2);
        $dimension->addAttribut((new ArticleAttribut())->setDimension('3x4')->setQuantite(2));
        self::assertTrue($service->exigeVariante($dimension));
        self::assertTrue($service->exigeVariante($this->article('Papier', 10, 3)));
    }

    public function testLaVarianteStandardEstReconnue(): void
    {
        self::assertTrue((new ArticleAttribut())->estStandard());
        self::assertTrue((new ArticleAttribut())->setCouleur('Standard')->estStandard());
        self::assertTrue((new ArticleAttribut())->setCouleur('  ')->estStandard());
        self::assertFalse((new ArticleAttribut())->setCouleur('Bleu')->estStandard());
        self::assertFalse((new ArticleAttribut())->setCouleur('Standard')->setGrammage('80g')->estStandard());
    }

    public function testLaQuantiteArticleEstLaSommeDesVariantes(): void
    {
        self::assertSame(13, $this->service()->quantiteArticle($this->article('Papier', 10, 3)));
    }

    public function testLaQuantiteArticleRetombeSurLAncienStockArticle(): void
    {
        // Ancien stock tenu sur l'article : une seule variante jamais renseignée (NULL)
        $article = $this->article('Papier', null);
        $article->setQuantite(25);

        self::assertSame(25, $this->service()->quantiteArticle($article));
    }

    public function testLaQuantiteDisponibleDUneVarianteEstSaPropreQuantite(): void
    {
        $article = $this->article('Papier', 10, 3);
        $service = $this->service();

        self::assertSame(3, $service->quantiteDisponible($article, $this->variante($article, 1)));
        self::assertSame(13, $service->quantiteDisponible($article, null));
    }
}
