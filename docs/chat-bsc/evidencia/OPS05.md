# OPS05 — Conectar medición y retiro de vínculos

Ejecutor: sonnet-OPS05. Todo local, en simulación, sin push, sin red externa y sin envíos. Rama `MVP2`. Único comando de Git que escribe: `git checkout -- docs/chat-bsc/evidencia/MVP01-capturas` tras el spec en vivo.

## Resumen

- **Prioridad 1 resuelta.** `#/campanas`, `#/campanas/calendario`, `#/campanas/<id>`, `#/reportes` (los cinco tipos y `#/reportes/demanda`) y `#/automatizaciones/seguimiento/automatizaciones` cargan en bsc.local sin 4xx/5xx ni errores de página. El sitio pasó de 87 a 89 patrones de ruta en `/wp-json/bsc-chat/v1` (la prueba cuenta 86 operaciones registradas en total, 13 de ellas de esta ficha).
- **Prioridad 2:** retiro de vínculos (`EraseSubject`), sincronización programada tras bandera apagada por defecto y avance de campañas, también tras bandera. Lo que exige decisión de negocio o una cuenta real (Meta Ads, GA4, plantillas) queda documentado y sin conectar.
- **Encargo posterior del coordinador:** conectar también `GET /demand/lost` y `GET /demand/objections` (NEG09). Hecho con `Http\DemandController`.
- **Nada se envía.** Programar una campaña solo escribe en la agenda (`FollowupStore`), y esos trabajos quedan bloqueados: la fuente de hechos de contacto (`ContactFacts`) devuelve vacío, así que ninguno es elegible. Además ningún consumidor despacha esa agenda (`JOB_KINDS` solo tiene ingestas, turno del asistente y `message.send`) y `bsc-local-safety.php` sigue intacto.
- Suite completa: **156 de 156** (`bash tools/chat-test.sh`). Spec en vivo `BSC_MVP_LIVE=1`: pasa.

## Qué quedó conectado

| Grupo (`Module::extend()`) | Operaciones | Manejador | Bandera |
|---|---|---|---|
| `campaigns_unavailable` | `Campaigns_list`, `_get`, `_create`, `_audience`, `_schedule`, `_cancel` (MKT01) y `Campaigns_results` (`GET /campaigns/{id}/results`) | `Http\CampaignsController` (+ `CampaignOutcome`) | ninguna |
| `automations_unavailable` | `Automations_list`, `Automations_update` (ADM08) | `Http\AutomationsController` (nuevo) sobre `AutomationQueries` y `AutomationSettings` | ninguna |
| resolvedor de `routes/reports.php` | `Reports_get` (`/reports/{kind}`), `Reports_export` (CSV, auditado) (BI10) | `Http\ReportsController` vía `Module::resolve()` | ninguna |
| resolvedor de `routes/demand.php` | `Demand_lost`, `Demand_objections` (NEG09) | `Http\DemandController` (nuevo) vía `Module::resolve()`; respuesta `{periods:[...]}` | ninguna |
| `Retention` (borrado de privacidad) | corta vínculos analíticos y de campañas por identidad, dentro de la misma transacción | `PrivacyStore` + `EraseSubject` + `CampaignStore::release_identity` | ninguna |

Cada grupo va en su propio `try/catch` con `Module::contain()`. Los controladores de reportes y demanda solo se resuelven si el modo no es `off` y existe la clave `encryption`.

### Banderas nuevas (apagadas por defecto; solo `1`/`true` enciende)

- `BSC_CHAT_CAMPAIGNS`: `periodic()` ejecuta `advance_campaigns()` (evalúa las campañas programadas; no envía).
- `BSC_CHAT_ANALYTICS`: `periodic()` ejecuta una vez por día UTC (`self::daily('analytics', …)`) `sync_analytics()`: `ReconcilePayments` sobre los últimos 2 días con `WooOrderReader` y `EraseSubject::purge`.

Calendario de tareas: el vigilante (`bsc_chat_watchdog`, Action Scheduler, cada 60 s) las recorre; cada paso va contenido por separado. Para apagarlas basta quitar la bandera (o ponerla en `0`); no hay tarea propia que cancelar.

Mu-plugin local `wp-content/mu-plugins/bsc-chat-local.php` (fuera del repo): añadí `BSC_CHAT_CAMPAIGNS` y `BSC_CHAT_ANALYTICS` en `'1'`. Con la de analítica encendida, una pasada del vigilante creó 10 movimientos y 10 señales en `wp_bsc_bi_*` a partir de los pedidos locales reales (no sintéticos); una segunda pasada tras borrar la reclamación diaria no cambió nada (idempotente, comprobado con hash). **No** toqué `bsc-local-safety.php`.

## Migraciones

- `migrations/021_automation_settings.php`: `{prefix}bsc_chat_automation_settings` (team, account, channel, version, `items_json` MEDIUMTEXT, `updated_by`, `updated_at`; PK team+account+channel).
- Tablas `bsc_bi_*` (analítica, de la ficha 003): `Schema::migrate` no las crea; las crea `MySqlAnalyticsStore::migrate()`. `Module::install()` ahora lo llama tras el esquema.
- Instalación local: `Module::install()` desde la CLI de Local y borrado del transitorio `bsc_chat_schema_ok` (antes `ready=false`, después `ready=true`). Las 6 tablas `wp_bsc_bi_*` y la de ajustes existen.

## Retiro de vínculos

- `Ports\AnalyticsErasure` + `Infrastructure\Analytics\AnalyticsErasureStore`: por hilo, deja `object_key/parent_key/media_key` de las señales y `session_key/receipt_ref` de los toques en NULL, y en el episodio pone `subject_key` NULL y `thread_id` en una lápida (hash). **Nunca** toca movimientos, créditos de pedido ni gasto publicitario. Idempotente. Si las tablas analíticas no existen, no hace nada y el borrado de privacidad sigue.
- `Application\Analytics\EraseSubject`: `unlink(list<string>)` (UUID en minúscula, máx. 500, deduplica) y `purge($now)`.
- `PrivacyStore` recibe un sexto argumento opcional (cierre) que se ejecuta por identidad dentro de la transacción del borrado: si falla, **todo** se revierte. Tras el borrado `identities.customer_id` ya es NULL, por eso el corte tiene que ir dentro.
- `CampaignStore::release_identity`: deja `customer_id=0` e hilo en ceros; si el miembro estaba pendiente o programado pasa a `cancelled` con motivo `erased`.

## Qué no se conectó y por qué

- **BI12 `/reports/retention`:** no existe controlador; no es una conexión simple.
- **BI13 `/reports/ask` y `/reports/brief`:** sin controlador ni decisión sobre el modelo que respondería.
- **Proyecciones desde mensajes y eventos hacia la analítica:** no hay un lector de hechos históricos; solo se concilian cobros.
- **Meta Ads (`SyncCampaigns`) y GA4:** exigen cuentas reales. `AttributionPolicy` se construye con cuentas publicitarias vacías.
- **`ContactFacts` real y envío de los trabajos de campaña retenidos**, y el propósito `campaign` en `ContactPolicy`: decisión de negocio. Por eso programar no despacha nada.
- **Grupo de control (MKT10) y árbitro:** no están enlistados al programar; los resultados usan `ControlGroup(secret, 0)`: sin control, sin elevación y sin significancia. `CampaignOutcome` devuelve `groups:null` con motivo `no_audience` o `not_started` y nunca inventa cifras.
- **Plantillas de automatización:** no hay registro de plantillas, así que `template_status` siempre es null y ninguna automatización puede encenderse (409, `template_missing`). Las siete de `replenish` no pueden cancelar sus propios trabajos y los disparadores no leen el interruptor.
- **Permiso propio para reportes:** se usan `bsc_chat_monitor` (leer) y `bsc_chat_configure` (exportar).
- **`CampaignSources::buyers`:** limitado a 5000 pedidos (`orders_too_many`).
- **Señales de comentarios sin episodio:** no se pueden ligar a una persona; salen por la purga de 90 días.
- **Reproyección tras un borrado:** podría volver a ligar; no hay lista de supresión.

## Diff por archivo

Nuevos:

| Archivo | Contenido |
|---|---|
| `plugins/bsc-chat/migrations/021_automation_settings.php` | tabla de ajustes de automatizaciones |
| `plugins/bsc-chat/routes/reports.php` | descriptor `Reports_get` / `Reports_export` |
| `plugins/bsc-chat/src/Http/AutomationsController.php` | lista y actualización con versión |
| `plugins/bsc-chat/src/Http/DemandController.php` | `lost()` y `objections()`; valida rango (de 1 a 92 días, por omisión 7), comprueba acceso a cada canal cubierto |
| `plugins/bsc-chat/src/Infrastructure/Db/AutomationSettings.php` | lectura y guardado con control de versión (`INSERT IGNORE` en la v2, `UPDATE … WHERE version=` después; 0 filas → `conflict`) |
| `plugins/bsc-chat/src/Infrastructure/Store/CampaignSources.php` | compradoras, cupones por vencer y compras de una audiencia; falla cerrado |
| `plugins/bsc-chat/src/Application/Outreach/CampaignOutcome.php` | resultados con `CampaignResults::compute`, ventana de 30 días |
| `plugins/bsc-chat/src/Application/Analytics/EraseSubject.php`, `src/Ports/AnalyticsErasure.php`, `src/Infrastructure/Analytics/AnalyticsErasureStore.php` | retiro de vínculos |
| `plugins/bsc-chat/tests/integration/OPS05.php` | prueba (en memoria y con MySQL desechable), en orden directo e inverso |
| `docs/chat-bsc/evidencia/OPS05-capturas/` | capturas y `ops05-secciones.cjs` |

Modificados:

| Archivo | Cambio |
|---|---|
| `src/Module.php` | importaciones; `install()` llama a `MySqlAnalyticsStore::migrate()`; `resolve()` para `ReportsController` y `DemandController`; grupos `campaigns_unavailable` y `automations_unavailable`; sexto argumento de `PrivacyStore`; pasos de `periodic()`; métodos privados `campaigns_on`, `analytics_on`, `analytics_store`, `reports_controller`, `demand_controller`, `campaign_sources`, `campaign_store`, `campaign_planner`, `campaigns_controller`, `advance_campaigns`, `automation_queries`, `unlink_identity`, `sync_analytics` |
| `routes/campaigns.php`, `src/Http/CampaignsController.php` | ruta y método `results` (cierre opcional) |
| `routes/demand.php` | añade `handler` a las dos entradas (de NEG09, a petición del coordinador) |
| `src/Infrastructure/Db/CampaignStore.php` | `release_identity`; **`insert` envía nombre y texto en hexadecimal** (ver «Lo que falló») |
| `src/Infrastructure/Db/PrivacyStore.php` | cierre `unlink` por identidad dentro de la transacción |
| `src/Http/Routes.php` | `limit` admite hasta 100 solo en `Campaigns_list` (el calendario pide 100; el tope general sigue en 50) |
| `tests/integration/F09.php` | el resolvedor crea instancias sin constructor y carga `ReportsController` y `DemandController` |
| `tests/integration/ADM19.php`, `OPS03.php` | recuento de rutas 73 → 86 |
| `tests/integration/NEG09.php` | la aserción «sin manejador» pasa a comprobar que `lost`/`objections` están conectados al mismo manejador |

Archivos de otros ejecutores que no toqué: `sections/reports/Demand.jsx`, el paquete, `app.scss`, `LostDemand`, `ObjectionReport`, `commerce-race.php`, `QA03.php`. `MySqlAnalyticsStore.php` quedó sin cambios (revertí una primera versión, ver abajo). `docs/chat-bsc/plan/estado.json` aparece modificado por el coordinador, no por mí.

## Comandos y resultados

- `bash tools/chat-test.sh` → **Pasaron 156 de 156**. Luego, tras un retoque de comentarios, `bash tools/chat-test.sh F09 OPS05 NEG09` → 3 de 3.
- `php tests/integration/OPS05.php` tres veces seguidas → `OPS05 MySQL OK`, `OPS05 OK` (cada prueba corre en orden directo e inverso; tablas desechables con prefijo aleatorio, borradas al final).
- PHPCS (`phpcs.xml.dist`): archivos nuevos sin errores. `Module.php`: 36 errores contra 36 en HEAD (mismos); advertencias 117 contra 113 en HEAD (las nuevas son parámetros no usados de cierres, alineaciones de flecha). `Routes.php` tiene un error de comentario (línea 171) que ya existía en HEAD.
- `php -l` sobre todos los PHP modificados y nuevos → sin errores.
- REST en vivo (cookie de administración y nonce): `GET /campaigns` 200; `POST /campaigns` 201; audiencia 200 (tamaño 0: localmente no hay compradoras con consentimiento); `GET /campaigns/{id}/results` 200 con `reason:'no_audience'`; programar 200 con `scheduled:0`; cancelar 200; `GET /campaigns/<desconocida>/results` 404; `GET /automations` 200 (11, todas apagadas, `template_missing`); `PUT /automations/cart` encendida 409, `delay_minutes:90` con versión 1 → 200 (versión 2), versión vieja 409, clave desconocida 404; `GET /reports/campaigns|service` 200, `/service/export` 200 (CSV), `/reports/zzzzz` 404; `GET /demand/lost` y `/demand/objections` 200 con `{periods:[…]}` (`no_data`, porque no hay hechos locales), con canal 200, fecha inválida 400, más de 13 períodos 400.
- Recorrido con Playwright (`docs/chat-bsc/evidencia/OPS05-capturas/ops05-secciones.cjs`): las ocho rutas de pantalla, los cinco reportes, creación de un borrador desde la interfaz, armado de audiencia y vista de resultados → 25 peticiones, **0 respuestas 4xx/5xx, 0 errores de página**. Capturas y `peticiones.txt` en esa carpeta.
- `BSC_MVP_LIVE=1 npx playwright test tests/e2e/smoke/bsc-chat-mvp.spec.js --project=desktop --workers=1 --retries=0` → 1 passed (1.6 min). Luego `git checkout -- docs/chat-bsc/evidencia/MVP01-capturas`.

## Lo que falló en el camino (y cómo quedó)

1. **BI02 y otras seis pruebas con error fatal.** Mi primera versión añadió `AnalyticsErasure` a `MySqlAnalyticsStore`; esas pruebas cargan archivos a mano y no encontraban la interfaz. Revertí el almacén y puse la lógica en `AnalyticsErasureStore`.
2. **ADM19 y OPS03:** esperaban 73 rutas. Actualizados (84 y luego 86 con demanda).
3. **F09:** el resolvedor ingenuo `new $class()` no sirve con controladores de constructor obligatorio, y no cargaba las clases de `Http`; ajustado. Era el «manejador no válido o sin resolvedor» que NEG09 anotó para quien conectara OPS05.
4. **Crear campañas desde la interfaz daba 503 con cualquier tilde** (descubierto en el recorrido en vivo; mi prueba por API usaba texto ASCII y no lo vio). Causa: `wpdb` rechaza («invalid data») cualquier consulta con caracteres no ASCII sobre una tabla que mezcla columnas `ascii` y `utf8mb4`. Arreglo: `CampaignStore::insert` envía nombre y texto con `CONVERT(UNHEX(%s) USING utf8mb4)`. Comprobado por API con ñ, tildes y emoji (201) y con una aserción nueva en OPS05 (el texto con tildes sobrevive al guardado). Otras tablas de texto sin columnas `ascii` (conocimiento) no tienen el problema.
5. **Calendario pedía `limit=100` y daba 400:** `Routes::valid_query` fija 50 para todas las listas. Subido a 100 solo para `Campaigns_list`.
6. **Un 502 intermitente** en `POST /campaigns/{id}/schedule` (nginx: `WSARecv() failed (10054)`, caída de php-cgi). No se reprodujo en las repeticiones y el registro de nginx muestra caídas parecidas, esporádicas, en rutas ajenas a esta ficha. A vigilar; no es de la ruta.
7. **`OPS05` (mi prueba):** ajusté expectativas de recuento de descartes en `CampaignOutcome` (lo ajeno ni siquiera entra a `compute`), y añadí a la prueba MySQL una segunda identidad por canal y un doble de `wp_json_encode`.

## Reversión

- Apagar: quitar o poner en `0` `BSC_CHAT_CAMPAIGNS` y `BSC_CHAT_ANALYTICS` (ya las tiene en `1` el mu-plugin local).
- Desconectar rutas: borrar los grupos `campaigns_unavailable` y `automations_unavailable` de `Module::extend()` y los dos casos de `Module::resolve()` (reportes y demanda); `routes/reports.php` y `routes/demand.php` (con `handler`) hay que volver a dejarlos sin resolvedor o F09 los rechaza.
- Retiro de vínculos: quitar el sexto argumento de `PrivacyStore` en `Module`; el cierre es opcional.
- Las tablas (`automation_settings`, `bsc_bi_*`) se dejan; no se borra ningún dato.
- Datos sintéticos locales: borradas las 8 campañas `OPS05*`, la fila de `automation_settings` y la constancia `report_export` de la prueba. Quedan los 10 movimientos y 10 señales analíticos que generó la bandera sobre pedidos reales locales.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con controladores, adaptadores, la migración 021 y los conteos de rutas (86). Corregidos en vivo: el 503 con tildes en CampaignStore (hex) y el límite 100 en Campaigns_list. Antes de producción: la revisión especializada y el 502 intermitente de php-cgi en schedule, que no se reprodujo. Sin conectar: retention, ask y brief (no hay controladores), Meta Ads y GA4 (cuentas), y el envío real de campañas con el árbitro de MKT10 (decisión de negocio).
