<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Invitation;
use App\Service\QrCodeService;
use PHPUnit\Framework\TestCase;

final class QrCodeServiceTest extends TestCase
{
    private string $tempDir;
    private QrCodeService $service;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mariage_access_qr_' . bin2hex(random_bytes(4));
        $this->service = new QrCodeService($this->tempDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
    }

    public function testGenerateTokenProducesUniqueSecureHex(): void
    {
        $tokenA = $this->service->generateToken();
        $tokenB = $this->service->generateToken();

        self::assertSame(64, strlen($tokenA));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $tokenA);
        self::assertNotSame($tokenA, $tokenB);
    }

    public function testHashTokenProducesSha256(): void
    {
        $token = 'abc123def456';
        self::assertSame(hash('sha256', $token), $this->service->hashToken($token));
    }

    public function testGenerateForInvitationCreatesFileAndStoresOnlyHash(): void
    {
        $invitation = (new Invitation())
            ->setNomInvite('Mamadou Fall')
            ->setTelephone('+221 77 123 45 67');

        $this->service->generateForInvitation($invitation);

        self::assertSame(64, strlen($invitation->getTokenHash()));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $invitation->getTokenHash());
        self::assertNotNull($invitation->getQrFilename());
        self::assertNotNull($invitation->getQrMimeType());

        $path = $this->service->getQrFilePath($invitation);
        self::assertNotNull($path);
        self::assertFileExists($path);
        self::assertGreaterThan(100, filesize($path));

        // La régénération invalide l'ancien hash et remplace l'ancien fichier.
        $oldHash = $invitation->getTokenHash();
        $oldPath = $path;
        $this->service->generateForInvitation($invitation);

        self::assertNotSame($oldHash, $invitation->getTokenHash());
        self::assertFileDoesNotExist($oldPath);
    }
}
