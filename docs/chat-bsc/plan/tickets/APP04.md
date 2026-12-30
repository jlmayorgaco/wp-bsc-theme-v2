# APP04 · Ajustes y Equipo en la aplicación

P3 · Interfaz · ola 19 · revisión especializada · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de APP04 acredita su alcance original. Para continuar «Ajustes y Equipo en la aplicación» revisar [SUP01](SUP01.md) (Reconciliar una pausa de resultado incierto). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** POST aplicado y respuesta perdida muestra «Comprobando» y luego Activo. Una sola escritura incluso al cambiar de cuenta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Migrar Ajustes (activación de canales ADM14, proveedores ADM20, auditoría y privacidad ADM13) y Equipo (horarios y asignación) a la aplicación, con paridad. Los campos de claves nunca reciben ni muestran un valor guardado; `autocomplete="new-password"`; las confirmaciones de ADM20 (generar clave, clave perdida o distinta) se conservan literalmente. Al terminar, cada `page=` antigua redirige a su ruta.

Contrato común: [APP.md](../APP.md). Diseño: [DESIGN.md](../../DESIGN.md), [PANEL.md](../PANEL.md) y [capturas](../../diseno/).

## Entradas

- [APP01](APP01.md)
- [APP](../APP.md) Aplicación de Chat BSC dentro de wp-admin
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/settings/Channels.jsx`
- `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`
- `plugins/bsc-chat/app/src/sections/settings/Privacy.jsx`
- `plugins/bsc-chat/app/src/sections/team/Team.jsx`
- `plugins/bsc-chat/app/src/sections/settings/format.js`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/tests/integration/APP04.php`
- `tests/e2e/smoke/bsc-chat-app04.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Paridad de acciones, permisos, confirmaciones y estados con las vistas PHP, incluidos los casos de ADM20 y ADM13.
- [ ] Ninguna clave guardada llega al navegador; el estado de memoria de la aplicación no conserva lo escrito tras guardar o fallar.
- [ ] Capturas 1440 y 390 px.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, Playwright del ticket con capturas en `docs/chat-bsc/evidencia/APP04-capturas/`, `npm run lint`, PHPCS. Evidencia en `docs/chat-bsc/evidencia/APP04.md`.
