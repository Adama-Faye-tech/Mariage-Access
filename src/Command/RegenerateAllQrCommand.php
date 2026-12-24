<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\EtatPresence;
use App\Enum\StatutInvitation;
use App\Repository\InvitationRepository;
use App\Service\QrCodeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:regenerate-all-qr',
    description: 'Régénère tous les jetons QR code (invalide immédiatement tous les anciens QR envoyés) et remet les statuts à zéro.',
)]
final class RegenerateAllQrCommand extends Command
{
    public function __construct(
        private readonly InvitationRepository $invitationRepository,
        private readonly QrCodeService $qrCodeService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirme explicitement l\'invalidation de tous les anciens QR codes')
            ->addOption('keep-status', null, InputOption::VALUE_NONE, 'Ne remet pas statut/etat_presence à NON_UTILISEE/ABSENT')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simule sans modifier la base ni les fichiers');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $confirm = (bool) $input->getOption('confirm');
        $keepStatus = (bool) $input->getOption('keep-status');
        $dryRun = (bool) $input->getOption('dry-run');

        $invitations = $this->invitationRepository->findBy([], ['id' => 'ASC']);
        $total = count($invitations);

        $io->title('Régénération complète des jetons QR — Mariage Access');
        $io->definitionList(
            ['Invitations concernées' => $total],
            ['Réinitialiser statuts / présence' => $keepStatus ? 'Non (--keep-status)' : 'Oui (NON_UTILISEE / ABSENT)'],
            ['Format QR (ext-gd)' => $this->qrCodeService->isPngAvailable() ? 'PNG' : 'SVG'],
            ['Mode' => $dryRun ? 'Simulation (--dry-run)' : 'RÉEL'],
        );

        if ($total === 0) {
            $io->warning('Aucune invitation trouvée dans la base.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->note(sprintf('Mode --dry-run : %d invitation(s) seraient régénérées (aucune modification effectuée).', $total));

            return Command::SUCCESS;
        }

        if (!$confirm) {
            $io->error('Sécurité : ajoutez l\'option --confirm pour invalider définitivement tous les anciens QR codes.');

            return Command::FAILURE;
        }

        $oldHashes = [];
        $oldFilenames = [];
        $newHashes = [];
        $newFilenames = [];
        $regenerated = 0;

        foreach ($invitations as $invitation) {
            $oldHashes[$invitation->getTokenHash()] = true;
            if ($invitation->getQrFilename() !== null && $invitation->getQrFilename() !== '') {
                $oldFilenames[$invitation->getQrFilename()] = true;
            }

            // Génère un nouveau jeton 256 bits, son SHA-256 et son image QR unique.
            // Supprime automatiquement l'ancien fichier QR sur disque.
            $this->qrCodeService->generateForInvitation($invitation);

            if (!$keepStatus) {
                $invitation
                    ->setStatut(StatutInvitation::NON_UTILISEE)
                    ->setEtatPresence(EtatPresence::ABSENT)
                    ->setUsedAt(null)
                    ->setLastEntryAt(null)
                    ->setLastExitAt(null);
            }

            $newHashes[$invitation->getTokenHash()] = true;
            if ($invitation->getQrFilename() !== null) {
                $newFilenames[$invitation->getQrFilename()] = true;
            }

            ++$regenerated;
            if ($regenerated % 50 === 0) {
                $this->entityManager->flush();
            }
        }

        $this->entityManager->flush();

        // Vérifications de sécurité post-régénération
        $overlappingHashes = count(array_intersect_key($oldHashes, $newHashes));
        $overlappingFiles = count(array_intersect_key($oldFilenames, $newFilenames));
        $validFiles = 0;
        $invalidFiles = 0;

        foreach ($invitations as $invitation) {
            $path = $this->qrCodeService->getQrFilePath($invitation);
            if ($path === null || !is_file($path)) {
                ++$invalidFiles;
                continue;
            }

            if ($invitation->getQrMimeType() === 'image/png') {
                $info = @getimagesize($path);
                if ($info === false || ($info['mime'] ?? '') !== 'image/png') {
                    ++$invalidFiles;
                    continue;
                }
            } elseif (filesize($path) === 0) {
                ++$invalidFiles;
                continue;
            }

            ++$validFiles;
        }

        $io->definitionList(
            ['Invitations régénérées' => $regenerated],
            ['Anciens token_hash encore présents' => $overlappingHashes],
            ['Anciens qr_filename encore utilisés' => $overlappingFiles],
            ['Nouveaux token_hash uniques' => count($newHashes)],
            ['Nouveaux qr_filename uniques' => count($newFilenames)],
            ['Fichiers QR lisibles vérifiés' => sprintf('%d / %d', $validFiles, $total)],
            ['Fichiers QR manquants/invalides' => $invalidFiles],
        );

        if ($overlappingHashes > 0 || $invalidFiles > 0 || count($newHashes) !== $total || count($newFilenames) !== $total) {
            $io->error('Anomalie détectée après régénération. Vérifiez immédiatement le rapport ci-dessus.');

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Tous les %d jetons QR ont été régénérés avec succès ! 100%% des anciens QR codes sont désormais invalides.',
            $regenerated,
        ));

        return Command::SUCCESS;
    }
}
