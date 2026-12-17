<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\Demande;
use App\Entity\MouvementStock;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Parcours HTTP d'une demande : validation par la comptabilité puis livraison par le stock.
 */
class DemandeWorkflowTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
    }

    private function creerDemande(Article $article, ?ArticleAttribut $variante, int $quantite, string $statut): Demande
    {
        $demande = (new Demande())
            ->setDepartement('Direction')
            ->setMateriel($variante ? $article->getNom() . ' (' . $variante->getValeur() . ')' : $article->getNom())
            ->setQuantite($quantite)
            ->setStatut($statut)
            ->setCreatedAt(new \DateTime())
            ->setArticle($article)
            ->setAttribut($variante);
        $this->em()->persist($demande);
        $this->em()->flush();

        return $demande;
    }

    private function statut(Demande $demande): string
    {
        return $this->relire(Demande::class, $demande->getId())->getStatut();
    }

    // ------------------------------------------------------------------
    // Validation compta : règle « sans variante seulement si l'article n'a pas d'attribut »
    // ------------------------------------------------------------------

    public function testLaComptaRefuseUneDemandeSansVariantePourUnArticleAvecAttribut(): void
    {
        $toner   = $this->creerArticle('Toner', ['Noir' => 10]);
        $demande = $this->creerDemande($toner, null, 1, 'Validé Chef');
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));

        $this->client->request('POST', '/dashboard/compta/valider/' . $demande->getId());

        self::assertResponseRedirects();
        self::assertSame('Validé Chef', $this->statut($demande), 'La demande n\'est pas validée');
    }

    public function testLaComptaValideUneDemandeSansVariantePourUnArticleSansAttribut(): void
    {
        $colle = $this->creerArticle('Colle', ['Standard' => 5]);
        $demande = $this->creerDemande($colle, null, 2, 'Validé Chef');
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));

        $this->client->request('POST', '/dashboard/compta/valider/' . $demande->getId());

        self::assertResponseRedirects();
        self::assertSame('Validé Compta', $this->statut($demande));
    }

    public function testLaComptaRefuseUneDemandeSuperieureAuStockDeLaVariante(): void
    {
        $toner = $this->creerArticle('Toner', ['Noir' => 10, 'Cyan' => 1]);
        $cyan  = $toner->getAttributs()->get(1);
        $demande = $this->creerDemande($toner, $cyan, 3, 'Validé Chef');
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));

        $this->client->request('POST', '/dashboard/compta/valider/' . $demande->getId());

        self::assertSame('Validé Chef', $this->statut($demande), 'Le stock de la variante (1) ne suffit pas, même si le total (11) suffit');
    }

    public function testUnUtilisateurSansRoleComptaNePeutPasValider(): void
    {
        $toner   = $this->creerArticle('Toner', ['Noir' => 10]);
        $demande = $this->creerDemande($toner, $toner->getAttributs()->first(), 1, 'En attente');
        $this->client->loginUser($this->creerUtilisateur('membre@test.local', ['ROLE_USER']));

        $this->client->request('POST', '/dashboard/compta/valider/' . $demande->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertSame('En attente', $this->statut($demande));
    }

    // ------------------------------------------------------------------
    // Livraison par le stock
    // ------------------------------------------------------------------

    public function testLaLivraisonSortLeStockEtJournaliseLeMouvement(): void
    {
        $toner = $this->creerArticle('Toner', ['Noir' => 10, 'Cyan' => 4]);
        $noir  = $toner->getAttributs()->first();
        $demande = $this->creerDemande($toner, $noir, 3, 'Validé Compta');
        $this->client->loginUser($this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']));

        $this->client->request('POST', '/dashboard/livrer/' . $demande->getId());

        self::assertResponseRedirects();
        self::assertSame('Livré par le Stock', $this->statut($demande));
        self::assertSame(7, $this->em()->find(ArticleAttribut::class, $noir->getId())->getQuantite());
        self::assertSame(11, $this->em()->find(Article::class, $toner->getId())->getQuantite());

        $mouvements = $this->em()->getRepository(MouvementStock::class)->findAll();
        self::assertCount(1, $mouvements);
        self::assertSame(MouvementStock::TYPE_SORTIE, $mouvements[0]->getType());
        self::assertSame(3, $mouvements[0]->getQuantite());
        self::assertSame('Demande #' . $demande->getId(), $mouvements[0]->getReference());
    }

    public function testUneDemandeNePeutPasEtreLivreeDeuxFois(): void
    {
        $toner = $this->creerArticle('Toner', ['Noir' => 10]);
        $noir  = $toner->getAttributs()->first();
        $demande = $this->creerDemande($toner, $noir, 3, 'Validé Compta');
        $this->client->loginUser($this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']));

        $this->client->request('POST', '/dashboard/livrer/' . $demande->getId());
        $this->client->request('POST', '/dashboard/livrer/' . $demande->getId());

        self::assertSame(7, $this->relire(ArticleAttribut::class, $noir->getId())->getQuantite(), 'Une seule sortie');
        self::assertSame(1, $this->em()->getRepository(MouvementStock::class)->count([]));
    }

    public function testUneDemandeNonValideeParLaComptaNEstPasLivree(): void
    {
        $toner = $this->creerArticle('Toner', ['Noir' => 10]);
        $noir  = $toner->getAttributs()->first();
        $demande = $this->creerDemande($toner, $noir, 3, 'En attente');
        $this->client->loginUser($this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']));

        $this->client->request('POST', '/dashboard/livrer/' . $demande->getId());

        self::assertSame('En attente', $this->statut($demande));
        self::assertSame(10, $this->em()->find(ArticleAttribut::class, $noir->getId())->getQuantite());
    }

    public function testUneLivraisonSuperieureAuStockEstRefuseeSansRienModifier(): void
    {
        $toner = $this->creerArticle('Toner', ['Noir' => 2]);
        $noir  = $toner->getAttributs()->first();
        $demande = $this->creerDemande($toner, $noir, 5, 'Validé Compta');
        $this->client->loginUser($this->creerUtilisateur('stock@test.local', ['ROLE_STOCK']));

        $this->client->request('POST', '/dashboard/livrer/' . $demande->getId());

        self::assertSame('Validé Compta', $this->statut($demande));
        self::assertSame(2, $this->em()->find(ArticleAttribut::class, $noir->getId())->getQuantite());
        self::assertSame(0, $this->em()->getRepository(MouvementStock::class)->count([]));
    }
}
