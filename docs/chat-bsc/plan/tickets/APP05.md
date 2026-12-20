# APP05 · Automatizaciones en la aplicación y retiro de vistas PHP

P3 · Interfaz · ola 20 · revisión estándar · trabajo local · hito H4

## Resultado y alcance

Migrar Automatizaciones (seguimiento OUT, acciones internas) y retirar las vistas PHP, sus JS y CSS ya reemplazados. Cada `admin.php?page=bsc-chat-*` antiguo redirige a su ruta de la aplicación conservando parámetros útiles. Actualizar pruebas que apuntaban a las vistas PHP.

Contrato común: [APP.md](../APP.md). Diseño: [DESIGN.md](../../DESIGN.md), [PANEL.md](../PANEL.md) y [capturas](../../diseno/).

## Entradas

- [APP02](APP02.md)
- [APP03](APP03.md)
- [APP04](APP04.md)
- [APP](../APP.md) Aplicación de Chat BSC dentro de wp-admin
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/automations/Followups.jsx`
- `plugins/bsc-chat/app/src/sections/automations/Extensions.jsx`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/src/Admin/Screens.php`
- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/tests/integration/APP05.php`
- `tests/e2e/smoke/bsc-chat-app05.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Seguimiento y acciones internas tienen paridad en la aplicación.
- [ ] Toda URL antigua lleva a su ruta nueva; ninguna vista PHP retirada queda accesible ni encolada.
- [ ] La suite completa y los Playwright pasan sin referencias a las vistas retiradas.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, Playwright del ticket con capturas en `docs/chat-bsc/evidencia/APP05-capturas/`, `npm run lint`, PHPCS. Evidencia en `docs/chat-bsc/evidencia/APP05.md`.
