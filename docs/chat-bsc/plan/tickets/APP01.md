# APP01 · Base de la aplicación de Chat BSC en wp-admin

P3 · Interfaz · ola 18 · revisión especializada · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de APP01 acredita su alcance original. Para continuar «Base de la aplicación de Chat BSC en wp-admin» revisar [UX01](UX01.md) (Verificar la carga integrada en el administrador), [BLD01](BLD01.md) (Verificar una compilación reproducible de la interfaz), [UX05](UX05.md) (Cargas estables y recuperables). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** 1366×768 con menú expandido y plegado conserva barra WP, historial ≥45 % del alto y redactor visible sin scroll global adicional.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Construir la base de la aplicación de una sola página descrita en [APP.md](../APP.md): carcasa dentro de wp-admin con el lateral de WordPress visible, router por hash con historial, cabecera y navegación de dos niveles según PANEL.md §2 y DESIGN.md, cliente REST sobre `wp.apiFetch`, capa `live` por consultas (fase 1, intercambiable por WebSockets), estados comunes (cargando, vacío, error recuperable, sesión vencida, permiso retirado, sin red) y compilación con esbuild versionada. Inicio (centro de control) es la primera sección migrada, con paridad con `views/home.php` y `home.js`.

La entrada «Chat BSC» de ADM21 abre la aplicación (`admin.php?page=bsc-chat`). Las secciones aún no migradas abren su vista PHP actual desde la navegación de la aplicación.

Contrato común: [APP.md](../APP.md). Diseño: [DESIGN.md](../../DESIGN.md), [PANEL.md](../PANEL.md) y [capturas](../../diseno/).

## Entradas

- [ADM21](ADM21.md)
- [APP](../APP.md) Aplicación de Chat BSC dentro de wp-admin
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/app/src/router.js`
- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `plugins/bsc-chat/app/src/shell/Header.jsx`
- `plugins/bsc-chat/app/src/shell/Nav.jsx`
- `plugins/bsc-chat/app/src/shell/States.jsx`
- `plugins/bsc-chat/app/src/sections/home/Home.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `tools/build-bsc-chat-app.cjs`
- `tools/check-app-build-sync.js`
- `package.json`
- `plugins/bsc-chat/tests/integration/APP01.php`
- `tests/e2e/smoke/bsc-chat-app01.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] La aplicación abre dentro de wp-admin con el lateral visible; cambiar de sección no recarga la página; Atrás, Adelante, recarga y enlace directo restauran la vista; el foco y el título se actualizan.
- [ ] Cabecera, navegación y estilo coinciden con DESIGN.md y las capturas (comparación lado a lado con la vista PHP de Inicio en 1440 y 390 px). Sin permiso, la sección no aparece y la URL directa muestra el estado de permiso.
- [ ] La capa live consulta solo con la pestaña visible, una pestaña por navegador, y retrocede ante errores; sin red muestra el estado y se recupera. `npm run lint:app-build` falla si lo compilado no coincide con la fuente.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, Playwright del ticket con capturas en `docs/chat-bsc/evidencia/APP01-capturas/`, `npm run lint`, PHPCS. Evidencia en `docs/chat-bsc/evidencia/APP01.md`.
