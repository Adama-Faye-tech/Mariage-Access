<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Invitation;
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
    name: 'app:repair-missing-qr',
    description: 'Génère un QR code unique uniquement pour une invitation ciblée dont qr_filename est absent ou manquant sur le disque.',
)]
final class RepairMissingQrCommand extends Command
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
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'ID exact de l\'invitation à réparer')
            ->addOption('code', null, InputOption::VALUE_OPTIONAL, 'Garde-fou optionnel : code_public attendu (ex. MA-A4F6-6785)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Inspecter uniquement sans rien modifier');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rawId = $input->getOption('id');
        $expectedCode = $input->getOption('code');
        $dryRun = (bool) $input->getOption('dry-run');

        if (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
            $io->error('Veuillez fournir un identifiant numérique valide avec --id=<ID>.');

            return Command::FAILURE;
        }

        $id = (int) $rawId;
        $invitation = $this->invitationRepository->find($id);

        if (!$invitation instanceof Invitation) {
            $io->error(sprintf('Aucune invitation trouvée avec l\'ID %d.', $id));

            return Command::FAILURE;
        }

        if (is_string($expectedCode) && trim($expectedCode) !== '' && strtoupper(trim($expectedCode)) !== strtoupper($invitation->getCodePublic())) {
            $io->error(sprintf(
                'Sécurité : le code public ne correspond pas (trouvé : %s, attendu : %s). Aucune modification effectuée.',
                $invitation->getCodePublic(),
                trim($expectedCode),
            ));

            return Command::FAILURE;
        }

        $existingPath = $this->qrCodeService->getQrFilePath($invitation);

        $io->title(sprintf('Inspection de l\'invitation #%d', $invitation->getId()));
        $io->definitionList(
            ['ID' => $invitation->getId()],
            ['Code public' => $invitation->getCodePublic()],
            ['Nom invité' => $invitation->getNomInvite()],
            ['Téléphone' => $invitation->getTelephone() ?? '(aucun)'],
            ['Statut' => $invitation->getStatut()->value],
            ['État présence' => $invitation->getEtatPresence()->value],
            ['token_hash présent' => strlen($invitation->getTokenHash()) === 64 ? 'Oui (64 hex)' : sprintf('Anormal (%d car.)', strlen($invitation->getTokenHash()))],
            ['qr_filename en base' => $invitation->getQrFilename() ?? 'NULL'],
            ['qr_mime_type en base' => $invitation->getQrMimeType() ?? 'NULL'],
            ['Fichier QR sur disque' => $existingPath ?? 'ABSENT'],
            ['Scans liés (historique)' => $invitation->getHistoriqueScans()->count()],
            ['Mode PNG (ext-gd)' => $this->qrCodeService->isPngAvailable() ? 'Oui (PNG)' : 'Non (SVG)'],
        );

        // Garde-fou strict : refuse de toucher une invitation qui a déjà un QR valide sur le disque.
        if ($invitation->getQrFilename() !== null && $existingPath !== null) {
            $io->warning('Cette invitation possède déjà un qr_filename ET un fichier QR valide sur le disque. Aucune modification effectuée.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->note('Mode --dry-run : aucune écriture effectuée. Relancez sans --dry-run pour générer le QR manquant.');

            return Command::SUCCESS;
        }

        $io->note('Le jeton brut n\'est jamais stocké en base (seule son empreinte SHA-256 l\'est) : un nouveau jeton sécurisé 256 bits sera généré via QrCodeService::generateForInvitation().');

        // Réutilise strictement le mécanisme existant du projet.
        $this->qrCodeService->generateForInvitation($invitation);
        $this->entityManager->flush();

        $newFilename = $invitation->getQrFilename();
        $newPath = $this->qrCodeService->getQrFilePath($invitation);

        if ($newFilename === null || $newPath === null || !is_file($newPath)) {
            $io->error('Le fichier QR généré est introuvable après écriture.');

            return Command::FAILURE;
        }

        $fileSize = (int) filesize($newPath);
        $readableCheck = 'OK';

        if ($invitation->getQrMimeType() === 'image/png') {
            $info = @getimagesize($newPath);
            if ($info === false || ($info['mime'] ?? '') !== 'image/png') {
                $io->error('Le fichier PNG généré n\'est pas une image PNG lisible.');

                return Command::FAILURE;
            }
            $readableCheck = sprintf('PNG lisible (%dx%d px, %d octets)', $info[0], $info[1], $fileSize);
        } else {
            $content = (string) file_get_contents($newPath);
            if (!str_contains($content, '<svg')) {
                $io->error('Le fichier SVG généré semble invalide.');

                return Command::FAILURE;
            }
            $readableCheck = sprintf('SVG lisible (%d octets)', $fileSize);
        }

        // Vérifie l'unicité de qr_filename dans la base.
        $duplicates = $this->invitationRepository->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.qrFilename = :filename')
            ->setParameter('filename', $newFilename)
            ->getQuery()
            ->getSingleScalarResult();

        $io->success(sprintf('QR unique généré avec succès pour %s (#%d — %s) !', $invitation->getNomInvite(), $invitation->getId(), $invitation->getCodePublic()));
        $io->definitionList(
            ['Nouveau qr_filename' => $newFilename],
            ['Chemin sur disque' => $newPath],
            ['MIME type' => $invitation->getQrMimeType() ?? '—'],
            ['Vérification lisibilité' => $readableCheck],
            ['Occurrences qr_filename en base' => (int) $duplicates],
            ['Nouveau token_hash (aperçu)' => substr($invitation->getTokenHash(), 0, 16) . '… (64 hex SHA-256)'],
        );

        return Command::SUCCESS;
    }
}
