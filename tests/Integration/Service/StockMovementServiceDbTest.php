<?php

namespace App\Tests\Integration\Service;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\MouvementStock;
use App\Exception\StockException;
use App\Service\StockMovementService;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Journal de stock sur une vraie base MariaDB : transactions, verrous, rollback, soldes.
 */
class StockMovementServiceDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function stock(): StockMovementService
    {
        return static::getContainer()->get(StockMovementService::class);
    }

    private function nbMouvements(): int
    {
        return $this->em()->getRepository(MouvementStock::class)->count([]);
    }

    public function testUneSortieDansUneTransactionEstEnregistreeEnBase(): void
    {
        $article = $this->creerArticle('Papier A4', ['Blanc' => 10, 'Bleu' => 3]);
        $blanc   = $article->getAttributs()->first();

        $em = $this->em();
        $em->beginTransaction();
        $this->stock()->record($article, $blanc, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 4, null, 'Demande #1');
        $em->flush();
        $em->commit();

        $blanc   = $this->relire(ArticleAttribut::class, $blanc->getId());
        $article = $this->em()->find(Article::class, $article->getId());
        self::assertSame(6, $blanc->getQuantite());
        self::assertSame(9, $article->getQuantite());

        $mouvements = $this->em()->getRepository(MouvementStock::class)->findAll();
        self::assertCount(1, $mouvements);
        self::assertSame(10, $mouvements[0]->getQuantiteAvant());
        self::assertSame(6, $mouvements[0]->getQuantiteApres());
        self::assertSame('Demande #1', $mouvements[0]->getReference());
        self::assertSame($blanc->getId(), $mouvements[0]->getAttribut()->getId());
    }

    public function testUneSortieRefuseeNeLaisseAucuneTraceApresRollback(): void
    {
        $article = $this->creerArticle('Papier A4', ['Blanc' => 10]);
        $blanc   = $article->getAttributs()->first();

        $em = $this->em();
        $em->beginTransaction();
        try {
            $this->stock()->record($article, $blanc, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 11);
            $em->flush();
            $em->commit();
            self::fail('La sortie supérieure au stock doit être refusée');
        } catch (StockException) {
            $em->rollback();
        }

        self::assertSame(10, $this->relire(ArticleAttribut::class, $blanc->getId())->getQuantite());
        self::assertSame(0, $this->nbMouvements());
    }

    public function testLeTotalArticleTientCompteDUneVarianteModifieeParUneAutreRequete(): void
    {
        $article = $this->creerArticle('Papier A4', ['Blanc' => 10, 'Bleu' => 3]);
        [$blanc, $bleu] = $article->getAttributs()->toArray();

        // Une autre requête a modifié la variante Bleu après le chargement de l'article
        $this->em()->getConnection()->executeStatement(
            'UPDATE article_attribut SET quantite = 50 WHERE id = ?',
            [$bleu->getId()]
        );

        $em = $this->em();
        $em->beginTransaction();
        $this->stock()->record($article, $blanc, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 1);
        $em->flush();
        $em->commit();

        $article = $this->relire(Article::class, $article->getId());
        self::assertSame(59, $article->getQuantite(), 'Total = 9 (Blanc) + 50 (Bleu relu en base), pas l\'ancien 3');
    }

    public function testLeSoldeDuJournalCorrespondAuStockPhysique(): void
    {
        $article = $this->creerArticle('Encre', ['Noir' => 7, 'Cyan' => 2]);
        [$noir, $cyan] = $article->getAttributs()->toArray();
        $stock = $this->stock();

        $stock->ouvrir($noir, new \DateTime('-1 hour'), null, 'Reprise', null);
        $stock->ouvrir($cyan, new \DateTime('-1 hour'), null, 'Reprise', null);
        $stock->record($article, $noir, MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 5);
        $stock->record($article, $noir, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 3);
        $stock->record($article, $cyan, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 2);
        $this->em()->flush();

        $noir = $this->relire(ArticleAttribut::class, $noir->getId());
        $cyan = $this->em()->find(ArticleAttribut::class, $cyan->getId());
        self::assertSame(9, $noir->getQuantite());
        self::assertSame(0, $cyan->getQuantite());

        $soldes = $this->stock()->soldesJournal([$noir, $cyan]);
        self::assertSame(9, $soldes[$noir->getId()], 'Journal = 7 + 5 − 3');
        self::assertSame(0, $soldes[$cyan->getId()], 'Journal = 2 − 2');
    }

    public function testUnArticleSansVarianteRecoitSaVarianteStandardEnBase(): void
    {
        $article = $this->creerArticle('Colle', [], 12);

        $this->stock()->record($article, null, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 5);
        $this->em()->flush();

        $article = $this->relire(Article::class, $article->getId());
        self::assertCount(1, $article->getAttributs());
        $standard = $article->getAttributs()->first();
        self::assertTrue($standard->estStandard());
        self::assertSame(7, $standard->getQuantite());
        self::assertSame(2, $this->nbMouvements(), 'Ouverture (12) puis sortie (5)');
        self::assertSame(7, $this->stock()->soldeJournal($standard));
    }
}
