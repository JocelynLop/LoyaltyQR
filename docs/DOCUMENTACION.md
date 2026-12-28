# Documentación Técnica del Proyecto — Loyalty QR

**Última actualización:** 28 de diciembre de 2026  
**Framework:** Symfony 7.4 · PHP >= 8.2 · Doctrine ORM 3.8 · MariaDB/MySQL  
**Zona horaria configurada:** `America/Mexico_City` (`src/Kernel.php`)  
**Suite de pruebas:** PHPUnit 11.5 (`151 tests, 798 assertions` en verde)

---

## Índice

1. [¿Qué es Loyalty QR y qué problema resuelve?](#1-qué-es-loyalty-qr-y-qué-problema-resuelve)
2. [Arquitectura general y estructura de archivos](#2-arquitectura-general-y-estructura-de-archivos)
3. [Modelo de datos y migraciones](#3-modelo-de-datos-y-migraciones)
4. [Mapa completo de rutas (Endpoints HTTP)](#4-mapa-completo-de-rutas-endpoints-http)
5. [Cómo funciona cada módulo (Flujos paso a paso)](#5-cómo-funciona-cada-módulo-flujos-paso-a-paso)
6. [Servicios, extensiones y frontend (Twig, JS y CSS)](#6-servicios-extensiones-y-frontend-twig-js-y-css)
7. [Seguridad, concurrencia y medidas anti-fraude](#7-seguridad-concurrencia-y-medidas-anti-fraude)
8. [¿Dónde nos quedamos? (Estado actual del proyecto)](#8-dónde-nos-quedamos-estado-actual-del-proyecto)
9. [Pendientes, deuda técnica detectada y hoja de ruta recomendada](#9-pendientes-deuda-técnica-detectada-y-hoja-de-ruta-recomendada)

---

## 1. ¿Qué es Loyalty QR y qué problema resuelve?

**Loyalty QR** es una plataforma web **multi-negocio** para digitalizar tarjetas de lealtad por sellos (por ejemplo, *"junta 10 sellos y gana 1 café gratis"*). Permite que comercios locales entreguen tarjetas digitales a sus clientes sin necesidad de instalar una aplicación de tiendas móviles (incluyendo instalación directa a pantalla de inicio como PWA con la marca de cada negocio).

### Actores del sistema
1. **Negocio (`Business`, `ROLE_BUSINESS`)**: comercio dado de alta desde el panel de administración. Configura su propia contraseña y clave de recuperación de 4 caracteres, crea y edita programas de recompensa, personaliza la apariencia de sus tarjetas con autoguardado y vista previa fiel, descarga QR en PNG, otorga sellos, verifica y canjea premios con código de 6 dígitos por WhatsApp, consulta su cartera de clientes clasificados por antigüedad (`Nuevo` / `Frecuente` / `Leal`), revisa analíticas Chart.js y reactiva inactivos por WhatsApp.
2. **Cliente final (`Customer`, `ROLE_CUSTOMER`)**: persona con identidad global (teléfono único en el sistema) y **sin contraseña**. Se registra escaneando el QR de un programa (`/p/{token}`), mantiene su sesión mediante cookie de dispositivo recordado (180 días) y puede volver a entrar desde cualquier dispositivo en `/acceso` con su **nombre completo + correo o teléfono**. En `/mi-tarjeta` consulta todos los negocios y tarjetas donde está inscrito.
3. **Administrador (`AdminUser`, `ROLE_ADMIN`)**: opera en el panel separado `/admin` (firewall independiente). Da de alta, edita, suspende o reinicia acceso de negocios, administra planes de suscripción, aprueba o rechaza comprobantes de pago manuales y edita los datos bancarios mostrados a los negocios.

### Principio clave de diseño: cliente global con tarjetas aisladas por negocio
- `Customer` es global (teléfono único en todo el sistema, correo opcional único).
- `LoyaltyCard` (con `business_id`, `customer_id` y `program_id`) es la entidad que vincula a un cliente con un comercio y un programa específico.
- **Aislamiento estricto del lado negocio**: ningún comercio puede ver tarjetas, transacciones, datos de antigüedad ni fichas de clientes que no tengan al menos una tarjeta emitida por ese mismo comercio. Incluso la clasificación `Nuevo` / `Frecuente` / `Leal` se calcula estrictamente con las fechas de actividad del cliente **dentro de cada negocio**.
- **Unificación del lado cliente**: al entrar a `/mi-tarjeta`, el cliente ve agrupados todos los comercios donde participa y sus tarjetas listas para usar o canjear.

---

## 2. Arquitectura general y estructura de archivos

La aplicación sigue el patrón MVC de Symfony con separación por capas (Controladores, Entidades, Repositorios, Servicios, Seguridad, Comandos CLI, Event Subscribers, Extensiones Twig y activos estáticos en `public/`):

```text
c:\xampp\htdocs\loyalty_qr\
├── config/
│   ├── packages/
│   │   ├── framework.yaml           # Proxy de confianza (cloudflared/ngrok), sesiones, CSRF
│   │   ├── security.yaml            # Firewalls `admin` y `main` (cadena Business + Customer)
│   │   ├── rate_limiter.yaml        # `customer_login` (5 fallos / 15 min por IP + cuenta) y `customer_login_ip` (20 fallos / 15 min por IP) para `/acceso` y `/p/{token}`, vía `CustomerLoginThrottle`; `redeem_code_generation` (5 códigos / 15 min por tarjeta)
│   │   ├── doctrine.yaml            # Configuración ORM
│   │   └── ...                      # Twig, validator, mailer, messenger, asset_mapper
│   └── services.yaml                # Autowiring y autoconfiguración de `App\`
├── docs/
│   └── DOCUMENTACION.md             # Este documento
├── migrations/                      # 16 migraciones Doctrine (esquema completo hasta 2026-12-27)
├── public/
│   ├── css/
│   │   ├── app-base.css             # Tokens `--lq-*`, modo oscuro, modales, pestañas, validación pw, banner PWA
│   │   ├── admin.css                # Panel `/admin/*` y vistas compartidas de gestión
│   │   ├── analytics.css            # Gráficas de `/dashboard/analiticas`
│   │   ├── customer-portal.css      # Vistas de cliente, tarjeta digital, barra Modo negocio y verificación de canje
│   │   ├── dashboard.css            # Panel `/dashboard/*`, pills de nivel de cliente y modal de canje
│   │   ├── legal.css                # Vistas `/terminos` y `/privacidad`
│   │   ├── login.css                # `/login`, `/acceso`, `/admin/login`, recuperación y configuración inicial
│   │   └── program-new.css          # `/program/new` y `/program/{id}/edit`
│   ├── js/
│   │   ├── app-base.js              # Tema claro/oscuro, modales genéricos, pestañas, toggle y checklist de contraseña, selector de archivo y campos de teléfono `[data-phone-input]`
│   │   ├── analytics.js             # Gráficas Chart.js en `/dashboard/analiticas` con soporte dark mode
│   │   ├── customer-portal.js       # Copiar enlace de tarjeta
│   │   ├── dashboard.js             # Copiar QR, filtros, WhatsApp, personalización con autoguardado, cámara QR y polling live
│   │   ├── login.js                 # Bloqueo anti doble envío en pantallas de acceso
│   │   ├── program-new.js           # Bloqueo anti doble envío al crear/editar programa
│   │   ├── redeem-verification.js   # Verificación de canje por código WhatsApp (5 min) en modal e inline
│   │   └── vendor/chart.umd.min.js  # Chart.js 4.4.9 vendorizado (sin CDN)
│   ├── icons/                       # Iconos PWA genéricos de respaldo (`icon-192.png`, `icon-512.png`)
│   ├── sw.js                        # Service worker mínimo (app-shell + `offline.html`)
│   ├── offline.html                 # Página de respaldo sin conexión
│   └── uploads/{logos,covers}/      # Logos y portadas públicos de negocios (ignorados en Git salvo `.gitkeep`)
├── src/
│   ├── Kernel.php                   # Fija zona horaria `America/Mexico_City`
│   ├── Command/
│   │   └── CreateAdminCommand.php   # CLI `app:admin:create` para alta o reset de administrador
│   ├── Controller/
│   │   ├── Admin/
│   │   │   ├── AdminAccountController.php       # `/admin/cuenta`
│   │   │   ├── AdminBusinessController.php      # CRUD, suspensión, reinicio de acceso y borrado de negocios
│   │   │   ├── AdminPlanController.php          # CRUD y retiro de planes de suscripción
│   │   │   ├── AdminSecurityController.php      # `/admin/login`, `/admin/logout`, `/admin/configurar-password`
│   │   │   └── SubscriptionController.php       # Pagos manuales y datos bancarios
│   │   ├── Business/
│   │   │   ├── AnalyticsController.php          # `/dashboard/analiticas`
│   │   │   ├── BusinessAccountController.php    # `/dashboard/cuenta` (cuenta + pestaña suscripción)
│   │   │   ├── BusinessSecurityController.php   # `/negocio/configurar` y `/negocio/recuperar`
│   │   │   ├── CustomerController.php           # `/dashboard/clientes`, configuración de registro y ficha individual
│   │   │   └── CustomerLinkController.php       # Ruta legada `/dashboard/vincular-cliente` (redirige a clientes)
│   │   ├── BusinessDashboardController.php      # Resumen, programas, live-data, personalización, movimientos, inactivos, escáner, sellos y canjes
│   │   ├── CustomerAuthController.php           # `/acceso` (nombre + correo/teléfono) y redirecciones legadas
│   │   ├── CustomerPortalController.php         # `/p/{token}`, `/mi-tarjeta`, `/negocio/{id}/cliente`, `/tarjeta/{cardToken}` e historial
│   │   ├── HomeController.php                   # `/` (redirección según rol/sesión)
│   │   ├── LegalController.php                  # `/terminos` y `/privacidad`
│   │   ├── PwaController.php                    # Manifest e iconos PWA dinámicos por negocio
│   │   ├── RegistrationController.php           # `/register` (cerrado; redirige a `/login`)
│   │   ├── RewardProgramController.php          # Crear, editar, archivar, regla 1/día y descarga QR PNG
│   │   └── SecurityController.php               # `/login`, `/logout`, `/negocio/suspendido`
│   ├── Entity/                      # AdminUser, Business, Customer, CustomerDevice, LoyaltyCard, PaymentSettings, Plan, RewardProgram, StampTransaction
│   ├── EventSubscriber/             # BusinessAccessSubscriber, CustomerLogoutSubscriber, PublicUrlSubscriber
│   ├── Form/                        # AdminBusinessType
│   ├── Repository/                  # Un repositorio por entidad (9 repositorios)
│   ├── Resources/fonts/             # `PlusJakartaSans-Variable.ttf` (OFL) para iconos PWA con iniciales
│   ├── Security/                    # AdminAuthenticator, BusinessAuthenticator, BusinessUserChecker, CustomerDeviceAuthenticator, BusinessAreaAccessDeniedHandler + excepciones PasswordNotSet
│   ├── Service/
│   │   ├── BrandThemeService.php                # Catálogos de marca, contraste YIQ y payloads WhatsApp (inactivos + código de canje)
│   │   ├── CustomerDeviceService.php            # Emisión y revocación de cookie `lq_customer_device` (180 días)
│   │   ├── CustomerLoginThrottle.php            # Límite anti-abuso de `/acceso` y `/p/{token}` (solo intentos fallidos)
│   │   ├── CustomerLoyaltyTierService.php       # Clasificación por negocio: Nuevo (<1m), Frecuente (1-2m), Leal (3+m)
│   │   ├── PublicUrlService.php                 # Resolución y caché del origen público (túnel/dominio)
│   │   ├── PwaIconService.php                   # Generación PNG 192/512 por negocio vía GD + ETag
│   │   └── QrCodeService.php                    # QR SVG Data URI y PNG descargable vía GD
│   ├── Twig/
│   │   └── BrandExtension.php                   # `lq_stamp_icon_svg`, `lq_brand_catalog`, `lq_on_brand_color`
│   └── Util/
│       └── PhoneNumber.php                      # Teléfonos de México: únicamente 10 dígitos sin código de país (`isValid` al guardar, `normalize` al buscar)
├── templates/                       # admin/, business/ (incl. `_redeem_modal.html.twig`), customer/, legal/, program/, security/, compartidas en raíz
└── tests/
    ├── Functional/                  # 10 suites WebTestCase (AdminPanel, AdminSubscription, BusinessAnalytics, BusinessClientsAndPrograms, BusinessCustomization, CriticalFlows, CustomerAccess, LegalPages, PwaPersonalization, UnifiedLogin)
    └── Unit/                        # BrandThemeServiceTest, CustomerLoyaltyTierServiceTest
```

---

## 3. Modelo de datos y migraciones

### Diagrama Entidad-Relación (ER)

> `Customer` tiene identidad global por teléfono y sin contraseña. `LoyaltyCard` une negocio, cliente y programa, y concentra los tokens/códigos de canje (`reward_token`, `redeem_code`, `redeem_code_expires_at`). Las antiguas tablas `customer_magic_link` y `customer_link_request` fueron eliminadas en la migración `Version20261217190000`.

```mermaid
erDiagram
    BUSINESS ||--o{ REWARD_PROGRAM : "crea"
    BUSINESS ||--o{ LOYALTY_CARD : "emite"
    BUSINESS }o--|| PLAN : "suscrito a (opcional)"
    CUSTOMER ||--o{ LOYALTY_CARD : "es titular (en N negocios)"
    CUSTOMER ||--o{ CUSTOMER_DEVICE : "dispositivos recordados"
    REWARD_PROGRAM ||--o{ LOYALTY_CARD : "rige reglas"
    LOYALTY_CARD ||--o{ STAMP_TRANSACTION : "registra historial"

    BUSINESS {
        int id PK
        string username UK "identificador de login"
        string email UK "opcional, contacto"
        json roles
        string password "nullable hasta primer setup"
        string business_name
        string owner_name
        string whatsapp
        string customer_number UK "LQ-00001"
        string logo_path
        string cover_image_path "estilo tarjeta photo"
        string primary_color
        string secondary_color
        string card_style "gradient|dark|light|pattern|vibrant|photo"
        string stamp_icon
        string stamp_shape
        string card_subtitle
        string whatsapp_country_code
        text whatsapp_template
        text description
        string contact_info
        string ask_email "off|optional|required"
        string ask_sex "off|optional|required"
        string ask_birthdate "off|optional|required"
        int plan_id FK "nullable"
        int program_limit "respaldo sin plan"
        int customer_limit "respaldo sin plan"
        datetime signup_at
        datetime deactivated_at
        text deactivation_reason
        datetime subscription_expires_at
        bool suspended
        text admin_notes
        string payment_proof_path
        datetime payment_proof_uploaded_at
        string payment_proof_status "none|pending|approved|rejected"
        text payment_rejection_reason
        string recovery_key_hash "password_hash() de 4 caracteres"
        int failed_key_attempts
        bool account_locked
    }

    PLAN {
        int id PK
        string name
        text description
        decimal monthly_cost
        int program_limit "null = sin limite"
        int customer_limit "null = sin limite"
        bool active "false = retirado"
        datetime created_at
    }

    REWARD_PROGRAM {
        int id PK
        int business_id FK
        string title
        string reward_description
        int required_stamps
        bool is_active
        bool one_stamp_per_day
        string qr_token UK
    }

    CUSTOMER {
        int id PK
        string name
        string phone UK "identidad GLOBAL, únicamente 10 dígitos, sin código de país"
        string email UK "opcional, nullable-unique"
        string sex
        int birth_month
        int birth_day
        datetime registered_at
    }

    CUSTOMER_DEVICE {
        int id PK
        int customer_id FK
        string selector UK
        string validator_hash "sha256 del validador"
        datetime created_at
        datetime last_used_at
        datetime expires_at
        string user_agent
    }

    PAYMENT_SETTINGS {
        int id PK "singleton getOrCreate"
        string bank_name
        string clabe
        string account_holder
        text instructions
        text terms_text
    }

    LOYALTY_CARD {
        int id PK
        int business_id FK
        int customer_id FK
        int program_id FK
        int current_stamps
        int redeemed_count
        string status "active|reward_ready"
        string card_token UK
        string reward_token "un solo uso al completar meta"
        string redeem_code "codigo 6 digitos WhatsApp"
        datetime redeem_code_expires_at "vence en 5 minutos"
        int redeem_code_attempts "fallos con el codigo vigente (max 5)"
        datetime created_at
        datetime last_activity_at
        datetime last_redeemed_at
        datetime last_whatsapp_sent_at
    }

    STAMP_TRANSACTION {
        int id PK
        int loyalty_card_id FK
        int business_id FK "copia de loyalty_card.business_id"
        int stamps_delta
        string type "earn|redeem"
        string note
        datetime created_at "hora real"
    }
```

Además existe `ADMIN_USER` (`id`, `email` UK, `password`, `name`, `created_at`), aislado en su propio firewall (`admin`).

### Detalle de tokens y secretos

| Campo | Entidad | Formato / TTL | Propósito |
| --- | --- | --- | --- |
| `qrToken` | `RewardProgram` | `bin2hex(random_bytes(16))` (32 hex) | URL pública del programa (`/p/{token}`) impresa en el QR del local. |
| `cardToken` | `LoyaltyCard` | `bin2hex(random_bytes(16))` (32 hex) | Identificador permanente de la tarjeta digital (`/tarjeta/{cardToken}`). |
| `rewardToken` | `LoyaltyCard` | `bin2hex(random_bytes(16))` (32 hex) | Token efímero generado al alcanzar `requiredStamps`; se añade como `?r={rewardToken}` al QR de premio y se invalida (`null`) al canjear. |
| `redeemCode` + `redeemCodeExpiresAt` | `LoyaltyCard` | 6 dígitos numéricos (`random_int(0, 999999)`), **validez 5 minutos** (`300 s`) | Segundo factor obligatorio para canjear un premio: el negocio lo genera y envía al WhatsApp registrado del cliente (`wa.me`), el cliente lo dicta y el negocio lo valida con `hash_equals()`. Se limpia al canjear o al expirar. |
| `selector:validator` | `CustomerDevice` (cookie `lq_customer_device`) | `16 bytes hex : 32 bytes hex`, **180 días** | Cookie de dispositivo recordado del cliente. En BD solo se guarda `sha256(validator)`. |
| `recoveryKeyHash` | `Business` | 4 caracteres alfanuméricos (`password_hash()`) | Clave que el negocio fija en `/negocio/configurar` para recuperar su contraseña sin intervención del admin. 5 intentos fallidos bloquean la cuenta (`accountLocked`). |

### Índices y rendimiento (optimización del 27 de diciembre de 2026)

Pensado para que el panel no se degrade cuando un negocio tiene miles de clientes y la plataforma cientos de negocios. Se midió con una BD de carga desechable (300 negocios, 50,000 clientes, 54,900 tarjetas, 549,000 movimientos; el negocio grande con 20,000 tarjetas).

| Índice | Tabla (columnas) | Para qué |
| --- | --- | --- |
| `idx_tx_business_created` | `stamp_transaction (business_id, created_at)` | Movimientos, Analíticas y "Movimientos hoy" filtran por negocio + rango de fechas sin unir todas las tarjetas. |
| `idx_tx_card_created` | `stamp_transaction (loyalty_card_id, created_at)` | Primer/último movimiento de una tarjeta (Clientes, Inactivos), "¿ya selló hoy?" e historial de la tarjeta. |
| `idx_card_business_customer` | `loyalty_card (business_id, customer_id)` | Clientes distintos del negocio (límite del plan, lista de Clientes, panel de suscripciones), índice cubriente. |
| índices simples de FK | `business_id`, `loyalty_card_id`, etc. | Doctrine (DBAL) exige uno propio por FK aunque un compuesto lo cubra; se conservan (costo mínimo en escritura). |

Decisiones y reglas a respetar:
- **`stamp_transaction.business_id`** es desnormalizado: lo asigna solo `StampTransaction::setLoyaltyCard()` (una tarjeta nunca cambia de negocio). Toda consulta "del negocio" filtra por `s.business`, no por `lc.business`.
- **Sin `LOWER()` en búsquedas ni logins**: las columnas usan collation `utf8mb4_general_ci`, que ya ignora mayúsculas; `LOWER(col)` impedía usar los índices UNIQUE de usuario, correo y teléfono.
- **Búsqueda de Movimientos por cliente**: primero se resuelven los ids de tarjetas que coinciden y luego `loyalty_card_id IN (...)`; el optimizador no puede estimar un `LIKE '%texto%'` y elegía recorrer todo el periodo (ver docblock de `StampTransactionRepository`).
- **Colecciones `EXTRA_LAZY`** (`Business::rewardPrograms/loyaltyCards`, `Customer::loyaltyCards`, `LoyaltyCard::transactions`): `->count()` hace `COUNT` en SQL en vez de cargar la colección.
- **Listas paginadas en el servidor**: Resumen (10 tarjetas, `BusinessDashboardController::DASHBOARD_CARDS_PER_PAGE`), Clientes (50, `CustomerController::PER_PAGE`), Inactivos (50, `INACTIVE_PER_PAGE`) y Admin › Negocios (20). Parcial reutilizable `templates/business/_pagination.html.twig`.
- **Totales con agregaciones SQL**: Movimientos (`findDailySummaryForBusiness`, `GROUP BY DATE(created_at)`; solo se hidratan los movimientos de los 7 días de la página), Analíticas (`LoyaltyCardRepository::findAnalyticsForBusiness`), conteos del admin agrupados por negocio (`countByBusinessIds`, `countActiveByBusinessIds`, `countDistinctCustomersByBusinessIds`).

Resultado con 20,000 tarjetas en un negocio (antes → después, mismo HTML en las páginas sin paginación nueva):

| Página | Tiempo | Consultas |
| --- | --- | --- |
| Resumen y su polling `live-data` (cada 3.5 s) | 12.2 s → 0.15 s | 10,005 → 9 |
| Clientes | 4.0 s → 0.4 s | 3 → 3 |
| Analíticas (365 días) | 9.8 s → 0.6 s | 3 → 7 |
| Inactivos | 2.5 s → 0.3 s | 3 → 4 |
| Movimientos "Todo" | 12.0 s → 6.0 s | 3 → 4 |
| Movimientos con búsqueda | 130 ms → 60 ms | 3 → 6 |
| Admin › Negocios | 844 ms → 13 ms | 42 → 5 |
| Admin › Suscripciones | 246 ms → 172 ms | 302 → 3 |

En Movimientos el SQL ya tarda ~0.2 s; el resto es dibujar todos los movimientos de cada día de la página (la carga de prueba tenía 21,450 en un solo día). Ver pendiente en 9.C.

> **Producción:** XAMPP trae `innodb_buffer_pool_size = 16M`. En el servidor real conviene subirlo (idealmente al tamaño de los datos + índices, p. ej. 512M–1G) para que los índices vivan en memoria.

### Cronología de migraciones (`migrations/` — 16 ejecutadas, 0 pendientes)
1. `Version20261130180920.php` / `Version20261130180941.php`: permiten `NULL` en `business.description` y `business.contact_info`.
2. `Version20261130202838.php`: añade `card_token`, `program_id` en `loyalty_card` y `qr_token` en `reward_program`.
3. `Version20261201212432.php`: agrega personalización de marca y WhatsApp en `business` y columnas de ciclo de vida en `loyalty_card`.
4. `Version20261204062520.php`: añade `one_stamp_per_day` en `reward_program` (y el antiguo `customer.business_id`).
5. `Version20261204151000.php`: agrega el antiguo `customer.password` (eliminado luego en F3).
6. `Version20261206040607.php`, `Version20261206063906.php`, `Version20261207162022.php`: evolución de panel admin y `business.primary_color` nullable.
7. `Version20261207184007.php` (F3): identidad passwordless global de clientes (`customer_device`, etc.), `plan`, `payment_settings`, `business.username`, suscripciones, pagos manuales y clave de recuperación.
8. `Version20261208182541.php`: añade `business.cover_image_path` para el estilo de tarjeta `"photo"` (Franja de Fotos).
9. `Version20261217054500.php`: añade `loyalty_card.redeem_code` (`VARCHAR(12)`) y `loyalty_card.redeem_code_expires_at` (`DATETIME`) para verificación de canje de 5 minutos por WhatsApp.
10. `Version20261217190000.php`: elimina las tablas legadas `customer_magic_link` y `customer_link_request` tras pasar al acceso directo `/acceso`.
11. `Version20261227233138.php`: añade `loyalty_card.redeem_code_attempts` (`INT DEFAULT 0`) para invalidar el código de canje tras 5 intentos fallidos.
12. `Version20261227233509.php` (solo datos): deja en `business.payment_proof_path` únicamente el nombre del archivo (antes `/uploads/payment_proofs/...`). **En despliegue hay que mover físicamente** los comprobantes de `public/uploads/payment_proofs/` a `var/uploads/payment_proofs/`.
13. `Version20261228034755.php`: añade `stamp_transaction.business_id` (nullable → rellenado desde `loyalty_card` → `NOT NULL` + FK) y los índices `idx_tx_business_created`, `idx_tx_card_created` e `idx_card_business_customer`. Segura con datos existentes; con 549,000 movimientos tardó ~22 s.
14. `Version20261228220000.php` (solo datos): normaliza `customer.phone` y `business.whatsapp` a 10 dígitos sin código de país (`52…`/`521…` → 10 dígitos). Si ese número de 10 dígitos ya lo tiene otro cliente, no lo toca y lo avisa en la salida (fusionar cuentas es manual). `down()` no revierte.

---

## 4. Mapa completo de rutas (Endpoints HTTP)

### Acceso público, autenticación y legales

| Método | Ruta | Nombre de ruta | Controlador / Método | Acceso | Descripción |
| --- | --- | --- | --- | --- | --- |
| `GET` | `/` | `app_home` | `HomeController::index` | Público | Redirige según sesión (`/dashboard`, `/mi-tarjeta` o `/login`). |
| `GET, POST` | `/login` | `app_login` | `SecurityController::login` | Público | Login de negocios (`username` + contraseña vía `BusinessAuthenticator`). Si no ha fijado contraseña, desvía a `/negocio/configurar`. Enlaza también al acceso de clientes (`/acceso`). |
| `GET` | `/logout` | `app_logout` | `SecurityController::logout` | Autenticado (`main`) | Cierra sesión. Si es `Customer`, `CustomerLogoutSubscriber` revoca además su `CustomerDevice` en BD. |
| `GET, POST` | `/register` | `app_register` | `RegistrationController::register` | Público | Cerrada: redirige a `/login` indicando que el alta de negocios la realiza el administrador. |
| `GET` | `/negocio/suspendido` | `app_business_suspended` | `SecurityController::suspended` | `ROLE_BUSINESS` | Pantalla informativa cuando el negocio está suspendido o con suscripción vencida (`BusinessAccessSubscriber`). |
| `GET, POST` | `/negocio/configurar` | `app_business_setup` | `Business\BusinessSecurityController::setup` | Sesión de setup | Primera entrada del negocio: configura contraseña y clave de recuperación de 4 caracteres. |
| `GET, POST` | `/negocio/recuperar` | `app_business_recovery` | `Business\BusinessSecurityController::recovery` | Público | Recuperación autónoma por usuario + clave de 4 caracteres (5 fallos bloquean la cuenta). |
| `GET, POST` | `/acceso` | `app_customer_access` | `CustomerAuthController::requestAccess` | Público | **Acceso directo de clientes** (sin contraseña y sin correo): pide **nombre completo + correo o teléfono**, emite cookie de dispositivo (180 días) y redirige a `/mi-tarjeta`. Solo los intentos fallidos gastan el límite (`CustomerLoginThrottle`). |
| `GET` | `/acceso/confirmar/{token}` | `app_customer_access_confirm` | `CustomerAuthController::confirmAccess` | Público | Ruta legada de enlace mágico: redirige a `/acceso`. |
| `GET, POST` | `/acceso/vincular` | `app_customer_link_confirm` | `CustomerAuthController::confirmLink` | Público | Ruta legada de vinculación en mostrador: redirige a `/acceso`. |
| `GET` | `/terminos` | `app_legal_terms` | `LegalController::terms` | Público | Términos de Servicio (pendiente sustituir correo placeholder). |
| `GET` | `/privacidad` | `app_legal_privacy` | `LegalController::privacy` | Público | Aviso de Privacidad LFPDPPP (pendiente sustituir correo placeholder). |
| `GET` | `/manifest.webmanifest` | `app_manifest` | `PwaController::genericManifest` | Público | Manifest PWA genérico (`/mi-tarjeta`), servido con `Content-Type: application/manifest+json` (ya no es un archivo estático en `public/`). |
| `GET` | `/negocio/{id}/manifest.webmanifest` | `app_business_manifest` | `PwaController::manifest` | Público | Manifest PWA personalizado con marca (`Business::getBrandColor()`) y `start_url` del negocio, mismo `Content-Type`. |
| `GET` | `/negocio/{id}/icon-{size}.png` | `app_business_pwa_icon` | `PwaController::icon` | Público | Icono PWA dinámico (`192` o `512`) generado vía GD con `ETag`/304. |

### Portal de clientes

| Método | Ruta | Nombre de ruta | Controlador / Método | Acceso | Descripción |
| --- | --- | --- | --- | --- | --- |
| `GET, POST` | `/p/{token}` | `app_program_public` | `CustomerPortalController::programPortal` | Público | Portal del QR de un programa: registra o reutiliza `Customer` global por teléfono (únicamente 10 dígitos, sin signos ni código de país: `+52 …` se rechaza), crea su `LoyaltyCard`, emite cookie de dispositivo y abre su tarjeta. Si el teléfono ya existe, el nombre debe coincidir (`CustomerRepository::nameMatches`, los fallos gastan el límite de `CustomerLoginThrottle`); nunca sobrescribe el nombre y solo completa datos vacíos. Respeta `PlanLimitService` (límite de clientes del plan y negocio suspendido/vencido). |
| `GET` | `/mi-tarjeta` | `app_customer_lookup` | `CustomerPortalController::lookup` | Público (requiere sesión cliente) | Portal unificado "Mis negocios y tarjetas". Sin sesión, invita a `/acceso`. |
| `GET` | `/negocio/{id}/cliente` | `app_business_customer_portal` | `CustomerPortalController::businessCustomerLookup` | Público (requiere sesión cliente) | Portal del cliente acotado a un negocio específico con su branding y PWA propia. |
| `GET` | `/tarjeta/{cardToken}` | `app_customer_card` | `CustomerPortalController::showCard` | Público* | Tarjeta digital con branding, sellos, QR de premio (`?r=...`), últimos 5 movimientos y barra *Modo negocio* (con widget inline de código WhatsApp para canjear) si la abre el dueño autenticado. |
| `GET` | `/tarjeta/{cardToken}/historial` | `app_customer_card_history` | `CustomerPortalController::cardHistory` | Público* | Historial completo paginado (20 por página) de una tarjeta. |

### Panel de negocio (`/dashboard/*` y `/program/*`, requiere `ROLE_BUSINESS`)

| Método | Ruta | Nombre de ruta | Controlador / Método | Descripción |
| --- | --- | --- | --- | --- |
| `GET` | `/dashboard` | `app_business_dashboard` | `BusinessDashboardController::index` | Resumen: KPIs y tabla operativa de tarjetas con actualización en vivo y modal de canje por WhatsApp. |
| `GET` | `/dashboard/programas` | `app_business_programs` | `BusinessDashboardController::programs` | Sección dedicada de programas con QR grande, descarga PNG, edición, archivado y toggle de regla diaria. |
| `GET` | `/dashboard/live-data` | `app_business_dashboard_live` | `BusinessDashboardController::liveData` | Endpoint JSON para polling cada 3.5 s (firma SHA-1 `?since=`, incluye estado de `redeemCode` activo) y para la búsqueda/paginación de la tabla del Resumen (`?q=`, `?page=`). |
| `GET` | `/dashboard/clientes` | `app_business_clients` | `Business\CustomerController::list` | Cartera de clientes del negocio (1 fila por cliente), buscador, clasificación automática (`Nuevo` / `Frecuente` / `Leal`), filtros por categoría (`?tier=all\|new\|frequent\|loyal`) y pestaña de configuración de registro (`?tab=configuracion`). |
| `POST` | `/dashboard/clientes/configuracion` | `app_business_customer_settings_update` | `Business\CustomerController::updateSettings` | Guarda qué campos pide el negocio al registrar clientes (`ask_email`, `ask_sex`, `ask_birthdate`). |
| `GET` | `/dashboard/clientes/{id}` | `app_business_customer_detail` | `Business\CustomerController::detail` | Ficha individual del cliente: datos de registro, badge de nivel (`Cliente Nuevo/Frecuente/Leal`), tarjetas en este negocio y botón **Canjear premio** con modal de código WhatsApp (incluye auto-sanación de tarjetas completas sin `rewardToken`). |
| `GET` | `/dashboard/analiticas` | `app_business_analytics` | `Business\AnalyticsController::index` | Gráficas Chart.js por periodo `?days=30\|90\|365` (actividad diaria, top programas, sexo y cumpleaños). |
| `GET, POST` | `/dashboard/personalizacion` | `app_business_customization` | `BusinessDashboardController::customization` | Identidad visual, logo, foto de portada, colores, estilos, iconos, formas y plantilla WhatsApp, con vista previa fiel y autoguardado AJAX. |
| `GET` | `/dashboard/movimientos` | `app_business_movements` | `BusinessDashboardController::movements` | Historial filtrado por día/mes/todo, tipo (`earn`/`redeem`), programa y búsqueda. |
| `GET, POST` | `/dashboard/inactivos` | `app_business_inactive` | `BusinessDashboardController::inactiveCustomers` | Tarjetas sin actividad (`1..365` días), enlaces `wa.me` y edición de plantilla de recordatorio. |
| `POST` | `/dashboard/card/{id}/whatsapp-sent` | `app_business_card_whatsapp_sent` | `BusinessDashboardController::markWhatsappSent` | Registra `lastWhatsappSentAt` en BD al pulsar WhatsApp en inactivos. |
| `GET` | `/dashboard/escanear` | `app_business_scan` | `BusinessDashboardController::scan` | Escáner QR con cámara (`BarcodeDetector`) o búsqueda manual (URL, token, correo o teléfono), suma de sellos y widget inline de canje por código WhatsApp. |
| `POST` | `/dashboard/card/{id}/stamp` | `app_business_card_stamp` | `BusinessDashboardController::addStamp` | Suma `+1` sello con `PESSIMISTIC_WRITE` y validación de regla `oneStampPerDay`. |
| `POST` | `/dashboard/card/{id}/redeem-code` | `app_business_card_redeem_code` | `BusinessDashboardController::generateRedeemCode` | Genera código aleatorio de 6 dígitos válido por **5 minutos** y devuelve el enlace `wa.me` (JSON o redirect) para enviarlo al WhatsApp registrado del cliente. |
| `POST` | `/dashboard/card/{id}/redeem` | `app_business_card_redeem` | `BusinessDashboardController::redeemCard` | Valida `reward_token` + `redeem_code` vigente (5 min) con `hash_equals()` bajo `PESSIMISTIC_WRITE`, reinicia la tarjeta e invalida ambos códigos. |
| `GET, POST` | `/dashboard/cuenta` | `app_business_account` | `Business\BusinessAccountController::index` | Pestaña Cuenta (usuario, contraseña, clave de recuperación) y pestaña Suscripción (plan, límites y subida de comprobante de pago). |
| `GET, POST` | `/dashboard/vincular-cliente` | `app_business_customer_link` | `Business\CustomerLinkController::generate` | Ruta legada: redirige a `/dashboard/clientes`. |
| `GET, POST` | `/program/new` | `app_program_new` | `RewardProgramController::new` | Crea programa respetando el límite del `Plan` asignado. Nombre y recompensa obligatorios en el servidor; si se rechaza (campos vacíos o límite) vuelve a pintar el formulario con lo capturado (HTTP 422). |
| `GET, POST` | `/program/{id}/edit` | `app_program_edit` | `RewardProgramController::edit` | Edita título, premio, meta de sellos y regla diaria de un programa existente. |
| `POST` | `/program/{id}/archive` | `app_program_archive` | `RewardProgramController::archive` | Archiva o reactiva un programa (`isActive`). |
| `POST` | `/program/{id}/toggle-stamp-rule` | `app_program_toggle_stamp_rule` | `RewardProgramController::toggleStampRule` | Alterna `oneStampPerDay`. |
| `GET` | `/program/{id}/qr/download` | `app_program_qr_download` | `RewardProgramController::downloadQr` | Descarga QR del programa en PNG de alta resolución (escala 12, vía GD). |

### Panel de administración (`/admin/*`, firewall `admin`, `ROLE_ADMIN`)

| Método | Ruta | Nombre de ruta | Controlador / Método | Descripción |
| --- | --- | --- | --- | --- |
| `GET, POST` | `/admin/login` | `app_admin_login` | `Admin\AdminSecurityController::login` | Acceso del administrador (si no tiene contraseña, redirige a `/admin/configurar-password`). |
| `GET` | `/admin/logout` | `app_admin_logout` | `Admin\AdminSecurityController::logout` | Cierre de sesión del panel admin. |
| `GET, POST` | `/admin/configurar-password` | `app_admin_set_password` | `Admin\AdminSecurityController::setPassword` | Fija la primera contraseña de un admin creado sin clave por `app:admin:create`. |
| `GET, POST` | `/admin/cuenta` | `app_admin_account` | `Admin\AdminAccountController::index` | Datos y cambio de contraseña del administrador. |
| `GET` | `/admin` | `app_admin_dashboard` | `Admin\AdminBusinessController::index` | Listado, filtros y resumen de negocios registrados. |
| `GET, POST` | `/admin/negocios/nuevo` | `app_admin_business_new` | `Admin\AdminBusinessController::new` | Alta de negocio (asigna `username`, plan y número de cliente `LQ-XXXXX`; sin fijar contraseña). |
| `GET, POST` | `/admin/negocios/{id}/editar` | `app_admin_business_edit` | `Admin\AdminBusinessController::edit` | Edición de negocio, plan, notas y modal de confirmación para suspender. |
| `POST` | `/admin/negocios/{id}/suspender` | `app_admin_business_toggle_suspend` | `Admin\AdminBusinessController::toggleSuspend` | Suspende (con motivo opcional) o reactiva un negocio. |
| `POST` | `/admin/negocios/{id}/reiniciar-acceso` | `app_admin_business_reset_access` | `Admin\AdminBusinessController::resetAccess` | Borra contraseña y clave de recuperación para que el negocio las reconfigure solo. |
| `POST` | `/admin/negocios/{id}/eliminar` | `app_admin_business_delete` | `Admin\AdminBusinessController::delete` | Eliminación de negocio desde administración. |
| `GET, POST` | `/admin/planes`, `/nuevo`, `/{id}/editar`, `/{id}/retirar` | `app_admin_plans` / `..._new` / `..._edit` / `..._toggle_active` | `Admin\AdminPlanController` | CRUD de planes de suscripción (retiro lógico con `active=false`). |
| `GET, POST` | `/admin/suscripciones`, `/{id}/pagado`, `/{id}/rechazar` | `app_admin_subscriptions` / `..._mark_paid` / `..._mark_rejected` | `Admin\SubscriptionController` | Revisión de comprobantes manuales: extiende suscripción o rechaza con motivo. |
| `GET` | `/admin/suscripciones/{id}/comprobante` | `app_admin_subscription_proof` | `Admin\SubscriptionController::proof` | Sirve el comprobante desde `var/uploads/payment_proofs/` (parámetro `app.payment_proofs_dir`) solo a `ROLE_ADMIN`: `inline`, `Cache-Control: private`, `nosniff`. Los comprobantes ya no son públicos. |
| `GET, POST` | `/admin/datos-de-pago` | `app_admin_payment_settings` | `Admin\SubscriptionController::paymentSettings` | Configura banco, CLABE, titular, instrucciones y términos de pago (`PaymentSettings`). |

---

## 5. Cómo funciona cada módulo (Flujos paso a paso)

### 5.1 Flujo completo: del QR impreso al canje verificado por WhatsApp

```mermaid
sequenceDiagram
    actor C as Cliente
    participant P as Portal /p/{token}
    participant Card as Tarjeta /tarjeta/{cardToken}
    actor B as Negocio (Autenticado)
    participant Dash as BusinessDashboardController

    B->>Dash: Crea programa (/program/new) y descarga QR PNG
    C->>P: Escanea QR del negocio en el local
    C->>P: Se registra (nombre, WhatsApp; correo/sexo/cumpleaños según pida el negocio)
    P-->>C: Reutiliza o crea Customer GLOBAL por teléfono + LoyaltyCard (0 sellos), emite cookie 180d y abre /tarjeta/{cardToken}
    Note over Dash: El dashboard se actualiza en <= 3.5 s (/dashboard/live-data)

    loop En cada visita
        C->>B: Muestra QR de su tarjeta (/tarjeta/{cardToken})
        B->>Dash: Escanea o selecciona tarjeta y pulsa "+1 Sello"
        Dash->>Dash: Bloqueo PESSIMISTIC_WRITE + valida meta y 1 sello/día
        Dash-->>Card: currentStamps++, crea StampTransaction (earn)
    end

    Note over Card: Al completar requiredStamps: status='reward_ready' y se genera rewardToken único
    B->>Dash: Pulsa "Generar código y enviar por WhatsApp" (POST /redeem-code)
    Dash->>Dash: PESSIMISTIC_WRITE + genera redeemCode (6 dígitos, TTL 5 min)
    Dash-->>B: Abre wa.me al WhatsApp registrado del cliente con el código
    C-->>B: Recibe el WhatsApp y dicta el código de 6 dígitos
    B->>Dash: Captura el código y envía POST /redeem
    Dash->>Dash: PESSIMISTIC_WRITE + valida rewardToken + redeemCode + TTL 5 min
    Dash-->>Card: currentStamps=0, redeemedCount++, limpia rewardToken y redeemCode, status='active', StampTransaction (redeem)
```

### 5.2 Estados de una tarjeta (`LoyaltyCard`)

```mermaid
stateDiagram-v2
    [*] --> active : Registro en /p/{token} (currentStamps = 0)
    active --> active : POST /stamp (currentStamps < requiredStamps)
    active --> reward_ready : POST /stamp alcanza meta (genera rewardToken único)
    reward_ready --> reward_ready : POST /redeem-code (genera redeemCode 6 dígitos, TTL 5 min)
    reward_ready --> active : POST /redeem con rewardToken + redeemCode vigentes (reinicia ciclo y limpia códigos)
```

### 5.3 Autenticación de clientes, negocios y administradores

1. **Clientes (`Customer`, sin contraseña)** — Firewall `main`:
   - **Dispositivo recordado** (`CustomerDevice` + `CustomerDeviceAuthenticator`): al registrarse en `/p/{token}` o entrar en `/acceso`, `CustomerDeviceService` emite la cookie `lq_customer_device` (`selector:validator`, 180 días, hash `sha256` en BD). En visitas posteriores autentica en silencio, **solo si el firewall `main` no tiene ya a alguien en sesión** (`_security_main`): así la cookie de un cliente nunca reemplaza la sesión de un negocio abierta en el mismo navegador (desde el 28/12/2026).
   - **Navegador con sesión de negocio abierta**: si el dueño registra a un cliente en `/p/{token}` desde su propio equipo, se emite la tarjeta pero **no** se inicia la sesión del cliente ni se deja su cookie (aviso en el formulario y flash en la tarjeta). `/acceso` tampoco inicia sesión de cliente mientras haya un negocio dentro.
   - **Cliente que abre el panel de negocio** (`/dashboard`, `/program/...`): `BusinessAreaAccessDeniedHandler` (`access_denied_handler` del firewall `main`) lo manda a `/login` con aviso en vez de un 403. Un negocio que abre algo ajeno sigue recibiendo 403.
   - **Acceso directo** (`/acceso` — `CustomerAuthController::requestAccess`): el cliente captura **nombre completo** + **correo electrónico o teléfono**. `CustomerRepository::findOneByNameAndIdentifier()` normaliza mayúsculas, tildes y espacios repetidos, y el teléfono a 10 dígitos (`PhoneNumber::normalize`: al buscar se tolera que escriban `+52`, espacios o guiones); si coincide, inicia sesión, emite cookie de dispositivo y redirige a `/mi-tarjeta`. Protegido por CSRF y `CustomerLoginThrottle` (solo cuentan los fallos: 5 por IP + cuenta y 20 por IP cada 15 min; un acceso correcto no gasta intentos).
   - **Cierre de sesión** (`/logout`): `CustomerLogoutSubscriber` elimina el `CustomerDevice` en BD para que una cookie vieja guardada manualmente no pueda reautenticar.
   - *Rutas legadas*: `/acceso/confirmar/{token}`, `/acceso/vincular` y `/dashboard/vincular-cliente` redirigen limpiamente a `/acceso` o `/dashboard/clientes`.

2. **Negocios (`Business`, `ROLE_BUSINESS`)** — Firewall `main`:
   - El admin crea el negocio con `username` (sin contraseña).
   - En el primer login, `BusinessAuthenticator` detecta `!isPasswordSet()` y desvía a `/negocio/configurar` para que el propio negocio fije su contraseña (mínimo 6 caracteres + dígito, con checklist en vivo) y su clave de recuperación de 4 caracteres.
   - Si olvida su contraseña, `/negocio/recuperar` la restablece con usuario + clave de 4 caracteres (5 intentos fallidos bloquean la cuenta hasta que el admin ejecute "Reiniciar acceso").
   - `BusinessAccessSubscriber` bloquea el acceso al panel si el negocio está suspendido o su suscripción expiró, redirigiendo a `/negocio/suspendido`.

3. **Administradores (`AdminUser`, `ROLE_ADMIN`)** — Firewall `admin`:
   - Completamente aislado del firewall `main`.
   - **Sesión compartida del navegador**: admin y negocio/cliente guardan su token en la misma sesión PHP, cada uno en su clave (`_security_admin` / `_security_main`). Ambos `logout` tienen `invalidate_session: false`, así que salir de un panel (o el cierre forzado por suspensión/vencimiento) ya no cierra el otro. Límite conocido: Symfony borra los tokens CSRF de la sesión al entrar o salir de cualquier panel; un formulario que estaba abierto en otra pestaña responde "Token de seguridad inválido" una vez y basta recargar.
   - Alta y recuperación mediante CLI: `php bin/console app:admin:create` (permite dejar contraseña vacía para configurarla en `/admin/configurar-password` en el primer ingreso).

### 5.4 Actualización en vivo del dashboard ("En vivo")
- `buildDashboardSnapshot()` genera una firma SHA-1 combinando conteo de programas, movimientos del día, inactivos y estado de cada tarjeta (`id:currentStamps:redeemedCount:status:stampedToday:activeRedeemExpiresTs:customerName`).
- `dashboard.js` consulta `GET /dashboard/live-data?since=<firma>&page=<n>&q=<texto>` cada **3.5 s** (solo con pestaña visible). La firma incluye los KPIs, la búsqueda, la página y las filas visibles, así que el polling respeta la página/búsqueda en la que está el usuario.
- La tabla está **paginada y filtrada en el servidor** (10 tarjetas por página, más recientes primero; busca por nombre, correo, teléfono o programa con debounce de 300 ms). El JSON devuelve `stats` (el KPI `cards` es el total del negocio), `pagination` {page, totalPages, matched, perPage, search} y `cardsHtml`. Las respuestas viejas (otra búsqueda/página) se descartan, y solo se resaltan con `.is-new-row` las tarjetas que llegan por el polling.
- **La URL refleja la búsqueda y la página** (`/dashboard?q=&page=`, con `history.replaceState`) y la carga inicial las respeta. "+1 Sello" y el canje mandan `redirect_to` con esa URL (`backUrl` en `_cards_table.html.twig`), así que tras la acción el negocio vuelve a la misma búsqueda y página (antes regresaba a la página 1 sin búsqueda).
- Si el polling recibe una redirección (sesión expirada, o negocio suspendido → `/negocio/suspendido`), la página la sigue en vez de ignorarla.
- "Auto-sanación" de premios: solo se cargan las tarjetas que alcanzaron sus sellos y aún no están en `reward_ready` (`LoyaltyCardRepository::findNeedingRewardHealing`).
- El modal de verificación de canje (`#redeemVerifyModal`) vive **fuera** de `#dashCardsLiveContainer` y los botones `.js-open-redeem-modal` usan delegación de eventos en `document`, de modo que el refresco automático nunca interrumpe al empleado mientras captura el código de 6 dígitos.

### 5.5 Personalización visual, contraste automático y autoguardado
- `BrandThemeService` define:
  - **6 estilos de tarjeta**: `gradient`, `dark`, `light`, `pattern`, `vibrant` y `photo` (Franja de Fotos con `coverImagePath` en `public/uploads/covers/`).
  - **10 iconos SVG de sellos**: `check`, `star`, `coffee`, `heart`, `fire`, `crown`, `gift`, `sparkle`, `pizza`, `scissors`.
  - **4 formas de casillas**: `circle`, `rounded`, `square`, `pill`.
  - **8 paletas rápidas de color**.
- **Contraste automático (YIQ)**: `BrandThemeService::resolveOnBrandTextColor()` (expuesto en Twig como `lq_on_brand_color()`) calcula `--lq-on-brand` para garantizar legibilidad incluso con colores de marca claros. `--lq-ui-accent` (UI del panel) y `--lq-brand-color` (tarjeta) están deliberadamente desacoplados.
- En `/dashboard/personalizacion`, la vista previa reproduce fielmente la tarjeta real y los cambios se persisten automáticamente vía AJAX.
- **Color por defecto único**: sin color elegido, todo (portal, tarjeta, vista previa, manifest, iconos PWA, `theme-color`) usa `Business::DEFAULT_PRIMARY_COLOR` (`#1e3a8a`) vía `Business::getBrandColor()` / `getBrandSecondaryColor()`; las plantillas no deben leer `primaryColor` crudo.
- **Contraste en ambos temas**: los elementos rellenos con color de marca llevan un anillo `--lq-brand-ring` (oscuro en claro, blanco en oscuro) para no fundirse con el panel (p. ej. Negro Ónix en modo oscuro). El texto con color de marca sobre la superficie (`.cust-link`, `.card-copy-btn`, etc.) usa color relativo `oklch(from var(--lq-brand-color) min(l, 0.5) c h)` en claro y `max(l, 0.8)` en oscuro (con *fallback* al color original). Los estilos `dark` y `light` de tarjeta/banner fijan su propio `--lq-on-brand` porque su fondo no depende de la marca.

### 5.6 Clasificación de clientes por antigüedad real en cada negocio
Implementada en `src/Service/CustomerLoyaltyTierService.php` y consultada en `Business\CustomerController` (`/dashboard/clientes` y `/dashboard/clientes/{id}`):
- **Aislamiento por comercio**: nunca usa `Customer.registeredAt` global para clasificar; toma únicamente la actividad del cliente **dentro del negocio actual**.
- **Cálculo de rango real**:
  - `firstAt`: la fecha más antigua entre `LoyaltyCard.createdAt` (de sus tarjetas en ese negocio) y `MIN(StampTransaction.createdAt)` en ese negocio.
  - Se calcula la diferencia en meses completos **desde su alta en ese negocio hasta hoy** (`$firstAt->diff($now)` → `y * 12 + m`). Decisión de producto (27/12/2026): la antigüedad cuenta aunque el cliente no haya vuelto; para detectar a quien dejó de venir está la pestaña *Inactivos*.
- **Categorías**:
  - `new` (**Nuevo**): `< 1 mes` como cliente.
  - `frequent` (**Frecuente**): `1 a 2 meses` como cliente (`1 <= meses < 3`).
  - `loyal` (**Leal**): `3 o más meses` como cliente (`meses >= 3`).
- **Rendimiento**: `StampTransactionRepository::findActivityBoundsByCustomerForBusiness()` obtiene los límites `MIN`/`MAX` de todos los clientes del negocio en **una sola consulta agregada** (sin N+1).
- En `/dashboard/clientes` hay pills de filtro con contador (`Todos`, `Nuevos`, `Frecuentes`, `Leales`), el buscador incluye el texto del nivel y la ficha `/dashboard/clientes/{id}` muestra el badge y la descripción del nivel.

### 5.7 Verificación de canje por código aleatorio vía WhatsApp (5 minutos)
Implementada en los 4 puntos desde donde un negocio puede canjear un premio:
- **Modal compartido** (`templates/business/_redeem_modal.html.twig`): usado en Resumen (`/dashboard`) y Ficha de cliente (`/dashboard/clientes/{id}`).
- **Widget inline**: usado en Escáner QR (`/dashboard/escanear`) y barra *Modo negocio* de `/tarjeta/{cardToken}`.
- **Flujo técnico** (`public/js/redeem-verification.js` + `BusinessDashboardController`):
  1. `POST /dashboard/card/{id}/redeem-code` valida propiedad del negocio, CSRF (`card_action_{id}`), adquiere `PESSIMISTIC_WRITE`, verifica que `currentStamps >= requiredStamps` (auto-sanando `status` y `rewardToken` si faltaran), genera un código de 6 dígitos con `random_int(0, 999999)` válido por 300 segundos, lo guarda en `LoyaltyCard` y construye el enlace `wa.me` vía `BrandThemeService::buildRedeemCodeWhatsappPayload()`.
  2. El frontend abre `wa.me` en una pestaña nueva, muestra el botón de respaldo *"Abrir WhatsApp nuevamente"* y arranca una cuenta regresiva en vivo `MM:SS` hasta el vencimiento.
  3. Al enviar el código en `POST /dashboard/card/{id}/redeem`, el servidor valida bajo `PESSIMISTIC_WRITE`: `reward_token` (`hash_equals`), existencia del código, no expiración (`redeemCodeExpiresAt > now`, si expiró lo limpia) y coincidencia exacta de `redeem_code` (`hash_equals`). Cada código incorrecto incrementa `redeemCodeAttempts`; al 5.º fallo (`BusinessDashboardController::REDEEM_CODE_MAX_ATTEMPTS`) el código se invalida y hay que generar otro. Generar código está limitado a 5 por tarjeta cada 15 min (`redeem_code_generation`, responde `429`).
  4. Al confirmar, reinicia `currentStamps = 0`, incrementa `redeemedCount`, limpia `rewardToken` y `redeemCode`/`redeemCodeExpiresAt`, cambia `status = 'active'` y registra `StampTransaction` (`type = 'redeem'`, nota `'Recompensa canjeada (código WhatsApp verificado)'`).

### 5.8 Reactivación de clientes inactivos por WhatsApp
- `LoyaltyCardRepository::countInactiveForBusiness()` / `findInactivePageForBusiness()` detectan tarjetas sin actividad (`1..365` días, botones rápidos 7/15/30/60/90): último movimiento (o `last_activity_at` si no tiene) anterior al umbral, ordenadas de más a menos días inactivas, 50 por página.
- `BrandThemeService::buildWhatsappPayload()` interpola `{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}` y `{premio}`, normaliza el teléfono con `whatsappCountryCode` (default `52`) y genera `https://wa.me/...`.
- Al hacer clic en enviar, `dashboard.js` lanza un `POST` (`keepalive: true`) a `/dashboard/card/{id}/whatsapp-sent` para registrar `lastWhatsappSentAt`.

### 5.9 URLs públicas para QR y PWA personalizada por negocio
- `PublicUrlSubscriber` + `PublicUrlService` memorizan automáticamente el origen HTTPS de túneles (`cloudflared`, `ngrok`) o dominio real en `var/share/public_base_url.txt`, priorizando: host público actual → `PUBLIC_BASE_URL` → caché → origen actual.
- `PwaController` + `PwaIconService` generan manifest e iconos `192`/`512` personalizados por negocio usando GD (logo centrado o iniciales con `PlusJakartaSans-Variable.ttf`), con caché `ETag`/304.
- `templates/customer/_pwa_register.html.twig` muestra el banner de instalación a pantalla de inicio (Android/Chrome/Edge: `beforeinstallprompt`; iOS: instructivo manual de *Compartir → Agregar a inicio*).

---

## 6. Servicios, extensiones y frontend (Twig, JS y CSS)

| Componente | Ubicación | Función principal |
| --- | --- | --- |
| `BrandThemeService` | `src/Service/BrandThemeService.php` | Catálogos de personalización (6 estilos, 10 iconos, 4 formas, 8 paletas), contraste YIQ (`resolveOnBrandTextColor`), SVG seguro, normalización de teléfonos y payloads `wa.me` (recordatorios de inactivos y código de canje de 5 min). |
| `CustomerLoyaltyTierService` | `src/Service/CustomerLoyaltyTierService.php` | Clasificación por negocio (`Nuevo` / `Frecuente` / `Leal`) según los meses desde la primera actividad del cliente en ese comercio hasta hoy. |
| `CustomerLoginThrottle` | `src/Service/CustomerLoginThrottle.php` | Límite de `/acceso` y de la verificación de nombre en `/p/{token}`: solo cuentan los intentos fallidos (5 / 15 min por IP + teléfono o correo, 20 / 15 min por IP). |
| `PhoneNumber` | `src/Util/PhoneNumber.php` | Regla única de teléfono: `isValid()` al guardar (únicamente 10 dígitos, sin signos ni código de país: registro del cliente y WhatsApp del negocio en el admin) y `normalize()` al buscar (`/acceso`, escáner, `CustomerRepository`; tolera signos y `+52`). |
| `PlanLimitService` | `src/Service/PlanLimitService.php` | `canAcceptCustomer()`: un cliente que ya tiene tarjeta en el negocio siempre entra; uno nuevo se rechaza si el negocio está suspendido/vencido o si llegó al límite de clientes del plan. `countCustomers()` alimenta el uso que ve el negocio en *Cuenta*. |
| `CustomerDeviceService` | `src/Service/CustomerDeviceService.php` | Emisión, rotación/verificación y revocación de cookies `lq_customer_device` (180 días). |
| `PublicUrlService` / `PublicUrlSubscriber` | `src/Service/PublicUrlService.php`, `src/EventSubscriber/PublicUrlSubscriber.php` | Detección, caché y resolución del origen público para QR y PWA. |
| `QrCodeService` | `src/Service/QrCodeService.php` | Generación de QR SVG Data URI (`ECC M`) y PNG descargable (`QRGdImagePNG`, requiere `ext-gd`). |
| `PwaIconService` / `PwaController` | `src/Service/PwaIconService.php`, `src/Controller/PwaController.php` | Manifest e iconos PWA por negocio con GD y `ETag`. |
| `BrandExtension` | `src/Twig/BrandExtension.php` | Expone `lq_stamp_icon_svg()`, `lq_brand_catalog()` y `lq_on_brand_color()` en Twig. |
| `app-base.js` / `app-base.css` | `public/js/app-base.js`, `public/css/app-base.css` | Fundamentos compartidos: tokens `--lq-*`, modo oscuro persistente, modales genéricos, pestañas, toggle de contraseña y validación en vivo, selector de archivo en español y `[data-phone-input]` (teléfono: solo números, 10 dígitos). |
| `dashboard.js` | `public/js/dashboard.js` | Copiar URLs, filtros de movimientos, WhatsApp inactivos, personalización con vista previa y autoguardado, escáner cámara (`BarcodeDetector`) y polling en vivo. |
| `redeem-verification.js` | `public/js/redeem-verification.js` | Flujo de verificación de canje de 5 min (generación AJAX de código, apertura de `wa.me`, contador regresivo `MM:SS`, control del modal compartido y widgets inline). |
| `analytics.js` | `public/js/analytics.js` | Renderizado de gráficas Chart.js 4.4.9 vendorizado con repintado reactivo al cambiar de tema claro/oscuro. |

---

## 7. Seguridad, concurrencia y medidas anti-fraude

- **Dos firewalls independientes (`config/packages/security.yaml`)**: `admin` (`AdminAuthenticator` / `AdminUser`) y `main` (`BusinessAuthenticator` + `CustomerDeviceAuthenticator` sobre provider en cadena).
- **Hashing de contraseñas y claves**: algoritmo `'auto'` de Symfony (`bcrypt`/`argon2`) para `Business` y `AdminUser`; `password_hash()`/`password_verify()` separado para la clave de recuperación de 4 caracteres de `Business`.
- **Protección de sesiones**: `Business::__serialize()` y `AdminUser::__serialize()` aplican `crc32c` al hash de contraseña; `CustomerLogoutSubscriber` revoca el `CustomerDevice` en BD al cerrar sesión.
- **Rate limiting y throttling**: `config/packages/rate_limiter.yaml` protege `/acceso` y los intentos con nombre equivocado en `/p/{token}` (`CustomerLoginThrottle`: solo fallos, `customer_login` 5 / 15 min por IP + cuenta y `customer_login_ip` 20 / 15 min por IP), la generación de códigos de canje (`redeem_code_generation`, 5 / 15 min por tarjeta), `login_throttling` en `config/packages/security.yaml` protege los logins de negocio y admin, y `/negocio/recuperar` bloquea la cuenta tras 5 claves de recuperación fallidas (`accountLocked`).
- **Protección CSRF**: tokens específicos por acción (`authenticate`, `program_new`, `program_edit_{id}`, `program_archive_{id}`, `program_rule_{id}`, `business_customization`, `whatsapp_template`, `whatsapp_sent_{id}`, `card_action_{id}`, `customer_access`, `customer_portal_{token}`, acciones de admin).
- **Aislamiento multi-negocio**: todas las operaciones del panel verifican `$entity->getBusiness() === $this->getUser()` y las fichas de cliente validan que exista al menos una tarjeta del cliente en ese negocio.
- **Bloqueos pesimistas SQL (`LockMode::PESSIMISTIC_WRITE`)**: aplicados en `addStamp()`, `generateRedeemCode()` y `redeemCard()` dentro de `$em->wrapInTransaction(...)` para impedir sellos de más, violación de `oneStampPerDay` o doble canje por clics concurrentes.
- **Doble protección anti-fraude al canjear premios**: requiere simultáneamente `reward_token` válido (`hash_equals`) **y** el código aleatorio de 6 dígitos (`redeem_code`) enviado al WhatsApp registrado del cliente dentro de su ventana de 5 minutos (`hash_equals`). Ambos se invalidan de inmediato al completar el canje.
- **Prevención de Open Redirect y Path Traversal**: `resolveSafeRedirect()` solo acepta rutas internas relativas; la eliminación de logos y portadas valida prefijo de carpeta y aplica `basename()`.
- **Dependencia de `ext-gd`**: obligatoria para descarga PNG de QR y generación de iconos PWA (cubierta por `PwaPersonalizationTest`).

---

## 8. ¿Dónde nos quedamos? (Estado actual del proyecto)

### Resumen de estado al 17 de diciembre de 2026
El sistema cuenta con una **plataforma multi-negocio completa, probada y operativa** (panel de administración, panel de negocio, portal de cliente sin contraseña, analíticas, PWA por negocio y canje con verificación por WhatsApp).

### Estado técnico verificado hoy (17 de diciembre de 2026)
- **Rama actual:** `master`
- **Último commit registrado:** `4a7b7` (`docs(readme): actualizar README al estado actual del proyecto`)
- **Cambios locales en el árbol de trabajo (pendientes de commit):**
  - **1) Acceso directo de clientes sin enlace mágico ni mostrador**: `/acceso` valida **nombre completo + correo o teléfono** (`CustomerAuthController`, `CustomerRepository::findOneByNameAndIdentifier`), elimina la pestaña "Vincular cliente" del menú de negocio y deja `/acceso/confirmar/{token}`, `/acceso/vincular` y `/dashboard/vincular-cliente` como redirecciones limpias.
  - **2) Verificación de canje con código aleatorio de 6 dígitos vía WhatsApp (5 minutos)**: migración `Version20261217054500`, campos `redeemCode` y `redeemCodeExpiresAt` en `LoyaltyCard`, endpoint `POST /dashboard/card/{id}/redeem-code`, validación obligatoria en `redeemCard()`, payload `wa.me` en `BrandThemeService`, modal reutilizable (`_redeem_modal.html.twig`), controlador JS (`redeem-verification.js`) e integración en Resumen, Ficha de cliente, Escáner QR y barra *Modo negocio* de `/tarjeta/{cardToken}`.
  - **3) Clasificación de clientes por antigüedad real en cada negocio (`Nuevo` / `Frecuente` / `Leal`)**: servicio `CustomerLoyaltyTierService`, consulta agregada `StampTransactionRepository::findActivityBoundsByCustomerForBusiness()`, pills de filtro y badges en `/dashboard/clientes` y `/dashboard/clientes/{id}`.
  - **4) Limpieza de código sin uso**: eliminación de entidades/repositorios/tablas legadas (`CustomerMagicLink`, `CustomerLinkRequest` vía `Version20261217190000`), `AccountMailerService`, `RegistrationFormType`, plantillas huérfanas (`customer_link`, `customer_access_confirm`, `customer_link_confirm`, `emails/password_reset`, `registration/register`), `public/css/register.css`, `public/js/register.js`, limiter `password_reset` sin uso y métodos/comentarios muertos en `PlanRepository` y `RewardProgramRepository`.
  - **5) Pruebas actualizadas y nuevas**: `CustomerLoyaltyTierServiceTest` (nuevo), `BrandThemeServiceTest`, `BusinessClientsAndProgramsTest`, `CriticalFlowsTest` y `CustomerAccessTest`.
- **Migraciones Doctrine:** `13 / 13` ejecutadas (`Already at latest version`: `Version20261217190000`) y `doctrine:schema:validate` en verde.
- **Suite PHPUnit:** `OK (78 tests, 402 assertions)` — 0 errores, 0 fallos, 0 warnings.

### Correcciones de la revisión integral (27 de diciembre de 2026)
Tras integrar los PR de `develop` (rama `main`, commit `589a565`) se probó el sistema completo en la BD de pruebas y se corrigió:
- **Límite de clientes del plan** que no se respetaba → `PlanLimitService` en el portal `/p/{token}` (y uso visible en *Cuenta*).
- **Negocio suspendido/vencido seguía dando de alta clientes** → bloqueado en `PlanLimitService` (los existentes siguen entrando).
- **Suplantación por teléfono en el portal** (otro nombre sobrescribía la cuenta) → el nombre debe coincidir, nunca se sobrescribe, con rate limiter.
- **Fuerza bruta del código de canje** → `redeem_code_attempts` (5 fallos invalidan) + `redeem_code_generation` (5 códigos / 15 min por tarjeta).
- **Clasificación de clientes** → meses desde el alta en el negocio hasta hoy.
- **Movimientos con hora 00:00** → se guarda y muestra la hora real.
- **Conteo de programas incluía archivados** → solo activos en Resumen y datos en vivo.
- **Comprobantes de pago públicos** → `var/uploads/payment_proofs/` + ruta admin `app_admin_subscription_proof` (migración de datos `Version20261227233509`).
- **Manifest genérico como `text/plain`** → ruta `app_manifest` con `application/manifest+json`.
- **Color de marca inconsistente / invisible en modo oscuro** → `Business::getBrandColor()` con `#1e3a8a` por defecto, `--lq-brand-ring`, texto de marca con `oklch` relativo y `--lq-on-brand` fijo en estilos `dark`/`light`.
- **Input de archivo con texto del navegador ("Choose File")** → componente `.lq-file` ("Elegir archivo") en `app-base.js`.
- Suite: `OK (98 tests, 532 assertions)`. Pendiente: correo de contacto real en las páginas legales.

### Optimización de consultas e índices (27 de diciembre de 2026)
- Migración `Version20261228034755` (`stamp_transaction.business_id` + 3 índices compuestos) y reescritura de las consultas del panel: ver **3. Índices y rendimiento**.
- Resumen, Clientes e Inactivos paginados en el servidor; Movimientos y Analíticas con totales en SQL; admin con conteos agrupados.
- Suite: `OK (103 tests, 577 assertions)` (nuevo `ServerPaginationTest` y prueba unitaria de `business_id`).

### Correcciones tras la QA completa en navegador (28 de diciembre de 2026)
Se probó todo el sistema en navegador con `loyalty_qr_test` y se corrigieron los 5 problemas encontrados:
1. **Resumen perdía búsqueda y página tras "+1 Sello"/canje** → `/dashboard?q=&page=` + `redirect_to` (ver 5.4).
2. **Analíticas contaba a todos como "Otro" en sexo** → el registro guarda `F`/`M`/`O`; `Customer::normalizeSex()` acepta también los valores antiguos (`female`/`male`, `Mujer`/`Hombre`) y `Customer::getSexLabel()` muestra "Femenino/Masculino/Otro" en la ficha. El portal ya no guarda valores fuera de la lista.
3. **Planes retirados en el select del admin** → `AdminBusinessType` solo ofrece planes activos, más el plan actual del negocio (marcado "· retirado") al editar.
4. **Sesiones de admin, negocio y cliente se cerraban entre sí** → ver 5.3 (cookie de cliente que no reemplaza sesiones, `invalidate_session: false`, registro desde el navegador del negocio sin iniciar sesión de cliente, `BusinessAreaAccessDeniedHandler`).
5. **Escáner por teléfono/correo solo mostraba la tarjeta más reciente** → `LoyaltyCardRepository::findByBusinessAndCustomerIdentifier()` devuelve todas (máx. 20) y `scan.html.twig` lista `cardChoices` para elegir.
- Suite: `OK (113 tests, 640 assertions)` (nuevo `RevisionQaFixesTest`).

Una segunda QA completa encontró 2 problemas más, también corregidos:
6. **"Marcar pagado" se saltaba un mes en fin de mes** (31/03 + 1 mes daba 01/05) → `SubscriptionController::addMonths()` ajusta al último día del mes destino (31/03 → 30/04, 31/01 → 28/02). Ojo: el día queda ajustado en las renovaciones siguientes (28/02 + 1 mes = 28/03).
7. **El admin no podía buscar negocios por número de cuenta** → la búsqueda de `/admin` incluye `b.customerNumber` (acepta `LQ-00002` o un parcial como `00002`), y el listado muestra el número bajo el nombre.
- Suite: `OK (116 tests, 654 assertions)`. Ambos verificados en navegador con `loyalty_qr_test`.

La tercera QA completa dejó 2 cambios de reglas, aplicados también:
8. **El límite de `/acceso` bloqueaba a clientes legítimos**: contaba también los accesos correctos y solo por IP (5 / 15 min), así que en un negocio con WiFi compartido el 6.º cliente que entraba quedaba bloqueado. Ahora `CustomerLoginThrottle` solo cuenta los **fallos** (cuenta inexistente o nombre que no coincide, en `/acceso` y en `/p/{token}`): 5 por IP + teléfono/correo (adivinar el nombre de una cuenta) y 20 por IP (recorrer teléfonos). Los campos vacíos tampoco gastan intentos.
9. **Teléfonos solo de México: únicamente 10 dígitos, sin código de país** (`App\Util\PhoneNumber`). Antes `+52 229…` se guardaba como `52229…`: no lo encontraba el escáner ni `/acceso` con el número de 10 dígitos, y la misma persona podía registrarse dos veces. Regla actual (cliente en `/p/{token}` y WhatsApp del negocio en el admin):
   - Solo se aceptan números, exactamente 10 (`PhoneNumber::isValid`, `/^\d{10}\z/`). No se aceptan `+`, espacios, guiones ni paréntesis, y como son 10 exactos tampoco cabe el `52`. Lo inválido se **rechaza** (no se "limpia"): "Tu WhatsApp debe tener únicamente 10 dígitos, sin código de país (ej. 2291234567)."
   - En el navegador, `[data-phone-input]` (`app-base.js`) borra al vuelo cualquier signo al escribir o pegar y `maxlength="10"` impide teclear más. Lo pegado no se recorta: pegar `+52 229 123 4567` deja 12 dígitos y el formulario no se envía hasta quitar el `52` (recortar daría en silencio un número equivocado).
   - Cada campo muestra el texto de ayuda "Únicamente 10 dígitos, sin código de país". En la interfaz no se usa la palabra "lada": mucha gente la entiende como los 3 primeros dígitos del número (la región), no como el código de país.
   - Al **buscar** (`/acceso`, escáner) se sigue tolerando que escriban `+52`, espacios o guiones (`PhoneNumber::normalize`).
   - El código de país solo se agrega al abrir WhatsApp (`BrandThemeService`, el que configura el negocio, `52` por defecto; etiqueta "Código de país para WhatsApp (México: 52)"). La migración `Version20261228220000` limpia los datos guardados antes de la regla.
- Suite: `OK (137 tests, 737 assertions)` (nuevos `PhoneAndAccessLimitTest` y `PhoneNumberTest`), verificados en navegador con `loyalty_qr_test`.
10. **Alta de programa sin validar en servidor**: con un POST directo (saltando el `required` del HTML) se creaba un programa sin nombre o sin recompensa. `RewardProgramController::new()` ahora los exige (mismo mensaje que `edit()`: "Completa el nombre del programa y la recompensa.") y, igual que al topar el límite de programas del plan, vuelve a pintar el formulario con lo capturado (HTTP 422) en vez de redirigir y vaciarlo.
11. **Variables de plantilla ilegibles en modo claro**: los chips `.token-chip` (`{cliente}`, `{negocio}`…, en Personalización e Inactivos) son `<button>` y no heredaban el color del texto: quedaban blanco sobre blanco. Ahora usan `color: var(--lq-text-primary)` (contraste 17.8:1 en claro, 16.2:1 en oscuro). `dashboard.css` pasa a `?v=20261228b`.
- Suite: `OK (151 tests, 798 assertions)` (incluye la regla estricta de teléfono del punto 9 y `app-base.js?v=20261228`), verificados en navegador con `loyalty_qr_test`.

### Inventario de funcionalidades completadas
- [x] Panel de administración (`/admin/*`) con firewall propio, alta/edición/suspensión con modal/borrado de negocios, reinicio de acceso, planes de suscripción, aprobación/rechazo de pagos manuales y datos bancarios.
- [x] Comando CLI `php bin/console app:admin:create` para alta y recuperación de administradores.
- [x] Autenticación de negocios con configuración inicial autónoma, clave de recuperación de 4 caracteres, validación en vivo de contraseñas y bloqueo por suspensión/vencimiento.
- [x] Acceso directo de clientes sin contraseña (`/acceso` con nombre + correo/teléfono) + dispositivo recordado de 180 días (`lq_customer_device`) + revocación en BD al cerrar sesión.
- [x] Portal de registro por QR (`/p/{token}`), portal global "Mis negocios y tarjetas" (`/mi-tarjeta`), portal por negocio (`/negocio/{id}/cliente`), tarjeta digital (`/tarjeta/{cardToken}`) e historial paginado.
- [x] Panel de negocio separado en pestañas: Resumen (KPIs + tabla en vivo cada 3.5 s), Programas (alta, edición, archivado, regla 1/día, QR SVG y descarga PNG), Clientes (lista, clasificación Nuevo/Frecuente/Leal con filtros, ficha individual, configuración de campos de registro y Analíticas Chart.js), Movimientos, Inactivos (WhatsApp), Escáner QR, Personalización y Cuenta/Suscripción.
- [x] Personalización visual con 6 estilos (incluido `photo` con portada), 10 iconos, 4 formas, 8 paletas, vista previa fiel, autoguardado AJAX y contraste automático YIQ (`--lq-on-brand`).
- [x] Canje de premios protegido con `PESSIMISTIC_WRITE`, `reward_token` único y **código aleatorio de 6 dígitos enviado por WhatsApp con validez de 5 minutos** en todas las pantallas de canje.
- [x] PWA dinámica por negocio (manifest + iconos GD con ETag + service worker + banner de instalación Android/iOS).
- [x] Modo oscuro global con tokens `--lq-*` compartidos y páginas legales (`/terminos`, `/privacidad`).
- [x] Suite de pruebas automatizadas (15 suites funcionales + 5 suites unitarias = 151 tests, 798 assertions al 2026-12-28).

---

## 9. Pendientes, deuda técnica detectada y hoja de ruta recomendada

### A. Pendientes inmediatos (detectados en la revisión del 17 de diciembre de 2026)

1. **Cambios sin commit en Git**: los cambios del 17 de diciembre (acceso directo de clientes, verificación de canje por WhatsApp, clasificación Nuevo/Frecuente/Leal, limpieza de código sin uso y documentación) están en el árbol de trabajo listos para organizarse en commits atómicos siguiendo Conventional Commits. Además, `config/reference.php` aparece modificado únicamente por fin de línea (`LF` vs `CRLF`) y conviene restaurarlo (`git checkout -- config/reference.php`) antes de commitear.
2. **Placeholders de correo en páginas legales**: `templates/legal/privacy.html.twig` (línea 67) y `templates/legal/terms.html.twig` (línea 109) aún contienen el marcador `[correo de contacto de jgorapx-sys]`. Reemplazar por el correo oficial de contacto antes de publicar.
3. ~~**Versiones de cache-busting `?v=` desalineadas en plantillas**~~ (resuelto el 27/12/2026: unificadas en `20261227`; hoy `dashboard.css` va en `20261228`). Antes: `dashboard.css` se referencia con `?v=20261211`, `?v=20261216` y `?v=20261217` según la vista (y `customer-portal.css` mezcla `?v=20261211` y `?v=20261216`). Unificar la versión en las vistas que comparten hoja de estilos evita estilos viejos cacheados en el navegador.
4. ~~**Placeholder menor en `/dashboard/escanear`**~~ (resuelto el 28/12/2026: ahora menciona el teléfono). Antes: el input de búsqueda de `templates/business/scan.html.twig` dice *"Pega la URL del QR, token o correo del cliente..."*, pero `LoyaltyCardRepository` ya busca también por **teléfono** (y normaliza dígitos); conviene actualizar ese texto para que el operador lo sepa.

### B. Consideraciones técnicas y de seguridad a valorar

1. **Balance de seguridad en acceso directo de clientes (`/acceso`)**: entrar solo con nombre + correo o teléfono elimina fricción y dependencia de SMTP, y el canje de premios está fuertemente protegido por el código de 5 minutos enviado al WhatsApp real del titular. Aun así, cualquier persona que conozca el nombre exacto y el teléfono/correo de un cliente podría abrir `/mi-tarjeta` y ver su progreso o datos básicos. `CustomerLoginThrottle` mitiga intentos masivos (solo cuentan los fallos: 5 por IP + cuenta y 20 por IP cada 15 min); si a futuro se requiere mayor privacidad de lectura, considerar un código de verificación opcional.
2. ~~**Límite de intentos fallidos sobre `redeem_code`**~~ (resuelto el 27/12/2026: `redeem_code_attempts`, ver 5.7). Antes: `redeemCard()` exige estar autenticado como el negocio dueño de la tarjeta y el código caduca en 5 minutos, pero no limita cuántos códigos erróneos se pueden probar dentro de esos 5 minutos. Agregar un contador (por ejemplo, invalidar el código tras 5 intentos incorrectos) cerraría cualquier intento de adivinación en caja.
3. ~~**Granularidad diaria en `StampTransaction::setCreatedAt()`**~~ (resuelto el 27/12/2026: se guarda la hora real y las vistas la muestran). Antes: en `src/Entity/StampTransaction.php` (línea 112), el setter sigue aplicando `$createdAt->setTime(0, 0, 0)`. Funciona bien con el desempate por `id DESC`, pero si se desea mostrar la hora exacta del sello/canje en movimientos o en la tarjeta del cliente, habrá que conservar hora/minuto/segundo (las consultas de `hasEarnedStampToday` y rangos ya operan con `>= start` y `< end`).
4. **Mensaje de WhatsApp de canje configurable**: hoy usa la constante fija `BrandThemeService::DEFAULT_REDEEM_WHATSAPP_TEMPLATE`. Si algún comercio pide personalizar el texto del mensaje de verificación, podría agregarse en `/dashboard/personalizacion` validando que siempre incluya `{codigo}`.

### C. Pendientes antes de pasar a producción

1. **Verificación manual en dispositivos reales (HTTPS)**: probar el banner de instalación PWA (`beforeinstallprompt` en Android Chrome/Edge e instructivo manual en iOS Safari) y el flujo de apertura de `wa.me` + captura de código de 5 minutos desde celular real a través de un túnel HTTPS o dominio de staging.
2. **Variables de entorno y limpieza de repositorio**:
   - Definir un `APP_SECRET` seguro en producción (en `.env` está vacío).
   - Subir `innodb_buffer_pool_size` en MySQL/MariaDB (XAMPP trae 16M; ver 3. Índices y rendimiento).
   - Configurar `APP_ENV=prod`, caché compilado, HTTPS obligatorio y respaldos periódicos de BD + `public/uploads/{logos,covers,payment_proofs}/`.
   - Configurar `MAILER_DSN` real únicamente si en el futuro se habilitan correos salientes (hoy está en `null://null` y ningún flujo activo depende de SMTP).
   - Evaluar si mantener o retirar `composer.phar` de la raíz del repositorio.
3. **Mejoras funcionales opcionales (siguiente etapa)**:
   - Exportación CSV/Excel de movimientos y cartera de clientes (incluyendo su nivel `Nuevo`/`Frecuente`/`Leal`).
   - ~~Búsqueda y paginación en tabla de tarjetas del Resumen~~ (resuelto el 27/12/2026, en el servidor).
   - Paginar los movimientos **dentro de un día** en `/dashboard/movimientos` si un negocio llega a miles de movimientos diarios (hoy cada día de la página se muestra completo; el SQL ya es rápido, el costo es dibujar la tabla).
   - Integración opcional con WhatsApp Cloud API (si algún negocio quiere envío automático del código de 6 dígitos sin abrir la app de WhatsApp manualmente).
