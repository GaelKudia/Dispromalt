<?php

namespace App\Command;

use App\Entity\Article;
use App\Entity\MouvementStock;
use App\Service\StockMovementService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Remise en cohérence des données de stock historiques (sans toucher aux quantités des variantes) :
 *  1. rattache à leur variante les anciens mouvements enregistrés sans variante,
 *     lorsque l'article n'en possède qu'une (aucune ambiguïté) ;
 *  2. recalcule Article.quantite = somme des variantes (simple total d'affichage) ;
 *  3. liste les écarts restants entre stock enregistré et journal, à régulariser
 *     par la comptabilité (page « Initialiser / Régulariser le stock »).
 *
 * Par défaut : simulation. Ajouter --force pour appliquer.
 */
#[AsCommand(
    name: 'app:stock:reparer',
    description: 'Contrôle et remet en cohérence le journal de stock (simulation par défaut, --force pour appliquer)'
)]
class StockReparerCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private StockMovementService $stockService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Applique réellement les corrections');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $force = (bool) $input->getOption('force');

        $io->title('Contrôle du journal de stock' . ($force ? '' : ' — SIMULATION (aucune modification)'));

        // ── 1. Mouvements sans variante ─────────────────────────────
        $orphelins = $this->em->getRepository(MouvementStock::class)->findBy(['attribut' => null], ['id' => 'ASC']);
        $rattaches = [];
        $ambigus   = [];

        foreach ($orphelins as $mvt) {
            $variantes = $mvt->getArticle()->getAttributs();
            if ($variantes->count() === 1) {
                $attr = $variantes->first();
                $rattaches[] = [$mvt->getId(), $mvt->getArticle()->getNom(), $mvt->getType(), $mvt->getQuantite(), $attr->getId()];
                if ($force) {
                    $mvt->setAttribut($attr);
                    $mvt->setCommentaire(trim(($mvt->getCommentaire() ?? '') . sprintf(
                        ' [Variante #%d rattachée automatiquement le %s — mouvement enregistré à l\'origine sans variante]',
                        $attr->getId(),
                        (new \DateTime())->format('d/m/Y H:i')
                    )));
                }
            } else {
                $ambigus[] = [$mvt->getId(), $mvt->getArticle()->getNom(), $mvt->getType(), $mvt->getQuantite(), $variantes->count()];
            }
        }

        $io->section('1. Mouvements enregistrés sans variante');
        if ($rattaches === [] && $ambigus === []) {
            $io->text('Aucun.');
        }
        if ($rattaches !== []) {
            $io->text(($force ? 'Rattachés' : 'À rattacher') . ' (article à variante unique) :');
            $io->table(['Mvt', 'Article', 'Type', 'Qté', '→ Variante'], $rattaches);
        }
        if ($ambigus !== []) {
            $io->warning('Non rattachables automatiquement (0 ou plusieurs variantes) — à traiter manuellement :');
            $io->table(['Mvt', 'Article', 'Type', 'Qté', 'Nb variantes'], $ambigus);
        }

        // ── 2. Totaux articles ──────────────────────────────────────
        $totaux    = [];
        $transferts = [];
        $aVerifier = [];
        foreach ($this->em->getRepository(Article::class)->findAll() as $article) {
            $variantes = $article->getAttributs();
            if ($variantes->isEmpty()) {
                continue;
            }
            $totalArticle = (int) ($article->getQuantite() ?? 0);

            // Ancien stock tenu au niveau de l'article : variante unique jamais renseignée (NULL)
            // → la quantité de l'article est reportée sur la variante (rien n'est perdu).
            if ($variantes->count() === 1 && $variantes->first()->getQuantite() === null && $totalArticle > 0) {
                $transferts[] = [$article->getId(), $article->getNom(), $totalArticle, $variantes->first()->getId()];
                if ($force) {
                    $variantes->first()->setQuantite($totalArticle);
                }
                continue;
            }

            $somme = $this->stockService->quantiteArticle($article);
            if ($totalArticle === $somme) {
                continue;
            }
            // Plusieurs variantes dont certaines jamais renseignées : on ne devine pas
            $nonRenseignees = $variantes->filter(fn ($v) => $v->getQuantite() === null)->count();
            if ($nonRenseignees > 0 && $somme < $totalArticle) {
                $aVerifier[] = [$article->getId(), $article->getNom(), $totalArticle, $somme, $nonRenseignees];
                continue;
            }

            $totaux[] = [$article->getId(), $article->getNom(), $totalArticle, $somme];
            if ($force) {
                $article->setQuantite($somme);
            }
        }

        $io->section('2. Total article ≠ somme des variantes');
        if ($transferts === [] && $totaux === [] && $aVerifier === []) {
            $io->text('Aucun.');
        }
        if ($transferts !== []) {
            $io->text(($force ? 'Reporté' : 'À reporter') . ' : stock tenu sur l\'article → variante unique non renseignée');
            $io->table(['Article', 'Nom', 'Quantité reportée', '→ Variante'], $transferts);
        }
        if ($totaux !== []) {
            $io->text(($force ? 'Recalculé' : 'À recalculer') . ' : le total article devient la somme des variantes');
            $io->table(['Article', 'Nom', 'Total enregistré', '→ Somme variantes'], $totaux);
        }
        if ($aVerifier !== []) {
            $io->warning('Non corrigés (variantes non renseignées, répartition inconnue) — à vérifier physiquement :');
            $io->table(['Article', 'Nom', 'Total article', 'Somme variantes', 'Variantes NULL'], $aVerifier);
        }

        if ($force) {
            $this->em->flush();
        }

        // ── 3. Écarts restants stock ↔ journal ──────────────────────
        $soldes = $this->stockService->soldesJournal();
        $ecarts = [];
        foreach ($this->em->getRepository(\App\Entity\ArticleAttribut::class)->findAll() as $attr) {
            $physique = (int) ($attr->getQuantite() ?? 0);
            $journal  = $soldes[$attr->getId()] ?? 0;
            if ($physique !== $journal) {
                $ecarts[] = [
                    $attr->getId(),
                    $attr->getArticle()?->getNom(),
                    $attr->getValeur(),
                    $physique,
                    $journal,
                    sprintf('%+d', $physique - $journal),
                    isset($soldes[$attr->getId()]) ? 'Régularisation' : 'Écriture d\'ouverture',
                ];
            }
        }

        $io->section('3. Écarts stock enregistré ↔ journal' . ($force ? '' : ' (après corrections simulées ci-dessus, les chiffres peuvent changer)'));
        $ecarts === []
            ? $io->success('Aucun écart : chaque quantité est justifiée par le journal.')
            : $io->table(['Variante', 'Article', 'Valeur', 'Stock', 'Journal', 'Écart', 'Action comptable'], $ecarts);

        if (!$force) {
            $io->note('Simulation terminée. Relancez avec --force pour appliquer les points 1 et 2. '
                . 'Les écarts du point 3 se régularisent par la comptabilité (page Initialiser / Régulariser le stock).');
        } else {
            $io->success('Corrections appliquées.');
        }

        return Command::SUCCESS;
    }
}
