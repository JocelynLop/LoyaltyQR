<?php

namespace App\Entity;

use App\Repository\RewardProgramRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entidad que define un programa de recompensas por sellos perteneciente a un negocio.
 *
 * Cada programa genera un `qrToken` único que da lugar a una URL pública (`/p/{token}`)
 * y a un código QR imprimible/descargable para que los clientes se registren u obtengan
 * su tarjeta digital.
 */
#[ORM\Entity(repositoryClass: RewardProgramRepository::class)]
class RewardProgram
{
    /** Identificador único autoincremental del programa. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Negocio propietario del programa de lealtad. */
    #[ORM\ManyToOne(inversedBy: 'rewardPrograms')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Business $business = null;

    /** Nombre público del programa (ej. "Café Frecuente"). */
    #[ORM\Column(length: 255)]
    private ?string $title = null;

    /** Descripción del premio que obtiene el cliente al completar la meta de sellos. */
    #[ORM\Column(length: 255)]
    private ?string $rewardDescription = null;

    /** Cantidad de sellos requeridos para habilitar el canje de la recompensa. */
    #[ORM\Column]
    private ?int $requiredStamps = null;

    /** Indica si el programa está activo y accesible mediante su URL/QR público. */
    #[ORM\Column]
    private ?bool $isActive = null;

    /**
     * Regla de frecuencia diaria:
     * - `false`: permite acumular múltiples sellos el mismo día.
     * - `true`: restringe a máximo 1 sello por día calendario por tarjeta.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $oneStampPerDay = false;

    /** Token único usado en la ruta pública `/p/{token}` y codificado en el QR del programa. */
    #[ORM\Column(length: 64, unique: true)]
    private ?string $qrToken = null;

    public function __construct()
    {
        // Genera el token público único del programa al instanciarlo.
        $this->qrToken = bin2hex(random_bytes(16));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBusiness(): ?Business
    {
        return $this->business;
    }

    public function setBusiness(?Business $business): static
    {
        $this->business = $business;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getRewardDescription(): ?string
    {
        return $this->rewardDescription;
    }

    public function setRewardDescription(string $rewardDescription): static
    {
        $this->rewardDescription = $rewardDescription;

        return $this;
    }

    public function getRequiredStamps(): ?int
    {
        return $this->requiredStamps;
    }

    public function setRequiredStamps(int $requiredStamps): static
    {
        $this->requiredStamps = $requiredStamps;

        return $this;
    }

    public function isActive(): ?bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function isOneStampPerDay(): bool
    {
        return $this->oneStampPerDay;
    }

    public function setOneStampPerDay(bool $oneStampPerDay): static
    {
        $this->oneStampPerDay = $oneStampPerDay;

        return $this;
    }

    public function getQrToken(): ?string
    {
        return $this->qrToken;
    }

    public function setQrToken(string $qrToken): static
    {
        $this->qrToken = $qrToken;

        return $this;
    }
}
