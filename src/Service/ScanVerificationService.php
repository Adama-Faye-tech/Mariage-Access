<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\HistoriqueScan;
use App\Entity\Invitation;
use App\Entity\Utilisateur;
use App\Enum\ResultatScan;
use App\Enum\StatutInvitation;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ScanVerificationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QrCodeService $qrCodeService,
    ) {
    }

    /**
     * Vérifie et consomme une invitation de manière ATOMIQUE via une transaction SQL
     * et une mise à jour conditionnelle (empêche toute double validation simultanée).
     *
     * @return array{
     *     historique_id: int|null,
     *     resultat: ResultatScan,
     *     allowed: bool,
     *     decision: string,
     *     label: string,
     *     message: string,
     *     invite: string|null,
     *     table: string|null,
     *     code_public: string|null,
     *     used_at: string|null,
     *     scanned_at: string
     * }
     */
    public function verifyAndConsume(
        string $rawToken,
        Utilisateur $agent,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $cleanToken = trim($rawToken);
        $now = new \DateTimeImmutable();

        if ($cleanToken === '' || strlen($cleanToken) < 16 || strlen($cleanToken) > 256) {
            $hash = $cleanToken !== '' ? $this->qrCodeService->hashToken($cleanToken) : null;
            $historique = $this->createHistorique(
                invitation: null,
                agent: $agent,
                tokenHash: $hash,
                resultat: ResultatScan::INVALIDE,
                message: 'QR code invalide ou format non reconnu.',
                ipAddress: $ipAddress,
                userAgent: $userAgent,
                scannedAt: $now,
            );
            $this->entityManager->persist($historique);
            $this->entityManager->flush();

            return $this->formatResponse($historique, null, null, null, null);
        }

        $tokenHash = $this->qrCodeService->hashToken($cleanToken);
        $connection = $this->entityManager->getConnection();
        $nowSql = $now->format('Y-m-d H:i:s');

        $connection->beginTransaction();

        try {
            // Mise à jour atomique conditionnelle : une SEULE transaction peut faire passer
            // l'invitation de NON_UTILISEE à UTILISEE même si 10 agents scannent en même temps.
            $affectedRows = $connection->executeStatement(
                'UPDATE invitation SET statut = :used, used_at = :usedAt, updated_at = :updatedAt WHERE token_hash = :hash AND statut = :pending',
                [
                    'used' => StatutInvitation::UTILISEE->value,
                    'usedAt' => $nowSql,
                    'updatedAt' => $nowSql,
                    'hash' => $tokenHash,
                    'pending' => StatutInvitation::NON_UTILISEE->value,
                ],
            );

            $platformClass = $connection->getDatabasePlatform()::class;
            $lockClause = (
                stripos($platformClass, 'MySQL') !== false
                || stripos($platformClass, 'MariaDB') !== false
                || stripos($platformClass, 'PostgreSQL') !== false
            ) ? ' FOR UPDATE' : '';

            /** @var array<string, mixed>|false $row */
            $row = $connection->fetchAssociative(
                'SELECT id, code_public, nom_invite, table_label, statut, used_at FROM invitation WHERE token_hash = :hash LIMIT 1' . $lockClause,
                ['hash' => $tokenHash],
            );

            $invitationRef = null;
            $guestName = null;
            $tableLabel = null;
            $codePublic = null;
            $usedAt = null;

            if ($affectedRows === 1 && $row !== false) {
                $resultat = ResultatScan::VALIDE;
                $message = 'Invitation valide — entrée autorisée.';
                $invitationRef = $this->entityManager->getReference(Invitation::class, (int) $row['id']);
                $guestName = (string) $row['nom_invite'];
                $tableLabel = isset($row['table_label']) && $row['table_label'] !== '' ? (string) $row['table_label'] : null;
                $codePublic = (string) $row['code_public'];
                $usedAt = isset($row['used_at']) ? (string) $row['used_at'] : $nowSql;
            } elseif ($row !== false) {
                $invitationRef = $this->entityManager->getReference(Invitation::class, (int) $row['id']);
                $guestName = (string) $row['nom_invite'];
                $tableLabel = isset($row['table_label']) && $row['table_label'] !== '' ? (string) $row['table_label'] : null;
                $codePublic = (string) $row['code_public'];
                $usedAt = isset($row['used_at']) ? (string) $row['used_at'] : null;

                $currentStatus = StatutInvitation::tryFrom((string) $row['statut']);
                if ($currentStatus === StatutInvitation::UTILISEE) {
                    $resultat = ResultatScan::DEJA_UTILISEE;
                    $message = $usedAt !== null
                        ? sprintf('Invitation déjà utilisée le %s.', $this->formatDateFr($usedAt))
                        : 'Invitation déjà utilisée — entrée refusée.';
                } elseif ($currentStatus === StatutInvitation::REVOQUEE) {
                    $resultat = ResultatScan::REVOQUEE;
                    $message = 'Invitation révoquée par l\'administrateur — entrée refusée.';
                } else {
                    $resultat = ResultatScan::INVALIDE;
                    $message = 'Statut d\'invitation invalide — entrée refusée.';
                }
            } else {
                $resultat = ResultatScan::INVALIDE;
                $message = 'QR code inconnu — aucune invitation correspondante.';
            }

            $historique = $this->createHistorique(
                invitation: $invitationRef,
                agent: $agent,
                tokenHash: $tokenHash,
                resultat: $resultat,
                message: $message,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
                scannedAt: $now,
            );

            $this->entityManager->persist($historique);
            $this->entityManager->flush();
            $connection->commit();

            return $this->formatResponse($historique, $guestName, $tableLabel, $codePublic, $usedAt);
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    private function createHistorique(
        ?Invitation $invitation,
        Utilisateur $agent,
        ?string $tokenHash,
        ResultatScan $resultat,
        string $message,
        ?string $ipAddress,
        ?string $userAgent,
        \DateTimeImmutable $scannedAt,
    ): HistoriqueScan {
        return (new HistoriqueScan())
            ->setInvitation($invitation)
            ->setAgent($agent)
            ->setTokenHashTente($tokenHash)
            ->setResultat($resultat)
            ->setMessage($message)
            ->setIpAddress($ipAddress)
            ->setUserAgent($userAgent)
            ->setScannedAt($scannedAt);
    }

    /**
     * @return array{
     *     historique_id: int|null,
     *     resultat: ResultatScan,
     *     allowed: bool,
     *     decision: string,
     *     label: string,
     *     message: string,
     *     invite: string|null,
     *     table: string|null,
     *     code_public: string|null,
     *     used_at: string|null,
     *     scanned_at: string
     * }
     */
    private function formatResponse(
        HistoriqueScan $historique,
        ?string $guestName,
        ?string $tableLabel,
        ?string $codePublic,
        ?string $usedAt,
    ): array {
        $resultat = $historique->getResultat();

        return [
            'historique_id' => $historique->getId(),
            'resultat' => $resultat,
            'allowed' => $resultat->isAllowed(),
            'decision' => $resultat->getDecision(),
            'label' => $resultat->getLabel(),
            'message' => $historique->getMessage(),
            'invite' => $guestName,
            'table' => $tableLabel,
            'code_public' => $codePublic,
            'used_at' => $usedAt !== null ? $this->formatDateFr($usedAt) : null,
            'scanned_at' => $historique->getScannedAt()->format('d/m/Y H:i:s'),
        ];
    }

    private function formatDateFr(string $sqlDate): string
    {
        try {
            return (new \DateTimeImmutable($sqlDate))->format('d/m/Y à H:i:s');
        } catch (\Throwable) {
            return $sqlDate;
        }
    }
}
