<?php

namespace App\Service;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\MouvementStock;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class StockMovementService
{
    public function __construct(private EntityManagerInterface $em) {}

    /**
     * Point d'entrée unique : met à jour la quantité ET log un mouvement.
     * $quantite est TOUJOURS positif (le type décide le sens).
     */
    public function record(
        Article $article,
        ?ArticleAttribut $attribut,
        string $type,
        string $motif,
        int $quantite,
        ?User $user = null,
        ?string $reference = null,
        ?string $commentaire = null
    ): MouvementStock {
        $quantiteAvant = $attribut
            ? (int) ($attribut->getQuantite() ?? 0)
            : (int) ($article->getQuantite() ?? 0);

        if ($type === MouvementStock::TYPE_ENTREE) {
            $quantiteApres = $quantiteAvant + $quantite;
        } elseif ($type === MouvementStock::TYPE_SORTIE) {
            $quantiteApres = max(0, $quantiteAvant - $quantite);
        } else {
            $quantiteApres = $quantite; // AJUSTEMENT = valeur absolue
        }

        if ($attribut) {
            $attribut->setQuantite($quantiteApres);
            $totalArticle = $article->getQuantite() ?? 0;
            $delta = $quantiteApres - $quantiteAvant;
            $article->setQuantite(max(0, $totalArticle + $delta));
        } else {
            $article->setQuantite($quantiteApres);
        }

        $mvt = new MouvementStock();
        $mvt->setArticle($article);
        $mvt->setAttribut($attribut);
        $mvt->setType($type);
        $mvt->setMotif($motif);
        $mvt->setQuantite($quantite);
        $mvt->setQuantiteAvant($quantiteAvant);
        $mvt->setQuantiteApres($quantiteApres);
        $mvt->setEffectuePar($user);
        $mvt->setReference($reference);
        $mvt->setCommentaire($commentaire);
        $mvt->setDateMouvement(new \DateTime());

        $this->em->persist($mvt);
        return $mvt;
    }
}
