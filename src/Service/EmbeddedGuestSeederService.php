<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use App\Entity\Utilisateur;
use App\Repository\InvitationRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EmbeddedGuestSeederService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private InvitationRepository $invitationRepository,
        private QrCodeService $qrCodeService,
        private string $projectDir,
    ) {
    }

    /**
     * Charge de manière idempotente la liste officielle embarquée (327 invités) dans MySQL
     * et génère un jeton sécurisé + empreinte SHA-256 + image QR code unique pour chacun.
     *
     * @return array{total: int, created: int, skipped: int}
     */
    public function seed(?Utilisateur $createdBy = null, bool $dryRun = false): array
    {
        $filePath = rtrim($this->projectDir, '/\\') . '/src/Data/invites_fall.php';
        if (!is_file($filePath)) {
            throw new \RuntimeException('Le fichier de données des invités (src/Data/invites_fall.php) est introuvable.');
        }

        /** @var list<array{nom: string, telephone: string|null, note: string|null}> $guests */
        $guests = require $filePath;

        // Indexation des invitations déjà en base pour éviter tout doublon lors d'une relance.
        $existingPhones = [];
        $existingNamesNoPhone = [];
        foreach ($this->invitationRepository->findAll() as $existing) {
            $phoneKey = $this->normalizePhone($existing->getTelephone());
            if ($phoneKey !== null) {
                $existingPhones[$phoneKey] = true;
            } else {
                $existingNamesNoPhone[mb_strtolower(trim($existing->getNomInvite()))] = true;
            }
        }

        $created = 0;
        $skipped = 0;
        $batch = 0;

        foreach ($guests as $guest) {
            $nom = trim($guest['nom']);
            $telephone = $guest['telephone'] !== null ? trim($guest['telephone']) : null;
            $note = $guest['note'];

            $phoneKey = $this->normalizePhone($telephone);
            $nameKey = mb_strtolower($nom);

            if ($phoneKey !== null) {
                if (isset($existingPhones[$phoneKey])) {
                    ++$skipped;
                    continue;
                }
                $existingPhones[$phoneKey] = true;
            } else {
                if (isset($existingNamesNoPhone[$nameKey])) {
                    ++$skipped;
                    continue;
                }
                $existingNamesNoPhone[$nameKey] = true;
            }

            if (!$dryRun) {
                $invitation = (new Invitation())
                    ->setNomInvite($nom)
                    ->setTelephone($telephone)
                    ->setNote($note)
                    ->setCreatedBy($createdBy);

                $this->qrCodeService->generateForInvitation($invitation);
                $this->entityManager->persist($invitation);

                ++$batch;
                if ($batch % 25 === 0) {
                    $this->entityManager->flush();
                }
            }

            ++$created;
        }

        if (!$dryRun && $batch > 0) {
            $this->entityManager->flush();
        }

        return [
            'total' => count($guests),
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
            $digits = '221' . $digits;
        }

        return $digits;
    }
}
