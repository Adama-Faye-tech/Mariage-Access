<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ResultatScan;
use App\Enum\TypeScan;
use App\Repository\HistoriqueScanRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: HistoriqueScanRepository::class)]
#[ORM\Table(name: 'historique_scan')]
#[ORM\Index(name: 'idx_historique_scanned_at', columns: ['scanned_at'])]
#[ORM\Index(name: 'idx_historique_resultat', columns: ['resultat'])]
#[ORM\Index(name: 'idx_historique_type_scan', columns: ['type_scan'])]
class HistoriqueScan
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Invitation::class, inversedBy: 'historiqueScans')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Invitation $invitation = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class, inversedBy: 'scans')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Utilisateur $agent = null;

    /**
     * Empreinte SHA-256 du code scanné (audit sans jamais conserver le jeton en clair).
     */
    #[ORM\Column(length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $tokenHashTente = null;

    #[ORM\Column(length: 20, enumType: TypeScan::class, options: ['default' => 'ENTREE'])]
    private TypeScan $typeScan = TypeScan::ENTREE;

    #[ORM\Column(length: 30, enumType: ResultatScan::class)]
    private ResultatScan $resultat = ResultatScan::INVALIDE;

    #[ORM\Column(length: 255)]
    private string $message = '';

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ipAddress = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userAgent = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $scannedAt;

    public function __construct()
    {
        $this->scannedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getInvitation(): ?Invitation
    {
        return $this->invitation;
    }

    public function setInvitation(?Invitation $invitation): static
    {
        $this->invitation = $invitation;

        return $this;
    }

    public function getAgent(): ?Utilisateur
    {
        return $this->agent;
    }

    public function setAgent(?Utilisateur $agent): static
    {
        $this->agent = $agent;

        return $this;
    }

    public function getTokenHashTente(): ?string
    {
        return $this->tokenHashTente;
    }

    public function setTokenHashTente(?string $tokenHashTente): static
    {
        $this->tokenHashTente = $tokenHashTente;

        return $this;
    }

    public function getTypeScan(): TypeScan
    {
        return $this->typeScan;
    }

    public function setTypeScan(TypeScan $typeScan): static
    {
        $this->typeScan = $typeScan;

        return $this;
    }

    public function getResultat(): ResultatScan
    {
        return $this->resultat;
    }

    public function setResultat(ResultatScan $resultat): static
    {
        $this->resultat = $resultat;

        return $this;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): static
    {
        $this->message = mb_substr($message, 0, 255);

        return $this;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function setIpAddress(?string $ipAddress): static
    {
        $this->ipAddress = $ipAddress !== null ? mb_substr($ipAddress, 0, 45) : null;

        return $this;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = $userAgent !== null ? mb_substr($userAgent, 0, 255) : null;

        return $this;
    }

    public function getScannedAt(): \DateTimeImmutable
    {
        return $this->scannedAt;
    }

    public function setScannedAt(\DateTimeImmutable $scannedAt): static
    {
        $this->scannedAt = $scannedAt;

        return $this;
    }
}
