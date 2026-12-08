<?php

namespace App\Tests\Integration\Service;

use App\Entity\ArticleAttribut;
use App\Entity\Inventaire;
use App\Entity\MouvementStock;
use App\Exception\StockException;
use App\Service\InventaireService;
use App\Service\StockEtatService;
use App\Service\StockMovementService;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Procédure d'inventaire complète sur une vraie base : création, gel du stock,
 * comptage, validation (ouverture / périodique) et annulation.
 */
class InventaireServiceDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function inventaires(): InventaireService
    {
        return static::getContainer()->get(InventaireService::class);
    }

    private function stock(): StockMovementService
    {
        return static::getContainer()->get(StockMovementService::class);
    }

    /** @return MouvementStock[] */
    private function mouvements(): array
    {
        return $this->em()->getRepository(MouvementStock::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * Saisit les quantités comptées, ligne par ligne dans l'ordre de l'inventaire.
     *
     * @param array<int, int|string> $quantites
     */
    private function compter(Inventaire $inv, array $quantites): void
    {
        $saisie = [];
        foreach (array_values($inv->getLignes()->toArray()) as $i => $ligne) {
            if (array_key_exists($i, $quantites)) {
                $saisie[$ligne->getId()] = (string) $quantites[$i];
            }
        }
        $this->inventaires()->compter($inv, $saisie, [], null);
    }

    private function ouvrirLeStock(): Inventaire
    {
        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);
        $this->compter($inv, array_map(fn ($l) => $l->getQuantiteSysteme(), $inv->getLignes()->toArray()));
        $this->inventaires()->valider($inv, null);

        return $inv;
    }

    public function testLInventaireDOuvertureFixeLeStockInitial(): void
    {
        $article = $this->creerArticle('Encre', ['Noir' => 7, 'Cyan' => 2]);
        [$noir, $cyan] = $article->getAttributs()->toArray();

        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);
        self::assertCount(2, $inv->getLignes(), 'Une ligne par variante');
        self::assertTrue($inv->isBrouillon());

        $this->compter($inv, [6, 2]); // 1 Noir manquant
        $this->inventaires()->valider($inv, null);

        $inv = $this->relire(Inventaire::class, $inv->getId());
        self::assertSame(Inventaire::STATUT_VALIDE, $inv->getStatut());
        self::assertSame(6, $this->em()->find(ArticleAttribut::class, $noir->getId())->getQuantite());
        self::assertSame(2, $this->em()->find(ArticleAttribut::class, $cyan->getId())->getQuantite());

        $mouvements = $this->mouvements();
        self::assertCount(2, $mouvements, 'Une écriture d\'ouverture par variante');
        foreach ($mouvements as $mvt) {
            self::assertSame(MouvementStock::TYPE_OUVERTURE, $mvt->getType());
            self::assertSame(MouvementStock::MOTIF_INVENTAIRE, $mvt->getMotif());
        }

        $etat = static::getContainer()->get(StockEtatService::class);
        self::assertNotNull($etat->dateOuverture());
        $variantes = [$this->em()->find(ArticleAttribut::class, $noir->getId()), $this->em()->find(ArticleAttribut::class, $cyan->getId())];
        self::assertSame([$noir->getId() => 6, $cyan->getId() => 2], $this->stock()->soldesJournal($variantes));
    }

    public function testLeStockEstGelePendantLeComptageEtLibereApres(): void
    {
        $article = $this->creerArticle('Encre', ['Noir' => 7]);
        $noir = $article->getAttributs()->first();

        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);

        try {
            $this->stock()->record($article, $noir, MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 3);
            self::fail('Le stock doit être gelé pendant l\'inventaire');
        } catch (StockException $e) {
            self::assertStringContainsString($inv->getNumero(), $e->getMessage());
        }

        $this->compter($inv, [7]);
        $this->inventaires()->valider($inv, null);

        $this->stock()->record($article, $noir, MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_REAPPRO, 3);
        $this->em()->flush();
        self::assertSame(10, $this->relire(ArticleAttribut::class, $noir->getId())->getQuantite());
    }

    public function testLaValidationEstRefuseeSiDesLignesNeSontPasComptees(): void
    {
        $this->creerArticle('Encre', ['Noir' => 7, 'Cyan' => 2]);
        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);
        $this->compter($inv, [7]); // Cyan non compté

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('1 ligne(s) non comptée(s)');
        $this->inventaires()->valider($inv, null);
    }

    public function testUnInventairePeriodiqueExigeDAbordLOuverture(): void
    {
        $this->creerArticle('Encre', ['Noir' => 7]);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('inventaire d\'ouverture');
        $this->inventaires()->creer(Inventaire::TYPE_PERIODIQUE, new \DateTime('today'), true, null, null);
    }

    public function testDeuxInventairesNePeuventPasEtreEnCoursEnMemeTemps(): void
    {
        $this->creerArticle('Encre', ['Noir' => 7]);
        $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('déjà en cours');
        $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);
    }

    public function testUnInventairePeriodiqueNeJournaliseQueLesEcarts(): void
    {
        $article = $this->creerArticle('Encre', ['Noir' => 7, 'Cyan' => 2]);
        [$noir, $cyan] = $article->getAttributs()->toArray();
        $this->ouvrirLeStock();
        $nbOuverture = count($this->mouvements());

        $inv = $this->inventaires()->creer(Inventaire::TYPE_PERIODIQUE, new \DateTime('today'), true, null, null);
        $this->compter($inv, [5, 2]); // Noir : écart −2 ; Cyan : pas d'écart
        $this->inventaires()->valider($inv, null);

        $nouveaux = array_slice($this->mouvements(), $nbOuverture);
        self::assertCount(1, $nouveaux, 'Seul l\'écart est journalisé');
        self::assertSame(MouvementStock::TYPE_AJUSTEMENT, $nouveaux[0]->getType());
        self::assertSame($noir->getId(), $nouveaux[0]->getAttribut()->getId());
        self::assertSame(2, $nouveaux[0]->getQuantite());

        self::assertSame(5, $this->relire(ArticleAttribut::class, $noir->getId())->getQuantite());
        self::assertSame(2, $this->em()->find(ArticleAttribut::class, $cyan->getId())->getQuantite());
    }

    public function testUnInventaireAnnuleLibereLeStockSansRienJournaliser(): void
    {
        $article = $this->creerArticle('Encre', ['Noir' => 7]);
        $noir = $article->getAttributs()->first();

        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);
        $this->compter($inv, [3]);
        $this->inventaires()->annuler($inv, null, 'Erreur de date');

        self::assertSame(Inventaire::STATUT_ANNULE, $this->relire(Inventaire::class, $inv->getId())->getStatut());
        self::assertSame([], $this->mouvements());
        self::assertSame(7, $this->em()->find(ArticleAttribut::class, $noir->getId())->getQuantite(), 'Le comptage annulé ne change pas le stock');

        $article = $this->em()->find(\App\Entity\Article::class, $article->getId());
        $noir    = $this->em()->find(ArticleAttribut::class, $noir->getId());
        $this->stock()->record($article, $noir, MouvementStock::TYPE_SORTIE, MouvementStock::MOTIF_DEMANDE, 1);
        $this->em()->flush();
        self::assertSame(6, $this->relire(ArticleAttribut::class, $noir->getId())->getQuantite(), 'Le stock est libéré');
    }

    public function testUneQuantiteCompteeInvalideEstRefusee(): void
    {
        $this->creerArticle('Encre', ['Noir' => 7]);
        $inv = $this->inventaires()->creer(Inventaire::TYPE_OUVERTURE, new \DateTime('today'), true, null, null);

        $this->expectException(StockException::class);
        $this->expectExceptionMessage('Quantité invalide');
        $this->compter($inv, ['-3']);
    }
}
