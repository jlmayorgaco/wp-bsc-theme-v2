# Evidencia MKT01 · Segmentos y campaña programable

Ejecutor: sonnet-MKT01. Estado: entregado para revisión. No conectado en `Module.php`.

## Resumen

Una campaña tiene un segmento (compró producto o categoría, no compra hace N días, puntos por vencer, preguntó y no compró), un texto con la forma de darse de baja y una salida deseada. La audiencia solo incluye a quien HOY tiene la última decisión de `marketing` en «concedido» con evidencia, identidad comprobada y hilo del equipo en ese canal. Al programar, cada persona recibe UN trabajo en la agenda de OUT02 (`ScheduleFollowup`), que al vencer vuelve a aplicar `ContactPolicy` (permiso, baja, incidencia, horario, tope semanal). Nada sale por otro camino.

Reglas propias de MKT01:
- Al programar se relee autorización y compras desde `built_at`: quien se dio de baja, perdió el permiso o compró después queda `skipped` con motivo (`permission_missing`, `purchased`) y no recibe trabajo.
- Horario permitido 9:00 a 19:00 America/Bogota. La salida se aplaza (`Campaign::window_start`). Al avanzar, fuera de horario no se evalúa ningún trabajo (`deferred_hours`).
- Un trabajo por persona y campaña (clave estable): repetir `schedule` devuelve `exists` y no duplica.
- Si una fuente de compras o puntos falla o devuelve algo fuera de contrato, no se arma ni se programa nada (`unavailable`).

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/Segment.php` | 104 |
| `plugins/bsc-chat/src/Domain/Outreach/Campaign.php` | 280 |
| `plugins/bsc-chat/src/Application/Outreach/BuildAudience.php` | 163 |
| `plugins/bsc-chat/src/Application/Outreach/ScheduleCampaign.php` | 356 |
| `plugins/bsc-chat/src/Ports/CampaignStore.php` | 109 |
| `plugins/bsc-chat/src/Infrastructure/Db/CampaignStore.php` | 432 |
| `plugins/bsc-chat/src/Http/CampaignsController.php` | 258 |
| `plugins/bsc-chat/routes/campaigns.php` | 110 |
| `plugins/bsc-chat/migrations/019_campaigns.php` | 59 |
| `plugins/bsc-chat/tests/integration/MKT01.php` | 729 |
| `docs/chat-bsc/contratos/MKT01.yaml` | contrato de las 6 operaciones |

No se tocó ningún archivo existente (ni `Routes.php`, `Module.php`, `openapi.yaml`, `ScheduleFollowup`, `ContactPolicy`). Todo es diff nuevo; reversión: borrar estos archivos (las tablas `campaigns` y `campaign_members` no se borran al desactivar).

## Migración 019

`campaigns` y `campaign_members`, formato de 018 (sin claves foráneas ni borrados, solo tipos que `Schema::verify()` sabe comprobar). La prueba comprueba que `Schema::template_valid()` acepta ambas plantillas y que ejecutar el `CREATE TABLE` dos veces con `IF NOT EXISTS` no falla. `members` guarda `identity_id`, `thread_id` y `customer_id` (referencias, nunca teléfono, correo ni nombre); `UNIQUE (campaign_id, identity_id)`.

## Rutas y contrato

`routes/campaigns.php`: `Campaigns_list|get|create|audience|schedule|cancel`, capacidad `bsc_chat_followup`, sin `handler` (se conectan con `CampaignsController::bind()`, como Notify/Team). `Routes::discover()` las acepta (6 operaciones, `campaigns.php` no figura en `rejected()`). Hasta que se conecte `bind()` quedan inertes, igual que `team.php`.

## Comandos y resultados

```
bash tools/chat-test.sh MKT01 F09 HTTP01 HTTP02 OUT02 OUT03 SALE06
Pasaron 7 de 7.

php -l (tools/chat-test.sh --php -l) en los 9 archivos de producción y MKT01.php: sin errores.

bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <9 archivos>
0 errores. 6 advertencias en CampaignsController: «parámetro $body/$query nunca usado» (firma común de los manejadores, igual que NotifyController).
```
`tablero.cjs` no se ejecutó: no hay un subcomando de solo lectura documentado y puede escribir `estado.json` (lo gestiona el coordinador). F09 y HTTP01/HTTP02 pasan con el descriptor presente, así que el registro lo acepta.

Salida real de MKT01 contra el MySQL desechable (variables del contenedor): `MKT01 dominio OK`, `MKT01 MySQL OK`, `MKT01 OK`. Sin MySQL imprime `MKT01 SALTADO MySQL` y solo corre el dominio.

## Qué prueba MKT01

- Dominio: segmentos válidos e inválidos (11 casos), campaña (texto sin BAJA, `BAJAR`, pasado, >90 días, nombre/ texto largos, saltos), 7 transiciones inválidas, 9 casos de horario (9:00 exacto, 18:59, 19:00, cambio de mes y de año, UTC vs Bogotá).
- MySQL real con la pila completa (`CampaignStore`, `FollowupStore`, `ScheduleFollowup`, `ContactPolicy`): 15 personas sintéticas. Audiencia excluye baja, concesión sin evidencia, identidad sin comprobar, otro equipo, otra finalidad y sin decisión; vale la última decisión (109: concedió, retiró, volvió a conceder). Baja y compra posteriores al armado quedan fuera con su motivo; un trabajo por persona; salida de madrugada→9:00 y de noche→día siguiente 9:00; de noche el avance no evalúa; de día el motor deja `held/allowed`; tope semanal (`weekly_limit`); baja tras programar (`permission_missing`); compra tras programar (`commerce_changed`); cancelar cancela los trabajos abiertos y es idempotente; campaña cerrada al no quedar pendientes; otro equipo/cuenta no ve nada; fuentes caídas o con basura; versión obsoleta; identidad con forma de inyección; carrera entre dos conexiones (B queda bloqueada y no duplica); la respuesta pública no contiene identidades ni hilos.
- Residuos: prefijo aleatorio, `DROP` en `finally` y comprobación de que no quedan tablas.

## Fallos inyectados (copias en el scratchpad, el código real no se tocó)

| # | Mutación | Resultado de MKT01 |
|---|---|---|
| M1 | `people()` sin `decision='granted'` | FALLA: «audiencia: tamaño» |
| M2 | `people()` sin exigir evidencia | FALLA: «audiencia: tamaño» |
| M3 | programar sin descartar compras posteriores | FALLA: «una sola persona sale» |
| M4 | programar sin releer el permiso | FALLA: «una sola persona sale» |
| M5 | `window_start` siempre dentro de horario | FALLA en el dominio |
| M6 | sin exigir BAJA en el texto | FALLA en el dominio |
| M7 | avanzar sin respetar el horario | FALLA: «de noche la campaña sigue programada» |
| M8 | cancelar sin cancelar los trabajos | FALLA: «trabajo cancelado» |

Las 8 se detectan.

## Plan de conexión (no hecho; `Module.php` es ajeno)

1. Fábrica en `Module::resolve()` (patrón de `FollowupStore`): `UnitOfWork` compartida; `Db\CampaignStore( $db, $work, $crypto, $account )` con el mismo `$account` que `FollowupStore`; `ScheduleCampaign( $store, $followups, $agenda, $clock, $buyers )`; `BuildAudience( $store, $clock, $buyers, $expiring )`; `CampaignsController( $store, $builder, $planner, $clock, $account, $team )`.
2. Las funciones del tema: `$buyers( int $since, ?int $product, ?int $category ): list<int>` (cuentas con compra pagada desde `$since`; 0 = alguna vez; HPOS/Woo) y `$expiring( int $days ): list<int>` (puntos de `bubble-points`). Ambas devuelven cuentas de tienda; cualquier excepción o valor no entero cierra el paso.
3. Bandera: nueva opción (p. ej. `bsc_chat_campaigns_enabled`, apagada por defecto). Apagada: no se construye el controlador ni se llama `bind()`; las rutas quedan inertes y no hay efecto.
4. `periodic()`: con la bandera encendida, para cada campaña `scheduled` llamar `ScheduleCampaign::advance( $scope, $id )`. Solo evalúa trabajos vencidos y dentro de horario. El envío de los trabajos `held` lo hace el despachador que se defina (ver decisiones pendientes).
5. `Module::install()` aplica la migración 019 (hecho en Local, ver abajo). `Routes::bind` no necesita cambios en `Routes.php`.

## Decisiones pendientes

1. **Propósito del trabajo.** `ScheduleFollowup`/`ContactPolicy` solo conocen `cart, replenish, payment, shipping, review`. Se usa `replenish` (comercial, solo WhatsApp), con lo que la política también exige `stock_available` y `purchased=false`. Lo correcto es un propósito `campaign` en esos dos archivos (ajenos). Mientras tanto, el `$facts` de `FollowupStore` debe devolver `stock_available=true` para estos trabajos.
2. **Envío del `held`.** MKT01 deja el trabajo listo (`held/allowed`) y refleja `sent` si la agenda lo marca. Componer el texto, reservar contacto (`ReserveContact`, correo y chat) y enviar es del despachador; no hay hoy uno para este propósito.
3. **Plantilla de WhatsApp.** Fuera de la ventana de 24 h Meta exige plantilla aprobada. `template_allowed` lo decide el `$facts`; MKT01 no registra plantillas.
4. **Tamaño.** Máx. 2000 personas por campaña y 20000 autorizadas examinadas (si hay más, `invalid_request`: acotar el segmento). Sin paginación.
5. **Horario.** 9:00 a 19:00 todos los días (incluye domingos y festivos). Confirmar con el negocio.
6. **Capacidad.** Se reutiliza `bsc_chat_followup`; el cambio a una `bsc_chat_campaigns` es de `Capabilities`/`002`.
7. `Routes.php` no necesita cambios.

## Lo que no funcionó / incidentes

- **Falso verde inicial.** La suite salió «Pasaron 1 de 1» sin ejecutar nada: `routes/*.php` hacen `defined('ABSPATH') || exit;` y `Routes::discover()` terminaba el proceso en silencio con código 0. `chat-test.sh` oculta la salida si pasa. Se corrigió definiendo `ABSPATH` en la prueba y se comprobó ejecutando el archivo con las variables de MySQL y viendo `MKT01 dominio OK`, `MKT01 MySQL OK`. Riesgo general: otra suite que cargue descriptores sin `ABSPATH` puede dar verde vacío.
- El controlador necesitaba `$query = array()` por defecto para las llamadas directas (ya está).
- Un comando `python -` lanzado por error abrió un REPL y se detuvo con `TaskStop`; no afectó a ningún archivo.
- PHPStan no se ejecutó. El controlador no se probó a través de `Routes::register()` con peticiones REST reales (solo `bind()` y llamadas directas).

## Instalación en Local (aviso del coordinador)

- `Module::install()` ejecutado por CLI con el PHP de Local, cargando WordPress de `bsc.local` (`wp.php` del scratchpad, `php -c <php.ini de Local> wp.php install.php`). Resultado: `wp_bsc_chat_campaigns` y `wp_bsc_chat_campaign_members` existen y `Schema::ready()` es `si`. `install()` ya borra el transient `bsc_chat_schema_ok`; se borró de nuevo explícitamente.
- Comprobación REST: `GET https://bsc.local/wp-json/bsc-chat/v1` vuelve a listar las rutas del módulo (agents, channels, control, health, notify, playbook, settings, team…, sin `schema_unavailable`).
- **No se cumplió el punto 3 tal cual:** `GET /wp-json/bsc-chat/v1/web/config` devuelve 404. Esa ruta no existe en ningún descriptor ni contrato del repositorio (`grep web/config` sin resultados); las rutas web registradas son `web/sessions`, `web/poll`, `web/context`, `web/messages` y `web/cart/*` (404 con GET porque son POST). Hace falta que el coordinador indique la URL correcta para el 200.
- Las rutas de campañas no aparecen en el índice REST: es lo esperado, siguen sin conectar.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La migración 019 ya está instalada en Local y el sitio volvió a 66 rutas. Antes de producción: la revisión especializada. Pendiente: un propósito campaign en ScheduleFollowup y ContactPolicy, el despachador de trabajos held, la conexión y las fuentes del tema para compras y puntos por vencer. Hallazgo: una suite que carga descriptores sin definir ABSPATH da un verde vacío. Hay que auditar chat-test.sh.
