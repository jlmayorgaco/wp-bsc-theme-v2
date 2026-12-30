# MKT02 · Recompra por duración del producto

Ejecutor: `sonnet-MKT02`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`, sin `python`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. No se tocó `tools/build-bsc-chat-copy.cjs`, `MarkdownReplies.php`, `CON01.php` ni `generated/copy.php`.

## Qué hace

`ReplenishmentClock` calcula cuándo se termina lo que la persona compró a partir de la **duración de la ficha del producto** (ADM04, `ProductFacts::replenishment_days`) y de la **cantidad comprada**, agenda el aviso unos días antes y lo entrega con el **carrito armado**.

| Regla | Cómo queda |
|---|---|
| Fecha de término | Por producto, cada compra suma `cantidad × días` a lo que todavía quedaba (o empieza el día de la compra si ya no quedaba nada). Un producto de 60 días comprado hoy termina a los 60; dos unidades, a los 120. |
| Antelación | 7 días; con plazos cortos, un cuarto del plazo (mínimo 1). 60 días → el aviso va al día 53; 120 → al 113; 12 → al 9. Sale a las 9:00 de Bogotá. |
| Se agenda al comprar | No cerca de la fecha: el borrador queda en la agenda desde el pago, con la hora futura. |
| Sin duración | `plan` contesta `none/no_duration`, no crea borrador ni escribe. Duración fuera de 7–730 equivale a no tenerla. Un tipo ajeno o una ficha caída es `error`, nunca «sin duración». |
| Recompra anticipada | La compra nueva cambia la huella: el borrador viejo se cancela al salir (`superseded`) y `plan` crea otro con la fecha recalculada (suma lo que quedaba). La compra que llega entre la lectura y la reserva la ve `ReserveContact`; la que llega con la reserva tomada, la relectura final. |
| Otras cancelaciones | Baja, incidencia abierta y falta de autorización cancelan; correo de recompra ya enviado por ese pedido, también. Un fallo de lectura es `error` y conserva el borrador. |
| Aplazamiento | Lee el mismo `defer_until` que `PlanReorder::defer` («todavía me queda»): `max(aviso, aplazado)`, nunca adelanta. |
| Vencimiento | Más de 30 días después de terminar ya no se avisa; fechas a más de 730 días no se agendan. |
| Carrito | `before_send` devuelve `cart` (producto, variación, clave, **cantidad de la última compra**, precio de hoy, etiqueta vigente), `total_cents` y `text`. Lo agotado no entra; si nada queda, cancela sin reservar. |
| Agrupación | Fechas a menos de 7 días de la primera salen juntas (hasta 5 líneas); las demás, en su propio aviso. |

### Lo que se reutiliza de OUT07 (no se duplicó)

Libro de `Repurchase` (`history`, `prefs`, `mark_notified`, `email_sent`, `job_ref`, `save_job_ref`), aplazamientos y marca «ya avisado» (mismas preferencias), `PlanReorder::judge`, `from_reserve`, `from_agenda`, `cancel_job`, `job_id`, `period`, `slot`, `date_label`, `result`, `clean`, `sections`, `ScheduleFollowup`, `ReserveContact` y la **misma reserva semanal** `repurchase:<persona>:<semana>` (si el reloj avisa, OUT07 no puede avisar esa semana, y al revés). No hay puerto ni adaptador nuevo: la duración entra como un `Closure` (`fn( int ): ?int`).

Lo único repetido son las validaciones de forma del libro (`history`, `prefs`, `subject`) y la lectura de catálogo, porque en `PlanReorder` son `private`; se copiaron con el mismo contrato y la misma prueba de fuera de contrato.

## Archivos

| Archivo | Líneas | Cambio |
|---|---|---|
| `plugins/bsc-chat/src/Application/Outreach/ReplenishmentClock.php` | 746 | Nuevo (propio). |
| `plugins/bsc-chat/messages/es_CO/replenish.md` | 8 | Nuevo (propio). Una sección `notice`, marcadores `items`, `total`, `date`. |
| `plugins/bsc-chat/tests/integration/MKT02.php` | 964 | Nuevo (propio). 19 escenarios, directa e invertida. |

LF en los tres. No se editó ningún archivo existente.

## Pruebas

`MKT02.php` usa los módulos reales (`ReplenishmentClock`, `PlanReorder`, `Repurchase`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact`) y dobles en memoria de agenda, reservas (tope de 7 días), evidencia (la compra posterior se deduce de pedidos sintéticos), catálogo, ficha de duración, WordPress/WooCommerce (pedidos de solo lectura: si el código llamara a `save`, fallaría) y la plantilla real con el control de marcadores de `MarkdownReplies`. Cada escenario crea su mundo; la lista corre directa e invertida. Sin base de datos, sin red, sin residuos.

| Escenario | Qué demuestra |
|---|---|
| `clock_math` | Una unidad, dos unidades, recompra que suma lo que quedaba, orden de entrada irrelevante, compra tras agotarse, antelación 7/5/1/7. |
| `sixty_days_today` | **Criterio 1.** 60 días comprado hoy: borrador el día 53 a las 9:00 (5–8 días antes); idempotente; no sale antes de la hora; sale con fecha de término, cantidad, precio de hoy, carrito, reserva semanal y sin afirmar agotamiento ni prometer; `sent` marca; no se repite. |
| `quantity_doubles` | **Criterio 2 (primera parte).** Dos unidades: aviso el día 113, fecha de término el 120, carrito con 2 unidades. Plazo corto con menos antelación. |
| `grouping` | Dos productos a menos de 7 días salen juntos; el de 60 espera y se agenda después. |
| `no_duration` | **Producto sin duración no genera aviso**: sin borrador ni escrituras; en un pedido mixto solo sale el que tiene; duraciones fuera de rango; tipo ajeno y ficha caída son `error`. |
| `duration_removed_after_scheduling` | Si la duración se quita después de agendar, no sale y el borrador se cancela. |
| `early_repurchase_cancels` | **Criterio 2 (segunda parte).** Recompra anticipada cancela el aviso, sin reserva; el plan nuevo cuenta lo que quedaba (día 58). |
| `repurchase_in_the_race` | Compra durante la evidencia y durante la reserva: nada sale y no quedan reservas; aplazamiento con la reserva ya tomada: se libera. |
| `defer_moves_notice` | «Todavía me queda» mueve el aviso; nunca lo adelanta. |
| `cancellations_and_blocks` | Baja, incidencia, sin autorización: cancelan y no revive; sin autorización no hay borrador; evidencia caída es `error` y conserva; Instagram bloqueado. |
| `email_and_weekly_cap` | Correo ya enviado (antes y después de agendar); tope semanal cede sin cancelar. |
| `availability_at_send` | Agotado no se ofrece; envío fallido libera sin marcar; nada disponible cancela; catálogo caído es `error`; precio de hoy. |
| `stale` | Terminó hace más de un mes: no se agenda; hace 25 días: sí; fecha absurda: no. |
| `shared_slot_with_reorder` / `foreign_job_untouched` | Convivencia con OUT07 en la casilla `repurchase` (ver riesgos). |
| `identity_and_off` | Hilo ajeno, sin cuenta, mal formado: nada se lee ni se escribe; apagado inerte; cada cuenta ve lo suyo. |
| `read_failures`, `template`, `isolation` | Tienda caída, libro incompleto o fuera de contrato; plantilla con marcadores exactos y texto limpio (nombre hostil, plantilla rota libera la reserva); repetir no crea trabajos y solo se escribe la referencia del trabajo. |

### Fallos inyectados (restaurados; los 12 hicieron fallar la suite)

Script en el scratchpad (`mutate.cjs`): reemplaza el texto, corre `MKT02`, restaura el archivo aun ante error.

| Fallo | Detectado por |
|---|---|
| M1 ignora la cantidad | `clock_math` («dos unidades duplican el plazo») |
| M2 la recompra no suma lo que quedaba | `clock_math` |
| M3 sin duración usa 90 días | `no_duration` |
| M4 sin segunda lectura con la reserva | `repurchase_in_the_race` («aplazamiento con la reserva tomada») |
| M5 acepta trabajos ajenos al salir | `shared_slot_with_reorder` |
| M6 cancela trabajos ajenos | `foreign_job_untouched` (escenario añadido: sobrevivía) |
| M7 antelación sin recorte por plazo corto | `clock_math` |
| M8 ignora el aplazamiento | `repurchase_in_the_race` y `defer_moves_notice` |
| M9 sin vencimiento por antigüedad | `stale` |
| M10 ignora el correo ya enviado | `email_and_weekly_cap` |
| M11 el envío no marca «avisado» | `sixty_days_today` |
| M12 el borrador viejo sale tras una recompra | `early_repurchase_cancels` |

## Comandos

```
bash tools/chat-test.sh MKT02 OUT07 ADM04                    → Pasaron 3 de 3.
bash tools/chat-test.sh --php -l <ReplenishmentClock.php y MKT02.php>   → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist src/.../ReplenishmentClock.php tests/integration/MKT02.php
                                                             → sin hallazgos (la carpeta tests/ está excluida por phpcs.xml.dist)
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <ReplenishmentClock.php>
                                                             → [OK] No errors
bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php   → código 0
```

La suite completa no se ejecutó (otros ejecutores editan en paralelo).

## Entradas que debe añadir el coordinador (no las edité)

**`tools/build-bsc-chat-copy.cjs`**, dentro de `sources` (junto a `reorder.md`):

```js
  'messages/es_CO/replenish.md': ['items', 'total', 'date'],
```

**`src/Infrastructure/AI/MarkdownReplies.php`**, en `MARKERS`:

```php
		'replenish'              => array( 'items', 'total', 'date' ),
```

**`tests/integration/CON01.php`, `c1_examples()`**: ningún ejemplo nuevo. `items`, `total` y `date` ya existen (los dejó OUT07). Después, regenerar `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs`. Comprobado: la introducción de la plantilla no menciona `GroundingGuard`, así que `c1_guarded()` no la cuenta como plantilla con guardia. **No ejecuté CON01 con las entradas puestas** (no hice la copia aparte como en OUT07): es lo primero que debe correr el coordinador. Mientras no se registre, `render( 'replenish' )` lanza `unknown_template` y los métodos devuelven `error`: nada sale.

## Plan de conexión (lo hace el coordinador)

1. Registrar la plantilla (arriba) y regenerar el catálogo.
2. Construir `new ReplenishmentClock( $repurchase->ledger(), static fn( int $id ): ?int => ProductFacts::replenishment_days( $id ), BscCatalog, Clock, FollowupStore, ScheduleFollowup, ReserveContact, ContactFacts, MarkdownReplies, $enabled )`. Es el mismo conjunto de dependencias que `PlanReorder`; siguen faltando los adaptadores reales de `FollowupStore` y `ContactFacts` (pendiente de OUT03/OUT04/OUT07).
3. **Regla de despacho por hilo (obligatoria).** Llamar primero a `ReplenishmentClock::plan`; solo si devuelve `reason = no_duration` llamar a `PlanReorder::plan`. Nunca llamar `PlanReorder::plan` ni `before_send` sobre un hilo cuya casilla tenga trabajo del reloj: `PlanReorder` no distingue trabajos ajenos y **cancelaría** el del reloj (huella distinta). Verificado a mano al escribir la prueba (la llamada devolvió `cancelled`). El reloj sí respeta el trabajo de OUT07: no lo cancela salvo que él mismo agende uno nuevo (entonces cede).
4. **Reagendar** (`plan`) en los mismos eventos que OUT07: pago aprobado, cambio de estado del pedido, baja o nuevo consentimiento, apertura y cierre de incidencia, barrido diario. Es idempotente.
5. **Salida** en `periodic()`: `before_send`. Con `status = send`: **armar el carrito con `cart` primero**; si falla, `finished( $r, 'failed' )` y no enviar; si se arma, enviar `text` y `finished( $r, 'sent'|'failed'|'ambiguous' )`. El texto promete «ya te dejé el carrito armado»: sin carrito, no debe salir.
6. Enrutar la respuesta «todavía me queda» a `PlanReorder::defer` (ya lo lee el reloj). Ver decisión 2.
7. `ReserveContact::reconcile_stale( 900 )` en el watchdog (requisito de OUT03).
8. Texto comercial fuera de las 24 horas de WhatsApp: necesita plantilla aprobada por Meta (decisión 6).

## Decisiones de negocio pendientes

1. **Antelación y vencimiento.** 7 días antes (menos con plazos cortos); se deja de avisar 30 días después de terminar. ¿Son los números?
2. **«Todavía me queda» usa la estimación de OUT07.** `PlanReorder::defer` calcula la nueva fecha desde *su* estimación (intervalos entre compras), no desde la del reloj. Con duración cargada puede aplazar a una fecha distinta de la esperada (nunca adelanta, porque el reloj toma el máximo). Lo correcto es que `defer` use el reloj para productos con duración: requiere editar `PlanReorder` (ficha ajena).
3. **Cantidad de la última compra.** El carrito repite la cantidad de la última compra del producto, no la suma histórica. ¿Es lo esperado?
4. **Cualquier compra cancela.** Como en OUT07, comprar *otro* producto también cancela y recalcula (si el producto sigue vencido, vuelve a agendarse enseguida). ¿Esperar un tiempo?
5. **Dos casillas, una sola.** Comparte la casilla `repurchase` con OUT07 porque el adaptador `Repurchase` solo admite `repurchase` e `inactive`. Una casilla propia (`replenish`) quitaría la regla de despacho: requiere editar `Repurchase` (ficha de OUT07).
6. **Plantilla de Meta.** Los textos son propuesta; el aviso comercial fuera de ventana necesita texto aprobado.
7. **Propósito de agenda.** Usa `replenish` como OUT07 y MKT01; `ContactPolicy` exige para él `purchased = false` y `stock_available`. Con varios productos, «stock_available» debería significar «hay algo que ofrecer». Propuesta de OUT07: propósitos propios (`repurchase`).
8. **Correo vs chat.** Si el chat avisa primero y el correo del tema sale otra semana, hay dos avisos (decisión 8 de OUT07). Sigue sin resolver.

## Lo que no funcionó / decisiones mías

- **Primer diseño con horizonte de 14 días (como OUT07).** Contradice el criterio «comprado hoy agenda el recordatorio»: nada se habría agendado hasta dos semanas antes. Lo quité: se agenda al comprar y solo se limita por arriba (730 días).
- **Compartir la casilla con OUT07 fue un riesgo real.** Mi primera prueba de convivencia llamó a `PlanReorder::before_send` sobre un trabajo del reloj y lo canceló. De ahí la regla de despacho y la propiedad por clave de comando (`replenish:`), que mi clase usa para no tocar trabajos ajenos.
- **M6 sobrevivía** (cancelar trabajos ajenos desde `plan` cuando no hay nada vigente): no había escenario. Añadí `foreign_job_untouched` y ahora se detecta.
- **Aserciones mal escritas al principio** (idempotencia esperaba `exists` pero `ScheduleFollowup` devuelve el trabajo existente como `scheduled`; un aplazamiento hacia atrás revivía un plan ya cancelado, que es el comportamiento diseñado). Corregí las pruebas, no el código. Tras enviar, `plan` cancela el trabajo ya enviado (`nothing_due`); es inofensivo.
- No hice la copia aparte para comprobar CON01 con las entradas puestas.

## Riesgos y no probado

- **Historial acotado a 30 pedidos** (límite del adaptador): una compra muy antigua que aún sume lo que quedaba podría no verse. Para plazos de hasta 730 días con compras muy frecuentes, el término se subestimaría.
- **Variaciones:** la duración es por producto, no por variación; dos presentaciones de distinto tamaño comparten duración. Cantidad × días no distingue un frasco de 30 ml de uno de 100 ml.
- **Adaptador contra WooCommerce real** (HPOS, reembolsos parciales, variaciones, `ProductFacts::replenishment_days` sobre la base): solo con dobles.
- **Carrito:** el contrato `cart` no se probó contra SALE; armar el carrito y la reserva de existencias son del conector.
- **Metadatos sin bloqueo** (heredado de OUT07): dos procesos podrían pisarse una preferencia; el error siempre es un aviso de más o de menos, nunca saltarse una baja.
- No probado: transporte real, MySQL, `Module::periodic()`, Playwright (no aplica: sin interfaz).

## Reversión

Borrar los tres archivos nuevos. Sin migraciones, opciones, ganchos ni rutas; nada los referencia fuera de la prueba. Los metadatos `_bsc_chat_repurchase_*` son los de OUT07. Nada quedó suelto en la raíz del repo.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré la plantilla replenish y amplié la ficha. Pendiente: en la conexión, el reloj va antes que PlanReorder en el despacho por hilo, porque comparten la casilla repurchase; hay que decidir cómo aplaza PlanReorder::defer.
