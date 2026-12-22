<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UtilisateurRepository;
use App\Service\InvitationImportService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import-invitations',
    description: 'Importe une liste d\'invités depuis un fichier Excel (.xlsx/.xls) ou CSV et génère les QR codes.',
)]
final class ImportInvitationsCommand extends Command
{
    public function __construct(
        private readonly InvitationImportService $importService,
        private readonly UtilisateurRepository $utilisateurRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Chemin vers le fichier Excel (.xlsx/.xls) ou CSV')
            ->addOption('include-sans-numero', null, InputOption::VALUE_NONE, 'Inclure aussi la feuille "Sans numéro"')
            ->addOption('prefer-alias', null, InputOption::VALUE_NONE, 'Utiliser "Autres noms relevés" comme nom affiché')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simuler l\'import sans écrire en base')
            ->addOption('admin-email', null, InputOption::VALUE_OPTIONAL, 'E-mail de l\'administrateur auteur de l\'import');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('file');
        $includeSansNumero = (bool) $input->getOption('include-sans-numero');
        $preferAlias = (bool) $input->getOption('prefer-alias');
        $dryRun = (bool) $input->getOption('dry-run');
        $adminEmail = $input->getOption('admin-email');

        $admin = null;
        if (is_string($adminEmail) && trim($adminEmail) !== '') {
            $admin = $this->utilisateurRepository->findOneBy(['email' => mb_strtolower(trim($adminEmail))]);
        }

        $io->title('Import des invitations — Mariage Access');
        if ($dryRun) {
            $io->note('Mode simulation (--dry-run) : aucune invitation ne sera enregistrée.');
        }

        try {
            $report = $this->importService->importFromFile(
                filePath: $file,
                createdBy: $admin,
                includeSansNumero: $includeSansNumero,
                preferAlias: $preferAlias,
                dryRun: $dryRun,
            );
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->definitionList(
            ['Lignes lues' => $report['total_rows']],
            ['Invitations importées' => $report['imported']],
            ['Doublons ignorés' => $report['skipped']],
            ['Erreurs' => count($report['errors'])],
        );

        foreach ($report['warnings'] as $warning) {
            $io->warning($warning);
        }

        foreach ($report['errors'] as $error) {
            $io->error($error);
        }

        $io->success(sprintf(
            '%s terminé : %d invitation(s) %s.',
            $dryRun ? 'Simulation' : 'Import',
            $report['imported'],
            $dryRun ? 'prête(s)' : 'créée(s) avec QR code'
        ));

        return Command::SUCCESS;
    }
}
