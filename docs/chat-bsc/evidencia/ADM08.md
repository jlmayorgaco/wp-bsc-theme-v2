# ADM08 · Automatizaciones con interruptor y embudo

Estado: entregado para revisión. No está marcado como aprobado. Ejecutor: sonnet-ADM08. Rama `MVP2`, sin Git que cambie estado. **No se tocaron `Routes.php`, `Module.php` ni `App.php`.** El servidor queda inerte hasta que el módulo lo conecte (plan abajo); la pantalla maneja el 404.

## Qué hace

Vista de tarjetas en `#/automatizaciones/seguimiento/automatizaciones` (la pestaña «Seguimiento» tiene ahora dos vistas; la actividad sigue siendo la de entrada y gana el botón «Automatizaciones»; la nueva vista devuelve con «Ver actividad de seguimiento»). La pestaña no se añadió en `Screens.php`/`App.php` (prohibido tocarlos en esta ola).

Una tarjeta por automatización (11, en orden fijo): carrito, pago fallido, recompra, preguntó y no compró, bienvenida, reactivación, puntos por vencer, cumpleaños, reseña, reposición y contraentrega. Cada una: interruptor (`role="switch"`, texto «Encendida/Apagada»), espera (selector), canal, plantilla (nombre y estado) y embudo (enviados, entregados, respuestas, ventas).

- **Todas arrancan apagadas** (por defecto del servidor y de la vista).
- **Sin plantilla aprobada no se enciende** (WhatsApp): la tarjeta lista lo que falta (falta elegir, no registrada, en espera de Meta, rechazada); hacer clic no envía nada y lo explica. El servidor vuelve a exigirlo (409). Instagram no pide plantilla.
- **Encender** deja la automatización activa para casos nuevos. **Apagar** pide confirmación (foco en «Dejarla encendida», Escape no hace nada) y cancela lo agendado en la misma transacción; dice cuántos mensajes se cancelaron.
- **Embudo:** un dato ausente es `null` y se dibuja «Sin dato» (trazo discontinuo); un cero real se dibuja 0.
- Estados: carga, vacío, error recuperable («Reintentar»), 404 (ruta no conectada), éxito, 401/403 (retira las tarjetas y lo dice), solo lectura sin permiso de configurar. Escrituras con `version` y clave de idempotencia (un 4xx la libera; el 503 reintenta con la misma clave); doble clic = una escritura. 409 recarga y explica.

## Archivos

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Application/Outreach/AutomationQueries.php` | Nuevo. `list( scope )`, `update( scope, key, cambios )`, ayuda `cancel_pending( store, scope, propósito )`. |
| `plugins/bsc-chat/routes/automations.php` | Nuevo. `Automations_list` (GET `/automations`, `bsc_chat_followup`) y `Automations_update` (PUT `/automations/{automation_key}`, `bsc_chat_configure`). Sin `handler`. |
| `docs/chat-bsc/contratos/ADM08.yaml` | Nuevo. Contrato de las dos rutas. |
| `plugins/bsc-chat/tests/integration/ADM08.php` | Nuevo. 11 escenarios en orden directo, inverso y directo. |
| `plugins/bsc-chat/app/src/sections/automations/Automations.jsx` | Nuevo (vista y `Tracking`, que reparte la pestaña). |
| `plugins/bsc-chat/app/src/sections/automations/Followups.jsx` | Enlace «Automatizaciones» en la cabecera. |
| `plugins/bsc-chat/app/src/index.jsx` | `/automatizaciones/seguimiento` → `Tracking`. |
| `sass/.../app.scss`, `assets/css/app.css(.map)` | Bloque `.bsc-auto*`. |
| `assets/app/app.js`, `.map`, `app.asset.php` | Reconstruidos (339 054 B, 94 654 B gzip). |
| `tests/e2e/smoke/bsc-chat-adm08.spec.js` | Nuevo, 17 casos × 3 proyectos. |

## Comandos y resultados

- `bash tools/chat-test.sh ADM08 F09 APP01 APP05 HTTP01 HTTP02`: **6 de 6**.
- PHPCS (`phpcs.xml.dist`) sobre `AutomationQueries.php` y `routes/automations.php`: sin hallazgos (tras corregir 6 avisos de docblocks).
- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- `playwright test bsc-chat-adm08.spec.js`: 51/51. Con `app05`, `adm07` y `adm17`: 210/210. No corrí la suite completa del proyecto.

## Sitio real (bsc.local, cookie de administración)

`#/automatizaciones/seguimiento/automatizaciones` carga sin errores de JS ni desborde y muestra «El servidor todavía no tiene activas las automatizaciones» con «Reintentar» (la ruta no está conectada).

## Plan de conexión (no ejecutado; lo hace quien edite `Module.php`)

1. Un controlador `AutomationsController` (`RouteHandler`, `bind()`) sobre `AutomationQueries`, con `Automations_list`→`list( scope )` y `Automations_update`→`update( scope, key, body )`; `OperationRejected` → `Errors` (`not_found` 404, `invalid_request` 400, `conflict` 409, `unavailable` 503). Añadir `handler` al descriptor.
2. Fábrica en `Module::resolve()` con las piezas que recibe `AutomationQueries`:
   - `settings`/`save`: **estado de ajustes versionado por ámbito**. No se pudo reutilizar la tabla `configs` de `FollowupStore::rules()`: `UpdateRules` reescribe el JSON solo con sus cinco claves y borraría las automatizaciones. Se propone una fila propia (tabla o clave nueva de `configs`).
   - `template_status`: leer el registro de plantillas (`TemplateRegistry`, estados `approved`/`pending_meta`/`rejected`).
   - `cancel`: `AutomationQueries::cancel_pending` sirve para propósitos exclusivos (`cart`, `payment`, `review`, `shipping`). **Los trabajos de agenda no guardan qué automatización los creó** (solo el propósito: `cart`, `replenish`, `payment`, `shipping`, `review`), y siete automatizaciones comparten `replenish` (MKT07). Para apagar una sola hace falta guardar la clave de la automatización en el trabajo, o cancelar por hecho/disparador con el `job_id` de `EvaluateTriggers`. Hasta entonces apagar una de esas siete no puede cancelar solo lo suyo.
   - `funnel` (opcional): enviados desde la agenda; entregados, respuestas y ventas desde las fuentes de entrega y de crédito (BI08). Sin esa fuente, la pantalla muestra «Sin dato».
3. Que los disparadores y `ContactPolicy` lean `enabled` de cada automatización antes de agendar o enviar (hoy solo existe `cart_enabled`).

## Lo que no funcionó / límites

- No hay pestaña propia en la navegación: exigiría `Screens.php`/`App.php`.
- Aviso de nombres: el nombre de plantilla se escribe a mano (`[a-z0-9_]`); no hay ruta que liste las plantillas registradas.
- Primer intento de `disabled` en el interruptor ocupado: quitaba el foco al teclado; ahora usa `aria-disabled`.
- El embudo, el cancelado por automatización y el almacén de ajustes no tienen servidor real; las pruebas usan dobles que respetan el contrato.

Capturas (`docs/chat-bsc/evidencia/ADM08-capturas/`, datos sintéticos): `adm08-1440-tarjetas`, `-sin-plantilla`, `-encendida`, `-apagar`, `-embudo`, `adm08-390-tarjetas`, y `real-1440-automatizaciones`, `real-390-automatizaciones`. Revisadas con Read: `encendida` y `390-tarjetas`.

Riesgo: bajo (el servidor está inerte; la vista solo escribe por rutas nuevas). Reversión: borrar los archivos nuevos y revertir las tres líneas en `index.jsx` y `Followups.jsx`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con Followups.jsx (acceso) y la prueba ADM08. Pendiente para OPS05: el handler de routes/automations.php en Module, guardar la clave de automatización en cada trabajo de agenda (siete comparten replenish) y una fila de ajustes propia fuera de configs.
