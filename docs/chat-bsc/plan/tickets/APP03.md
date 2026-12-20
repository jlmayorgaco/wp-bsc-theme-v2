# APP03 · Asistente en la aplicación

P3 · Interfaz · ola 19 · revisión estándar · trabajo local · hito H4

## Resultado y alcance

Migrar la sección Asistente (personalidad y borrador de ADM05/UI07, conocimiento ADM03, guías de venta ADM19, autonomía ADM02 y campo de pruebas ADM06) a la aplicación, con paridad con sus vistas PHP y JS actuales. Borradores sin perder lo editado ante conflicto de versión. Al terminar, cada `page=` antigua redirige a su ruta.

Contrato común: [APP.md](../APP.md). Diseño: [DESIGN.md](../../DESIGN.md), [PANEL.md](../PANEL.md) y [capturas](../../diseno/).

## Entradas

- [APP01](APP01.md)
- [APP](../APP.md) Aplicación de Chat BSC dentro de wp-admin
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/assistant/Assistant.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/Knowledge.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/Playbook.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/Autonomy.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/Playground.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/common.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/personality.js`
- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/tests/integration/APP03.php`
- `tests/e2e/smoke/bsc-chat-app03.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Cada pantalla del Asistente tiene paridad de acciones, permisos y estados con su vista PHP.
- [ ] Conflicto de versión conserva lo editado; doble clic y respuesta demorada no duplican.
- [ ] Capturas 1440 y 390 px.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, Playwright del ticket con capturas en `docs/chat-bsc/evidencia/APP03-capturas/`, `npm run lint`, PHPCS. Evidencia en `docs/chat-bsc/evidencia/APP03.md`.
