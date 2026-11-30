<?php

namespace App\Entity;

use App\Repository\LiveCodeRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un billet Tick Africa validé pour le direct (créé à sa première saisie).
 * Pour une séance à la demande, il porte aussi son lancement et sa position de lecture.
 */
#[ORM\Entity(repositoryClass: LiveCodeRepository::class)]
#[ORM\Table(name: 'live_code')]
#[ORM\UniqueConstraint(name: 'uniq_live_code_direct_code', columns: ['direct_id', 'code'])]
class LiveCode
{
    /** Avance tolérée entre deux relevés de position, en plus du temps écoulé, en secondes */
    private const MARGE = 5;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Direct pour lequel ce billet a été validé : il n'en ouvre aucun autre */
    #[ORM\ManyToOne]
    private ?Direct $direct;

    /** Code du billet Tick Africa, casse comprise : kR4mNpQ2 */
    #[ORM\Column(length: 64)]
    private string $code;

    /** Porteur et type de billet donnés par Tick Africa, modifiable dans l'administration */
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $label = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstUsedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /** Jeton de l'appareil qui a la main sur ce billet (un seul à la fois). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $claimToken = null;

    /** À la demande : lancement de la séance par le spectateur, début des 24 h */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $seanceLanceeAt = null;

    /** À la demande : point de la vidéo atteint, en secondes. Il ne recule jamais. */
    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    /** À la demande : dernier relevé de position */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $positionAt = null;

    /** À la demande : la vidéo a été vue jusqu'au bout */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $seanceTermineeAt = null;

    public function __construct(Direct $direct, string $code, ?string $label = null)
    {
        $this->direct = $direct;
        $this->code = $code;
        $this->label = $label;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDirect(): ?Direct
    {
        return $this->direct;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): void
    {
        $label = null === $label ? null : trim($label);
        $this->label = '' === $label ? null : mb_substr((string) $label, 0, 160);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFirstUsedAt(): ?\DateTimeImmutable
    {
        return $this->firstUsedAt;
    }

    public function markUsed(\DateTimeImmutable $at): void
    {
        $this->firstUsedAt ??= $at;
        $this->lastSeenAt = $at;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(\DateTimeImmutable $at): void
    {
        $this->lastSeenAt = $at;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function revoke(): void
    {
        $this->revokedAt = new \DateTimeImmutable();
        $this->claimToken = null;
    }

    public function restore(): void
    {
        $this->revokedAt = null;
    }

    public function getSeanceLanceeAt(): ?\DateTimeImmutable
    {
        return $this->seanceLanceeAt;
    }

    /** Démarre les 24 h. Sans effet si la séance l'est déjà. */
    public function lancerSeance(\DateTimeImmutable $at): void
    {
        $this->seanceLanceeAt ??= $at;
        $this->positionAt ??= $at;
    }

    /** Fin de validité de la séance, ou null tant qu'elle n'est pas lancée. */
    public function seanceExpireAt(): ?\DateTimeImmutable
    {
        return $this->seanceLanceeAt?->modify(sprintf('+%d seconds', Direct::DUREE_SEANCE));
    }

    public function isSeanceExpiree(?\DateTimeImmutable $now = null): bool
    {
        $expire = $this->seanceExpireAt();

        return null !== $expire && ($now ?? new \DateTimeImmutable()) >= $expire;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Enregistre la position annoncée par le lecteur : jamais en arrière, et pas plus
     * loin que le temps écoulé depuis le dernier relevé ne le permet.
     */
    public function avancer(int $position, \DateTimeImmutable $now): void
    {
        if (null === $this->positionAt) {
            return; // séance pas encore lancée
        }
        $maximum = $this->position + max(0, $now->getTimestamp() - $this->positionAt->getTimestamp()) + self::MARGE;
        $this->position = max($this->position, min($position, $maximum));
        $this->positionAt = $now;
    }

    public function getSeanceTermineeAt(): ?\DateTimeImmutable
    {
        return $this->seanceTermineeAt;
    }

    public function terminerSeance(\DateTimeImmutable $at): void
    {
        if (null !== $this->seanceLanceeAt) {
            $this->seanceTermineeAt ??= $at;
        }
    }

    public function getClaimToken(): ?string
    {
        return $this->claimToken;
    }

    public function setClaimToken(?string $token): void
    {
        $this->claimToken = $token;
    }
}
