# Loyalty QR

Sistema web de **tarjetas digitales de lealtad por sellos y códigos QR** diseñado bajo una arquitectura **multi-negocio**. Permite que comercios locales (cafeterías, estéticas, restaurantes, tiendas, etc.) creen programas de recompensas personalizados, entreguen tarjetas digitales a sus clientes sin que estos tengan que instalar aplicaciones, registren sellos de forma segura, canjeen premios con protección anti-fraude y reactiven clientes inactivos mediante WhatsApp.

> Para el detalle completo de arquitectura, modelo de datos, rutas, flujos paso a paso y estado exacto del desarrollo (**"¿Dónde nos quedamos?"**), consulta **[docs/DOCUMENTACION.md](docs/DOCUMENTACION.md)**.

---

## Funcionalidades principales

### Para negocios (Empresas)
- **Registro y autenticación segura** (`/register`, `/login`, `/`) con contraseñas encriptadas (`auto`), CSRF y opción *Mantener sesión iniciada* (7 días).
- **Gestión de programas de recompensa** (`/program/new`): define título, premio, meta de sellos (1 a 50) y regla diaria (**sellos ilimitados** o **máximo 1 sello por día**), con cambio de regla en un clic desde el panel.
- **Códigos QR automáticos y descargables**: cada programa genera un QR SVG en el dashboard y una descarga PNG de alta resolución lista para imprimir (`/program/{id}/qr/download`), resolviendo automáticamente la URL pública cuando se usa un túnel HTTPS (Cloudflare Tunnel, ngrok) o dominio real.
- **Panel administrativo en tiempo real** (`/dashboard`): KPIs de programas, tarjetas emitidas, movimientos de hoy y clientes inactivos (30+ días), con actualización automática en vivo cada 3.5 segundos (`/dashboard/live-data`).
- **Escáner QR y modo negocio** (`/dashboard/escanear` y barra rápida en `/tarjeta/{cardToken}`): lectura desde la cámara del dispositivo (`BarcodeDetector`), búsqueda por URL/token/correo/teléfono, suma de `+1 Sello` y canje de recompensas con bloqueo pesimista (`PESSIMISTIC_WRITE`) y tokens de premio de un solo uso.
- **Historial de movimientos** (`/dashboard/movimientos`): filtros por día, mes o historial completo, por tipo (`earn` / `redeem`) y por programa, con resumen diario y desglose detallado.
- **Reactivación de clientes inactivos por WhatsApp** (`/dashboard/inactivos`): detecta tarjetas sin actividad (7, 15, 30, 60, 90 o días personalizados), genera enlaces `wa.me` con plantilla personalizable e interpolación de variables (`{cliente}`, `{negocio}`, `{programa}`, `{sellos}`, `{meta}`, `{faltan}`, `{premio}`) y registra cuándo se envió el último mensaje.
- **Personalización visual en vivo** (`/dashboard/personalizacion`): logotipo (PNG/JPG/WEBP hasta 2 MB), colores principal y secundario, 8 paletas predefinidas, 5 estilos de tarjeta, 10 iconos SVG de sellos, 4 formas de casillas, subtítulo y vista previa instantánea.

### Para clientes finales
- **Alta rápida escaneando el QR del negocio** (`/p/{token}`): registro con nombre, teléfono, correo y contraseña (mínimo 6 caracteres) que emite al instante su tarjeta digital.
- **Tarjeta digital personalizada** (`/tarjeta/{cardToken}`): muestra el branding del comercio, progreso visual de sellos, código QR propio (con token único `?r=...` al completar la meta) e historial de los últimos 10 movimientos.
- **Portal unificado "Mis negocios y tarjetas"** (`/mi-tarjeta`): al iniciar sesión con su correo/teléfono y contraseña, el cliente ve todos los comercios donde está registrado agrupados con sus tarjetas y premios listos, manteniendo estricto aislamiento de datos entre negocios.
- **Portal por establecimiento** (`/negocio/{id}/cliente`): vista filtrada a un negocio concreto con su propia identidad visual.

---

## Stack tecnológico

| Capa | Tecnología |
| --- | --- |
| Lenguaje | PHP >= 8.2 (probado en PHP 8.2.12 / XAMPP Windows) |
| Framework | Symfony 7.4 |
| ORM y Migraciones | Doctrine ORM 3.8 + Doctrine Migrations 3.7 |
| Base de datos | MariaDB 10.4 / MySQL (`utf8mb4`) |
| Generación QR | `chillerlan/php-qrcode` ^6.0 (SVG Data URI y PNG vía GD) |
| Plantillas | Twig 3 + extensión propia `BrandExtension` |
| Frontend | HTML5, CSS3 nativo con variables `--lq-*` y Vanilla JS (ES6+) |
| Pruebas | PHPUnit 11.5 |

---

## Instalación y puesta en marcha (entorno local XAMPP)

### 1. Requisitos previos
- PHP 8.2+ con extensiones `pdo_mysql`, `gd`, `mbstring`, `ctype`, `iconv`.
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
Puedes servir `public/` mediante Apache (XAMPP) o con el servidor embebido de PHP / Symfony CLI:

```bash
php -S 127.0.0.1:8000 -t public
```

> **Uso con celulares y códigos QR en desarrollo:**  
> `config/packages/framework.yaml` ya confía en proxies locales (`trusted_proxies: '127.0.0.1,REMOTE_ADDR'`) y `PublicUrlSubscriber` guarda automáticamente el último origen público en `var/share/public_base_url.txt`. Si abres el proyecto una vez desde un túnel HTTPS (ej. `cloudflared tunnel --url http://127.0.0.1:8000`), todos los QR generados apuntarán automáticamente a esa URL pública.

### 6. Ejecutar pruebas
```bash
php vendor/bin/phpunit
```

---

## Estructura rápida del proyecto

```text
loyalty_qr/
├── config/                    # Configuración Symfony (security, framework, doctrine, routes, services)
├── docs/
│   └── DOCUMENTACION.md       # Documentación técnica completa y estado actual del proyecto
├── migrations/                # 6 migraciones Doctrine (esquema evolutivo hasta 2026-12-04)
├── public/
│   ├── css/                   # Hojas de estilo por vista (app-base, home, login, register, program-new, dashboard, customer-portal)
│   ├── js/                    # Scripts Vanilla JS por módulo (dashboard.js, customer-portal.js, login.js, etc.)
│   └── uploads/logos/         # Logotipos subidos por los negocios
├── src/
│   ├── Controller/            # 6 controladores (Home, Security, Registration, RewardProgram, BusinessDashboard, CustomerPortal)
│   ├── Entity/                # 5 entidades Doctrine (Business, Customer, RewardProgram, LoyaltyCard, StampTransaction)
│   ├── EventSubscriber/       # PublicUrlSubscriber (detección de dominio/túnel público)
│   ├── Form/                  # RegistrationFormType
│   ├── Repository/            # 5 repositorios con consultas especializadas
│   ├── Security/              # BusinessAuthenticator
│   ├── Service/               # BrandThemeService, PublicUrlService, QrCodeService
│   ├── Twig/                  # BrandExtension (lq_stamp_icon_svg, lq_brand_catalog)
│   └── Kernel.php             # Configuración de zona horaria (America/Mexico_City)
├── templates/                 # 15 plantillas Twig organizadas por dominio
└── tests/                     # Pruebas unitarias (BrandThemeServiceTest)
```
