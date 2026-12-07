# CLAUDE.md — LoyaltyQR

## Proyecto
Sistema web de **tarjetas digitales de lealtad por sellos y códigos QR**, con arquitectura **multi-negocio**: comercios locales (cafeterías, estéticas, restaurantes, etc.) crean programas de recompensas, emiten tarjetas digitales a sus clientes sin apps que instalar, registran sellos de forma segura, canjean premios con protección anti-fraude y reactivan clientes inactivos por WhatsApp.
- **Stack:** PHP 8.2, Symfony 7.4, Doctrine ORM 3.8 + Migrations, MariaDB/MySQL (`utf8mb4`), Twig 3, HTML/CSS nativo (variables `--lq-*`), Vanilla JS (ES6+), `chillerlan/php-qrcode`, PHPUnit 11.5.
- **Entorno local:** XAMPP (ruta: `c:\xampp\htdocs\LoyaltyQR`), servidor interno de Symfony (`symfony server:start` o `php -S`).

## Idioma
**Responder siempre en español**, en todo momento, salvo que el usuario pida explícitamente lo contrario.

## Documentación técnica del repo
`docs/DOCUMENTACION.md` tiene el detalle profundo de arquitectura, modelo de datos (ER), mapa de rutas y flujos paso a paso — léelo antes de tocar entidades, migraciones o seguridad.

⚠️ **Puede estar desactualizado.** Se generó el 2026-12-05 pero varias sesiones de trabajo reales ocurrieron antes y después de esa foto (rate limiting, recuperación de contraseña, edición/archivado de programas, búsqueda y paginación, suite de tests, login unificado, accesibilidad, rediseño visual de escritorio). **La fuente de verdad del estado real y los pendientes es el vault** (`estado-actual.md`), no la sección 8/9 de ese documento. Si cambias algo de arquitectura o modelo de datos, actualiza también `docs/DOCUMENTACION.md`.

---

## Memoria del proyecto (Obsidian Vault)
**Vault:** `C:\Users\joseg\Documents\SyServ-Vault\proyectos\LoyaltyQR\`

### OBLIGATORIO al iniciar cualquier sesión
Lee `C:\Users\joseg\Documents\SyServ-Vault\proyectos\LoyaltyQR\estado-actual.md`
**antes de responder** sobre el proyecto.

### Al terminar sesión (cuando el usuario lo pida)
Cuando el usuario diga "actualiza el vault" o "guarda la sesión", ejecutar en orden:

1. **Actualizar `estado-actual.md`** — campo `updated:`, sección con cambios del día, rama y último commit, pendientes. Si hay módulo nuevo: agregar `[[modulos/nuevo-modulo]]` en la lista.
2. **Crear `sesiones/YYYY-MM-DD.md`** — copiar `sesiones/template.md`, reemplazar `{{modulo}}` con el módulo real, completar todas las secciones. La primera línea del cuerpo debe quedar:
   `Módulo: [[../modulos/[modulo]]] | Proyecto: [[../estado-actual]]`
3. **Actualizar `modulos/[modulo].md`** — agregar `[[../sesiones/YYYY-MM-DD]]` al bloque "Sesiones del módulo" y actualizar info técnica relevante.
4. **Si se creó un módulo nuevo** — crear `modulos/[nuevo-modulo].md` con la estructura estándar y linkear desde `estado-actual.md`.

**Regla de wiki-links (Obsidian):** todos los archivos de la vault deben usar `[[...]]` para conectarse en el grafo. Sin ellos los nodos quedan aislados.

**Checklist antes de confirmar al usuario:**
- [ ] `estado-actual.md` tiene `updated:` con fecha de hoy
- [ ] Existe `sesiones/YYYY-MM-DD.md` con el módulo real (no `{{modulo}}`)
- [ ] `modulos/[modulo].md` tiene la sesión nueva enlazada y notas técnicas actualizadas
- [ ] Si hubo módulo nuevo: su archivo existe y está linkeado desde `estado-actual.md`

### Estructura obligatoria de un nodo de módulo (`modulos/[modulo].md`)

Cada módulo debe documentar sus archivos relevantes como rutas de texto y conectarse al grafo con wiki-links. Estructura mínima:

```markdown
---
project: LoyaltyQR
module: [nombre]
updated: YYYY-MM-DD
---

Proyecto: [[../estado-actual]]

## Sesiones del módulo
- [[../sesiones/YYYY-MM-DD]]

## Estado: EN DESARROLLO | TERMINADO | DEPRECADO

## Descripción
Qué hace el módulo y para qué sirve.

## Controller
- `src/Controller/XyzController.php` — métodos principales y su función

## Entidades
- `src/Entity/Xyz.php` — campos clave y relaciones

## Servicios
- `src/Service/Xyz.php` — responsabilidad

## Seguridad
- `src/Security/Xyz.php` — si aplica

## Templates
- `templates/[modulo]/` — vista por vista con su propósito

## JS / CSS
- `public/js/xyz.js` — funcionalidad principal
- `public/css/xyz.css` — qué controla (incluye breakpoints desktop si el módulo ya pasó por rediseño)

## Notas técnicas
Decisiones de diseño, invariantes, gotchas, workarounds. Estas notas son lo más valioso del nodo.
```

**Regla:** cuando se agregue o modifique un servicio, entidad, template o archivo JS/CSS significativo en un módulo, actualizar su nodo con la referencia al archivo y una nota si hay algo no obvio. El objetivo es que al leer el nodo se entienda el módulo sin abrir el código.

---

## Convenciones y prácticas específicas de este proyecto

### Verificación visual en navegador (Chrome extension / `mcp__claude-in-chrome__*`)
- Usar el patrón `javascript_tool` con setters nativos (`Object.getOwnPropertyDescriptor(...).set` + `dispatchEvent`) para rellenar formularios, y `form.requestSubmit()` para enviarlos — es más confiable que `computer` para clicks/tecleo en este entorno.
- Para probar un flujo (registro de negocio, creación de programa, registro/login de cliente, etc.) crear datos de prueba **temporales** con nombres/correos claramente marcados como prueba (p. ej. `diseno-xxx@example.com`).
- **Al terminar la verificación, borrar siempre esos datos de prueba de la base de datos dev** (`php bin/console dbal:run-sql "DELETE ..."`, respetando el orden de FKs: `stamp_transaction` → `loyalty_card` → `reward_program`/`customer` → `business`) para dejar la BD en su estado de fixtures limpio:
  - `business`: `cafeprueba@test.com` (id 1), `barberia@test.com` (id 2)
  - `customer`: `cliente1@test.com` (id 1, negocio 1) y `cliente1@test.com` (id 2, negocio 2)

### Commits
**NO hacer commits automáticamente.** Solo cuando el usuario lo indique explícitamente (ver además la regla general de la sesión: nunca commitear sin petición directa).

**Convención — Conventional Commits:**
`type(scope): descripción en imperativo` — tipos: `feat`, `fix`, `refactor`, `docs`, `test`, `chore`, `perf`, `style`. Máximo ~50 caracteres en el subject, sin punto final, primera letra minúscula después de `:`.

```
feat(login): unificar acceso de negocio y cliente en un solo formulario
fix(tests): usar EntityManager fresco en vez de refresh() tras reboot del kernel
refactor(program): extraer layout de tips a program-new.css
```

### Pull Requests
Mismo estilo que el commit en el título. Cuerpo con `## ¿Qué cambia?`, `## ¿Por qué?`, `## Cómo probar`, `## Checklist`. Un PR = un propósito.

---

## Flujo de trabajo

Para cambios no triviales (varios archivos o una feature completa), antes de tocar código: resumir el plan (archivos a tocar, orden, criterio de verificación) y, si el alcance no es obvio, confirmarlo con el usuario antes de ejecutar.

Las fases grandes de trabajo acordadas con el usuario (orden lógico de prioridades) viven en `estado-actual.md` del vault, no aquí, porque cambian de sesión a sesión.
