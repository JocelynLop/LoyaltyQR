# Loyalty QR

Sistema web de **tarjetas digitales de lealtad por sellos y códigos QR** diseñado bajo una arquitectura **multi-negocio**. Permite que comercios locales (cafeterías, estéticas, restaurantes, tiendas, etc.) creen programas de recompensas personalizados, entreguen tarjetas digitales a sus clientes sin que estos tengan que instalar aplicaciones (con un banner para "Agregar a pantalla de inicio" como alternativa a Wallet), registren sellos de forma segura, canjeen premios con doble protección anti-fraude (token de premio + código aleatorio de 6 dígitos enviado por WhatsApp con validez de 5 minutos), clasifiquen automáticamente a sus clientes por antigüedad (`Nuevo`, `Frecuente`, `Leal`) y reactiven clientes inactivos mediante WhatsApp. Un panel de administración (`/admin`) gestiona de forma centralizada el alta de negocios, sus planes de suscripción y la aprobación de pagos manuales.

> Para el detalle completo de arquitectura, modelo de datos (ER), mapa de rutas, flujos paso a paso y lista priorizada de pendientes consulta **[docs/DOCUMENTACION.md](docs/DOCUMENTACION.md)** (actualizado al 27 de diciembre de 2026).

---

## Funcionalidades principales

### Para negocios (`/dashboard/*`)
- **Login de negocios** (`/login`) y acceso unificado desde `/`: acceso por usuario y contraseña con CSRF, rate limiting, configuración autónoma en primer ingreso (`/negocio/configurar`) y recuperación mediante clave propia de 4 caracteres (`/negocio/recuperar`).
- **Cuenta y seguridad del negocio** (`/dashboard/cuenta`): datos de la cuenta, cambio de usuario/contraseña/clave con ícono de mostrar/ocultar y validación en vivo de reglas (longitud, dígito), y pestaña separada de **suscripción** (plan activo, uso contra los límites del plan —p. ej. `3 / 10 clientes`— con aviso al llegar al tope, y subida de comprobante de pago).
- **Límites del plan aplicados de verdad**: el límite de programas activos se valida al crear y al reactivar; el de clientes, en el portal del QR (`PlanLimitService`). Un cliente que ya tiene tarjeta en el negocio nunca se bloquea; un negocio **suspendido o vencido** no acepta clientes nuevos.
- **Panel con pestañas de primer nivel**: "Resumen" (KPIs y tabla operativa en vivo cada 3.5 s vía `/dashboard/live-data`, con búsqueda y paginación de 10 en 10 resueltas en el servidor; `+1 Sello` y el canje regresan a la misma búsqueda y página), **"Programas"** (`/dashboard/programas`, creación/edición/archivado —nombre y recompensa obligatorios también en el servidor; si se rechaza, el formulario conserva lo escrito—, regla 1 sello/día y QR grande descargable en PNG) y **"Clientes"** (`/dashboard/clientes`, cartera del negocio, ficha individual, configuración de datos de registro y acceso a "Gráficas").
- **Clasificación automática de clientes por negocio (`Nuevo` / `Frecuente` / `Leal`)**: cuenta los meses que cada cliente lleva **como cliente de ese negocio**, desde su alta ahí (primera tarjeta o movimiento) hasta hoy. Quien dejó de venir se detecta en *Inactivos*:
  - **Nuevo**: menos de 1 mes como cliente.
  - **Frecuente**: 1 a 2 meses como cliente.
  - **Leal**: 3 o más meses como cliente.
  Incluye filtros por categoría con contadores, buscador y paginación de 50 en 50 en `/dashboard/clientes`, además del badge en `/dashboard/clientes/{id}`.
- **Analíticas de clientes** (`/dashboard/analiticas`, dentro de "Clientes"): KPIs históricos y series diarias (altas, sellos, canjes) por periodo de 30/90/365 días, con gráficas Chart.js (vendorizado, sin CDN).
- **Códigos QR automáticos y descargables**: cada programa genera un QR SVG en el dashboard y una descarga PNG de alta resolución (`/program/{id}/qr/download`), resolviendo automáticamente la URL pública cuando se usa un túnel HTTPS (Cloudflare Tunnel, ngrok) o dominio real.
- **Escáner QR, barra Modo negocio y canje verificado por WhatsApp (5 minutos)** (`/dashboard/escanear`, Resumen, Ficha de cliente y `/tarjeta/{cardToken}`): lectura desde cámara (`BarcodeDetector`), búsqueda por URL/token/correo/teléfono (si el cliente tiene varias tarjetas en el negocio, se listan todas para elegir), suma de `+1 Sello` y **canje de recompensas** protegido con bloqueo pesimista (`PESSIMISTIC_WRITE`), `reward_token` de un solo uso y **código aleatorio de 6 dígitos enviado al WhatsApp registrado del cliente (`POST /dashboard/card/{id}/redeem-code`, validez 5 minutos con contador en vivo)**. Anti fuerza bruta: el código se invalida tras 5 intentos incorrectos y solo se pueden generar 5 códigos por tarjeta cada 15 minutos.
- **Historial de movimientos** (`/dashboard/movimientos`): fecha **y hora real** de cada sello/canje, filtros por día, mes o historial completo, por tipo (`earn`/`redeem`), programa y búsqueda.
- **Reactivación de clientes inactivos por WhatsApp** (`/dashboard/inactivos`): detecta tarjetas sin actividad (1 a 365 días, atajos de 7 a 90), genera enlaces `wa.me` con plantilla e interpolación de variables (`{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}`, `{premio}`) y registra envíos. Lista paginada de 50 en 50, de más a menos días inactivo.
- **Rendimiento con muchos clientes**: índices compuestos por negocio/tarjeta + fecha, `stamp_transaction.business_id` desnormalizado, totales en SQL y listas paginadas en el servidor. Con 20,000 tarjetas en un negocio el Resumen pasó de 12 s a 0.15 s (detalle en [docs/DOCUMENTACION.md](docs/DOCUMENTACION.md), sección 3 "Índices y rendimiento").
- **Personalización visual con vista previa fiel, contraste automático y autoguardado** (`/dashboard/personalizacion`): logotipo, foto de portada (estilo `photo`), colores de marca, paletas predefinidas, 6 estilos de tarjeta, 10 íconos de sello, 4 formas de casilla y subtítulo; guarda por AJAX y calcula automáticamente el color de texto legible sobre el color de marca (fórmula YIQ). Sin color elegido se usa el mismo predeterminado en todas partes (`Business::getBrandColor()`, `#1e3a8a`), y los colores extremos (negro, blanco) siguen siendo legibles en modo claro y oscuro.
- **PWA propia por negocio**: cada negocio tiene su propio manifest (nombre, color; servido como `application/manifest+json`, igual que el genérico `/manifest.webmanifest`) y su propio ícono generado con GD (logotipo centrado o iniciales), para que "Agregar a pantalla de inicio" instale un ícono con SU marca.

### Para clientes finales (identidad sin contraseña)
- **Alta rápida escaneando el QR del negocio** (`/p/{token}`): registro con nombre, WhatsApp (**únicamente 10 dígitos, sin código de país**: el campo solo acepta números) y los datos opcionales que el negocio solicite (correo, sexo `F`/`M`/`O`, cumpleaños), sin contraseña que crear ni recordar. Si el WhatsApp ya está registrado, el nombre debe coincidir con el guardado (ignora mayúsculas y acentos) y los datos existentes nunca se sobrescriben: así nadie puede apropiarse de la cuenta de otro conociendo solo su teléfono.
- **Acceso por dispositivo recordado**: cookie `lq_customer_device` (`selector:validator`, 180 días) que autentica en silencio en visitas posteriores y se revoca en BD al cerrar sesión.
- **Acceso directo desde cualquier dispositivo** (`/acceso`): el cliente ingresa su **nombre completo** y su **correo electrónico o teléfono** registrado (sin enlaces por correo ni vinculación manual en mostrador) para entrar de inmediato a sus tarjetas. Solo los intentos **fallidos** gastan el límite (`CustomerLoginThrottle`): 5 por IP + cuenta y 20 por IP cada 15 min, así varios clientes en el WiFi del negocio nunca se bloquean entre sí. La seguridad en el cobro de premios recae en el código de 6 dígitos de 5 minutos enviado por WhatsApp al titular.
- **Tarjeta digital personalizada** (`/tarjeta/{cardToken}`): branding del comercio, progreso visual de sellos, QR propio (token de un solo uso `?r=...` al completar la meta), últimos 5 movimientos + historial paginado (`/tarjeta/{cardToken}/historial`) y banner de instalación a pantalla de inicio (Android: `beforeinstallprompt`; iOS: instructivo de *Compartir → Agregar a inicio*).
- **Portal unificado "Mis negocios y tarjetas"** (`/mi-tarjeta`): todos los comercios donde el cliente está registrado, agrupados con sus tarjetas y premios listos, conservando aislamiento estricto de datos entre negocios.
- **Modo oscuro** global con tokens `--lq-*` compartidos y toggle persistente en toda la app.

### Panel de administración (`/admin/*`)
- **Alta y gestión de negocios** (`AdminBusinessController`): crea negocios con `username` (sin fijar ni conocer su contraseña; registro público cerrado) y WhatsApp de contacto de 10 dígitos sin código de país, busca por nombre, usuario, correo o **número de cuenta** (`LQ-00001`), edita datos, suspende/reactiva con modal de confirmación (motivo opcional), reinicia acceso o elimina negocios.
- **Planes de suscripción** (`AdminPlanController`): define planes con costo mensual y límites de programas/clientes, asignables por negocio (retiro lógico con `active=false`: un plan retirado ya no se ofrece al dar de alta, solo se conserva en los negocios que ya lo tienen).
- **Pagos manuales** (`SubscriptionController`): el negocio sube su comprobante desde `/dashboard/cuenta`; el archivo se guarda **fuera de `public/`** (`var/uploads/payment_proofs/`) y solo el admin lo abre (`/admin/suscripciones/{id}/comprobante`); lo aprueba o rechaza desde `/admin/suscripciones` ("Pagado" extiende por meses sin saltarse ninguno: 31/03 + 1 mes = 30/04) y edita los datos bancarios en `/admin/datos-de-pago`.
- **Cuenta y seguridad de admin propias** (`AdminAccountController`/`AdminSecurityController`), con su propio firewall (`AdminAuthenticator`), separado del de negocios/clientes.

### Páginas legales
- `/terminos` y `/privacidad` (`LegalController`), enlazadas desde el pie del portal de cliente y desde `/dashboard/cuenta`. *(Pendiente sustituir el correo de contacto placeholder antes de producción).*

---

## Stack tecnológico

| Capa | Tecnología |
| --- | --- |
| Lenguaje | PHP >= 8.2 (probado en PHP 8.2.12 / XAMPP Windows) |
| Framework | Symfony 7.4 |
| ORM y Migraciones | Doctrine ORM 3.8 + Doctrine Migrations 3.7 (16 migraciones) |
| Base de datos | MariaDB 10.4 / MySQL (`utf8mb4`) |
| Generación QR | `chillerlan/php-qrcode` ^6.0 (SVG Data URI y PNG vía GD) |
| Gráficas | Chart.js 4.4.9 (vendorizado en `public/js/vendor/`, sin CDN) |
| Plantillas | Twig 3 + extensión propia `BrandExtension` |
| Frontend | HTML5, CSS3 nativo con variables `--lq-*` (incluye modo oscuro) y Vanilla JS (ES6+) |
| PWA | Manifest e ícono generados por negocio, service worker, banner de instalación propio |
| Pruebas | PHPUnit 11.5 (`151 tests, 798 assertions`) |

---

## Instalación y puesta en marcha (entorno local XAMPP)

### 1. Requisitos previos
- PHP 8.2+ con extensiones `pdo_mysql`, `gd`, `mbstring`, `ctype`, `iconv`. **La extensión `gd` debe estar habilitada** en `php.ini` — sin ella fallan la descarga de QR en PNG y la generación de íconos PWA.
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
El registro público de negocios está cerrado: los negocios se dan de alta desde `/admin`. Para crear el primer `AdminUser` (o restablecer su contraseña) ejecuta:

```bash
php bin/console app:admin:create
```

Si dejas la contraseña vacía al crearlo, el administrador podrá fijarla él mismo en `/admin/configurar-password` en su primer ingreso.

### 7. Ejecutar pruebas
```bash
php vendor/bin/phpunit
```

---

## Estructura rápida del proyecto

```text
LoyaltyQR/
├── config/                        # Configuración Symfony (security, framework, rate_limiter, doctrine, routes, services)
├── docs/
│   └── DOCUMENTACION.md           # Documentación técnica completa, estado actual y hoja de ruta (al día)
├── migrations/                    # 16 migraciones Doctrine (esquema completo hasta Version20261228034755)
├── public/
│   ├── css/                       # app-base, admin, analytics, customer-portal, dashboard, legal, login, program-new
│   ├── js/                        # app-base, analytics, customer-portal, dashboard, login, program-new, redeem-verification, vendor/chart.umd.min.js
│   └── uploads/{logos,covers}/    # Logos y portadas (públicos) — ignorados por Git salvo `.gitkeep`
├── src/
│   ├── Command/                   # CreateAdminCommand (`app:admin:create`)
│   ├── Controller/
│   │   ├── Admin/                 # AdminAccountController, AdminBusinessController, AdminPlanController, AdminSecurityController, SubscriptionController
│   │   └── Business/              # AnalyticsController, BusinessAccountController, BusinessSecurityController, CustomerController, CustomerLinkController (legado)
│   │   # + HomeController, SecurityController, RegistrationController, BusinessDashboardController, RewardProgramController,
│   │   #   CustomerAuthController, CustomerPortalController, LegalController, PwaController
│   ├── Entity/                    # AdminUser, Business, Customer, CustomerDevice, LoyaltyCard, PaymentSettings, Plan, RewardProgram, StampTransaction
│   ├── EventSubscriber/           # BusinessAccessSubscriber, CustomerLogoutSubscriber, PublicUrlSubscriber
│   ├── Form/                      # AdminBusinessType
│   ├── Repository/                # Un repositorio especializado por entidad (9 repositorios)
│   ├── Security/                  # AdminAuthenticator, BusinessAuthenticator, BusinessUserChecker, CustomerDeviceAuthenticator (+ excepciones PasswordNotSet)
│   ├── Service/                   # BrandThemeService, CustomerDeviceService, CustomerLoyaltyTierService, PlanLimitService, PublicUrlService, PwaIconService, QrCodeService
│   ├── Twig/                      # BrandExtension (`lq_stamp_icon_svg`, `lq_brand_catalog`, `lq_on_brand_color`)
│   └── Kernel.php                 # Zona horaria (`America/Mexico_City`)
├── var/uploads/payment_proofs/    # Comprobantes de pago (privados, fuera de `public/`; `app.payment_proofs_dir`)
├── templates/                     # admin/, business/ (incl. `_redeem_modal`), customer/, legal/, program/, security/, + compartidas en raíz
└── tests/
    ├── Functional/                # AdminPanelTest, AdminSubscriptionTest, BusinessAnalyticsTest, BusinessClientsAndProgramsTest, BusinessCustomizationTest, CriticalFlowsTest, CustomerAccessTest, CustomerLimitTest, CustomerPortalIdentityTest, LegalPagesTest, PwaPersonalizationTest, UnifiedLoginTest
    └── Unit/                      # BrandThemeServiceTest, BusinessBrandColorTest, CustomerLoyaltyTierServiceTest, StampTransactionTest
```

---

## Notas para quien se incorpore al proyecto

- **No existe contraseña de cliente**: `/acceso` valida nombre completo + correo o teléfono y emite la cookie `lq_customer_device` (180 días). Las rutas `/acceso/confirmar/{token}`, `/acceso/vincular` y `/dashboard/vincular-cliente` se conservan solo como redirecciones legadas.
- **Doble verificación al canjear premios**: todo canje requiere `reward_token` válido y un código aleatorio de 6 dígitos enviado al WhatsApp del cliente (`POST /dashboard/card/{id}/redeem-code`, validez de 5 minutos).
- **Comprobantes de pago en despliegue**: viven en `var/uploads/payment_proofs/` (no en `public/`). La migración `Version20261227233509` solo ajusta la BD; los archivos existentes de `public/uploads/payment_proofs/` deben moverse a mano.
- **Migración de rendimiento `Version20261228034755`**: agrega `stamp_transaction.business_id` y lo rellena desde `loyalty_card` antes de volverlo obligatorio, así que es segura con datos existentes (con 549,000 movimientos tardó ~22 s). En el código, ese campo lo asigna solo `StampTransaction::setLoyaltyCard()`.
- **MySQL en producción**: subir `innodb_buffer_pool_size` (XAMPP trae 16M) para que los índices quepan en memoria.
- **Dos firewalls separados**: `AdminAuthenticator` (`/admin`) y `BusinessAuthenticator` + `CustomerDeviceAuthenticator` (`main`) son independientes a propósito. Comparten la sesión PHP, así que cerrar sesión en uno no cierra el otro (`invalidate_session: false`); la cookie del cliente nunca reemplaza una sesión de negocio abierta, y un cliente que abre `/dashboard` va al login (`BusinessAreaAccessDeniedHandler`), no a un 403.
- **Teléfonos (solo México)**: al guardar, únicamente 10 dígitos sin signos ni código de país (`App\Util\PhoneNumber::isValid`, en el navegador `[data-phone-input]` de `app-base.js`); al buscar (`/acceso`, escáner) se tolera `+52`, espacios o guiones (`PhoneNumber::normalize`). El código de país solo se antepone al abrir WhatsApp. En la interfaz no se usa la palabra "lada" (mucha gente la entiende como los 3 primeros dígitos). La migración de datos `Version20261228220000` limpia los números guardados antes de la regla y avisa (sin tocarlos) si dos clientes quedarían con el mismo número.
- **`--lq-ui-accent` vs `--lq-brand-color`**: el acento de la interfaz propia del panel de negocio y el color de marca de la tarjeta del cliente están separados para que el color de marca no rompa el contraste del panel.
- **El banner de instalación a pantalla de inicio** no tiene cobertura automatizada (`beforeinstallprompt` no se dispara en PHPUnit/WebTestCase); se verifica manualmente en un túnel HTTPS.
- Consulta la sección 9 de **[docs/DOCUMENTACION.md](docs/DOCUMENTACION.md)** para el listado actualizado de pendientes y hoja de ruta antes de producción.
