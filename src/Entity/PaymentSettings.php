<?php

namespace App\Entity;

use App\Repository\PaymentSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Datos bancarios e instrucciones de pago que el admin configura una sola vez y que
 * cada negocio ve en su "Cuenta" al subir su comprobante (junto con su propio
 * `customerNumber` como concepto de referencia). Tabla de una sola fila (`id = 1`), ver
 * `PaymentSettingsRepository::getOrCreate()`.
 */
#[ORM\Entity(repositoryClass: PaymentSettingsRepository::class)]
class PaymentSettings
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id = 1;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $bankName = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $clabe = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $accountHolder = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $instructions = null;

    /** Texto legal de responsabilidad mostrado junto a los datos de pago (ver F4/F8). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $termsText = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getBankName(): ?string
    {
        return $this->bankName;
    }

    public function setBankName(?string $bankName): static
    {
        $this->bankName = $bankName;

        return $this;
    }

    public function getClabe(): ?string
    {
        return $this->clabe;
    }

    public function setClabe(?string $clabe): static
    {
        $this->clabe = $clabe;

        return $this;
    }

    public function getAccountHolder(): ?string
    {
        return $this->accountHolder;
    }

    public function setAccountHolder(?string $accountHolder): static
    {
        $this->accountHolder = $accountHolder;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return $this->instructions;
    }

    public function setInstructions(?string $instructions): static
    {
        $this->instructions = $instructions;

        return $this;
    }

    public function getTermsText(): ?string
    {
        return $this->termsText;
    }

    public function setTermsText(?string $termsText): static
    {
        $this->termsText = $termsText;

        return $this;
    }
}
