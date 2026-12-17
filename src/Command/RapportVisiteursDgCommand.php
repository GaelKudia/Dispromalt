<?php

namespace App\Command;

use App\Service\FiltreVisiteurs;
use App\Service\RapportVisiteursDg;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** À lancer chaque soir par une tâche planifiée (Coolify → Scheduled Tasks). */
#[AsCommand(name: 'app:visiteurs:rapport-dg', description: 'Envoie au DG le nombre de visiteurs reçus aujourd\'hui')]
class RapportVisiteursDgCommand extends Command
{
    public function __construct(private readonly RapportVisiteursDg $rapport)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envoi = $this->rapport->envoyer(FiltreVisiteurs::aujourdhui());

        if ($envoi['destinataires'] === 0) {
            $output->writeln('<error>Aucun compte DG actif : rapport non envoyé.</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('%s Envoyé à %d compte(s) DG.', $envoi['message'], $envoi['destinataires']));

        return Command::SUCCESS;
    }
}
