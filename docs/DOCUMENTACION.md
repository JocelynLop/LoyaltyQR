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
│   │   ├── home.css                 # Vista `/` (acceso segmentado Empresa / Cliente)
│   │   ├── login.css                # Vista `/login` (layout dividido escritorio/móvil)
│   │   ├── register.css             # Vista `/register` (alta de comercio)
│   │   ├── program-new.css          # Vista `/program/new` (alta de programa + regla diaria)
│   │   ├── dashboard.css            # Todo el panel `/dashboard/*` (KPIs, QR, tabla en vivo, escáner, etc.)
│   │   └── customer-portal.css      # Todas las vistas de cliente + preview en vivo de tarjeta
│   ├── js/
│   │   ├── app-base.js              # Utilidades globales (`window.LoyaltyApp.isValidHex`)
│   │   ├── login.js                 # Tabs Empresa/Cliente, ver contraseña, bloqueo doble envío
│   │   ├── register.js              # Sincronía del color hex y bloqueo doble envío
│   │   ├── program-new.js           # Bloqueo doble envío al crear programa
│   │   ├── dashboard.js             # Copiar QR, filtros, WhatsApp, preview en vivo, cámara QR y polling live
│   │   └── customer-portal.js       # Tabs Registrarme/Ya tengo tarjeta, ver contraseña, copiar enlace tarjeta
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

```mermaid
erDiagram
    BUSINESS ||--o{ REWARD_PROGRAM : "crea"
    BUSINESS ||--o{ CUSTOMER : "posee (aislado)"
    BUSINESS ||--o{ LOYALTY_CARD : "emite"
    CUSTOMER ||--o{ LOYALTY_CARD : "es titular"
    REWARD_PROGRAM ||--o{ LOYALTY_CARD : "rige reglas"
    LOYALTY_CARD ||--o{ STAMP_TRANSACTION : "registra historial"

    BUSINESS {
        int id PK
        string email UK
        json roles
        string password
        string business_name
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
        int business_id FK
        string name
        string phone
        string email
        string password
        string qr_token UK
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

### Detalle de tokens criptográficos (128 bits en hexadecimal = 32 caracteres)
Todos los tokens se generan con `bin2hex(random_bytes(16))`:

| Token | Entidad | Propósito |
| --- | --- | --- |
| `qrToken` | `RewardProgram` | Identificador único de la URL pública del programa (`/p/{token}`) impresa en el QR del local. |
| `qrToken` | `Customer` | Identificador único del cliente dentro de su negocio. |
| `cardToken` | `LoyaltyCard` | Identificador permanente de la tarjeta digital (`/tarjeta/{cardToken}`). |
| `rewardToken` | `LoyaltyCard` | **Token efímero de un solo uso**. Se genera únicamente cuando `currentStamps >= requiredStamps` (`status = 'reward_ready'`), se añade como `?r={rewardToken}` en el QR del cliente y se borra (`null`) en el instante exacto del canje para impedir cobros duplicados. |

### Cronología de migraciones existentes (`migrations/`)
1. `Version20261130180920.php` / `Version20261130180941.php`: permiten valores `NULL` en `business.description` y `business.contact_info` para agilizar el registro inicial.
2. `Version20261130202838.php`: agrega índice único a `customer.qr_token`, añade `card_token` y relación `program_id` a `loyalty_card`, corrige la clave foránea de `customer_id` y agrega `reward_program.qr_token` (rellenando registros existentes).
3. `Version20261201212432.php`: añade columnas de personalización y WhatsApp en `business` (`secondary_color`, `card_style`, `stamp_icon`, `stamp_shape`, `card_subtitle`, `whatsapp_country_code`, `whatsapp_template`) y columnas de control de ciclo de vida en `loyalty_card` (`reward_token`, `created_at`, `last_activity_at`, `last_redeemed_at`, `last_whatsapp_sent_at`), con migración de datos históricos.
4. `Version20261204062520.php`: introduce el **aislamiento multi-negocio** agregando `customer.business_id` (duplicando automáticamente clientes compartidos en distintos negocios y reasignando sus tarjetas) y añade `reward_program.one_stamp_per_day`.
5. `Version20261204151000.php`: añade `customer.password` (nullable) para autenticar clientes y proteger sus tarjetas.

---

## 4. Mapa completo de rutas (Endpoints HTTP)

| Método | Ruta | Nombre de ruta | Controlador / Método | Acceso | Descripción |
| --- | --- | --- | --- | --- | --- |
| `GET` | `/` | `app_home` | `HomeController::index` | Público | Pantalla de acceso segmentada (Empresa / Cliente). Redirige a `/dashboard` si ya hay sesión de negocio. |
| `GET, POST` | `/login` | `app_login` | `SecurityController::login` | Público | Login dedicado (interceptado por `BusinessAuthenticator` en POST). |
| `GET` | `/logout` | `app_logout` | `SecurityController::logout` | Negocio | Cierre de sesión del negocio (interceptado por firewall `main`). |
| `GET, POST` | `/register` | `app_register` | `RegistrationController::register` | Público | Registro de un nuevo negocio + auto-login inmediato. |
| `GET` | `/dashboard` | `app_business_dashboard` | `BusinessDashboardController::index` | `ROLE_USER` | Resumen principal: KPIs, programas con QR y tabla de tarjetas en vivo. |
| `GET` | `/dashboard/live-data` | `app_business_dashboard_live` | `BusinessDashboardController::liveData` | `ROLE_USER` | Endpoint JSON para polling cada 3.5 s (compara firma SHA-1 `?since=`). |
| `GET, POST` | `/dashboard/personalizacion` | `app_business_customization` | `BusinessDashboardController::customization` | `ROLE_USER` | Gestión de identidad, logo, colores, estilo, iconos y plantilla WhatsApp. |
| `GET` | `/dashboard/movimientos` | `app_business_movements` | `BusinessDashboardController::movements` | `ROLE_USER` | Historial filtrado por día, mes o todo + tipo + programa. |
| `GET, POST` | `/dashboard/inactivos` | `app_business_inactive` | `BusinessDashboardController::inactiveCustomers` | `ROLE_USER` | Lista de clientes inactivos (1..365 días), enlaces `wa.me` y edición de plantilla. |
| `POST` | `/dashboard/card/{id}/whatsapp-sent` | `app_business_card_whatsapp_sent` | `BusinessDashboardController::markWhatsappSent` | `ROLE_USER` | Endpoint JSON que registra `lastWhatsappSentAt` al hacer clic en WhatsApp. |
| `GET` | `/dashboard/escanear` | `app_business_scan` | `BusinessDashboardController::scan` | `ROLE_USER` | Escáner QR con cámara (`BarcodeDetector`) o búsqueda manual para sellar/canjear. |
| `POST` | `/dashboard/card/{id}/stamp` | `app_business_card_stamp` | `BusinessDashboardController::addStamp` | `ROLE_USER` | Suma `+1` sello con bloqueo pesimista y validación de regla diaria. |
| `POST` | `/dashboard/card/{id}/redeem` | `app_business_card_redeem` | `BusinessDashboardController::redeemCard` | `ROLE_USER` | Canjea recompensa validando `reward_token` único y reinicia el ciclo. |
| `GET, POST` | `/program/new` | `app_program_new` | `RewardProgramController::new` | `ROLE_USER` | Crea un nuevo programa de recompensas. |
| `POST` | `/program/{id}/toggle-stamp-rule` | `app_program_toggle_stamp_rule` | `RewardProgramController::toggleStampRule` | `ROLE_USER` | Alterna `oneStampPerDay` entre ilimitado y 1 sello/día. |
| `GET` | `/program/{id}/qr/download` | `app_program_qr_download` | `RewardProgramController::downloadQr` | `ROLE_USER` | Descarga el código QR del programa en PNG de alta resolución (escala 12). |
| `GET, POST` | `/p/{token}` | `app_program_public` | `CustomerPortalController::programPortal` | Público | Portal del QR del programa: registro de cliente o acceso a su tarjeta. |
| `GET, POST` | `/mi-tarjeta` | `app_customer_lookup` | `CustomerPortalController::lookup` | Público | Login global de cliente y vista agrupada de todos sus negocios y tarjetas. |
| `GET, POST` | `/negocio/{id}/cliente` | `app_business_customer_portal` | `CustomerPortalController::businessCustomerLookup` | Público | Portal de tarjetas acotado a un único negocio con su branding. |
| `GET` | `/tarjeta/{cardToken}` | `app_customer_card` | `CustomerPortalController::showCard` | Público* | Tarjeta digital del cliente (muestra barra *Modo negocio* si la abre el dueño autenticado). |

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
    C->>P: Se registra (nombre, teléfono, correo, contraseña)
    P-->>C: Crea Customer aislado + LoyaltyCard (0 sellos) y redirige a /tarjeta/{cardToken}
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

### 5.3 Autenticación de clientes y cuentas legacy
- Al registrarse en `/p/{token}`, el cliente debe crear una contraseña de mínimo 6 caracteres con confirmación.
- **Cuentas legacy (anteriores a la migración `Version20261204151000`)**: si un cliente ya existía en ese negocio con `password = null`, puede actualizar su cuenta de forma transparente desde la pestaña *"Registrarme"* usando el mismo correo/teléfono; si intenta entrar directo en `/mi-tarjeta`, recibe un aviso guiándolo a escanear el QR del negocio para configurar su contraseña.
- **Sesión unificada**: `CustomerPortalController::authenticateCustomerSession()` verifica la contraseña ingresada contra todos los registros `Customer` que coincidan con el correo o teléfono del usuario y guarda solo los IDs verificados en `lq_customer_auth`.
- **Cierre automático al regresar al inicio**: tanto `/` como `/login` invocan `CustomerPortalController::clearCustomerSessions()` y envían `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` para evitar exponer sesiones anteriores en dispositivos compartidos.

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
| `customer-portal.js` | `public/js/customer-portal.js` | Pestañas del portal de programa, ver/ocultar contraseña y copiar enlace de tarjeta. |
| `login.js` | `public/js/login.js` | Control segmentado Empresa/Cliente con sincronía en `?tab=`, ver/ocultar contraseña y anti doble envío. |

---

## 7. Seguridad, concurrencia y medidas anti-fraude

- **Hashing de contraseñas**: algoritmo `'auto'` de Symfony (`bcrypt`/`argon2`) tanto para `Business` como para `Customer`, con re-hashing automático en `BusinessRepository::upgradePassword()`.
- **Protección de sesiones**: `Business::__serialize()` aplica `crc32c` al hash de contraseña antes de serializar en sesión (estándar Symfony 7.3+).
- **Protección CSRF**: cada formulario y acción sensible utiliza su propio token (`authenticate`, `program_new`, `program_rule_{id}`, `business_customization`, `whatsapp_template`, `whatsapp_sent_{id}`, `card_action_{id}`, `customer_portal_{token}`, `customer_lookup`).
- **Aislamiento multi-negocio**: todas las acciones sobre programas, tarjetas y escaneos validan `$entity->getBusiness() === $this->getUser()` y la consistencia `customer.business === card.business`.
- **Bloqueos pesimistas SQL (`LockMode::PESSIMISTIC_WRITE`)**: tanto `addStamp()` como `redeemCard()` bloquean la fila `LoyaltyCard` dentro de `$em->wrapInTransaction(...)` para impedir sellos por encima de la meta, violaciones de la regla de 1 sello/día o doble canje por clics simultáneos.
- **Anti-fraude en canje de premios**: uso de `rewardToken` aleatorio comparado con `hash_equals()` e invalidado inmediatamente al canjear.
- **Prevención de Open Redirect y Path Traversal**: `resolveSafeRedirect()` y `sanitizeInternalUrl()` solo aceptan rutas relativas que empiecen por `/` (nunca `//` ni hosts externos); `deleteLocalLogoIfExists()` valida prefijo `/uploads/logos/` y aplica `basename()`.
- **Navegación segura sin caché**: `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` en pantallas de login y portales de cliente.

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
