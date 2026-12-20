# Evidencia MKT07 · Disparadores por comportamiento

Ejecutor: `sonnet-MKT07`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin `python`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. No se tocó ningún archivo existente (solo diff nuevo); reversión: borrar los 8 archivos.

## Qué hace

Cinco disparadores y un evaluador llevan hechos de comportamiento a la agenda de OUT02 (`ScheduleFollowup`). Nada sale por otro camino: al vencer, esa agenda reaplica permiso, baja, incidencia, horario y tope semanal (`ContactPolicy`).

| Disparador | Hecho (`fact`) | Cuándo sale | Deja de valer si |
|---|---|---|---|
| `BoughtDaysAgo(N=30)` | `order:<id>` | pago + N días | hay una compra posterior; pasaron más de 7 días de la fecha |
| `AskedNoPurchase` | `asked:<id>` | 20 a 23 h después del último mensaje, dentro del horario 9–19 Bogotá | compra desde la consulta; hilo con asesora; ventana cerrada (>23 h); franja entera fuera de horario |
| `Inactive(N=90)` | `since:<último pedido>` | último pago + N días (se agenda al comprar) | compra nueva (el hecho cambia y el viejo se cancela); >7 días tarde. Quien nunca compró no entra |
| `PointsExpiring(N=14)` | `points:<expires_at>` | vencimiento − N días | saldo 0, ya vencidos, o el horario lo empuja pasado el vencimiento |
| `FirstPurchase(delay=2)` | `first:<primer pedido>` | primer pago + 2 días | existe una segunda compra; >7 días tarde |

Reglas del evaluador (`EvaluateTriggers::evaluate( scope )`):
- **Un hecho, un trabajo.** El id del trabajo (`job_id( hilo, disparador, hecho )`) y la clave de comando salen de (hilo, disparador, hecho). Evaluar otra vez no agenda; un hecho ya atendido (incluso cancelado) no se reagenda. Cuenta `existing`.
- **Reclamo abierto** (`open_issue`): nada dispara y se cancela lo ya agendado (`attention_pending`).
- **Hecho que dejó de valer** → cancela si el trabajo sigue `scheduled/held/blocked` (motivos `commerce_changed`, `attention_pending`, `expired`). Un trabajo que ya salió no se toca.
- **Datos fuera de contrato**: la persona se omite entera (`invalid_person`); un disparador que lanza se omite para esa persona (`trigger_error`); fuente caída o no-array o >5000 personas → `unavailable` sin agendar nada. Solo WhatsApp (`invalid_request` en otro canal).
- Propósito del trabajo: `replenish` (el mismo que usa MKT01; ver decisiones).
- Persona normalizada (contrato de entrada, documentado en `Trigger.php`): `thread_id`, `customer_id`, `purchases[{order_id,paid_at}]` (solo pagos confirmados), `last_inbound_at`, `asked{id,at}`, `points{balance,expires_at}`, `assigned`, `open_issue`.

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/Trigger.php` | 42 |
| `plugins/bsc-chat/src/Application/Outreach/EvaluateTriggers.php` | 276 |
| `plugins/bsc-chat/src/Application/Outreach/Triggers/BoughtDaysAgo.php` | 77 |
| `plugins/bsc-chat/src/Application/Outreach/Triggers/AskedNoPurchase.php` | 73 |
| `plugins/bsc-chat/src/Application/Outreach/Triggers/Inactive.php` | 72 |
| `plugins/bsc-chat/src/Application/Outreach/Triggers/PointsExpiring.php` | 70 |
| `plugins/bsc-chat/src/Application/Outreach/Triggers/FirstPurchase.php` | 78 |
| `plugins/bsc-chat/tests/integration/MKT07.php` | 727 |

Dependencias de solo lectura: `ScheduleFollowup`, `ContactPolicy`, `FollowupStore`, `Clock`, `Campaign::window_start()` (horario 9–19 Bogotá, de MKT01), `OperationRejected`.

## Prueba

`tests/integration/MKT07.php`: dobles en memoria (agenda por ámbito con reversión, reloj fijo, hechos); sin MySQL, red ni archivos. 10 escenarios, ejecutados en orden normal y en inverso (sin dependencia del orden, sin residuos): cotización→agenda→doble evaluación→compra→cancela→no reagenda; hilo con asesora (no agenda / cancela si la toma); reclamo (nada dispara, cancela); franja (23:00 no sale, 19:30→15:30, 12:00→9:00, ventana cerrada, «ahora mismo»); compró hace N; inactividad; primera compra; puntos; datos inválidos y fuentes caídas; aislamiento por equipo y paso por `ContactPolicy` al vencer (permitido y baja → `permission_missing`).

**Fallos inyectados.** La propia suite copia los 7 archivos de producción a un directorio temporal, aplica 9 mutaciones una a una (verifica que cada texto buscado aparece exactamente una vez), lanza un proceso hijo con `MKT07_SRC` y exige que falle. Se borra siempre (`finally`). Resultado: **9 de 9 detectados**:
dedupe ignorado; reclamo no frena; no se cancela lo agendado; se ignora la asesora; franja de 18 h; se ignora el horario; la compra no cancela; compra repetida no anula el viejo; puntos sin saldo siguen vivos.
Comprobado además a mano que fallan por la causa correcta (franja 18 h → «no sale: 23:00…»; dedupe → «el mismo hecho dos veces no agenda otra vez»), no por error de sintaxis.

## Comandos y resultados

```
bash tools/chat-test.sh MKT07 MKT01 OUT04 OUT07        → Pasaron 4 de 4.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT07.php
  → MKT07 OK (10 escenarios en dos órdenes, 9 fallos inyectados detectados)
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <7 archivos de src>  → exit 0, sin hallazgos
bash tools/chat-test.sh --php -l <los 7 + MKT07.php>  → sin errores
```
PHPCS no cubre `tests/` (excluido en `phpcs.xml.dist`). Se aplicó `phpcbf` solo a `EvaluateTriggers.php` (alineación de docblocks).

## Plan de conexión (no ejecutado)

1. **Lector de hechos** `people( scope, now )` en el tema (no existe): une hilos de WhatsApp del equipo con identidad verificada y cuenta de tienda y arma la persona normalizada. Fuentes: pagos confirmados (SALE05/`PaidLedger`; no pedidos `pending`), `threads.last_inbound_at`, última consulta/cotización guardada (OUT04), saldo de puntos (`LoyaltyReader`/user_meta `bsc_bubble_points`), hilo asignado a asesora (Inbox) y reclamo abierto (`open_complaint`, como en `RequestRating`). Debe acotar a hilos con actividad reciente (el tope es 5000 personas).
2. **Módulo**: en `Module.php` construir `new EvaluateTriggers( $followup_store, $schedule_followup, $clock, array( new BoughtDaysAgo(), new AskedNoPurchase(), new Inactive(), new PointsExpiring(), new FirstPurchase() ), $lector )`.
3. **Trabajo periódico** (cada 15–30 min, no más de una vez por ámbito a la vez) que llama `evaluate( scope )` para el ámbito WhatsApp. Debe correr con más frecuencia que 3 h para respetar la franja de «no compró», y antes de que venzan los trabajos para que las cancelaciones lleguen a tiempo.
4. La salida real sigue siendo la de OUT02/MKT01 (`due()` y el transporte); MKT10 (tope y arbitraje) y MKT12 (cupón) se enchufan ahí, no aquí.
5. Encender por disparador en reglas/Admin (ADM08/MKT08, que esta ficha desbloquea): cada uno debe poder apagarse.

## Decisiones pendientes

- **Propósito propio.** La agenda solo acepta `cart|replenish|payment|shipping|review`; todos los disparadores usan `replenish` (como MKT01), y el tipo solo vive en el id del trabajo. `ContactPolicy` para `replenish` exige `purchased=false` y `stock_available=true`: con `BoughtDaysAgo`, `Inactive` y `FirstPurchase` el lector de evidencia no debe tratar «compró antes» como compra que bloquea (solo compras posteriores al borrador), o esos tres saldrán `commerce_changed`. Conviene un propósito `behavior` (cambia `ScheduleFollowup`/`ContactPolicy`, fuera de mis archivos).
- **Puntos por vencer: no existe vencimiento.** El tema guarda un solo saldo (`bsc_bubble_points`) sin fecha; el cupón canjeado sí vence a 60 días, pero eso no es el saldo. Hace falta definir la regla de expiración (p. ej. 12 meses desde el último movimiento del libro) y quién calcula `expires_at`. Hasta entonces el lector devuelve `points = null` y el disparador no hace nada. Para que un canje cancele el aviso, el lector debe devolver `points` con saldo 0 y el mismo `expires_at`.
- **Texto de cada disparador.** No hay plantillas (`copy.php` no se tocó). Cada mensaje fuera de la ventana de 24 h necesita plantilla aprobada; `AskedNoPurchase` va dentro de ventana y puede ir como texto libre.
- **Nueva consulta tras la cotización.** El hecho es `asked:<id>` y la hora sale del último mensaje al agendar; si la clienta vuelve a escribir, el trabajo conserva su hora. Si se quiere moverlo, el lector debe darle un `id` nuevo a la nueva consulta (el viejo se cancela por ventana cerrada).
- **Vigencia de 7 días** (`Trigger::STALE`), días de `FirstPurchase` (2) y cuántos pedidos revisa `Inactive` (los dos últimos) son valores míos; confirmar con negocio.
- **Cancelación de lo ya enviado a `held`.** Un trabajo `held` (aprobado por la política, esperando transporte) se cancela si el hecho deja de valer; confirmar que el transporte relee el estado antes de enviar.

## Lo que no funcionó / límites

- Primer intento de escribir la prueba con un solo comando de shell falló por tamaño (límite de la herramienta); se escribió con el editor. Sin efecto en el resultado.
- `phpcs` marcó el tipo `list<Trigger>` del parámetro nativo `array` y alineación de docblocks; corregido (`Trigger[]`, `phpcbf`).
- No se ejecutó contra MySQL ni contra el `FollowupStore` real (`Infrastructure/Db`): la suite usa un doble en memoria con el mismo contrato; la columna `last_reason` recibe `commerce_changed`, `attention_pending` y `expired` (valores cortos; no se verificó el ancho de la columna).
- No hay prueba de concurrencia entre dos evaluadores simultáneos: la idempotencia descansa en `by_key` bajo la transacción de `ScheduleFollowup::handle`, ya cubierta por OUT02.
- Los pasos de la lectura de hechos reales (SALE05, puntos, asignación) no existen todavía; todo lo anterior se probó con datos sintéticos.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Antes de producción: la revisión especializada. Pendiente: definir el vencimiento de los puntos (hoy PointsExpiring no se dispara), crear un propósito de agenda propio, el lector de hechos del tema, las plantillas y la conexión.
