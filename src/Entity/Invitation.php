<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EtatPresence;
use App\Enum\StatutInvitation;
use App\Repository\InvitationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: InvitationRepository::class)]
#[ORM\Table(name: 'invitation')]
#[ORM\UniqueConstraint(name: 'uniq_invitation_token_hash', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_invitation_code_public', columns: ['code_public'])]
#[ORM\Index(name: 'idx_invitation_nom', columns: ['nom_invite'])]
#[ORM\Index(name: 'idx_invitation_telephone', columns: ['telephone'])]
#[ORM\Index(name: 'idx_invitation_statut', columns: ['statut'])]
#[ORM\Index(name: 'idx_invitation_etat_presence', columns: ['etat_presence'])]
#[ORM\Index(name: 'idx_invitation_dossier', columns: ['dossier'])]
class Invitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, unique: true)]
    private string $codePublic = '';

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank(message: 'Le nom de l\'invité est obligatoire.')]
    #[Assert\Length(min: 2, max: 150, minMessage: 'Le nom doit contenir au moins {{ limit }} caractères.')]
    private string $nomInvite = '';

    #[ORM\Column(length: 30, nullable: true)]
    #[Assert\Length(max: 30)]
    #[Assert\Regex(
        pattern: '/^[0-9+\-\s().]{6,30}$/',
        message: 'Le numéro de téléphone ne semble pas valide.'
    )]
    private ?string $telephone = null;

    #[ORM\Column(length: 60, nullable: true)]
    #[Assert\Length(max: 60)]
    private ?string $tableLabel = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $dossier = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $note = null;

    /**
     * Empreinte SHA-256 hexadécimale (64 caractères) du jeton aléatoire.
     * Le jeton brut n'est JAMAIS stocké en base de données.
     */
    #[ORM\Column(length: 64, unique: true, options: ['fixed' => true])]
    private string $tokenHash = '';

    /**
     * Nom du fichier QR généré dans var/qrcodes/ (hors dossier public/).
     */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $qrFilename = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $qrMimeType = null;

    #[ORM\Column(length: 20, enumType: StatutInvitation::class, options: ['default' => 'NON_UTILISEE'])]
    private StatutInvitation $statut = StatutInvitation::NON_UTILISEE;

    #[ORM\Column(length: 20, enumType: EtatPresence::class, options: ['default' => 'ABSENT'])]
    private EtatPresence $etatPresence = EtatPresence::ABSENT;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastEntryAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastExitAt = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class, inversedBy: 'invitationsCreees')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Utilisateur $createdBy = null;

    /** @var Collection<int, HistoriqueScan> */
    #[ORM\OneToMany(targetEntity: HistoriqueScan::class, mappedBy: 'invitation')]
    #[ORM\OrderBy(['scannedAt' => 'DESC'])]
    private Collection $historiqueScans;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->statut = StatutInvitation::NON_UTILISEE;
        $this->etatPresence = EtatPresence::ABSENT;
        $this->codePublic = self::generateCodePublic();
        $this->historiqueScans = new ArrayCollection();
    }

    public static function generateCodePublic(): string
    {
        $bytes = strtoupper(bin2hex(random_bytes(4)));

        return sprintf('MA-%s-%s', substr($bytes, 0, 4), substr($bytes, 4, 4));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCodePublic(): string
    {
        return $this->codePublic;
    }

    public function setCodePublic(string $codePublic): static
    {
        $this->codePublic = $codePublic;

        return $this;
    }

    public function getNomInvite(): string
    {
        return $this->nomInvite;
    }

    public function setNomInvite(string $nomInvite): static
    {
        $this->nomInvite = trim($nomInvite);
        $this->touch();

        return $this;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): static
    {
        $clean = $telephone !== null ? trim($telephone) : null;
        $this->telephone = $clean === '' ? null : $clean;
        $this->touch();

        return $this;
    }

    /**
     * Retourne un numéro formaté pour WhatsApp (indicatif Sénégal +221 si numéro local 9 chiffres).
     */
    public function getWhatsappNumber(): ?string
    {
        if ($this->telephone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $this->telephone) ?? '';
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

    public function getTableLabel(): ?string
    {
        return $this->tableLabel;
    }

    public function setTableLabel(?string $tableLabel): static
    {
        $clean = $tableLabel !== null ? trim($tableLabel) : null;
        $this->tableLabel = $clean === '' ? null : $clean;
        $this->touch();

        return $this;
    }

    public function getDossier(): ?string
    {
        return $this->dossier;
    }

    public function setDossier(?string $dossier): static
    {
        $clean = $dossier !== null ? trim($dossier) : null;
        $this->dossier = $clean === '' ? null : $clean;
        $this->touch();

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $clean = $note !== null ? trim($note) : null;
        $this->note = $clean === '' ? null : $clean;
        $this->touch();

        return $this;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function setTokenHash(string $tokenHash): static
    {
        $this->tokenHash = strtolower($tokenHash);
        $this->touch();

        return $this;
    }

    public function getQrFilename(): ?string
    {
        return $this->qrFilename;
    }

    public function setQrFilename(?string $qrFilename): static
    {
        $this->qrFilename = $qrFilename;
        $this->touch();

        return $this;
    }

    public function getQrMimeType(): ?string
    {
        return $this->qrMimeType;
    }

    public function setQrMimeType(?string $qrMimeType): static
    {
        $this->qrMimeType = $qrMimeType;

        return $this;
    }

    public function getStatut(): StatutInvitation
    {
        return $this->statut;
    }

    public function setStatut(StatutInvitation $statut): static
    {
        $this->statut = $statut;
        $this->touch();

        return $this;
    }

    public function getEtatPresence(): EtatPresence
    {
        return $this->etatPresence;
    }

    public function setEtatPresence(EtatPresence $etatPresence): static
    {
        $this->etatPresence = $etatPresence;
        $this->touch();

        return $this;
    }

    public function getLastEntryAt(): ?\DateTimeImmutable
    {
        return $this->lastEntryAt;
    }

    public function setLastEntryAt(?\DateTimeImmutable $lastEntryAt): static
    {
        $this->lastEntryAt = $lastEntryAt;
        $this->touch();

        return $this;
    }

    public function getLastExitAt(): ?\DateTimeImmutable
    {
        return $this->lastExitAt;
    }

    public function setLastExitAt(?\DateTimeImmutable $lastExitAt): static
    {
        $this->lastExitAt = $lastExitAt;
        $this->touch();

        return $this;
    }

    public function isPresent(): bool
    {
        return $this->etatPresence === EtatPresence::PRESENT;
    }

    public function isExited(): bool
    {
        return $this->etatPresence === EtatPresence::SORTI;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function setUsedAt(?\DateTimeImmutable $usedAt): static
    {
        $this->usedAt = $usedAt;
        $this->touch();

        return $this;
    }

    public function getCreatedBy(): ?Utilisateur
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?Utilisateur $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    /** @return Collection<int, HistoriqueScan> */
    public function getHistoriqueScans(): Collection
    {
        return $this->historiqueScans;
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function isRevoked(): bool
    {
        return $this->statut === StatutInvitation::REVOQUEE;
    }

    public function isUsed(): bool
    {
        return $this->statut === StatutInvitation::UTILISEE;
    }

    public function isPending(): bool
    {
        return $this->statut === StatutInvitation::NON_UTILISEE;
    }
}
