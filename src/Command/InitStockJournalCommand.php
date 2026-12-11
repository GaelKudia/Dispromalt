<?php

namespace App\Command;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\MouvementStock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:init-stock-journal',
    description: 'Initialise le journal de stock avec les quantités actuelles (S.I de départ)',
)]
class InitStockJournalCommand extends Command
{
    public function __construct(private EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $mvtRepo  = $this->em->getRepository(MouvementStock::class);
        $articles = $this->em->getRepository(Article::class)->findAll();
        $nbMvts   = 0;
        $nbIgnores = 0;

        // La saisie initiale ne concerne que ce qui n'a encore AUCUN mouvement :
        // une variante déjà présente dans le journal (réappro, livraison, saisie…)
        // a déjà son stock expliqué, l'ajouter à nouveau le compterait deux fois.
        foreach ($articles as $article) {
            $attributs = $article->getAttributs();

            if ($attributs->isEmpty()) {
                if ($mvtRepo->count(['article' => $article]) > 0) {
                    $nbIgnores++;
                    continue;
                }
                $qte = (int) ($article->getQuantite() ?? 0);
                if ($qte > 0) {
                    $mvt = new MouvementStock();
                    $mvt->setArticle($article);
                    $mvt->setType(MouvementStock::TYPE_ENTREE);
                    $mvt->setMotif(MouvementStock::MOTIF_SAISIE_INITIALE);
                    $mvt->setQuantite($qte);
                    $mvt->setQuantiteAvant(0);
                    $mvt->setQuantiteApres($qte);
                    $mvt->setDateMouvement(new \DateTime());
                    $mvt->setCommentaire('Saisie initiale à l\'activation du journal');
                    $this->em->persist($mvt);
                    $nbMvts++;
                }
            } else {
                foreach ($attributs as $attr) {
                    /** @var ArticleAttribut $attr */
                    if ($mvtRepo->count(['attribut' => $attr]) > 0) {
                        $nbIgnores++;
                        continue;
                    }
                    $qte = (int) ($attr->getQuantite() ?? 0);
                    if ($qte > 0) {
                        $mvt = new MouvementStock();
                        $mvt->setArticle($article);
                        $mvt->setAttribut($attr);
                        $mvt->setType(MouvementStock::TYPE_ENTREE);
                        $mvt->setMotif(MouvementStock::MOTIF_SAISIE_INITIALE);
                        $mvt->setQuantite($qte);
                        $mvt->setQuantiteAvant(0);
                        $mvt->setQuantiteApres($qte);
                        $mvt->setDateMouvement(new \DateTime());
                        $mvt->setCommentaire('Saisie initiale (attribut : ' . ($attr->getValeur() ?: 'N/A') . ')');
                        $this->em->persist($mvt);
                        $nbMvts++;
                    }
                }
            }
        }

        $this->em->flush();

        $io->success(sprintf(
            '%d mouvement(s) de saisie initiale créé(s) pour %d article(s) ; %d ignoré(s) car déjà présents dans le journal.',
            $nbMvts,
            count($articles),
            $nbIgnores
        ));
        return Command::SUCCESS;
    }
}
