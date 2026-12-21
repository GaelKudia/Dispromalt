<?php

namespace App\Command;

use App\Service\FiltreVisiteurs;
use App\Service\RapportVisiteursDg;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function Sentry\captureCheckIn;

/** À lancer chaque soir par une tâche planifiée (Coolify → Scheduled Tasks). */
#[AsCommand(name: 'app:visiteurs:rapport-dg', description: 'Envoie au DG le nombre de visiteurs reçus aujourd\'hui')]
class RapportVisiteursDgCommand extends Command
{
    public function __construct(
        private readonly RapportVisiteursDg $rapport,
        #[Autowire('%kernel.environment%')]
        private readonly string $environnement,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $suivi  = $this->signaler(CheckInStatus::inProgress());
        $statut = CheckInStatus::error();

        try {
            $code   = $this->envoyer($output);
            $statut = $code === Command::SUCCESS ? CheckInStatus::ok() : $statut;

            return $code;
        } finally {
            $this->signaler($statut, $suivi);
        }
    }

    private function envoyer(OutputInterface $output): int
    {
        $envoi = $this->rapport->envoyer(FiltreVisiteurs::aujourdhui());

        if ($envoi['destinataires'] === 0) {
            $output->writeln('<error>Aucun compte DG actif : rapport non envoyé.</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('%s Envoyé à %d compte(s) DG.', $envoi['message'], $envoi['destinataires']));

        return Command::SUCCESS;
    }

    /** Prévient Sentry du passage de la tâche : une alerte part si elle échoue ou n'a pas lieu à 19 h. */
    private function signaler(CheckInStatus $statut, ?string $suivi = null): ?string
    {
        if ($this->environnement !== 'prod') {
            return null; // un lancement à la main en local ne doit pas créer d'alerte quotidienne
        }

        return captureCheckIn(
            slug: 'rapport-visiteurs-dg',
            status: $statut,
            monitorConfig: new MonitorConfig(
                MonitorSchedule::crontab('0 19 * * *'),
                checkinMargin: 15,
                maxRuntime: 10,
                timezone: 'Africa/Kinshasa',
            ),
            checkInId: $suivi,
        );
    }
}
