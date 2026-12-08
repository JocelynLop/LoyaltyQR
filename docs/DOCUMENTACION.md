# Documentación Técnica del Proyecto — Loyalty QR

**Última actualización:** 5 de diciembre de 2026  
**Framework:** Symfony 7.4 · PHP >= 8.2 · Doctrine ORM 3.8 · MariaDB/MySQL  
**Zona horaria configurada:** `America/Mexico_City` (`src/Kernel.php`)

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
9. [Observaciones técnicas y hoja de ruta recomendada](#9-observaciones-técnicas-y-hoja-de-ruta-recomendada)

---

## 1. ¿Qué es Loyalty QR y qué problema resuelve?

**Loyalty QR** es una plataforma web multi-negocio para digitalizar las tradicionales tarjetas de sellos en papel (por ejemplo, *"junta 10 sellos y gana 1 café gratis"*).

### Actores del sistema
1. **Negocio (`Business`)**: comercio registrado con cuenta propia (correo y contraseña). Gestiona sus programas de recompensa, personaliza la apariencia de sus tarjetas, imprime su código QR, otorga sellos, cobra/canjea premios, audita movimientos diarios/mensuales y contacta por WhatsApp a clientes que dejaron de visitar el local.
2. **Cliente final (`Customer`)**: persona que escanea el QR del negocio para crear su tarjeta digital en segundos (sin instalar apps). Protege su cuenta con contraseña, consulta su progreso y muestra el QR de su tarjeta en caja para sumar sellos o reclamar premios.

### Principio clave de diseño: aislamiento multi-negocio
Cada negocio es propietario estricto de sus programas (`RewardProgram`), sus clientes (`Customer`) y sus tarjetas (`LoyaltyCard`):
- Si una persona se registra en **Café A** y en **Barbería B**, existen dos registros `Customer` independientes (uno vinculado a Café A y otro a Barbería B). Ningún negocio puede ver clientes ni tarjetas de otro comercio.
- Sin embargo, si el cliente usa la **misma contraseña** en ambos comercios, al iniciar sesión en el portal global (`/mi-tarjeta`), el sistema verifica cada cuenta individualmente y le muestra **todos sus negocios y tarjetas agrupados** en una sola vista.

---

## 2. Arquitectura general y estructura de archivos

La aplicación sigue el patrón MVC clásico de Symfony con separación por capas (Controladores, Entidades, Repositorios, Servicios, Formularios, Seguridad, Event Subscribers, Extensiones Twig y activos estáticos en `public/`):

```text
c:\xampp\htdocs\loyalty_qr\
├── config/
│   ├── packages/
│   │   ├── framework.yaml           # Proxy de confianza (cloudflared/ngrok) y sesiones
│   │   ├── security.yaml            # Firewall `main`, provider `Business`, BusinessAuthenticator, remember_me
│   │   ├── doctrine.yaml            # Configuración ORM
│   │   └── ...                      # Twig, validator, mailer, messenger, asset_mapper, etc.
│   └── services.yaml                # Autowiring y autoconfiguración de `App\`
├── docs/
│   └── DOCUMENTACION.md             # Este documento
├── migrations/                      # Evolución histórica del esquema de BD (6 migraciones)
├── public/
│   ├── css/
│   │   ├── app-base.css             # Tokens CSS (`--lq-*`), tipografía y utilidades globales
│   │   ├── login.css                # Vista `/login` y vistas públicas de acceso de cliente
│   │   ├── register.css             # Vista `/register` (alta de comercio, cerrada desde F3)
│   │   ├── program-new.css          # Vista `/program/new` (alta de programa + regla diaria)
│   │   ├── dashboard.css            # Todo el panel `/dashboard/*` (KPIs, QR, tabla en vivo, escáner, etc.)
│   │   ├── analytics.css            # Vista `/dashboard/analiticas` (tabs de periodo, grids de gráficas)
│   │   ├── legal.css                # Vistas `/terminos` y `/privacidad` (prosa simple)
│   │   └── customer-portal.css      # Todas las vistas de cliente + preview en vivo de tarjeta
│   ├── js/
│   │   ├── app-base.js              # Utilidades globales (`window.LoyaltyApp.isValidHex`) + toggle de tema
│   │   ├── login.js                 # Login de negocios: ver/ocultar contraseña, bloqueo doble envío
│   │   ├── register.js              # Sincronía del color hex y bloqueo doble envío
│   │   ├── program-new.js           # Bloqueo doble envío al crear programa
│   │   ├── dashboard.js             # Copiar QR, filtros, WhatsApp, preview en vivo, cámara QR y polling live
│   │   ├── analytics.js             # Dibuja las gráficas Chart.js de `/dashboard/analiticas` desde el JSON embebido
│   │   ├── vendor/chart.umd.min.js  # Chart.js 4.4.9 vendorizado (sin CDN)
│   │   └── customer-portal.js       # Copiar enlace de tarjeta (sin contraseña: el cliente ya no la usa)
│   ├── icons/icon-192.png, icon-512.png  # Iconos PWA genéricos (respaldo cuando no hay un negocio en contexto)
│   ├── manifest.webmanifest         # Manifest PWA genérico (`start_url: /mi-tarjeta`); cada negocio tiene el suyo dinámico, ver `PwaController`
│   ├── sw.js                        # Service worker mínimo: cachea solo el app-shell estático + `offline.html`
│   ├── offline.html                 # Página estática de respaldo sin red (la sirve `sw.js`)
│   └── uploads/logos/               # Logotipos subidos por negocios (PNG/JPG/WEBP)
├── src/
│   ├── Kernel.php                   # Fija zona horaria `America/Mexico_City`
│   ├── Controller/
│   │   ├── HomeController.php               # Ruta `/`
│   │   ├── SecurityController.php           # Rutas `/login` y `/logout`
│   │   ├── RegistrationController.php       # Ruta `/register`
│   │   ├── RewardProgramController.php      # Rutas `/program/*`
│   │   ├── BusinessDashboardController.php  # Rutas `/dashboard/*` (10 endpoints)
│   │   └── CustomerPortalController.php     # Rutas públicas de clientes (`/p/{token}`, `/mi-tarjeta`, etc.)
│   ├── Entity/
│   │   ├── Business.php
│   │   ├── RewardProgram.php
│   │   ├── Customer.php
│   │   ├── LoyaltyCard.php
│   │   └── StampTransaction.php
│   ├── EventSubscriber/
│   │   └── PublicUrlSubscriber.php          # Recuerda automáticamente el origen público (túnel/dominio)
│   ├── Form/
│   │   └── RegistrationFormType.php         # Formulario de alta de negocio
│   ├── Repository/
│   │   ├── BusinessRepository.php
│   │   ├── CustomerRepository.php
│   │   ├── LoyaltyCardRepository.php
│   │   ├── RewardProgramRepository.php
│   │   └── StampTransactionRepository.php
│   ├── Security/
│   │   └── BusinessAuthenticator.php        # Autenticador de formulario para `Business`
│   ├── Service/
│   │   ├── BrandThemeService.php            # Catálogos de personalización + motor de WhatsApp
│   │   ├── PublicUrlService.php             # Resolución de URL pública para QR
│   │   └── QrCodeService.php                # Generación QR SVG y PNG
│   └── Twig/
│       └── BrandExtension.php               # Funciones Twig `lq_stamp_icon_svg` y `lq_brand_catalog`
├── templates/
│   ├── base.html.twig                       # Layout raíz + inyección de variables CSS de marca
│   ├── home/index.html.twig
│   ├── security/login.html.twig
│   ├── registration/register.html.twig
│   ├── program/new.html.twig
│   ├── business/
│   │   ├── _topbar.html.twig                # Cabecera fija y barra de navegación del panel
│   │   ├── _cards_table.html.twig           # Parcial reutilizado por carga inicial y polling live
│   │   ├── dashboard.html.twig
│   │   ├── customization.html.twig
│   │   ├── movements.html.twig
│   │   ├── inactive_customers.html.twig
│   │   └── scan.html.twig
│   └── customer/
│       ├── program_portal.html.twig
│       ├── lookup.html.twig
│       └── card.html.twig
└── tests/
    └── Unit/BrandThemeServiceTest.php       # 4 pruebas unitarias sobre `BrandThemeService`
```

---

## 3. Modelo de datos y migraciones

### Diagrama Entidad-Relación (ER)

> ⚠️ Rediseño F3 (2026-12-07): el cliente dejó de estar aislado por negocio. `Customer`
> ya no tiene `business_id` ni contraseña: su teléfono es su identidad GLOBAL, y
> `LoyaltyCard` (con sus propios `business_id`+`customer_id`) es lo único que vincula a un
> cliente con un negocio. Ni `Business` ni `Customer` usan ya un `qrToken`/token de reset
> propio para login.

```mermaid
erDiagram
    BUSINESS ||--o{ REWARD_PROGRAM : "crea"
    BUSINESS ||--o{ LOYALTY_CARD : "emite"
    BUSINESS }o--|| PLAN : "suscrito a (opcional)"
    BUSINESS ||--o{ CUSTOMER_LINK_REQUEST : "confirma en mostrador"
    CUSTOMER ||--o{ LOYALTY_CARD : "es titular (en N negocios)"
    CUSTOMER ||--o{ CUSTOMER_DEVICE : "dispositivos recordados"
    CUSTOMER ||--o{ CUSTOMER_MAGIC_LINK : "enlaces de acceso"
    CUSTOMER ||--o{ CUSTOMER_LINK_REQUEST : "códigos de vinculación"
    REWARD_PROGRAM ||--o{ LOYALTY_CARD : "rige reglas"
    LOYALTY_CARD ||--o{ STAMP_TRANSACTION : "registra historial"

    BUSINESS {
        int id PK
        string username UK "identificador de login, NO el correo"
        string email UK "opcional, solo contacto"
        json roles
        string password "nullable hasta que el negocio lo configura"
        string business_name
        string owner_name
        string whatsapp
        string customer_number UK "LQ-00001, asignado tras el primer flush"
        string logo_path
        string primary_color
        string secondary_color
        string card_style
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
        int program_limit "respaldo si no tiene plan"
        int customer_limit "respaldo si no tiene plan"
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
        string recovery_key_hash "password_hash() de 4 caracteres, NO el hasher de Symfony"
        int failed_key_attempts
        bool account_locked
    }

    PLAN {
        int id PK
        string name
        text description
        decimal monthly_cost
        int program_limit "null = sin límite"
        int customer_limit "null = sin límite"
        bool active "false = retirado, nunca se borra"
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
        string phone UK "identidad GLOBAL, ya no por negocio"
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
        string validator_hash "sha256 del validador; el valor en claro nunca se guarda"
        datetime created_at
        datetime last_used_at
        datetime expires_at
        string user_agent
    }

    CUSTOMER_MAGIC_LINK {
        int id PK
        int customer_id FK
        string token_hash UK "sha256 del token; expira en 15 min, un solo uso"
        datetime created_at
        datetime expires_at
        datetime used_at
    }

    CUSTOMER_LINK_REQUEST {
        int id PK
        int customer_id FK
        int confirmed_by_business_id FK
        string code UK "6 dígitos en claro; expira en 10 min, un solo uso"
        datetime created_at
        datetime expires_at
        datetime used_at
    }

    PAYMENT_SETTINGS {
        int id PK "fijo, singleton (getOrCreate)"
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
        string status
        string card_token UK
        string reward_token
        datetime created_at
        datetime last_activity_at
        datetime last_redeemed_at
        datetime last_whatsapp_sent_at
    }

    STAMP_TRANSACTION {
        int id PK
        int loyalty_card_id FK
        int stamps_delta
        string type
        string note
        datetime created_at
    }
```

Además existe `ADMIN_USER` (`id`, `email` UK, `password`, `name`, `created_at`), sin relación
directa con el resto del modelo: vive en su propio firewall/provider (`app_admin_provider`),
completamente aislado de `Business`/`Customer`.

### Detalle de tokens y secretos

| Campo | Entidad | Formato | Propósito |
| --- | --- | --- | --- |
| `qrToken` | `RewardProgram` | `bin2hex(random_bytes(16))` (32 hex) | URL pública del programa (`/p/{token}`) impresa en el QR del local. |
| `cardToken` | `LoyaltyCard` | `bin2hex(random_bytes(16))` (32 hex) | Identificador permanente de la tarjeta digital (`/tarjeta/{cardToken}`). |
| `rewardToken` | `LoyaltyCard` | `bin2hex(random_bytes(16))` (32 hex) | **Token efímero de un solo uso**: se genera solo cuando `currentStamps >= requiredStamps`, se añade como `?r={rewardToken}` en el QR del cliente y se borra (`null`) en el instante exacto del canje. |
| `selector:validator` | `CustomerDevice` (cookie `lq_customer_device`) | `bin2hex(random_bytes(16))` : `bin2hex(random_bytes(32))` | Cookie de "dispositivo recordado" del cliente, 180 días. Solo se guarda `sha256(validator)` en BD; el valor en claro nunca persiste. |
| token del enlace mágico | `CustomerMagicLink` | `bin2hex(random_bytes(32))` (64 hex), solo se guarda su `sha256` | Acceso de cliente por correo (`/acceso` → `/acceso/confirmar/{token}`), vence en 15 min, un solo uso. |
| `code` | `CustomerLinkRequest` | 6 dígitos numéricos, **en claro** en BD | Código de vinculación en mostrador (`/dashboard/vincular-cliente` → `/acceso/vincular`), vence en 10 min, un solo uso. |
| clave de recuperación | `Business.recoveryKeyHash` | 4 caracteres alfanuméricos (`password_hash()` normal de PHP, no el hasher de Symfony) | El propio negocio la fija en `/negocio/configurar`; el admin nunca la conoce ni la genera. 5 intentos fallidos en `/negocio/recuperar` bloquean la cuenta (`accountLocked`). |

### Cronología de migraciones existentes (`migrations/`)
1. `Version20261130180920.php` / `Version20261130180941.php`: permiten valores `NULL` en `business.description` y `business.contact_info` para agilizar el registro inicial.
2. `Version20261130202838.php`: agrega índice único a `customer.qr_token`, añade `card_token` y relación `program_id` a `loyalty_card`, corrige la clave foránea de `customer_id` y agrega `reward_program.qr_token` (rellenando registros existentes).
3. `Version20261201212432.php`: añade columnas de personalización y WhatsApp en `business` (`secondary_color`, `card_style`, `stamp_icon`, `stamp_shape`, `card_subtitle`, `whatsapp_country_code`, `whatsapp_template`) y columnas de control de ciclo de vida en `loyalty_card` (`reward_token`, `created_at`, `last_activity_at`, `last_redeemed_at`, `last_whatsapp_sent_at`), con migración de datos históricos.
4. `Version20261204062520.php`: introduce el **aislamiento multi-negocio** agregando `customer.business_id` (duplicando automáticamente clientes compartidos en distintos negocios y reasignando sus tarjetas) y añade `reward_program.one_stamp_per_day`.
5. `Version20261204151000.php`: añade `customer.password` (nullable) para autenticar clientes y proteger sus tarjetas.
6. `Version20261206040607.php`, `Version20261206063906.php`, `Version20261207162022.php`: ajustes menores de panel admin (p. ej. `business.primary_color` pasa a nullable: el admin ya no lo fija al crear un negocio).
7. **`Version20261207184007.php` (F3 — el cambio más grande del proyecto hasta ahora)**: revierte por completo el aislamiento multi-negocio de clientes y el login por contraseña.
   - Crea `plan`, `customer_device`, `customer_magic_link`, `customer_link_request` y `payment_settings`.
   - `business`: agrega `username` (nuevo identificador de login, único), `owner_name`, `whatsapp`, `customer_number`, `ask_email`/`ask_sex`/`ask_birthdate`, `plan_id`, `signup_at`, `deactivated_at`/`deactivation_reason`, campos de comprobante de pago, `recovery_key_hash`/`failed_key_attempts`/`account_locked`; **elimina** `reset_token_hash`/`reset_token_expires_at`; `email` y `password` pasan a nullable.
   - `customer`: **elimina** `business_id`, `password`, `qr_token`, `reset_token_hash`/`reset_token_expires_at`; agrega `sex`, `birth_month`, `birth_day`, `registered_at`; `phone` y `email` pasan a únicos globalmente (antes el índice único era compuesto con `business_id`).
   - Aplicada sobre datos de desarrollo/prueba ya vaciados (no hubo migración de datos históricos: el usuario confirmó que los datos existentes eran desechables en esta fase).

---

## 4. Mapa completo de rutas (Endpoints HTTP)

> El antiguo `ROLE_USER` de negocio se renombró a `ROLE_BUSINESS` en F3 (en todos los `#[IsGranted]`).

| Método | Ruta | Nombre de ruta | Controlador / Método | Acceso | Descripción |
| --- | --- | --- | --- | --- | --- |
| `GET` | `/` | `app_home` | `HomeController::index` | Público | Punto de entrada puro: redirige según el principal autenticado (`/dashboard`, `/mi-tarjeta` o `/login`). Nunca renderiza contenido propio. |
| `GET, POST` | `/login` | `app_login` | `SecurityController::login` | Público | Login de NEGOCIOS (usuario + contraseña, interceptado por `BusinessAuthenticator`). Si el negocio aún no fijó contraseña, lo desvía a `/negocio/configurar`. |
| `GET` | `/logout` | `app_logout` | `SecurityController::logout` | Negocio o cliente | Cierre de sesión (firewall `main`). Si es un `Customer`, `CustomerLogoutSubscriber` revoca también su `CustomerDevice` en BD. |
| `GET, POST` | `/register` | `app_register` | `RegistrationController::register` | Público | Cerrada: ya no da de alta negocios, solo redirige a `/login` con un flash explicando que el alta la hace el admin. |
| `GET, POST` | `/negocio/configurar` | `app_business_setup` | `Business\BusinessSecurityController::setup` | Negocio (sesión de setup) | Primera entrada de un negocio recién creado por el admin: fija su contraseña Y su clave de recuperación de 4 caracteres en un mismo paso. |
| `GET, POST` | `/negocio/recuperar` | `app_business_recovery` | `Business\BusinessSecurityController::recovery` | Público | Usuario + clave de 4 caracteres → nueva contraseña. 5 intentos fallidos bloquean la cuenta (`accountLocked`), solo el admin la desbloquea ("Reiniciar acceso"). |
| `GET, POST` | `/dashboard/cuenta` | `app_business_account` | `Business\BusinessAccountController::index` | `ROLE_BUSINESS` | Cambiar usuario/contraseña/clave (pide la contraseña actual) y subir el comprobante de pago de la suscripción. |
| `GET, POST` | `/dashboard/vincular-cliente` | `app_business_customer_link` | `Business\CustomerLinkController::generate` | `ROLE_BUSINESS` | Genera en pantalla un código de 6 dígitos (10 min) para que un cliente que solo dejó WhatsApp vincule un celular nuevo. |
| `GET` | `/dashboard` | `app_business_dashboard` | `BusinessDashboardController::index` | `ROLE_BUSINESS` | Resumen principal: KPIs, programas con QR y tabla de tarjetas en vivo. |
| `GET` | `/dashboard/live-data` | `app_business_dashboard_live` | `BusinessDashboardController::liveData` | `ROLE_BUSINESS` | Endpoint JSON para polling cada 3.5 s (compara firma SHA-1 `?since=`). |
| `GET, POST` | `/dashboard/personalizacion` | `app_business_customization` | `BusinessDashboardController::customization` | `ROLE_BUSINESS` | Gestión de identidad, logo, colores, estilo, iconos y plantilla WhatsApp. |
| `GET` | `/dashboard/movimientos` | `app_business_movements` | `BusinessDashboardController::movements` | `ROLE_BUSINESS` | Historial filtrado por día, mes o todo + tipo + programa. |
| `GET, POST` | `/dashboard/inactivos` | `app_business_inactive` | `BusinessDashboardController::inactiveCustomers` | `ROLE_BUSINESS` | Lista de clientes inactivos (1..365 días), enlaces `wa.me` y edición de plantilla. |
| `GET` | `/dashboard/analiticas` | `app_business_analytics` | `Business\AnalyticsController::index` | `ROLE_BUSINESS` | Gráficas (Chart.js vendorizado) de actividad diaria, top programas y, si el negocio las pide, segmentación por sexo/cumpleaños. Periodo `?days=30\|90\|365`. |
| `POST` | `/dashboard/card/{id}/whatsapp-sent` | `app_business_card_whatsapp_sent` | `BusinessDashboardController::markWhatsappSent` | `ROLE_BUSINESS` | Endpoint JSON que registra `lastWhatsappSentAt` al hacer clic en WhatsApp. |
| `GET` | `/dashboard/escanear` | `app_business_scan` | `BusinessDashboardController::scan` | `ROLE_BUSINESS` | Escáner QR con cámara (`BarcodeDetector`) o búsqueda manual para sellar/canjear. |
| `POST` | `/dashboard/card/{id}/stamp` | `app_business_card_stamp` | `BusinessDashboardController::addStamp` | `ROLE_BUSINESS` | Suma `+1` sello con bloqueo pesimista y validación de regla diaria. |
| `POST` | `/dashboard/card/{id}/redeem` | `app_business_card_redeem` | `BusinessDashboardController::redeemCard` | `ROLE_BUSINESS` | Canjea recompensa validando `reward_token` único y reinicia el ciclo. |
| `GET, POST` | `/program/new` | `app_program_new` | `RewardProgramController::new` | `ROLE_BUSINESS` | Crea un nuevo programa de recompensas (bloqueado por el límite del `Plan` asignado). |
| `POST` | `/program/{id}/toggle-stamp-rule` | `app_program_toggle_stamp_rule` | `RewardProgramController::toggleStampRule` | `ROLE_BUSINESS` | Alterna `oneStampPerDay` entre ilimitado y 1 sello/día. |
| `GET` | `/program/{id}/qr/download` | `app_program_qr_download` | `RewardProgramController::downloadQr` | `ROLE_BUSINESS` | Descarga el código QR del programa en PNG de alta resolución (escala 12). |
| `GET, POST` | `/p/{token}` | `app_program_public` | `CustomerPortalController::programPortal` | Público | Portal del QR del programa: alta/acceso de cliente por teléfono (sin contraseña). Si ya hay sesión de cliente, abre la tarjeta directo. |
| `GET` | `/acceso` | `app_customer_access` | `CustomerAuthController::requestAccess` | Público | Pide correo o WhatsApp; si hay correo en archivo, manda un enlace mágico de 15 min de un solo uso. Mensaje siempre genérico. |
| `GET` | `/acceso/confirmar/{token}` | `app_customer_access_confirm` | `CustomerAuthController::confirmAccess` | Público | Confirma el enlace mágico: autentica al cliente y emite su cookie de dispositivo recordado. |
| `GET, POST` | `/acceso/vincular` | `app_customer_link_confirm` | `CustomerAuthController::confirmLink` | Público | El cliente captura en su celular nuevo el código de 6 dígitos que le dio el negocio en persona. |
| `GET, POST` | `/mi-tarjeta` | `app_customer_lookup` | `CustomerPortalController::lookup` | Público (requiere sesión de cliente) | Vista agrupada de todos los negocios y tarjetas del cliente autenticado; sin sesión, invita a `/acceso`. |
| `GET` | `/negocio/{id}/cliente` | `app_business_customer_portal` | `CustomerPortalController::businessCustomerLookup` | Público (requiere sesión de cliente) | Igual que `/mi-tarjeta` pero acotado a un único negocio con su branding. |
| `GET` | `/tarjeta/{cardToken}` | `app_customer_card` | `CustomerPortalController::showCard` | Público* | Tarjeta digital: QR grande, últimos 5 movimientos + "Ver todo". Muestra la barra *Modo negocio* si la abre el dueño autenticado. |
| `GET` | `/tarjeta/{cardToken}/historial` | `app_customer_card_history` | `CustomerPortalController::cardHistory` | Público* | Historial completo paginado (20 por página) de una tarjeta. |
| `GET, POST` | `/admin/planes` | `app_admin_plans` / `..._new` / `..._edit` / `..._toggle_active` | `Admin\AdminPlanController` | `ROLE_ADMIN` | CRUD de planes de suscripción (nombre, costo, límite de programas/clientes). Un plan nunca se borra, solo se "retira" (`active=false`). |
| `GET, POST` | `/admin/suscripciones` | `app_admin_subscriptions` / `..._mark_paid` / `..._mark_rejected` | `Admin\SubscriptionController` | `ROLE_ADMIN` | Panel manual de pagos: extiende `subscriptionExpiresAt` N meses o rechaza el comprobante subido por el negocio. Sin proración ni cobro automático. |
| `GET, POST` | `/admin/datos-de-pago` | `app_admin_payment_settings` | `Admin\SubscriptionController::paymentSettings` | `ROLE_ADMIN` | Datos bancarios e instrucciones que ve el negocio al subir su comprobante (`PaymentSettings`, singleton). |
| `POST` | `/admin/negocios/{id}/reiniciar-acceso` | `app_admin_business_reset_access` | `Admin\AdminBusinessController::resetAccess` | `ROLE_ADMIN` | Borra contraseña y clave de recuperación del negocio; vuelve al estado de "primera vez" sin que el admin llegue a conocer ninguna credencial nueva. |
| `GET` | `/terminos` | `app_legal_terms` | `LegalController::terms` | Público | Términos de Servicio (F8). Contenido genérico de referencia; falta reemplazar el correo de contacto placeholder antes de ser definitivo. |
| `GET` | `/privacidad` | `app_legal_privacy` | `LegalController::privacy` | Público | Aviso de Privacidad (F8, estructura LFPDPPP). Mismo pendiente del correo de contacto placeholder. |
| `GET` | `/negocio/{id}/manifest.webmanifest` | `app_business_manifest` | `PwaController::manifest` | Público | Manifest PWA personalizado del negocio (nombre, color de marca, `start_url` a su portal). Requiere GD (ver §7). |
| `GET` | `/negocio/{id}/icon-{size}.png` | `app_business_pwa_icon` | `PwaController::icon` | Público | Icono PWA del negocio (`size` 192 o 512): logotipo centrado sobre su color de marca, o sus iniciales si no subió logo (`PwaIconService`, con `ETag`/304). |

---

## 5. Cómo funciona cada módulo (Flujos paso a paso)

### 5.1 Flujo completo: del QR impreso al canje único anti-fraude

```mermaid
sequenceDiagram
    actor C as Cliente
    participant P as Portal /p/{token}
    participant Card as Tarjeta /tarjeta/{cardToken}
    actor B as Negocio (Autenticado)
    participant Dash as BusinessDashboardController

    B->>Dash: Crea programa (/program/new) y descarga QR PNG
    C->>P: Escanea QR del negocio en el local
    C->>P: Se registra (nombre, WhatsApp; correo/sexo/nacimiento según pida el negocio)
    P-->>C: Reutiliza o crea el Customer GLOBAL por teléfono + LoyaltyCard (0 sellos), emite cookie de dispositivo y redirige a /tarjeta/{cardToken}
    Note over Dash: El dashboard del negocio se actualiza solo en <= 3.5 s (/dashboard/live-data)

    loop En cada visita del cliente
        C->>B: Muestra QR de su tarjeta (/tarjeta/{cardToken})
        B->>Dash: Escanea desde cámara nativa o /dashboard/escanear y pulsa "+1 Sello"
        Dash->>Dash: Bloqueo PESSIMISTIC_WRITE + valida meta y 1 sello/día
        Dash-->>Card: currentStamps++, crea StampTransaction (earn)
    end

    Note over Card: Al completar requiredStamps: status='reward_ready' y se genera rewardToken único
    C->>B: Muestra QR de premio (/tarjeta/{cardToken}?r={rewardToken})
    B->>Dash: Pulsa "Cobrar / Canjear premio"
    Dash->>Dash: Bloqueo PESSIMISTIC_WRITE + hash_equals(rewardToken)
    Dash-->>Card: currentStamps=0, redeemedCount++, rewardToken=null, status='active', StampTransaction (redeem)
    Note over C,B: Si alguien intenta reusar una captura del QR viejo (?r=viejo), se marca "Premio ya cobrado"
```

### 5.2 Estados de una tarjeta (`LoyaltyCard`)

```mermaid
stateDiagram-v2
    [*] --> active : Registro en /p/{token}\n(currentStamps = 0)
    active --> active : POST /stamp\n(currentStamps < requiredStamps)
    active --> reward_ready : POST /stamp alcanza meta\n(genera rewardToken único)
    reward_ready --> active : POST /redeem con rewardToken válido\n(currentStamps = 0, redeemedCount++, rewardToken = null)
```

### 5.3 Autenticación de clientes (passwordless) y de negocios (sin credenciales del admin)

**Clientes — `Customer` implementa `UserInterface`, nunca `PasswordAuthenticatedUserInterface`.**
El teléfono es su identidad global (único en todo el sistema); no existe contraseña en
ningún punto. Tres mecanismos, todos sin contraseña:

1. **Dispositivo recordado** (el de todos los días): al registrarse o vincularse, `CustomerDeviceService` emite la cookie `lq_customer_device` (`selector:validator`, 180 días). `CustomerDeviceAuthenticator` la valida en silencio en cada request (`hash_equals()` contra `CustomerDevice.validatorHash`); si falla o no existe, el usuario sigue anónimo sin ningún error visible.
2. **Enlace mágico por correo** (`/acceso` → `/acceso/confirmar/{token}`): para quien registró correo y cambia de dispositivo. Token de 15 min, un solo uso (`CustomerMagicLink`).
3. **Vinculación en mostrador** (`/dashboard/vincular-cliente` genera el código → `/acceso/vincular` lo confirma): para quien solo dejó WhatsApp. El negocio confirma la identidad en persona y genera un código de 6 dígitos (10 min, un solo uso, `CustomerLinkRequest`); nunca se envía por WhatsApp, se lee en la pantalla del negocio.

Al cerrar sesión (`/logout`), `CustomerLogoutSubscriber` borra el `CustomerDevice` en BD
(no solo expira la cookie), así que una cookie vieja conservada a propósito no revive la sesión.

**Negocios — `Business` implementa `PasswordAuthenticatedUserInterface`, pero el admin nunca fija ni conoce su contraseña.**
El admin crea el negocio solo con `username` (su identificador de login, no el correo) y
sin contraseña. En su primer intento de login, `BusinessAuthenticator` detecta
`!isPasswordSet()` y lo desvía a `/negocio/configurar`, donde el propio negocio fija su
contraseña **y** una clave de recuperación de 4 caracteres (combinando letra y dígito) en
un mismo paso — el admin nunca ve ninguna de las dos. Si la olvida, `/negocio/recuperar`
(usuario + clave → nueva contraseña) la resuelve sola; 5 intentos fallidos bloquean la
cuenta (`accountLocked`), recuperable solo por el admin vía "Reiniciar acceso"
(`Business::resetAccess()`), que borra ambas credenciales y regresa al negocio al estado
de "primera vez" — nunca genera ni entrega una clave nueva en su lugar.

**Un solo firewall (`main`), dos `UserInterface` distintos.** `security.yaml` encadena
`app_business_provider` (por `username`) y `app_customer_provider` (por `phone`) en
`main_provider`, y registra ambos autenticadores (`BusinessAuthenticator` +
`CustomerDeviceAuthenticator`) como `custom_authenticators` del mismo firewall: cada uno
decide por su cuenta si la petición le corresponde (`supports()`).

### 5.4 Actualización en vivo del dashboard ("En vivo")
1. Al renderizar `/dashboard`, `buildDashboardSnapshot()` calcula una firma `sha1` que combina: cantidad de programas, movimientos de hoy, inactivos (30+ días) y, por cada tarjeta, `id:currentStamps:redeemedCount:status:stampedToday:customerName`.
2. `public/js/dashboard.js` consulta `GET /dashboard/live-data?since=<firma>` cada **3.5 segundos** (solo cuando la pestaña está activa/visible y también al recuperar foco).
3. Si la firma coincide, el servidor devuelve `{ ok: true, changed: false }` sin generar HTML.
4. Si cambió, devuelve las nuevas estadísticas y el parcial `business/_cards_table.html.twig` renderizado; JS reemplaza la tabla y aplica la clase `.is-new-row` a cualquier cliente nuevo para destacarlo visualmente.

### 5.5 Personalización visual y vista previa en tiempo real
- `BrandThemeService` define los catálogos oficiales:
  - **5 estilos de tarjeta**: `gradient`, `dark`, `light`, `pattern`, `vibrant`.
  - **10 iconos SVG de sellos**: `check`, `star`, `coffee`, `heart`, `fire`, `crown`, `gift`, `sparkle`, `pizza`, `scissors`.
  - **4 formas de casillas**: `circle`, `rounded`, `square`, `pill`.
  - **8 paletas rápidas de color**: Azul Real, Café Espresso, Verde Esmeralda, Rosa Studio, Morado Berry, Terracota, Negro Ónix y Turquesa Mar.
- `templates/base.html.twig` inyecta `--lq-brand-color` y `--lq-brand-secondary` en el `<body>` cada vez que existe `business` en contexto.
- En `/dashboard/personalizacion`, `dashboard.js` sincroniza al instante los pickers de color, presets, texto, radios y el archivo de logotipo (`FileReader`) sobre `#cardPreviewStage` antes de guardar.
- Al subir un logotipo, el servidor valida MIME (`image/png`, `image/jpeg`, `image/webp`), tamaño <= 2 MB, genera un nombre aleatorio `biz-{id}-{16hex}.{ext}` en `public/uploads/logos/` y borra el archivo previo de forma segura (`basename()`).

### 5.6 Reactivación de clientes inactivos por WhatsApp
1. `LoyaltyCardRepository::findInactiveForBusiness()` calcula el último uso real de cada tarjeta tomando `MAX(stamp_transaction.created_at)` o, si no hay transacciones, `loyalty_card.last_activity_at`.
2. Filtra las tarjetas cuya última actividad supera o iguala el umbral elegido (`days` de 1 a 365, con botones rápidos de 7, 15, 30, 60 y 90 días) y las ordena por mayor inactividad.
3. `BrandThemeService::buildWhatsappPayload()`:
   - Interpola `{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}` y `{premio}`.
   - Normaliza el teléfono (quita símbolos, rechaza < 8 dígitos y antepone `whatsappCountryCode` —por defecto `52`— a números de 10 dígitos sin prefijo `+`/`00`).
   - Construye `https://wa.me/{phone}?text={rawurlencode(message)}`.
4. Al hacer clic en *"Enviar WhatsApp"*, el navegador abre WhatsApp en una nueva pestaña y simultáneamente lanza un `fetch(..., { method: 'POST', keepalive: true })` a `/dashboard/card/{id}/whatsapp-sent` para guardar `lastWhatsappSentAt` y actualizar la etiqueta en pantalla.

### 5.7 Resolución inteligente de URLs públicas para QR
`PublicUrlService` + `PublicUrlSubscriber` permiten probar y operar con celulares incluso trabajando desde XAMPP en `localhost`:
1. `config/packages/framework.yaml` habilita `trusted_proxies: '127.0.0.1,REMOTE_ADDR'` y cabeceras `x-forwarded-*`.
2. Cuando llega una petición desde un host público (no `localhost`, no `.local`, no IP privada), `PublicUrlSubscriber` guarda el origen en `var/share/public_base_url.txt`.
3. Al generar cualquier QR (de programa o de tarjeta), `PublicUrlService::resolveBaseOrigin()` prioriza: host público actual -> variable de entorno `PUBLIC_BASE_URL` -> caché `var/share/public_base_url.txt` -> origen de la petición actual.

---

## 6. Servicios, extensiones y frontend (Twig, JS y CSS)

| Componente | Ubicación | Función principal |
| --- | --- | --- |
| `BrandThemeService` | `src/Service/BrandThemeService.php` | Catálogos de personalización, renderizado seguro de SVG, validación hex, formateo y normalización de enlaces WhatsApp. |
| `PublicUrlService` | `src/Service/PublicUrlService.php` | Resolución y persistencia en caché del origen público para códigos QR. |
| `QrCodeService` | `src/Service/QrCodeService.php` | Generación de QR SVG Data URI (nivel ECC `M`) y binario PNG (`QRGdImagePNG`). |
| `PublicUrlSubscriber` | `src/EventSubscriber/PublicUrlSubscriber.php` | Escucha `KernelEvents::REQUEST` (prioridad 16) para memorizar el dominio público. |
| `BrandExtension` | `src/Twig/BrandExtension.php` | Expone `lq_stamp_icon_svg(iconKey, class)` y `lq_brand_catalog()` en plantillas Twig. |
| `BusinessAuthenticator` | `src/Security/BusinessAuthenticator.php` | Login de negocios con CSRF (`authenticate`), `RememberMeBadge` y `TargetPathTrait`. |
| `dashboard.js` | `public/js/dashboard.js` | 7 módulos en uno: copiar URL, filtros de movimientos, chips WhatsApp, tracking de envío, preview de personalización, cámara QR (`BarcodeDetector`) y polling en vivo. |
| `Business\AnalyticsController` | `src/Controller/Business/AnalyticsController.php` | `/dashboard/analiticas`: agrega tarjetas/transacciones en PHP (sin SQL de agregación) por día, top programas y, si aplica, sexo/cumpleaños; manda los datos al Twig como JSON (`JSON_HEX_*`) para `analytics.js`. |
| `PwaController` / `PwaIconService` | `src/Controller/PwaController.php`, `src/Service/PwaIconService.php` | Manifest e icono PWA personalizados por negocio (color de marca + logotipo centrado con GD, o iniciales con la tipografía vendorizada `src/Resources/fonts/PlusJakartaSans-Variable.ttf`, licencia SIL OFL). `ETag` por huella de los datos de marca para cachear/304. |
| `analytics.js` | `public/js/analytics.js` | Lee el JSON embebido y dibuja 4 gráficas Chart.js (actividad diaria, top programas, sexo, cumpleaños); repinta colores al cambiar el modo oscuro. |
| `customer-portal.js` | `public/js/customer-portal.js` | Copiar el enlace directo de la tarjeta al portapapeles (sin contraseña: el cliente ya no la usa en ninguna pantalla). |
| `login.js` | `public/js/login.js` | Login de negocios (`/login`, `/negocio/configurar`, `/negocio/recuperar`): ver/ocultar contraseña y anti doble envío. |

---

## 7. Seguridad, concurrencia y medidas anti-fraude

- **Hashing de contraseñas**: algoritmo `'auto'` de Symfony (`bcrypt`/`argon2`) para `Business` (único principal con contraseña real) y para `AdminUser`, con re-hashing automático en `BusinessRepository::upgradePassword()`. `Customer` no tiene contraseña (ver 5.3); su `recoveryKeyHash` de 4 caracteres usa `password_hash()`/`password_verify()` de PHP, deliberadamente separado del hasher de Symfony.
- **Protección de sesiones**: `Business::__serialize()` aplica `crc32c` al hash de contraseña antes de serializar en sesión (estándar Symfony 7.3+).
- **Protección CSRF**: cada formulario y acción sensible utiliza su propio token (`authenticate`, `program_new`, `program_rule_{id}`, `business_customization`, `whatsapp_template`, `whatsapp_sent_{id}`, `card_action_{id}`, `customer_portal_{token}`, `customer_lookup`).
- **Aislamiento multi-negocio**: todas las acciones sobre programas, tarjetas y escaneos validan `$entity->getBusiness() === $this->getUser()` y la consistencia `customer.business === card.business`.
- **Bloqueos pesimistas SQL (`LockMode::PESSIMISTIC_WRITE`)**: tanto `addStamp()` como `redeemCard()` bloquean la fila `LoyaltyCard` dentro de `$em->wrapInTransaction(...)` para impedir sellos por encima de la meta, violaciones de la regla de 1 sello/día o doble canje por clics simultáneos.
- **Anti-fraude en canje de premios**: uso de `rewardToken` aleatorio comparado con `hash_equals()` e invalidado inmediatamente al canjear.
- **Prevención de Open Redirect y Path Traversal**: `resolveSafeRedirect()` y `sanitizeInternalUrl()` solo aceptan rutas relativas que empiecen por `/` (nunca `//` ni hosts externos); `deleteLocalLogoIfExists()` valida prefijo `/uploads/logos/` y aplica `basename()`.
- **Navegación segura sin caché**: `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` en pantallas de login y portales de cliente.
- **Dependencia de la extensión PHP GD**: `RewardProgramController::downloadQr()` (PNG imprimible) y `PwaIconService` (iconos PWA por negocio, F8) requieren `ext-gd`. Estuvo deshabilitada en `php.ini` hasta esta sesión (rompía la descarga de QR sin que hubiera pruebas que lo cubrieran); se habilitó y ya hay pruebas (`PwaPersonalizationTest`) que fallarían si se vuelve a deshabilitar.

---

## 8. ¿Dónde nos quedamos? (Estado actual del proyecto)

### Resumen de estado al 5 de diciembre de 2026
El sistema cuenta con un **MVP funcional completo de extremo a extremo** para negocios y clientes, con el último bloque de trabajo centrado en **seguridad de cuentas de clientes (contraseñas + portal multi-negocio agrupado)**, **regla de 1 sello por día**, **actualización en vivo del dashboard**, **personalización completa con vista previa**, **escáner QR con canje único anti-fraude** y **reactivación por WhatsApp**.

### Estado del repositorio Git
- **Rama actual:** `master`
- **Últimos commits registrados:**
  - `171a5` — `Add initial set of files`
  - `fa1aa` — `Add webapp packages`
- **Árbol de trabajo actual:** **Todo el código funcional de la aplicación** (entidades, migraciones, controladores, servicios, vistas Twig, CSS, JS, prueba unitaria y modificaciones de configuración en `.env`, `composer.json`, `framework.yaml`, `security.yaml`, `Kernel.php`, `base.html.twig`) **aún no tiene commit en Git** (se encuentra como archivos modificados / sin seguimiento).
- También existe un logotipo de prueba cargado en `public/uploads/logos/biz-3-23adbf9dcc023415.png` y `composer.phar` en la raíz (conviene valorar si ignorar `public/uploads/logos/*` y `composer.phar` en `.gitignore` antes del primer commit).

### Inventario de funcionalidades completadas
- [x] Registro, login y logout de negocios (`BusinessAuthenticator` + `remember_me`).
- [x] Selector unificado de acceso Empresa / Cliente en `/` y `/login`.
- [x] Creación de programas de recompensa con QR SVG, descarga PNG y toggle de regla *1 sello por día*.
- [x] Portal público del QR del programa (`/p/{token}`) con registro con contraseña, soporte a cuentas legacy y login.
- [x] Aislamiento estricto de clientes por negocio (`customer.business_id`) + vista agrupada multi-negocio en `/mi-tarjeta`.
- [x] Portal de clientes acotado por negocio (`/negocio/{id}/cliente`).
- [x] Tarjeta digital personalizada (`/tarjeta/{cardToken}`) con cuadrícula dinámica, QR único de recompensa, historial de 10 movimientos y barra rápida *Modo negocio*.
- [x] Escáner QR con cámara (`BarcodeDetector`) y búsqueda manual (`/dashboard/escanear`).
- [x] Suma de sellos y canje único anti-fraude con `LockMode::PESSIMISTIC_WRITE` y `rewardToken`.
- [x] Dashboard con KPIs y auto-actualización en vivo cada 3.5 s (`/dashboard/live-data`).
- [x] Historial de movimientos con filtros por día, mes, todo, tipo y programa (`/dashboard/movimientos`).
- [x] Módulo de clientes inactivos con plantilla personalizable, enlaces `wa.me` y tracking de envíos (`/dashboard/inactivos`).
- [x] Personalización visual completa con subida de logo y vista previa en vivo (`/dashboard/personalizacion`).
- [x] Detección automática de URL pública para túneles HTTPS (`PublicUrlService` + `PublicUrlSubscriber`).
- [x] Pruebas unitarias iniciales para `BrandThemeService` (`tests/Unit/BrandThemeServiceTest.php`).
- [x] Código fuente comentado detalladamente y documentación técnica actualizada (`README.md` y `docs/DOCUMENTACION.md`).

---

## 9. Observaciones técnicas y hoja de ruta recomendada

### Detalles técnicos detectados en la revisión del código actual
1. **Granularidad diaria en `StampTransaction::setCreatedAt()`**: en `src/Entity/StampTransaction.php` (línea 112), el setter ejecuta `$createdAt->setTime(0, 0, 0)`, por lo que las transacciones almacenan solo la fecha (a las `00:00:00`) y no la hora exacta del movimiento. El orden dentro del mismo día funciona gracias a `ORDER BY createdAt DESC, id DESC`, pero si en el futuro deseas mostrar la hora exacta en `/dashboard/movimientos` o en la tarjeta del cliente, bastará con conservar la hora completa en `setCreatedAt()` (las consultas de `hasEarnedStampToday` y filtros ya usan rangos `>= start` y `< end`).
2. **Estado de Git pendiente**: todo el desarrollo desde el esqueleto inicial de Symfony está sin confirmar; es altamente recomendable ajustar `.gitignore` (para `public/uploads/logos/*` y `composer.phar`) y hacer un commit base estable antes de abrir nuevas funcionalidades.
3. **`APP_SECRET` vacío y `MAILER_DSN=null://null` en `.env`**: aceptable para desarrollo local, pero antes de pasar a producción hay que definir un `APP_SECRET` aleatorio en `.env.local` y configurar un proveedor SMTP real si se habilita recuperación de contraseñas.
4. **Cobertura de pruebas**: actualmente solo existe `BrandThemeServiceTest` (4 pruebas unitarias). Los flujos críticos de negocio (sellado, límite 1/día, canje anti-fraude, aislamiento multi-negocio y login de clientes) todavía no tienen pruebas funcionales/integración automatizadas.

### Próximos pasos recomendados (priorizados)
1. **Consolidar control de versiones**: limpiar `.gitignore` y realizar el commit del estado actual del MVP.
2. **Gestión completa de programas**: añadir acciones para **editar** título/premio/meta y **activar/desactivar (archivar)** programas existentes desde el dashboard (actualmente solo se pueden crear y alternar la regla de 1 sello/día).
3. **Recuperación y cambio de contraseña**: flujo de restablecimiento o cambio de contraseña tanto para negocios (`Business`) como para clientes (`Customer`), aprovechando `symfony/mailer`.
4. **Suite de pruebas funcionales (`WebTestCase`)**: cubrir automáticamente registro de negocio, creación de programa, registro/login de cliente, regla `oneStampPerDay`, bloqueo de doble canje con `rewardToken` viejo y aislamiento entre dos negocios.
5. **Búsqueda y paginación en el dashboard**: cuando un negocio acumule cientos de clientes, añadir buscador por nombre/correo/teléfono y paginación en la tabla de tarjetas y en `/dashboard/movimientos`.
6. **Conservación de hora exacta en transacciones y exportación CSV/Excel**: guardar hora real en `StampTransaction` y ofrecer descarga del reporte mensual de movimientos.
7. **Preparación para despliegue a producción**: configurar `APP_ENV=prod`, `APP_SECRET`, caché optimizado, HTTPS obligatorio, respaldos de base de datos y persistencia de `public/uploads/logos/`.
