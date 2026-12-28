<?php

namespace App\Entity;

use App\Repository\BusinessRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Entidad que representa a un negocio (comercio/empresa) registrado en Loyalty QR.
 *
 * Actúa simultáneamente como:
 * 1. Usuario autenticable en el firewall principal de Symfony (`UserInterface`), con
 *    `username` (no el correo) como identificador de acceso — ver `BusinessAuthenticator`.
 * 2. Contenedor raíz del modelo multi-negocio (propietario de programas y tarjetas;
 *    desde que `Customer` dejó de pertenecer a un único negocio, "sus" clientes se
 *    determinan vía `LoyaltyCard.business`, no mediante una relación directa aquí).
 * 3. Configuración visual y de marca (logotipo, colores, estilo de tarjeta, iconos y plantilla de WhatsApp).
 *
 * Alta sin contraseña: el administrador crea el negocio sin fijar ninguna contraseña ni
 * clave temporal (`password`/`recoveryKeyHash` quedan `null`). En su primer intento de
 * acceso (solo con `username`), `BusinessAuthenticator` detecta `!isPasswordSet()` y lo
 * desvía a configurar su contraseña Y su clave de recuperación de 4 caracteres en un
 * mismo paso (`BusinessSecurityController::setup()`). El administrador nunca conoce
 * ninguna de las dos. Si el negocio olvida la clave también, solo el admin puede
 * recuperarlo vía "Reiniciar acceso" (`AdminBusinessController::resetAccess()`), que
 * borra ambas y regresa la cuenta a este mismo estado inicial — nunca genera ni entrega
 * una clave nueva en su lugar.
 */
#[ORM\Entity(repositoryClass: BusinessRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_BUSINESS_USERNAME', fields: ['username'])]
#[ORM\UniqueConstraint(name: 'UNIQ_BUSINESS_CUSTOMER_NUMBER', fields: ['customerNumber'])]
#[UniqueEntity(fields: ['username'], message: 'Ya existe un negocio con ese usuario.')]
class Business implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** Color de marca por defecto ("Azul Real", primer preset de Personalización). */
    public const DEFAULT_PRIMARY_COLOR = '#1e3a8a';

    /** Identificador único autoincremental del negocio. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Usuario de acceso (único en el sistema; identificador de login, lo asigna el admin). */
    #[ORM\Column(length: 180)]
    private ?string $username = null;

    /** Correo electrónico de contacto (opcional; ya NO es el identificador de login). */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    /**
     * Roles de seguridad asignados al negocio en Symfony.
     *
     * @var list<string>
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * Contraseña encriptada con el algoritmo configurado en `security.yaml` (`auto`).
     * `null` mientras el negocio no haya completado su configuración inicial.
     */
    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    /** Nombre comercial visible en el panel, portal de clientes y tarjetas digitales. */
    #[ORM\Column(length: 255)]
    private ?string $businessName = null;

    /** Nombre del propietario o encargado del negocio (dato de contacto, opcional). */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $ownerName = null;

    /** WhatsApp de contacto del negocio (obligatorio): lo usa el admin para soporte/cobranza. */
    #[ORM\Column(length: 20)]
    private ?string $whatsapp = null;

    /**
     * Número de cuenta/cliente único asignado por el sistema al crear el negocio
     * (formato `LQ-00001`), usado como concepto de referencia en transferencias de pago.
     * Se asigna justo después del primer `flush()` (necesita el `id` autoincremental).
     */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $customerNumber = null;

    /** Ruta pública relativa del logotipo subido (ej. `/uploads/logos/biz-3-xxxx.png`). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logoPath = null;

    /**
     * Imagen horizontal de la franja de fotos del estilo de tarjeta `photo` (ver
     * `BrandThemeService::CARD_STYLES`): una foto de producto con los sellos
     * superpuestos encima, en vez de en una cuadrícula aparte. Solo se usa con ese
     * estilo; con cualquier otro queda ignorada aunque el negocio ya la haya subido.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $coverImagePath = null;

    /**
     * Color principal de marca en formato hexadecimal (`#rrggbb`). Nullable porque el
     * admin no lo fija al crear un negocio (es configuración del negocio mismo, ver
     * Personalización); sin valor rige `DEFAULT_PRIMARY_COLOR` vía `getBrandColor()`.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $primaryColor = null;

    /** Color secundario o de acento en formato hexadecimal (opcional). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $secondaryColor = null;

    /** Clave de estilo visual de la tarjeta (`gradient`, `dark`, `light`, `pattern`, `vibrant`). */
    #[ORM\Column(length: 30, options: ['default' => 'gradient'])]
    private string $cardStyle = 'gradient';

    /** Clave del icono SVG usado para los sellos completados (catálogo en `BrandThemeService::STAMP_ICONS`). */
    #[ORM\Column(length: 30, options: ['default' => 'check'])]
    private string $stampIcon = 'check';

    /** Forma geométrica de las casillas de sellos (`circle`, `rounded`, `square`, `pill`). */
    #[ORM\Column(length: 20, options: ['default' => 'circle'])]
    private string $stampShape = 'circle';

    /** Subtítulo o etiqueta breve mostrada encima del nombre del negocio en la tarjeta. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $cardSubtitle = null;

    /** Código de país (lada) por defecto para construir enlaces `wa.me` de WhatsApp (ej. `52`). */
    #[ORM\Column(length: 6, options: ['default' => '52'])]
    private string $whatsappCountryCode = '52';

    /** Plantilla personalizada de WhatsApp para clientes inactivos (admite variables como `{cliente}`, `{sellos}`, etc.). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $whatsappTemplate = null;

    /** Descripción comercial breve mostrada en el portal público del programa. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** Información de contacto o dirección mostrada al pie del portal y listado del cliente. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $contactInfo = null;

    /**
     * Qué tan obligatorios son, en el registro de ESTE negocio, los campos opcionales del
     * cliente (nombre y WhatsApp siempre son obligatorios y no se configuran aquí).
     * Valor de cada uno: `off` (no se pide), `optional` o `required`.
     */
    #[ORM\Column(length: 10, options: ['default' => 'optional'])]
    private string $askEmail = 'optional';

    #[ORM\Column(length: 10, options: ['default' => 'off'])]
    private string $askSex = 'off';

    #[ORM\Column(length: 10, options: ['default' => 'off'])]
    private string $askBirthdate = 'off';

    /** Plan de suscripción asignado (gobierna `programLimit`/`customerLimit` efectivos; ver F5). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Plan $plan = null;

    /**
     * Límite manual de programas activos, usado solo si el negocio no tiene `plan`
     * asignado (compatibilidad con negocios dados de alta antes de los Planes).
     */
    #[ORM\Column(nullable: true)]
    private ?int $programLimit = null;

    /** Límite manual de clientes activos, mismo criterio de respaldo que `programLimit`. */
    #[ORM\Column(nullable: true)]
    private ?int $customerLimit = null;

    /** Fecha de alta del negocio en el sistema. */
    #[ORM\Column]
    private ?\DateTimeImmutable $signupAt = null;

    /** Fecha de baja/desactivación (null mientras el negocio esté activo). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deactivatedAt = null;

    /** Motivo de la baja, capturado por el admin al desactivar. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $deactivationReason = null;

    /** Fecha de vencimiento de la suscripción (null = sin vencimiento gestionado). Pasada esta fecha, el acceso se bloquea. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $subscriptionExpiresAt = null;

    /** Suspensión manual por el administrador, independiente de la fecha de vencimiento. */
    #[ORM\Column(options: ['default' => false])]
    private bool $suspended = false;

    /** Nota libre del administrador sobre este negocio (acuerdos de pago, observaciones, etc.). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $adminNotes = null;

    /**
     * Nombre de archivo del comprobante de pago subido por el negocio, dentro de
     * `%app.payment_proofs_dir%` (fuera de `public/`; el admin lo abre por
     * `/admin/suscripciones/{id}/comprobante`). Ya no es una URL pública.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $paymentProofPath = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paymentProofUploadedAt = null;

    /** `none` (sin comprobante pendiente), `pending`, `approved` o `rejected`. */
    #[ORM\Column(length: 10, options: ['default' => 'none'])]
    private string $paymentProofStatus = 'none';

    /** Motivo capturado por el admin al rechazar el comprobante. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $paymentRejectionReason = null;

    /**
     * Hash (`password_hash`, independiente del hasher de Symfony) de la clave de
     * recuperación de 4 caracteres que el propio negocio elige en su configuración
     * inicial. Nunca la ve ni la genera el administrador.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $recoveryKeyHash = null;

    /** Intentos fallidos consecutivos al usar la clave de recuperación (se reinicia al acertar). */
    #[ORM\Column(options: ['default' => 0])]
    private int $failedKeyAttempts = 0;

    /** `true` tras 5 intentos fallidos de clave: bloquea la recuperación hasta que el admin reinicie el acceso. */
    #[ORM\Column(options: ['default' => false])]
    private bool $accountLocked = false;

    /**
     * Programas de recompensa creados por este negocio.
     *
     * @var Collection<int, RewardProgram>
     */
    // EXTRA_LAZY: `->count()` hace un COUNT en SQL en vez de cargar toda la colección.
    #[ORM\OneToMany(targetEntity: RewardProgram::class, mappedBy: 'business', fetch: 'EXTRA_LAZY')]
    private Collection $rewardPrograms;

    /**
     * Tarjetas de lealtad emitidas bajo este negocio.
     *
     * @var Collection<int, LoyaltyCard>
     */
    #[ORM\OneToMany(targetEntity: LoyaltyCard::class, mappedBy: 'business', fetch: 'EXTRA_LAZY')]
    private Collection $loyaltyCards;

    public function __construct()
    {
        $this->rewardPrograms = new ArrayCollection();
        $this->loyaltyCards = new ArrayCollection();
        $this->signupAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->username;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_BUSINESS';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /** `false` para un negocio recién creado: `BusinessAuthenticator` lo desvía a configurar su cuenta. */
    public function isPasswordSet(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0" . self::class . "\0password"] = hash('crc32c', (string) $this->password);

        return $data;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
        // @deprecated, to be removed when upgrading to Symfony 8
    }

    public function getBusinessName(): ?string
    {
        return $this->businessName;
    }

    public function setBusinessName(string $businessName): static
    {
        $this->businessName = $businessName;

        return $this;
    }

    public function getOwnerName(): ?string
    {
        return $this->ownerName;
    }

    public function setOwnerName(?string $ownerName): static
    {
        $this->ownerName = $ownerName;

        return $this;
    }

    public function getWhatsapp(): ?string
    {
        return $this->whatsapp;
    }

    public function setWhatsapp(string $whatsapp): static
    {
        $this->whatsapp = $whatsapp;

        return $this;
    }

    public function getCustomerNumber(): ?string
    {
        return $this->customerNumber;
    }

    public function setCustomerNumber(?string $customerNumber): static
    {
        $this->customerNumber = $customerNumber;

        return $this;
    }

    public function getLogoPath(): ?string
    {
        return $this->logoPath;
    }

    public function setLogoPath(?string $logoPath): static
    {
        $this->logoPath = $logoPath;

        return $this;
    }

    public function getCoverImagePath(): ?string
    {
        return $this->coverImagePath;
    }

    public function setCoverImagePath(?string $coverImagePath): static
    {
        $this->coverImagePath = $coverImagePath;

        return $this;
    }

    public function getPrimaryColor(): ?string
    {
        return $this->primaryColor;
    }

    public function setPrimaryColor(?string $primaryColor): static
    {
        $this->primaryColor = $primaryColor;

        return $this;
    }

    public function getSecondaryColor(): ?string
    {
        return $this->secondaryColor;
    }

    /**
     * Color principal EFECTIVO: el que eligió el negocio o, si no eligió (o es inválido),
     * `DEFAULT_PRIMARY_COLOR`. Es la ÚNICA fuente del color por defecto: la vista previa de
     * Personalización, el portal del cliente, la PWA y su icono lo usan, así nunca difieren.
     */
    public function getBrandColor(): string
    {
        return self::isValidHexColor($this->primaryColor) ? $this->primaryColor : self::DEFAULT_PRIMARY_COLOR;
    }

    /** Color secundario EFECTIVO: el elegido o, si no hay, el mismo principal (degradado plano). */
    public function getBrandSecondaryColor(): string
    {
        return self::isValidHexColor($this->secondaryColor) ? $this->secondaryColor : $this->getBrandColor();
    }

    /** Acepta solo `#rrggbb` (lo que guarda Personalización); cualquier otra cosa cae al color por defecto. */
    private static function isValidHexColor(?string $hex): bool
    {
        return $hex !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1;
    }

    public function setSecondaryColor(?string $secondaryColor): static
    {
        $this->secondaryColor = $secondaryColor;

        return $this;
    }

    public function getCardStyle(): string
    {
        return $this->cardStyle ?: 'gradient';
    }

    public function setCardStyle(string $cardStyle): static
    {
        $this->cardStyle = $cardStyle;

        return $this;
    }

    public function getStampIcon(): string
    {
        return $this->stampIcon ?: 'check';
    }

    public function setStampIcon(string $stampIcon): static
    {
        $this->stampIcon = $stampIcon;

        return $this;
    }

    public function getStampShape(): string
    {
        return $this->stampShape ?: 'circle';
    }

    public function setStampShape(string $stampShape): static
    {
        $this->stampShape = $stampShape;

        return $this;
    }

    public function getCardSubtitle(): ?string
    {
        return $this->cardSubtitle;
    }

    public function setCardSubtitle(?string $cardSubtitle): static
    {
        $this->cardSubtitle = $cardSubtitle;

        return $this;
    }

    public function getWhatsappCountryCode(): string
    {
        return $this->whatsappCountryCode ?: '52';
    }

    public function setWhatsappCountryCode(string $whatsappCountryCode): static
    {
        $this->whatsappCountryCode = $whatsappCountryCode;

        return $this;
    }

    public function getWhatsappTemplate(): ?string
    {
        return $this->whatsappTemplate;
    }

    public function setWhatsappTemplate(?string $whatsappTemplate): static
    {
        $this->whatsappTemplate = $whatsappTemplate;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getContactInfo(): ?string
    {
        return $this->contactInfo;
    }

    public function setContactInfo(?string $contactInfo): static
    {
        $this->contactInfo = $contactInfo;

        return $this;
    }

    /** @return 'off'|'optional'|'required' */
    public function getAskEmail(): string
    {
        return $this->askEmail;
    }

    public function setAskEmail(string $askEmail): static
    {
        $this->askEmail = in_array($askEmail, ['off', 'optional', 'required'], true) ? $askEmail : 'optional';

        return $this;
    }

    /** @return 'off'|'optional'|'required' */
    public function getAskSex(): string
    {
        return $this->askSex;
    }

    public function setAskSex(string $askSex): static
    {
        $this->askSex = in_array($askSex, ['off', 'optional', 'required'], true) ? $askSex : 'off';

        return $this;
    }

    /** @return 'off'|'optional'|'required' */
    public function getAskBirthdate(): string
    {
        return $this->askBirthdate;
    }

    public function setAskBirthdate(string $askBirthdate): static
    {
        $this->askBirthdate = in_array($askBirthdate, ['off', 'optional', 'required'], true) ? $askBirthdate : 'off';

        return $this;
    }

    public function getPlan(): ?Plan
    {
        return $this->plan;
    }

    public function setPlan(?Plan $plan): static
    {
        $this->plan = $plan;

        return $this;
    }

    /** Límite de programas activos EFECTIVO: el del plan si tiene uno asignado, si no el manual heredado. */
    public function getProgramLimit(): ?int
    {
        return $this->plan !== null ? $this->plan->getProgramLimit() : $this->programLimit;
    }

    public function setProgramLimit(?int $programLimit): static
    {
        $this->programLimit = $programLimit;

        return $this;
    }

    /** Límite de clientes activos EFECTIVO: el del plan si tiene uno asignado, si no el manual heredado. */
    public function getCustomerLimit(): ?int
    {
        return $this->plan !== null ? $this->plan->getCustomerLimit() : $this->customerLimit;
    }

    public function setCustomerLimit(?int $customerLimit): static
    {
        $this->customerLimit = $customerLimit;

        return $this;
    }

    public function getSignupAt(): ?\DateTimeImmutable
    {
        return $this->signupAt;
    }

    public function setSignupAt(\DateTimeImmutable $signupAt): static
    {
        $this->signupAt = $signupAt;

        return $this;
    }

    public function getDeactivatedAt(): ?\DateTimeImmutable
    {
        return $this->deactivatedAt;
    }

    public function getDeactivationReason(): ?string
    {
        return $this->deactivationReason;
    }

    public function setDeactivation(?\DateTimeImmutable $deactivatedAt, ?string $reason): static
    {
        $this->deactivatedAt = $deactivatedAt;
        $this->deactivationReason = $reason;

        return $this;
    }

    public function getSubscriptionExpiresAt(): ?\DateTimeImmutable
    {
        return $this->subscriptionExpiresAt;
    }

    public function setSubscriptionExpiresAt(?\DateTimeImmutable $subscriptionExpiresAt): static
    {
        $this->subscriptionExpiresAt = $subscriptionExpiresAt;

        return $this;
    }

    public function isSuspended(): bool
    {
        return $this->suspended;
    }

    public function setSuspended(bool $suspended): static
    {
        $this->suspended = $suspended;

        return $this;
    }

    public function getAdminNotes(): ?string
    {
        return $this->adminNotes;
    }

    public function setAdminNotes(?string $adminNotes): static
    {
        $this->adminNotes = $adminNotes;

        return $this;
    }

    public function getPaymentProofPath(): ?string
    {
        return $this->paymentProofPath;
    }

    public function getPaymentProofUploadedAt(): ?\DateTimeImmutable
    {
        return $this->paymentProofUploadedAt;
    }

    public function getPaymentProofStatus(): string
    {
        return $this->paymentProofStatus;
    }

    public function getPaymentRejectionReason(): ?string
    {
        return $this->paymentRejectionReason;
    }

    public function setPaymentProof(?string $path, ?\DateTimeImmutable $uploadedAt): static
    {
        $this->paymentProofPath = $path;
        $this->paymentProofUploadedAt = $uploadedAt;
        $this->paymentProofStatus = $path !== null ? 'pending' : 'none';
        $this->paymentRejectionReason = null;

        return $this;
    }

    public function markPaymentApproved(): static
    {
        $this->paymentProofStatus = 'approved';
        $this->paymentRejectionReason = null;

        return $this;
    }

    public function markPaymentRejected(?string $reason): static
    {
        $this->paymentProofStatus = 'rejected';
        $this->paymentRejectionReason = $reason;

        return $this;
    }

    public function getRecoveryKeyHash(): ?string
    {
        return $this->recoveryKeyHash;
    }

    public function setRecoveryKeyHash(?string $recoveryKeyHash): static
    {
        $this->recoveryKeyHash = $recoveryKeyHash;

        return $this;
    }

    /** `true` una vez que el negocio fijó contraseña Y clave de recuperación (configuración inicial completa). */
    public function isSetupComplete(): bool
    {
        return $this->isPasswordSet() && $this->recoveryKeyHash !== null;
    }

    public function getFailedKeyAttempts(): int
    {
        return $this->failedKeyAttempts;
    }

    public function setFailedKeyAttempts(int $failedKeyAttempts): static
    {
        $this->failedKeyAttempts = $failedKeyAttempts;

        return $this;
    }

    public function isAccountLocked(): bool
    {
        return $this->accountLocked;
    }

    public function setAccountLocked(bool $accountLocked): static
    {
        $this->accountLocked = $accountLocked;

        return $this;
    }

    /**
     * Reinicia por completo el acceso del negocio (acción del admin "Reiniciar acceso"):
     * borra contraseña y clave, limpia el contador de intentos y el bloqueo, y lo regresa
     * al estado de "primera vez" sin que el admin llegue a conocer ninguna credencial.
     */
    public function resetAccess(): static
    {
        $this->password = null;
        $this->recoveryKeyHash = null;
        $this->failedKeyAttempts = 0;
        $this->accountLocked = false;

        return $this;
    }

    /**
     * Indica si el acceso del negocio está bloqueado: suspensión manual del administrador
     * o suscripción vencida. Se usa tanto al autenticar (`BusinessUserChecker`) como en
     * requests ya en sesión (`BusinessAccessSubscriber`), para que una suspensión a mitad
     * de sesión también corte el acceso.
     */
    public function isAccessBlocked(): bool
    {
        if ($this->suspended) {
            return true;
        }

        return $this->subscriptionExpiresAt !== null && $this->subscriptionExpiresAt < new \DateTimeImmutable();
    }

    /**
     * Indica si la suscripción vence dentro de los próximos `$days` días (sin haber vencido ya),
     * para mostrar el aviso preventivo en el dashboard antes de que se bloquee el acceso.
     */
    public function isExpiringSoon(int $days = 7): bool
    {
        if ($this->subscriptionExpiresAt === null) {
            return false;
        }

        $now = new \DateTimeImmutable();
        if ($this->subscriptionExpiresAt < $now) {
            return false;
        }

        return $this->subscriptionExpiresAt <= $now->modify("+{$days} days");
    }

    /**
     * @return Collection<int, RewardProgram>
     */
    public function getRewardPrograms(): Collection
    {
        return $this->rewardPrograms;
    }

    public function addRewardProgram(RewardProgram $rewardProgram): static
    {
        if (!$this->rewardPrograms->contains($rewardProgram)) {
            $this->rewardPrograms->add($rewardProgram);
            $rewardProgram->setBusiness($this);
        }

        return $this;
    }

    public function removeRewardProgram(RewardProgram $rewardProgram): static
    {
        if ($this->rewardPrograms->removeElement($rewardProgram)) {
            // set the owning side to null (unless already changed)
            if ($rewardProgram->getBusiness() === $this) {
                $rewardProgram->setBusiness(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, LoyaltyCard>
     */
    public function getLoyaltyCards(): Collection
    {
        return $this->loyaltyCards;
    }

    public function addLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if (!$this->loyaltyCards->contains($loyaltyCard)) {
            $this->loyaltyCards->add($loyaltyCard);
            $loyaltyCard->setBusiness($this);
        }

        return $this;
    }

    public function removeLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if ($this->loyaltyCards->removeElement($loyaltyCard)) {
            // set the owning side to null (unless already changed)
            if ($loyaltyCard->getBusiness() === $this) {
                $loyaltyCard->setBusiness(null);
            }
        }

        return $this;
    }
}
