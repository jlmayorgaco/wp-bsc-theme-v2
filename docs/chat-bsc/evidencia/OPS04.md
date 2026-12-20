# OPS04 — Integrar compra, posventa, talleres y fidelización

Ejecutor: sonnet-OPS04. Todo local, en simulación, sin push ni red externa. Rama `MVP2`.

## Resumen

- **Prioridad 1 (los 404 de bsc.local): resuelta.** Seis grupos de rutas quedaron conectados; el sitio pasó de 75 a 87 rutas en `/wp-json/bsc-chat/v1`. Ninguna sección de la app responde 4xx/5xx.
- **Prioridad 2 (posventa, talleres, fidelización):** se conectó lo que tiene adaptador real y se documentó lo que no (sección «Lo que no se conectó»).
- **Prioridad 3 (criterios):** cumplidos con las matizaciones de la sección «Criterios del ticket».
- Campañas (MKT01) y reportes (BI10) no se tocaron: son de OPS05.

## Qué quedó conectado

| Grupo (en `Module::extend()`) | Operaciones | Controlador | Bandera |
|---|---|---|---|
| `testbed_unavailable` | `Playground_state`, `Playground_turn`, `Playground_save` | `Http\PlaygroundController` (nuevo) + `Application\Assistant\PlayTurn` (nuevo) | ninguna; el turno exige modo simulación (si no, 409 `conflict`) |
| `setup_unavailable` | `ChannelSetup_checklist` | `Http\ChannelSetupController` (nuevo) | ninguna |
| `audit_unavailable` | `Audit_list` | `Http\AuditController` (nuevo) | ninguna |
| `followups_unavailable` | lista, cancelar y reglas de seguimiento (4) | `FollowupsController` (existente) | ninguna (solo lectura/cancelar/reglas; no envía nada) |
| `extension_unavailable` | `Extensions_*` (3) | `ExtensionsController` (existente) | `BSC_CHAT_EXTENSIONS` (ya existía en OPS06, ahora sí se lee) |

Cada grupo va en su propio `try/catch` con `Module::contain()`: si uno falla, los demás siguen. Eso suma 12 rutas REST nuevas.

Banderas nuevas, apagadas por defecto (valor distinto de `1`/`true` = apagada):

- `BSC_CHAT_WORKSHOPS`: registra una sola vez, con prioridad 20, seis ganchos de pedido (`woocommerce_order_status_changed`, `woocommerce_payment_complete`, `bsc_wompi_payment_verified`, `woocommerce_order_refunded`, `bsc_workshops_expire_order`, `bsc_workshops_retry_order`) hacia `Module::on_workshop_order()` → `OnBookingConfirmed`. Con el chat apagado o la bandera apagada no se registra nada. Un pedido sin `_bsc_chat_thread_id` devuelve `ignored`.
- `BSC_CHAT_LOYALTY`: las fuentes `expiries`/`tiers` de `PointsTool` leen `Infrastructure\Store\PointsSource` (escalones de `plugins/bubble-points/config/coupons.php` y cupones vigentes sin usar; nunca devuelve el código). Solo tiene efecto en simulación.
- `BSC_CHAT_EXTENSIONS`: ver arriba.

Mu-plugin local `wp-content/mu-plugins/bsc-chat-local.php` (fuera del repo): añadí `BSC_CHAT_WORKSHOPS`, `BSC_CHAT_LOYALTY` y `BSC_CHAT_EXTENSIONS` en `'1'`. `bsc-local-safety.php` no se tocó.

### Sobre el 503 de `POST knowledge`

No se reprodujo. `POST /knowledge` responde 201 por API y desde la interfaz (Playwright: Nueva entrada → Guardar borrador → 201; luego `DELETE` 200 y la lista queda vacía). Causa no confirmada; lo más probable es que fuera la ruta caída por la migración sin instalar (una migración sin instalar deja el sitio sin rutas, ver «Migraciones»). Si reaparece, hay que capturar el cuerpo del 503 (`Errors::response` convierte cualquier motivo desconocido en `unavailable`).

## Migraciones

- Nueva: `plugins/bsc-chat/migrations/020_corpus_cases.php` → tabla `wp_bsc_chat_corpus_cases` (casos guardados desde el campo de pruebas).
- Instalación en Local: `Module::install()` desde el PHP CLI de Local (`scratchpad\ops04_install.php`), resultado `ready` y transient `bsc_chat_schema_ok` borrado. Comprobado: `GET /wp-json/bsc-chat/v1` lista 87 rutas.
- Validador (`Schema::template_valid`): solo admite `TINYINT` sin longitud y `MEDIUMTEXT` (no `TEXT` ni `TINYINT(1)`); mi primera versión fue rechazada por eso y quedó corregida.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Module.php` (mod., +396 −~19) | cinco grupos en `extend()`; fábricas `extension_actions`, `followup_store`, `channel_checklist`, `audit_queries`, `playground_controller`, `play_turn`, `points_source`; banderas `workshops_on`/`loyalty_on`; `connect_workshops`, `on_workshop_order`, `on_booking`; `simulated_compose` acepta un `ExplainTurn` opcional; `boot()` llama `connect_workshops()` |
| `src/Http/AuditController.php` (nuevo) | enlaza solo `Audit_list`. Las cuatro de privacidad (revisar, exportar, descargar, borrar) quedan sin enlazar a propósito |
| `src/Http/ChannelSetupController.php` (nuevo) | `ChannelSetup_checklist` con `ChannelChecklist::summarize`; añade `web` si el canal web está encendido |
| `src/Http/PlaygroundController.php` (nuevo) | estado, turno y guardar caso |
| `src/Application/Assistant/PlayTurn.php` (nuevo) | turno del campo de pruebas que no escribe nada: contexto minimizado, reglas locales, clasificador y redactor simulados, `EscapeHatch`, `AutonomyPolicy`; texto sensible → traspaso a persona |
| `src/Infrastructure/Db/CorpusCases.php` (nuevo) | `add()` (idempotente, texto como hex por una rareza de `wpdb`) y `total()` |
| `src/Infrastructure/Store/PointsSource.php` (nuevo) | escalones y vencimientos de puntos |
| `migrations/020_corpus_cases.php` (nuevo) | tabla de casos |
| `src/Infrastructure/Db/AuditStore.php` (mod., +53) | `search()` de solo lectura, filtros preparados |
| `src/Infrastructure/Db/FollowupStore.php` (mod., +21) | **fuera de la lista**: `$actor` pasa a `int\|Closure` (al enlazar rutas aún no hay usuario; daba 409 al guardar reglas) |
| `tests/integration/OPS04.php` (nuevo) | 9 escenarios, orden directo e invertido |
| `tests/integration/ADM19.php`, `OPS03.php` (mod.) | **fuera de la lista**: el conteo de rutas conectadas pasó de 61 a 73 (+12 de OPS04) |
| `docs/chat-bsc/evidencia/OPS04-capturas/` (nuevo) | 12 capturas de secciones, 4 de interacción y los dos guiones Playwright |
| `wp-content/mu-plugins/bsc-chat-local.php` | **fuera del repo**: tres banderas |

No se tocaron `App.php`, `Screens.php`, `app/src/sections/campaigns/`, el bundle ni `app.scss`.

## Comandos y resultados

```
# instalar la migración (PHP de Local, flags de la evidencia CON02)
php.exe ops04_install.php                         -> ready
# pruebas del ticket, orden directo e invertido
bash tools/chat-test.sh OPS04                     -> Pasaron 1 de 1
bash tools/chat-test.sh ADM19 OPS03 OPS04         -> tras corregir el conteo, ok
bash tools/chat-test.sh                           -> ver «Suite completa»
# estilo
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <archivos>
   archivos nuevos y AuditStore/FollowupStore: 0 errores y 0 avisos
   Module.php: 36 errores (los mismos 36 de HEAD), avisos 113 vs 103 de HEAD (alineación y parámetros sin usar de cierres)
php -l en los 13 archivos .php tocados            -> sin errores
# pantallas reales (cookie de administradora)
NODE_PATH=<tema>/node_modules node docs/chat-bsc/evidencia/OPS04-capturas/ops04-secciones.cjs <cookie> <carpeta>
   12 secciones: 0 respuestas 4xx/5xx, 0 errores de página
node ops04-interaccion.cjs                        -> turno del campo de pruebas 200; guardar conocimiento 201
BSC_MVP_LIVE=1 npx playwright test tests/e2e/smoke/bsc-chat-mvp.spec.js --project=desktop --workers=1 --retries=0
   -> 1 passed (2.0m)
```

Comprobaciones en vivo por API (Playwright + nonce): `/playground` 200; turno «tienen super cica toner?» → sugerencia con fuente del catálogo; «quiero hablar con una persona» → traspaso; texto sensible → traspaso; `POST /playground/cases` 201 `created:true` y luego `created:false`; `/channel-setup` 200; `/audit` 200 con filas reales; `/followups` 200; `PUT /rules` con la versión observada 200; `/extensions` 200; `POST /audit/privacy/review` 404 (sin enlazar a propósito).

## Criterios del ticket

- **Mapa de 39 operaciones = OpenAPI:** el test lo verifica. OpenAPI tiene 39 `operationId`; 35 son `Routes::OPERATIONS` y las 4 `Meta_*` viven fuera de `Routes`. Las 35 están en OpenAPI. Cada operación conectada la enlaza exactamente un controlador. Quedan 4 de privacidad de auditoría deliberadamente sin enlazar (ver abajo).
- **Servicio deshabilitado muestra su estado y conserva atención manual:** `Extensions_list` devuelve `enabled:false` sin acciones con la bandera apagada, y con ella encendida las cinco acciones (Taller, Rutina, Saldo de puntos, Alerta, Caso de entrega) salen como «Atención manual», porque no hay adaptadores (captura `automatizaciones_acciones.png`).
- **Comprador ajeno al chat:** con `BSC_CHAT_WORKSHOPS` encendido se ejecutó `on_workshop_order` y `OnBookingConfirmed::handle` contra los tres últimos pedidos reales: los tres `ignored`, cero filas nuevas en `messages`, `events`, `jobs`, `changes` y `threads`, y `Module::failure()` nulo. El checkout no se tocó; los ganchos corren a prioridad 20 y se contienen si fallan.
- **Paridad con el chat apagado:** el test comprueba que con el chat apagado no se registra gancho ni ruta nueva, y que las banderas se ignoran.
- **Reversión sin borrar datos:** ver siguiente sección.

## Reversión

1. Apagar: quitar (o poner en `0`) `BSC_CHAT_WORKSHOPS`, `BSC_CHAT_LOYALTY` y `BSC_CHAT_EXTENSIONS` del entorno o del mu-plugin. Los ganchos dejan de registrarse en la siguiente petición; las fuentes de puntos vuelven a vacías.
2. Quitar las rutas: borrar los cinco grupos nuevos de `Module::extend()` (`testbed_unavailable`, `setup_unavailable`, `audit_unavailable`, `followups_unavailable`, `extension_unavailable`). Esas operaciones vuelven a 404 individualmente, sin afectar al resto.
3. Datos: la tabla `bsc_chat_corpus_cases` se deja en su sitio (no se borra nada; la migración `020` ya instalada es inocua si queda sin uso). Los casos de prueba que yo creé (2 filas) los borré al terminar; el resto de datos del chat está intacto.
4. Si hubiera que revertir también el esquema, hay que borrar `020_corpus_cases.php` y la tabla a mano; no lo recomiendo (una migración instalada y luego ausente es lo que deja al sitio sin rutas).

## Lo que no se conectó y por qué

**Seguimiento y recuperación (OUT04–OUT08, MKT02, NEG04, NEG08):** no existe un adaptador real de `ContactFacts` (`Module::contact_reserve()` usa una clase anónima que bloquea a todos), ni un `RecoverySource`, y las plantillas de Meta siguen sin aprobación. Además quedan decisiones de negocio abiertas (OUT07: 10; MKT02: 8). No creé `BSC_CHAT_OUTREACH`: no habría nada que colgarle. Solo se conectó el panel de seguimiento (leer, cancelar, reglas). En `FollowupStore` el cierre `facts` devuelve `array()`, así que cualquier trabajo quedaría bloqueado: es el comportamiento seguro. NEG04 (contraentrega) y NEG08 (cupón de recuperación) tienen su plan de conexión en sus fichas y dependen de lo mismo más de una migración (`CodConfirmations`) y de la secuencia MKT08.

**Acciones internas (OPS06):** conectadas sin adaptadores ni libro (`ExtensionLedger` necesita su propia conexión autocommit y migración; cada adaptador es grande). Todo queda en «Atención manual».

**Privacidad de auditoría (revisar, exportar, descargar, borrar):** sin enlazar. Necesitan una bóveda de exportación cifrada con `take` atómico, que `RequestGuard` no envuelva en transacción, los mapeos 410/422/409 en `Errors` (hoy todo lo desconocido sale 503) y un índice único en `AuditStore`.

**Talleres:**
- TAL02: los ganchos están, pero inertes: ningún flujo copia `bsc_chat_workshop_thread` de la sesión a `_bsc_chat_thread_id` del pedido (cambio en el tema) y falta la ruta que canjea el enlace de reserva. No hay barrido de avisos pendientes.
- TAL03 (lista de espera y recordatorio): requiere `ContactFacts` y propósitos de agenda.
- TAL04 (QR de asistencia): requiere migración con tabla de asistencia, ruta pública, capacidades nuevas, secreto y kit; decisiones pendientes.

**Fidelización:** solo se conectaron las fuentes de `PointsTool`. CRM02 (`TakeSpecialOrder`), CRM03 (regalo/referido/rutina), `CustomerSummary` y `SegmentEligibility` necesitan herramientas e intenciones en el asistente.

**Posventa:** CON04 ya conecta `OpenIssue`, `RecordDeliveryReply` y `AskAboutDelivery`. Sin conectar: POS03 (`OfferGuide`/`RequestReview`, necesita puerto y adaptador `CareLedger`), POS04 (emisión de guía: solo existe `CarrierSandbox`; falta tabla de intentos, botón en Pedidos BSC y 4 decisiones) y SALE08 (`ConfirmSelection`: marcador `confirm-selection` en `MarkdownReplies::MARKERS` y regenerar los textos). SALE07 ya quedó enlazado por CON03 (`bind_sales`).

## Limitaciones del campo de pruebas

- Los casos guardados en `corpus_cases` no los lee aún `RunCorpus` (IA21 sigue leyendo `tests/fixtures/corpus/casos.json`); el total mostrado suma ambos.
- El historial del campo de pruebas no se pasa al redactor simulado.
- Las respuestas por plantilla solo cubren las seis intenciones simples.
- El turno exige modo simulación.

## Lo que no funcionó (y cómo se resolvió)

- Llamadas REST desde el PHP CLI daban 401: pasé a Playwright con la cookie y el nonce de `admin-ajax.php?action=rest-nonce`.
- Migración 020 rechazada («plantilla de tabla fuera de formato») por `TINYINT(1)` y `TEXT`.
- `wpdb` falló con «invalid data» al insertar texto con tildes en `CorpusCases`: se envía como hex con `CONVERT(UNHEX(%s) USING utf8mb4)`.
- `PUT /rules` 409: el actor era 0 al enlazar y el cuerpo debe llevar la versión observada.
- Un texto con datos de menor de edad rompía el armado del contexto del turno (400): ahora es un traspaso a persona.
- ADM19 y OPS03 fallaron en la suite completa por el conteo de rutas (61 → 73): actualizados.
- PHPCS: `lonely if` en `PlayTurn`, parámetro reservado `$case`, alineación de docblock, dos condiciones sin estilo Yoda; todo corregido.

## Datos de prueba creados y limpiados

Conocimiento 1–4 (borrados; lista vacía), 2 filas en `corpus_cases` (borradas; quedan 0) y reglas de seguimiento locales en versión 2 con los mismos valores.

## Suite completa

**Pasaron 151 de 151** , con el código final. Antes de actualizar el conteo de rutas, ADM19 y OPS03 eran los únicos fallos.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con los controladores nuevos, la migración 020, AuditStore::search, el actor diferido en FollowupStore y los conteos de rutas de ADM19 y OPS03. Antes de producción: la revisión especializada. Sin conectar, con su motivo en la evidencia: los envíos de seguimiento (falta ContactFacts, más decisiones de negocio), la privacidad de auditoría, la copia del hilo al pedido para talleres, POS03, POS04, SALE08, CRM02 y CRM03.
