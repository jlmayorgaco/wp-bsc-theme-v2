# OUT04 · Recuperar cotización, carrito o intento fallido

Ejecutor: `sonnet-OUT04`. Rama `MVP2`, sin Git que cambie estado ni red. Solo dominio y aplicación: no se tocó `Module.php`, `tools/build-bsc-chat-copy.cjs`, `MarkdownReplies`, `generated/copy.php`, `backlog.json` ni `estado.json`. No se marca como aprobada.

## Resumen

`RecoverCart` (`Application/Outreach`) distingue tres orígenes a partir de una relectura del servidor en cada llamada:

| Origen | Cómo se reconoce | Qué hace |
|---|---|---|
| `quote` | cotización guardada con `wanted_at` (fecha que la clienta pidió) | Borrador en la agenda para esa fecha. La fecha debe ser futura, estar a ≤ 7 días y antes de la vigencia; si no, cancela con `date_invalid`. |
| `cart` | carrito o intento fallido (pedido `pending`/`failed` sin cobro en curso) con `abandoned_at` | Borrador para `abandoned_at + 60 min` (configurable, 15–1440). |
| `payment` | pedido ligado con cobro asíncrono en curso (`payment_in_progress`), en revisión, `on-hold` o de estado desconocido | **No recuerda ni ofrece enlace.** `PaidLedger::review( order, 'payment_uncertain' )` (una asesora lo verifica) y cancela los borradores del carrito: no hay segundo cobro. |

Cancelan: pago ya confirmado (`paid` o `processing`/`completed`/`preparing`/`shipped`), pedido cerrado, cotización vencida, compra posterior por cualquier canal vinculado, baja, y fecha pedida inválida. Sin autorización efectiva (`authorized !== true`) no se crea borrador y, ya creado, no sale: `blocked` con `commercial_blocked`. Evidencia ausente, no booleana o que lanza → `error` (temporal), nunca una baja ni una compra.

`schedule( scope, thread )` crea el borrador por `ScheduleFollowup::handle` (propósito `cart`, clave estable `recover:<hash>`, id de trabajo derivado del hilo, cotización, versión y motivo → idempotente). Si cambia la fecha sin cambiar la versión de la cotización, la agenda responde conflicto y se devuelve `exists` (ver riesgos).

`before_send( scope, thread )` hace la última comprobación, en este orden: módulo encendido → relee el origen → pago (cancela/verifica) → ya recordado (una vez por versión y motivo) → relee catálogo (producto/variante deben coincidir, estar disponibles; si no, cancela con `unavailable`) → `ScheduleFollowup::due` (política de contacto) → `ReserveContact::reserve( 'cart:<persona>:<semana Bogotá>', canal, sujeto )` (repite compra, baja, incidencia, permiso y el tope de 7 días móviles entre canales) → pide el enlace (`RecoverySource::link`, solo con reserva en la mano) → compone el texto. Si el total vigente difiere del guardado, usa la sección `*_changed` con **los dos importes**. Devuelve `status: send` con `text`, `ref`, `channel`, `cart_id`, `version`, `total_cents`, `previous_cents`, `changed`.

Traducción de la reserva: `withdrawn`, `purchased` y `already_sent` (el correo ya salió) cancelan el trabajo; `no_authorization` → `blocked/commercial_blocked`; `issue_open` → `attention_pending`; `weekly_limit`; `taken` → `contact_busy`; `reconcile`; `error`/`invalid` → `error`. Un enlace nulo o inseguro (no HTTPS, controles, comillas, `<>`, >500 caracteres) devuelve la reserva (`failed`) y bloquea con `link_unavailable`. Una excepción tras reservar libera con `aborted`.

`finished( resultado_de_before_send, 'sent'|'failed'|'aborted'|'ambiguous' )` cierra la reserva con `ReserveContact::finish`. `sent` y `ambiguous` marcan el motivo como recordado (si pudo salir, no se repite); `failed` y `aborted` no marcan. Un proceso ajeno no puede cerrar la reserva (`not_held`).

La plantilla `reminder.md` tiene cuatro secciones (`quote`, `quote_changed`, `cart`, `cart_changed`) y tres marcadores (`total`, `previous`, `url`). Sin promesas de existencias, plazos ni descuentos; envío «se calcula al finalizar la compra»; el pago es siempre en la tienda.

## Archivos

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Application/Outreach/RecoverCart.php` | Nuevo (propio de la ficha). |
| `plugins/bsc-chat/messages/es_CO/reminder.md` | Nuevo (propio). |
| `plugins/bsc-chat/tests/integration/OUT04.php` | Nuevo (propio). |
| `plugins/bsc-chat/src/Ports/RecoverySource.php` | **Nuevo, fuera de la lista de la ficha** (contrato imprescindible, aditivo, como los puertos de OUT03). El coordinador debe confirmarlo. |

LF en los cuatro (0 CR). Ningún archivo existente modificado.

## Entrada que hay que añadir (no la edité)

En `tools/build-bsc-chat-copy.cjs`, dentro de `sources`, y quitar `messages/es_CO/reminder.md` del comentario de fichas pausadas:

```js
  'messages/es_CO/reminder.md': ['total', 'previous', 'url'],
```

Y en `src/Infrastructure/AI/MarkdownReplies.php`, en `MARKERS`:

```php
		'reminder'               => array( 'total', 'previous', 'url' ),
```

Después regenerar `generated/copy.php` con el script. Mientras no se haga, `MarkdownReplies::render( 'reminder' )` lanza `unknown_template` y `RecoverCart` devuelve `error` (cierra ante duda: nada sale).

## Pruebas

`OUT04.php`: dominio y aplicación reales (`RecoverCart`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact`); dobles en memoria de agenda, reservas, evidencia, pedido (`PaidLedger`), catálogo y fuente; la plantilla es la real y el doble del compositor aplica el mismo control de marcadores que `MarkdownReplies`. Cada escenario crea su propio entorno; la lista corre directa e invertida. Sin base de datos, sin red, sin residuos.

| Escenario | Qué demuestra |
|---|---|
| `quote_normal` | Cotización con fecha: borrador, `schedule` idempotente, no sale antes de tiempo (sin enlace ni reserva), sale con importe vigente y enlace, cierre `sent`, una sola vez. |
| `quote_changed` | Total cambió (85.000→90.000 por unidad): informa los dos importes (`$170.000` y `$180.000`), `reason total_changed`; `failed` libera. |
| `quote_dates` | Fecha a 9 días, pasada, posterior a la vigencia: sin borrador. Cotización vencida: cancelada. |
| `cart_abandoned` | Espera de una hora, texto de carrito, una vez; intento fallido (pedido `failed`) recordable. |
| `paid_cancels` | Pago confirmado cancela el borrador abierto, sin enlace ni reserva ni revisión; pedido cerrado. |
| `uncertain_payment` | Cobro en curso → `verify`, una revisión, borrador cancelado, **sin enlace, sin reserva, sin mensaje**; también con revisión de cobro, `on-hold` y estado desconocido; al limpiarse el cobro el trabajo cancelado no revive. |
| `purchase_other_channel` | Compra vista por la agenda, por la reserva, o con el borrador ya creado: cancela, sin enlace ni reserva. |
| `withdrawal` | Baja antes de crear (sin borrador) y antes de salir (cancela). |
| `no_authorization` | Sin permiso no hay borrador; permiso retirado antes de salir; permiso que la agenda no ve; evidencia incompleta, no booleana o que lanza → `error`. |
| `open_issue` | Incidencia bloquea sin cancelar; al cerrarse sale. |
| `cross_channel` | Correo con reserva abierta → `contact_busy`; correo ya enviado → se omite y cancela; tope de 7 días; envío ambiguo previo → no se repite y queda en conciliación. |
| `unavailable` | Agotado o ausente del catálogo: cancela, sin reserva ni enlace. |
| `concurrent` | Dos instancias a la vez: un ganador, el otro cede; el ajeno no cierra la reserva; cierre repetido → `not_held`. |
| `send_outcomes` | `failed`/`aborted` liberan y se reintenta; `ambiguous` concilia y marca; enlace nulo, `http`, con `<>` o espacios libera la reserva. |
| `off_and_errors` | Módulo apagado inerte (0 lecturas); fuente que lanza → `error`; nada que recuperar; sin borrador no sale; origen mal formado → `none`. |
| `template` | Solo los tres marcadores, las cuatro secciones, texto plano, las secciones `*_changed` traen los dos importes. |
| `isolation` | Un trabajo por hilo; nueva versión de la cotización, nuevo trabajo. |

Mutaciones comprobadas (restauradas después; cada una hizo fallar la suite): sin marca de «ya recordado», pago confirmado no detectado, cobro en curso ignorado, sin tope de 7 días para la fecha, sin aviso de total cambiado, reserva ignorada.

## Comandos

```
bash tools/chat-test.sh OUT04 OUT03 OUT02 OUT01                      → Pasaron 4 de 4.   (repetida tras phpcbf: igual)
bash tools/chat-test.sh --php -l <RecoverCart, RecoverySource, OUT04> → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist RecoverCart.php RecoverySource.php
                                                                      → 2 avisos de alineación (corregidos con phpcbf); después, sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <2 archivos de src> → [OK] No errors
bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php → código 0
```

PHPStan con el límite de memoria por defecto (128M) se cae por memoria; con `--memory-limit=1G` pasa. No ejecuté la suite completa (otros ejecutores editan en paralelo).

## Plan de conexión (lo hace el coordinador)

1. **Adaptador `RecoverySource`** (`Infrastructure/Store`, nuevo, pendiente):
   - `candidate`: sobre `CartStore::current( thread )` (la `Cart` guardada), `bsc_chat_carts.expires_at`, el vínculo `bsc_chat_orders` (pedido ligado) y el contexto de persona del tema. `person`, `aliases`, `email`, `user_id`, `origin_at` y `origin_order_id` salen de `bsc_marketing_reminder_context()` (mismos que usa el correo; así la clave de reserva coincide con la de OUT03). `wanted_at` es la fecha que la clienta pidió («te compro después»): debe guardarse al ofrecer el recordatorio y **cambiar la versión de la cotización si la clienta cambia la fecha** (la agenda es idempotente por versión).
   - `reminded` / `mark_reminded`: una marca por (`cart_id`, versión, motivo). Propuesta sin migración: una fila de `bsc_chat_events` con `dedupe_key` único (`kind = recover.<motivo>`), como la reserva de OUT03.
   - `link`: `PrepareLink`/`ShareLink` (SALE02) sobre la cotización; devolver nulo si falla.
2. **Hooks y `periodic()`** (solo con el módulo encendido):
   - Al guardar una cotización con fecha, o al detectar un carrito abandonado (barrido en `periodic()` sobre carritos `quoted` sin actividad): `RecoverCart::schedule( scope, thread )`.
   - Al cambiar el estado de un pedido ligado (pago aprobado, `PENDING` de Wompi, fallo): `schedule` de nuevo (cancela o pasa a verificación). Gancho natural: el de `OnPaid` y el de la pasarela que escribe `_bsc_wompi_pending_id`.
   - Cada minuto en `periodic()`, para los trabajos de agenda `cart` vencidos: `before_send`; si `status` es `send`, enviar `text` por el transporte y llamar `finished( $resultado, 'sent'|'failed'|'ambiguous' )`. Un envío con resultado desconocido es `ambiguous`.
   - `ReserveContact::reconcile_stale( 900 )` en el watchdog (requisito de OUT03; sin él una reserva abierta bloquea el motivo de la semana).
3. **Adaptadores de OUT03** (`ContactFacts`, `ContactReservations`) y un `PaidLedger` ya existen en contrato (`WooPaid` implementa `PaidLedger`). `RecoverCart` se construye con `ScheduleFollowup`, `FollowupStore`, `ReserveContact`, `ContactFacts`, `PaidLedger`, `Catalog`, `Clock`, `ReplyComposer` y un cierre `enabled` ligado al interruptor del módulo (apagado por defecto).
4. Registrar la plantilla (ver arriba) y regenerar `generated/copy.php`.

## Lo que no funcionó / decisiones

- **Primera ejecución**: falló solo por un defecto de la prueba (el interruptor del módulo se capturaba por valor en una función flecha); corregido con un objeto compartido. No hubo defectos en `RecoverCart`.
- **«Tope de 7 días».** La ficha no lo define. Lo entendí en dos sentidos y apliqué ambos: el tope semanal de promociones entre canales (`ReserveContact`, `weekly_limit`) y un tope de **7 días hacia adelante** para la fecha pedida de una cotización (`MAX_WAIT_DAYS`). Esto último es decisión mía; si la regla es otra, es una constante.
- **Pago incierto sin mensaje a la clienta.** La ficha pide «verificación sin segundo cobro»; no escribí texto de servicio para ese caso (tampoco hay sección en la plantilla). Solo `review()` y cancelar el borrador. Si se quiere avisar a la clienta, es un servicio aparte.
- **No se pasa nada por IA.** El texto sale de la plantilla; precios y enlace los pone el servidor.

## Riesgos y no probado

- **Cambio de fecha sin nueva versión** devuelve `exists` y conserva la fecha anterior (la agenda rechaza el mismo trabajo con otra fecha). El adaptador debe subir la versión de la cotización.
- **`from_agenda` con `commerce_changed`** devuelve `cancelled` pero no cancela el trabajo (no hay ámbito en ese punto); la agenda lo reevalúa en cada llamada, así que no sale, pero el borrador queda `blocked` hasta que alguien lo cancele o venza.
- **Cancelación propia.** `RecoverCart` cancela escribiendo el trabajo por `FollowupStore` (como `cancel_restock`); un fallo al cancelar se ignora y `before_send` vuelve a evaluar.
- **Pedido ilegible → `verify`.** Si `PaidLedger::order` devuelve nulo para un pedido ligado, se trata como pago incierto (no se ofrece otro cobro), lo que genera una revisión; es el lado seguro.
- **Sin la plantilla registrada nada sale** (ver «Entrada que hay que añadir»).
- No probado: transporte real, adaptadores SQL, MySQL (la prueba es en memoria; la atomicidad de la reserva ya la cubre OUT03), WooCommerce/Wompi reales, el flujo con `Module::periodic()`.

## Reversión

Borrar los cuatro archivos nuevos. Sin migraciones, opciones, ganchos ni rutas; nada los referencia fuera de la prueba.

## Integración del coordinador

**Verificación.** Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente.

**Plantilla `reminder`.** Quedó registrada en `build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS`, y `generated/copy.php` se regeneró. La ficha se amplió para incluir esos archivos y el puerto `RecoverySource`.

**Pendiente**
- Conectarla: el adaptador de `RecoverySource` y `periodic`. Va junto con las demás piezas que siguen sin conectar.
- Que Marketing confirme la espera de 60 minutos y la fecha máxima de 7 días.
