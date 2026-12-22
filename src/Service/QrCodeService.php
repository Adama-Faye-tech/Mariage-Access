<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;
use Endroid\QrCode\Writer\WriterInterface;

final readonly class QrCodeService
{
    public function __construct(
        private string $qrStorageDir,
    ) {
    }

    /**
     * Génère un jeton aléatoire cryptographiquement sécurisé (256 bits d'entropie).
     */
    public function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Calcule l'empreinte SHA-256 hexadécimale du jeton.
     */
    public function hashToken(string $rawToken): string
    {
        return hash('sha256', trim($rawToken));
    }

    /**
     * Génère le jeton, stocke uniquement son empreinte SHA-256 sur l'invitation
     * et sauvegarde l'image QR code (contenant uniquement le jeton brut) dans var/qrcodes/.
     */
    public function generateForInvitation(Invitation $invitation): void
    {
        $this->deleteQrFile($invitation);

        $rawToken = $this->generateToken();
        $tokenHash = $this->hashToken($rawToken);

        $writer = $this->createWriter();
        $isPng = $writer instanceof PngWriter;
        $extension = $isPng ? 'png' : 'svg';

        $qrCode = new QrCode(
            data: $rawToken,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 460,
            margin: 18,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            foregroundColor: new Color(31, 28, 24),
            backgroundColor: new Color(255, 255, 255),
        );

        $result = $writer->write($qrCode);

        $this->ensureStorageDirectory();
        $filename = sprintf('qr_%s.%s', bin2hex(random_bytes(16)), $extension);
        $fullPath = $this->getFullPath($filename);
        $result->saveToFile($fullPath);

        $invitation
            ->setTokenHash($tokenHash)
            ->setQrFilename($filename)
            ->setQrMimeType($result->getMimeType());
    }

    public function getQrFilePath(Invitation $invitation): ?string
    {
        $filename = $invitation->getQrFilename();
        if ($filename === null || $filename === '') {
            return null;
        }

        // Protection contre toute traversée de répertoire
        $safeName = basename($filename);
        $fullPath = $this->getFullPath($safeName);

        return is_file($fullPath) ? $fullPath : null;
    }

    public function getQrExtension(Invitation $invitation): string
    {
        return $invitation->getQrMimeType() === 'image/png' ? 'png' : 'svg';
    }

    public function isPngAvailable(): bool
    {
        return extension_loaded('gd');
    }

    public function deleteQrFile(Invitation $invitation): void
    {
        $path = $this->getQrFilePath($invitation);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private function createWriter(): WriterInterface
    {
        return $this->isPngAvailable() ? new PngWriter() : new SvgWriter();
    }

    private function getFullPath(string $filename): string
    {
        return rtrim($this->qrStorageDir, '/\\') . DIRECTORY_SEPARATOR . basename($filename);
    }

    private function ensureStorageDirectory(): void
    {
        if (!is_dir($this->qrStorageDir) && !mkdir($this->qrStorageDir, 0770, true) && !is_dir($this->qrStorageDir)) {
            throw new \RuntimeException('Impossible de créer le dossier sécurisé de stockage des QR codes.');
        }
    }
}
