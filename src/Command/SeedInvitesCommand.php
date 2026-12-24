<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UtilisateurRepository;
use App\Service\EmbeddedGuestSeederService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:seed-invites',
    description: 'Charge la liste officielle embarquée (327 invités) dans MySQL avec génération automatique des QR codes.',
)]
final class SeedInvitesCommand extends Command
{
    public function __construct(
        private readonly EmbeddedGuestSeederService $seederService,
        private readonly UtilisateurRepository $utilisateurRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simuler sans écrire en base')
            ->addOption('admin-email', null, InputOption::VALUE_OPTIONAL, 'E-mail de l\'administrateur créateur');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $adminEmail = $input->getOption('admin-email');

        $admin = null;
        if (is_string($adminEmail) && trim($adminEmail) !== '') {
            $admin = $this->utilisateurRepository->findOneBy(['email' => mb_strtolower(trim($adminEmail))]);
        }

        $io->title('Chargement des invités officiels — Mariage de Mr & Mrs Fall');
        if ($dryRun) {
            $io->note('Mode simulation (--dry-run).');
        }

        $result = $this->seederService->seed($admin, $dryRun);

        $io->definitionList(
            ['Invités dans la liste officielle' => $result['total']],
            ['Nouvelles invitations créées (+ QR)' => $result['created']],
            ['Déjà présentes (ignorées)' => $result['skipped']],
        );

        $io->success(sprintf(
            '%d invitation(s) %s avec succès !',
            $result['created'],
            $dryRun ? 'simulée(s)' : 'enregistrée(s) dans MySQL avec QR code unique'
        ));

        return Command::SUCCESS;
    }
}
