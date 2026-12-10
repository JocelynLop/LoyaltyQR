# Loyalty QR

Sistema web de **tarjetas digitales de lealtad por sellos y códigos QR** diseñado bajo una arquitectura **multi-negocio**. Permite que comercios locales (cafeterías, estéticas, restaurantes, tiendas, etc.) creen programas de recompensas personalizados, entreguen tarjetas digitales a sus clientes sin que estos tengan que instalar aplicaciones (con un banner para "Agregar a pantalla de inicio" como alternativa a Wallet), registren sellos de forma segura, canjeen premios con protección anti-fraude y reactiven clientes inactivos mediante WhatsApp. Un panel de administración (`/admin`) gestiona de forma centralizada el alta de negocios, sus planes de suscripción y la aprobación de pagos manuales.

> Para el detalle completo de arquitectura, modelo de datos, rutas y flujos paso a paso consulta **[docs/DOCUMENTACION.md](docs/DOCUMENTACION.md)**. Ese documento puede estar desatrasado respecto al código — si lo está, este README y el historial de Git (`git log`) son la fuente más confiable del estado actual.

---

## Funcionalidades principales

### Para negocios (`/dashboard/*`)
- **Login unificado** (`/`): un solo formulario de acceso para negocios y clientes (detecta cuál es por el identificador usado), con CSRF, rate limiting y recuperación de contraseña. El negocio tiene contraseña propia; el cliente ya no la necesita (ver más abajo).
- **Cuenta y seguridad del negocio** (`/dashboard/cuenta`): datos de la cuenta, cambio de contraseña con ícono de mostrar/ocultar y validación en vivo de reglas (longitud, dígito), y pestaña separada de **suscripción** (plan activo, límites, subir comprobante de pago).
- **Panel con pestañas de primer nivel**: "Resumen" (KPIs en vivo cada 3.5 s vía `/dashboard/live-data`), **"Programas"** (`/dashboard/programas`, creación/edición/archivado, QR grande descargable en PNG) y **"Clientes"** (`/dashboard/clientes`, lista de clientes del negocio, ficha individual, configuración de qué datos pedir al registrar, y acceso a "Analíticas").
- **Analíticas de clientes** (dentro de "Clientes"): KPIs históricos y series diarias (altas, sellos, canjes) por periodo de 30/90/365 días, con gráficas Chart.js (vendorizado, sin CDN).
- **Códigos QR automáticos y descargables**: cada programa genera un QR SVG en el dashboard y una descarga PNG de alta resolución (`/program/{id}/qr/download`), resolviendo automáticamente la URL pública cuando se usa un túnel HTTPS (Cloudflare Tunnel, ngrok) o dominio real.
- **Escáner QR y modo negocio** (`/dashboard/escanear` y barra rápida en `/tarjeta/{cardToken}`): lectura desde la cámara (`BarcodeDetector`), búsqueda por URL/token/correo/teléfono, suma de `+1 Sello` y canje de recompensas con bloqueo pesimista (`PESSIMISTIC_WRITE`) y tokens de premio de un solo uso.
- **Historial de movimientos** (`/dashboard/movimientos`): filtros por día, mes o historial completo, por tipo (`earn`/`redeem`) y por programa.
- **Vinculación de clientes sin correo** (`/dashboard/vincular-cliente`): genera en mostrador un código de 6 dígitos para que un cliente que solo dejó WhatsApp pueda vincular un nuevo dispositivo.
- **Reactivación de clientes inactivos por WhatsApp** (`/dashboard/inactivos`): detecta tarjetas sin actividad (7 a 90 días o personalizado), genera enlaces `wa.me` con plantilla e interpolación de variables (`{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}`, `{premio}`).
- **Personalización visual con vista previa en vivo y autoguardado** (`/dashboard/personalizacion`): logotipo, imagen de portada, colores de marca, paletas predefinidas, estilos de tarjeta, íconos de sello, formas de casilla y subtítulo — la vista previa refleja de inmediato cada cambio (ya no es una versión "mini" distinta de la tarjeta real), los cambios se guardan por AJAX sin botón "Guardar", y el color de texto sobre el color de marca se ajusta automáticamente por contraste (fórmula YIQ) para que un color de marca claro no deje texto invisible.
- **PWA propia por negocio**: cada negocio tiene su propio manifest (nombre, color) y su propio ícono generado con GD (logotipo centrado o iniciales), para que "Agregar a pantalla de inicio" instale un ícono con SU marca, no uno genérico.

### Para clientes finales (identidad sin contraseña)
- **Alta rápida escaneando el QR del negocio** (`/p/{token}`): registro con nombre y los datos que el negocio pida (teléfono y/o correo), sin contraseña que crear ni recordar.
- **Acceso por dispositivo recordado**: cookie de "dispositivo recordado" (selector + validador, 180 días) para el día a día, sin pedir nada más.
- **Cambio de dispositivo por enlace mágico** (`/acceso`): enlace enviado por correo, válido 15 minutos.
- **Vinculación por código** (`/acceso/vincular`): para clientes que solo dejaron WhatsApp, usando el código de 6 dígitos que el negocio genera en mostrador.
- **Tarjeta digital personalizada** (`/tarjeta/{cardToken}`): branding del comercio, progreso visual de sellos, QR propio (token de un solo uso `?r=...` al completar la meta) e historial de movimientos recientes, con banner de instalación a pantalla de inicio (Android: `beforeinstallprompt`; iOS: instructivo de "Compartir → Agregar a inicio", sin instalación programática).
- **Portal unificado "Mis negocios y tarjetas"** (`/mi-tarjeta`): todos los comercios donde el cliente está registrado, agrupados con sus tarjetas y premios listos, con estricto aislamiento de datos entre negocios.
- **Modo oscuro** global, con mismo sistema de tokens de diseño (`--lq-*`) y toggle persistente en toda la app (incluido el portal de cliente).

### Panel de administración (`/admin/*`)
- **Alta y gestión de negocios** (`AdminBusinessController`): crea negocios con enlace de activación de contraseña (registro público cerrado), edita datos, suspende/reactiva con modal de confirmación (motivo opcional).
- **Planes de suscripción** (`AdminPlanController`): define planes con costo mensual y límites de programas/clientes, asignables por negocio.
- **Pagos manuales** (`SubscriptionController` en admin y negocio): el negocio sube su comprobante desde `/dashboard/cuenta`; el admin lo aprueba o rechaza desde `/admin/suscripciones`.
- **Cuenta y seguridad de admin propias** (`AdminAccountController`/`AdminSecurityController`), con su propio firewall (`AdminAuthenticator`), separado del de negocios/clientes.

### Páginas legales
- `/terminos` y `/privacidad` (`LegalController`), enlazadas desde el pie del portal de cliente y desde `/dashboard/cuenta`.

---

## Stack tecnológico

| Capa | Tecnología |
| --- | --- |
| Lenguaje | PHP >= 8.2 (probado en PHP 8.2.12 / XAMPP Windows) |
| Framework | Symfony 7.4 |
| ORM y Migraciones | Doctrine ORM 3.8 + Doctrine Migrations 3.7 |
| Base de datos | MariaDB 10.4 / MySQL (`utf8mb4`) |
| Generación QR | `chillerlan/php-qrcode` ^6.0 (SVG Data URI y PNG vía GD) |
| Gráficas | Chart.js 4.4.9 (vendorizado en `public/js/vendor/`, sin CDN) |
| Plantillas | Twig 3 + extensión propia `BrandExtension` |
| Frontend | HTML5, CSS3 nativo con variables `--lq-*` (incluye modo oscuro) y Vanilla JS (ES6+) |
| PWA | Manifest e ícono generados por negocio, service worker, banner de instalación propio |
| Pruebas | PHPUnit 11.5 |

---

## Instalación y puesta en marcha (entorno local XAMPP)

### 1. Requisitos previos
- PHP 8.2+ con extensiones `pdo_mysql`, `gd`, `mbstring`, `ctype`, `iconv`. **La extensión `gd` debe estar habilitada** en `php.ini` — sin ella fallan silenciosamente la descarga de QR en PNG y la generación de íconos PWA.
- MariaDB / MySQL activo (por ejemplo desde XAMPP Control Panel).
- Composer (el proyecto incluye `composer.phar` en la raíz si no lo tienes global).

### 2. Instalar dependencias
```bash
composer install
# o usando el phar local:
php composer.phar install
```

### 3. Configurar variables de entorno
Revisa `.env` (o crea `.env.local` para sobreescribir valores locales sin subirlos a Git):

```dotenv
APP_ENV=dev
APP_SECRET=genera_una_clave_segura_aqui
DATABASE_URL="mysql://root@127.0.0.1:3306/loyalty_qr?serverVersion=10.4.32-MariaDB&charset=utf8mb4"
# Opcional: fija la URL pública para los códigos QR si no usas autodetección por túnel
# PUBLIC_BASE_URL="https://tu-dominio-o-tunel.trycloudflare.com"
```

### 4. Crear la base de datos y ejecutar migraciones
```bash
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate
```

### 5. Levantar el servidor
Puedes servir `public/` mediante Apache (XAMPP), con el servidor embebido de PHP o con Symfony CLI:

```bash
php -S 127.0.0.1:8000 -t public
# o, si tienes Symfony CLI:
symfony server:start -d
```

> **Uso con celulares y códigos QR en desarrollo:**
> `config/packages/framework.yaml` ya confía en proxies locales (`trusted_proxies: '127.0.0.1,REMOTE_ADDR'`) y `PublicUrlSubscriber` guarda automáticamente el último origen público en `var/share/public_base_url.txt`. Si abres el proyecto una vez desde un túnel HTTPS (ej. `cloudflared tunnel --url http://127.0.0.1:8000`), todos los QR generados y la PWA apuntarán automáticamente a esa URL pública. Esto también es necesario para probar el banner de instalación a pantalla de inicio, que requiere HTTPS.

### 6. Dar de alta el primer administrador
El registro público de negocios está cerrado: los negocios se dan de alta desde `/admin` y reciben un enlace de activación de contraseña. Para crear el primer `AdminUser` (acceso a `/admin/login`) revisa `docs/DOCUMENTACION.md` o usa la consola de Doctrine/Symfony según el estado de tus migraciones.

### 7. Ejecutar pruebas
```bash
php vendor/bin/phpunit
```

---

## Estructura rápida del proyecto

```text
LoyaltyQR/
├── config/                        # Configuración Symfony (security, framework, doctrine, routes, services)
├── docs/
│   └── DOCUMENTACION.md           # Documentación técnica (puede estar desatrasada, ver nota arriba)
├── migrations/                    # Migraciones Doctrine (esquema evolutivo)
├── public/
│   ├── css/                       # app-base (fundamentos compartidos: modal, pestañas, tema, íconos de contraseña, banner PWA), admin, analytics, customer-portal, dashboard, legal, login, program-new, register
│   ├── js/                        # app-base.js (modal/pestañas/validación de contraseña compartidos), analytics, customer-portal, dashboard, login, program-new, register, vendor/chart.umd.min.js
│   └── uploads/{logos,covers,payment_proofs}/  # Archivos subidos por negocios (logotipos, portadas, comprobantes de pago) — ignorados por Git salvo `.gitkeep`
├── src/
│   ├── Controller/
│   │   ├── Admin/                 # AdminAccountController, AdminBusinessController, AdminPlanController, AdminSecurityController, SubscriptionController
│   │   └── Business/              # AnalyticsController, BusinessAccountController, BusinessSecurityController, CustomerController, CustomerLinkController
│   │   # + HomeController, SecurityController, RegistrationController, BusinessDashboardController, RewardProgramController,
│   │   #   CustomerAuthController, CustomerPortalController, LegalController, PwaController (nivel raíz de Controller/)
│   ├── Entity/                    # AdminUser, Business, Customer, CustomerDevice, CustomerLinkRequest, CustomerMagicLink, LoyaltyCard, PaymentSettings, Plan, RewardProgram, StampTransaction
│   ├── EventSubscriber/           # BusinessAccessSubscriber, CustomerLogoutSubscriber, PublicUrlSubscriber
│   ├── Form/                      # AdminBusinessType, RegistrationFormType
│   ├── Repository/                # Un repositorio especializado por entidad
│   ├── Security/                  # AdminAuthenticator, BusinessAuthenticator, BusinessUserChecker, CustomerDeviceAuthenticator (+ excepciones de "contraseña no establecida")
│   ├── Service/                   # AccountMailerService, BrandThemeService, CustomerDeviceService, PublicUrlService, PwaIconService, QrCodeService
│   ├── Twig/                      # BrandExtension (lq_stamp_icon_svg, lq_brand_catalog, lq_on_brand_color)
│   └── Kernel.php                 # Configuración de zona horaria (America/Mexico_City)
├── templates/                     # admin/, business/, customer/, emails/, legal/, program/, registration/, security/, + compartidas en la raíz (base, _theme_toggle, _back_link, _pw_toggle_icons)
└── tests/
    ├── Functional/                 # AdminPanelTest, AdminSubscriptionTest, BusinessAnalyticsTest, BusinessClientsAndProgramsTest, BusinessCustomizationTest, CriticalFlowsTest, CustomerAccessTest, LegalPagesTest, PwaPersonalizationTest, UnifiedLoginTest
    └── Unit/BrandThemeServiceTest.php
```

---

## Notas para quien se incorpore al proyecto

- **No existe contraseña de cliente**: si ves `/acceso`, `/acceso/vincular` o "dispositivo recordado", es el sistema de identidad passwordless — no un login tradicional a medio hacer.
- **Dos firewalls separados**: `AdminAuthenticator` (panel `/admin`) y `BusinessAuthenticator` (negocios) son independientes a propósito; no comparten lógica de validación de contraseña aunque se parezca.
- **`--lq-ui-accent` vs `--lq-brand-color`**: el acento de la interfaz propia del panel de negocio y el color de marca de la tarjeta del cliente son variables CSS separadas a propósito, para que el color de marca de un negocio no rompa el contraste del panel.
- **El banner de instalación a pantalla de inicio** no tiene cobertura de test automatizado: `beforeinstallprompt` no se puede disparar desde PHPUnit/WebTestCase; se verifica manualmente contra un túnel HTTPS.
- Para el historial de decisiones de diseño, pendientes conocidos y el detalle sesión a sesión del desarrollo, el vault de Obsidian del proyecto (fuera de este repo) es la fuente más completa — si no tienes acceso a él, el `git log` y los mensajes de commit (Conventional Commits) son la siguiente mejor fuente.
