# OUT07 · Recompra parcial y reactivación

Ejecutor: `sonnet-OUT07`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. Solo dominio, aplicación y adaptador; **nada conectado** en `Module.php` ni en el tema. Ningún archivo existente se tocó (ni `tools/build-bsc-chat-copy.cjs`, ni `MarkdownReplies.php`, ni `CON01.php`, ni `generated/copy.php`).

## Qué hace

Tres operaciones sobre lo que la persona ya compró, siempre para la **dueña verificada del hilo** (un hilo ajeno, sin verificar o mal formado no recibe nada, ni un motivo):

| Operación | Clase | Qué hace |
|---|---|---|
| `repeat( user, thread, exclude, order_id )` | `PlanReorder` | «Repíteme el pedido, pero sin el tónico». Quita las líneas pedidas y **recalcula precio y disponibilidad contra el catálogo (Woo) en ese momento**; el envío se calcula al finalizar la compra. No guarda la exclusión. Si pide quitar algo que no está en el pedido, no adivina (`clarify`): repetir todo incluiría justo lo que pidió dejar fuera. Devuelve las líneas (producto, variación, clave, cantidad, precio de hoy) para que SALE arme el carrito, y el texto. |
| `defer( scope, user, thread, products, days )` | `PlanReorder` | «Todavía me queda». **Mueve la preferencia autorizada**: la nueva fecha es `max(hoy, fecha estimada o ya aplazada) + días` (7 a 90, 30 por defecto), nunca adelanta un aviso. Solo con autorización efectiva, sin baja ni incidencia: si no, no guarda nada ni promete un aviso. Borra la marca «ya avisado» de ese producto para que el aviso pueda salir una vez más, relee lo guardado y recalcula la agenda. |
| `plan` / `before_send` / `finished` | `PlanReorder` | Aviso de **reposición**: estima por producto cuándo podría necesitar reponer y agenda un borrador (`purpose = replenish`). El texto da una **fecha estimada** y nunca dice que el producto se acabó. |
| `plan` / `before_send` / `finished` | `PlanReactivation` | Aviso de **inactividad**: la persona lleva meses sin comprar. Sin productos, sin fechas, sin cupón. |

### Reposición e inactividad son cosas distintas

| | Reposición (`PlanReorder`) | Inactividad (`PlanReactivation`) |
|---|---|---|
| Disparo | La fecha estimada de **un producto** cae en los próximos 14 días (y no pasó hace más de 60) | Pasaron los meses del tema (`bsc_inactive_email_months`, 5) desde la **última compra**, y no más de 24 |
| Texto (`reorder.md` / `reactivation.md`) | Nombra productos y la fecha estimada, invita a responder «todavía me queda» | Solo saluda y ofrece ayuda; no menciona productos ni fechas ni «reponer» |
| Reserva de contacto | `repurchase:<persona>:<semana>` | `inactive:<persona>:<semana>` (la misma que usa el correo) |
| «Todavía me queda» | Mueve la fecha | Una persona con un aplazamiento vigente **no está inactiva** |
| Marca de «ya avisado» | Por producto y compra de origen | Por compra de origen |

Una compra de hace 80 días es reposición, no inactividad; una de hace 160 días ya es inactividad y ya no reposición (la estimación venció hace más de 60 días y deja de ser fiable). Probado en `reorder_vs_inactivity`.

### Reglas del aviso

- **Estimación por producto** (`PlanReorder::cycle`): promedio de los últimos tres intervalos reales entre compras de ese producto; un intervalo de menos de 7 días no cuenta (fue ampliar el pedido); sin al menos dos compras separadas, los días de recompra del tema (los de Growth y del correo, 90 por defecto); siempre entre 15 y 365 días.
- **Cancelan el borrador** (como pide la ficha): compra nueva por cualquier canal, baja, incidencia abierta. Sin autorización efectiva no se crea borrador y, si había uno, se cancela. Un fallo de lectura es `error` y **no** cancela: nunca se confunde con una baja ni con una compra.
- **Compra nueva.** La huella del plan incluye la última compra, así que cualquier pedido posterior cambia el trabajo: el viejo se cancela y `plan` crea otro con lo que siga vencido. La compra que llega después de leer la ve la reserva (`ContactFacts::purchased`).
- **Incidencia.** Cancela (la ficha lo pide; OUT04 la dejó bloqueando sin cancelar). Un borrador cancelado **no revive solo** dentro del mismo ciclo (`cancelled_earlier`): solo un plan distinto (compra, aplazamiento) crea otro.
- **Correo.** Si el correo de recompra o de inactividad ya salió por ese pedido (marcas del tema), el chat no repite.
- **Antes de salir** (`before_send`): módulo encendido → dueña → trabajo abierto → evidencia → relee historial, aplazamientos, correo ya enviado → catálogo (lo agotado no se ofrece; si nada queda, cancela) → `ScheduleFollowup::due` (política de la agenda) → `ReserveContact::reserve` (repite compra, baja, incidencia, permiso y el tope de 7 días móviles entre canales y motivos) → **relee una vez más con la reserva en la mano**: un aplazamiento o una compra que llegó en medio gana la carrera (se devuelve la reserva con `aborted`) → compone el texto. Devuelve `status: send` con `text`, `ref`, `channel`, `user`, `lines`.
- `finished( send, 'sent'|'failed'|'aborted'|'ambiguous' )` cierra la reserva. `sent` y `ambiguous` marcan cada producto como ya avisado para esa compra (si pudo salir, no se repite); `failed` y `aborted` liberan sin marcar; un proceso ajeno no cierra la reserva (`not_held`).
- Solo WhatsApp: Instagram no tiene recetas comerciales (`channel_blocked`).

### Contrato del libro (`$ledger`, arreglo de funciones, como OUT06)

`owner`, `subject`, `history`, `prefs`, `defer`, `mark_notified`, `email_sent`, `default_days`, `job_ref`, `save_job_ref` (reposición) y además `inactive_months`, `reactivated_for`, `mark_reactivated` (inactividad). El detalle está en el docblock de cada clase. Cada clase valida lo que recibe del libro y trata cualquier respuesta fuera de contrato como `error`.

## Archivos

| Archivo | Líneas | Cambio |
|---|---|---|
| `plugins/bsc-chat/src/Application/Outreach/PlanReorder.php` | 1188 | Nuevo (propio). |
| `plugins/bsc-chat/src/Application/Outreach/PlanReactivation.php` | 448 | Nuevo (propio). |
| `plugins/bsc-chat/src/Infrastructure/Store/Repurchase.php` | 325 | Nuevo (propio). Adaptador del libro sobre `wc_get_orders`, las funciones del tema y tres metadatos de usuario propios. |
| `plugins/bsc-chat/tests/integration/OUT07.php` | 1260 | Nuevo (propio). 22 escenarios. |
| `plugins/bsc-chat/messages/es_CO/reorder.md` | 22 | Nuevo (plantilla, seis secciones). **Agregar a la evidencia, ver más abajo.** |
| `plugins/bsc-chat/messages/es_CO/reactivation.md` | 6 | Nuevo (plantilla, una sección). |

LF en los seis. **No se creó ningún puerto nuevo** (se usó el libro de funciones, como OUT06), así que no hay archivos fuera de la lista de la ficha salvo las dos plantillas que pidió la tarea.

`Repurchase` solo escribe tres metadatos de usuario propios del chat (`_bsc_chat_repurchase_prefs`, `_bsc_chat_reactivated_for`, `_bsc_chat_repurchase_jobs`), y cada escritura se relee. Nunca toca pedidos, cupones, las marcas del correo ni la cola de seguimientos del tema (la prueba lo comprueba sobre el código fuente).

## Entradas que hay que añadir (no las edité)

**`tools/build-bsc-chat-copy.cjs`**, dentro de `sources` (junto a `reminder.md`):

```js
  'messages/es_CO/reorder.md': ['items', 'total', 'skipped', 'date', 'product'],
  'messages/es_CO/reactivation.md': [],
```

**`src/Infrastructure/AI/MarkdownReplies.php`**, en `MARKERS`:

```php
		'reorder'                => array( 'items', 'total', 'skipped', 'date', 'product' ),
		'reactivation'           => array(),
```

**`tests/integration/CON01.php`**, en `c1_examples()`, dos marcadores nuevos (`total`, `product` y `date` ya existen):

```php
		'items'         => "• ese producto × 1 — ese valor\n• otro producto",
		'skipped'       => 'ese producto',
```

Después regenerar `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs`.

**Comprobado en una copia aparte** (scratchpad, no en el repo): con exactamente esas tres ediciones y el catálogo regenerado, `CON01` pasa («registro: 53 plantillas», «catálogo: coincide», «guardia: 43 secciones», «render: 49 claves», «CON01 OK»). Mientras no se registren, **`CON01` falla en el árbol** por las plantillas sin registrar (`reorder.md`, `reactivation.md` y también `care.md`, de otra ficha): es lo esperado hasta que el coordinador las integre. `render( 'reorder' )` lanza `unknown_template` y los métodos devuelven `error`: cierran ante duda, nada sale. La plantilla `reorder` exige los cinco marcadores a la vez (el compositor real rechaza un marcador sin valor): el código pasa los que no usa la sección como cadena vacía.

## Pruebas

`OUT07.php`: `PlanReorder`, `PlanReactivation`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact` y `Repurchase` reales. Dobles en memoria de: agenda, reservas (con el tope de 7 días por fecha), evidencia de la persona (la compra posterior se deduce de los **pedidos sintéticos**, no de una bandera), catálogo, reloj, y de WordPress/WooCommerce (`get_user_meta`, `update_user_meta`, `wc_get_orders`, `wc_get_order`; los pedidos son de solo lectura: si el código llamara a `save` o `update_meta_data` fallaría). La plantilla es la real con el mismo control de marcadores que `MarkdownReplies`. Cada escenario crea su propio mundo; la lista corre directa e invertida. Sin base de datos, sin red, sin residuos (el mundo se reinicia al final y no se escribe nada fuera de memoria).

| Escenario | Qué demuestra |
|---|---|
| `repeat_without_line` | Sin el tónico: líneas 102 y 103, texto sin la línea quitada, total recalculado; un precio nuevo del catálogo cambia el total; repetir no escribe nada (ni preferencias, ni agenda, ni reservas). |
| `repeat_edges` | Exclusión desconocida pide aclarar, sin texto; quitar todo; pedido elegido, inexistente y de otra cuenta; parcial con faltante, nada disponible; catálogo caído es `error`, no «no disponible»; entradas inválidas; nombre de producto con marcado o `{{total}}` sale limpio. |
| `defer_moves_preference` | Mueve la fecha desde la estimada, nunca hacia atrás y acumulando; borra la marca de avisado; texto exacto; la agenda se recalcula (el borrador viejo queda cancelado, hay uno nuevo); varios productos; con todo aplazado no queda borrador. |
| `defer_rules` | Producto que no compró, días fuera de rango, entradas mal tipadas (sin escrituras); sin autorización o con baja no se guarda ni se promete; evidencia caída es `error`; guardado que no se confirma es `save_failed`. |
| `deferral_reopens_notice` | Tras avisar, «todavía me queda» limpia la marca; pasado el aplazamiento sale solo ese producto, una vez más. |
| `notice_normal` | Borrador, plan idempotente, sale con productos, fecha estimada y «todavía me queda»; **sin** «se acabó», descuentos, cupones, gratis ni porcentajes; reserva por motivo y persona; cierre `sent` marca los tres productos; no se repite ni por salida ni por plan. |
| `before_due_and_not_scheduled` | Sin borrador no sale; antes de la hora no reserva; lo lejano (20 días) y lo vencido hace más de 60 días no se agenda. |
| `purchase_cancels` | Compra de una línea del aviso, de otro producto, y compra que llega **entre la lectura y la reserva**: cancelan sin enviar y devuelven la reserva; el plan recalculado crea un trabajo nuevo, y el aviso sale sin la línea ya comprada; compra vista por la agenda. |
| `withdrawal_issue_authorization` | Baja y reclamo cancelan (causas `permission_missing`, `attention_pending`) sin reservar; el cancelado no revive solo; el plan cancela sin esperar la hora; sin autorización no hay borrador; permiso retirado con borrador creado; evidencia incompleta o que lanza es `error` y conserva el borrador. |
| `email_and_channels` | Correo ya enviado por ese pedido (antes y después de agendar); el correo ya salió esta semana (`contact_reserved`, cancela); reserva ajena abierta (cede, conserva); tope de 7 días; conciliación pendiente; Instagram; fuera de horario no reserva. |
| `availability_at_send` | Lo agotado no se ofrece ni se marca; todo agotado cancela sin reservar; catálogo caído es `error` y conserva el borrador. |
| `races_and_outcomes` | Aplazamiento con la reserva ya tomada: se libera y no sale; `failed`/`aborted`/`ambiguous`; cierre repetido y ajeno; dos procesos, un ganador; plantilla rota libera la reserva; marca que falla tras enviar no deshace el cierre. |
| `reactivation_normal` | Borrador, idempotente, sale sin productos, fechas ni dígitos, sin «reponer», cupón ni agotamiento; reserva `inactive:`; una vez por compra. |
| `reactivation_window` | Compra reciente, lista fría (900 días), sin historial, aplazamiento vigente; tope de fin de mes (31→30) y cambio de año. |
| `reactivation_cancellations` | Compra nueva, compra en la carrera, aplazamiento con la reserva tomada, baja, reclamo, autorización, correo de inactividad ya enviado, correo que reservó esta semana, tienda caída. |
| `reorder_vs_inactivity` | 80 días: reposición y no inactividad; 160 días: al revés; la reposición de la semana frena la reactivación (tope de 7 días). |
| `identity_and_off` | Hilo de otra cuenta, sin cuenta, inexistente o mal formado: ningún método lee pedidos ni escribe; cada cuenta ve solo lo suyo; apagado y con interruptor roto: inerte (cero lecturas de pedidos, cero escrituras). |
| `read_failures` | Tienda caída es `error` en todos los métodos, sin efectos; libro fuera de contrato (historial, preferencias, persona) es `error`; libro incompleto se rechaza al construir. |
| `cycle_estimate` | Sin historial, uno, dos y tres intervalos; los de menos de 7 días no cuentan; topes 15 y 365; con historial real el sérum vence con su ciclo de 40 días. |
| `adapter` | Dueña verificada, valores por defecto del tema, escrituras releídas, solo tres metadatos propios, entradas inválidas, guardado que falla, historial (solo pagados, variaciones, clave de presentación, nombre sin marcado), marcas del correo, pedido ilegible lanza, sin escrituras ajenas en el código fuente. |
| `template` | Solo marcadores declarados, seis secciones, texto plano; ninguna sección afirma agotamiento ni promete; marcadores exactos por sección; reactivación sin marcadores ni «reponer». |
| `isolation` | Un trabajo por hilo y por cuenta; el aplazamiento no toca a otra cuenta; repetir el plan no crea trabajos. |

### Fallos inyectados (restaurados después; los 14 hicieron fallar la suite)

Ejecutados con un script en el scratchpad que reemplaza el texto, corre `OUT07.php` y restaura el archivo (también ante error).

| Fallo | Detectado por |
|---|---|
| M1 `defer` del adaptador no borra la marca de avisado | `deferral_reopens_notice` («aplaza tras el aviso») |
| M2 sin segunda lectura con la reserva en la mano (reposición) | `races_and_outcomes` («aplazamiento en la carrera») |
| M3 el reclamo abierto ya no cancela (la lógica invertida cancela siempre) | rompe el camino normal («agendado») y los escenarios de reclamo |
| M4 el aviso no se marca como ya dado | `deferral_reopens_notice` («solo el aplazado») |
| M5 repetir no quita las líneas excluidas | `repeat_without_line` («sin el tónico») |
| M6 la plantilla afirma «ya se te acabó» | `notice_normal` («sin afirmaciones de agotamiento ni promesas») |
| M7 la inactividad ignora el aplazamiento vigente | `reactivation_window` («aplazamiento vigente») |
| M8 aplazar sin comprobar la autorización | `defer_rules` («sin autorización no hay promesa») |
| M9 un intervalo de dos días cuenta como ciclo | `cycle_estimate` |
| M10 el hilo de otra cuenta se acepta | `identity_and_off` |
| M11 la baja no cancela el borrador (lógica invertida) | rompe el camino normal y `withdrawal_issue_authorization` |
| M12 no se relee el correo ya enviado | `email_and_channels` |
| M13 la reactivación no relee con la reserva en la mano | escenario añadido tras ver que **sobrevivía** (ver «Lo que no funcionó») |
| M14 una compra posterior no cancela la reactivación | `reactivation_normal`/cancelaciones (redundante con el cambio de huella, que también cancela) |

## Comandos

```
bash tools/chat-test.sh OUT07 OUT03 OUT04 OUT06 SALE06 CAT02 OUT02 OUT01
                                                     → Pasaron 8 de 8.   (OUT07 corre directa e invertida dentro de la suite)
bash tools/chat-test.sh --php -l <los 4 archivos PHP>                    → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <los 4 archivos>
                                                     → primero 29 avisos (corregidos con phpcbf y a mano); después, sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <3 archivos de src>
                                                     → [OK] No errors
bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php   → código 0
```

PHPCS no aceptó `list<int>` en `@param` (pide `array<int,int>`); y avisó de `count()` dentro de un `for`. Ambos corregidos. La suite completa no se ejecutó (otros ejecutores editan en paralelo). `CON01` falla en el árbol por las plantillas sin registrar (ver arriba); pasa en la copia con las entradas puestas.

## Plan de conexión (lo hace el coordinador)

1. **Construir** `new Repurchase( $owner_of )` con la misma función de cuenta verificada de `BirthdayBenefit` (`identity_of()->customer_id` solo si `verified_at` no es nulo). `->ledger()` sirve a las dos clases.
2. **Instanciar** `PlanReorder( ledger, BscCatalog, Clock, FollowupStore, ScheduleFollowup, ReserveContact, ContactFacts, MarkdownReplies, enabled )` y `PlanReactivation( ledger, Clock, FollowupStore, ScheduleFollowup, ReserveContact, ContactFacts, MarkdownReplies, enabled )`. `enabled` es el interruptor del módulo (apagado por defecto). **Hoy no existe un adaptador real de `FollowupStore`** (ninguna clase de `src/` lo implementa), ni el de `ContactFacts`: sin ellos la conexión no puede cerrarse. Los de OUT03/OUT04 tienen la misma dependencia.
3. **Intención «repíteme el pedido, pero sin…»**: tool/handler que llame `repeat( user, thread, product_ids )` con los productos que el modelo resolvió **contra el pedido** (si no coinciden devuelve `clarify`). Con `status` `ready`/`partial`, SALE arma el carrito con `lines` (los importes definitivos los calcula WooCommerce) y envía `text`.
4. **Intención «todavía me queda»**: `defer( scope, user, thread, product_ids, days )`; `days` solo si la persona lo dijo, si no el valor por defecto.
5. **Reagendar** (`plan` de `PlanReorder` y de `PlanReactivation`) para cada hilo verificado de la cuenta, solo con el módulo encendido, en: pago aprobado (`OnPaid`), cambio de estado de un pedido, baja o nuevo consentimiento, apertura y cierre de una incidencia, y un barrido diario en `periodic()` sobre cuentas con compras pagadas recientes o inactivas. Es idempotente.
6. **Salida**: en `periodic()`, para cada hilo con trabajo vencido, llamar `PlanReorder::before_send` y `PlanReactivation::before_send`. El que no tenga trabajo contesta `none/not_scheduled`. Con `status` `send`, enviar `text` por el transporte y llamar `finished( $resultado, 'sent'|'failed'|'ambiguous' )`; un resultado desconocido es `ambiguous`.
7. `ReserveContact::reconcile_stale( 900 )` en el watchdog (requisito de OUT03).
8. **Registrar las plantillas** (sección anterior) y regenerar `generated/copy.php`.
9. Hay que decidir y, en su caso, añadir en `ScheduleFollowup` y `ContactPolicy` los propósitos `repurchase` e `inactive` (decisión 1 abajo).

## Decisiones de negocio pendientes

1. **Propósito en la agenda.** `ScheduleFollowup` solo acepta `cart`, `replenish`, `payment`, `shipping`, `review`, y `ContactPolicy` exige para `replenish` la evidencia `purchased` y `stock_available`. Usé `replenish` para las dos clases (los ids de trabajo y las reservas sí distinguen reposición de inactividad). Consecuencia: el panel mostrará «reposición» también para la reactivación, y `stock_available` tendrá que significar «hay algo que ofrecer» para la inactividad. Propuesta: añadir `repurchase` e `inactive` a ambos.
2. **Estimación.** Promedio de los últimos tres intervalos, intervalo mínimo 7 días, topes 15–365, 90 por defecto (los del tema). La **cantidad comprada no alarga el ciclo** (tres unidades duran lo mismo que una). ¿Debería?
3. **Ventana de aviso.** Horizonte 14 días (como el panel de Growth), agrupar fechas a menos de 7 días entre sí, hasta 5 productos, dejar de avisar a los 60 días de la fecha estimada, salida a las 9:00 de Bogotá.
4. **Aplazamiento.** 30 días por defecto (7 a 90), acumulativo, sin tope de veces. ¿Después de tres «todavía me queda» seguidos se deja de avisar de ese producto?
5. **Incidencia.** Cancela (como pide la ficha) y no revive sola; OUT04 la dejó bloqueando. ¿Debe reabrirse al cerrarse la incidencia? Hoy solo se reagenda si cambia el plan (compra o aplazamiento).
6. **Compra de otro producto.** Cualquier compra cancela el borrador y se recalcula; si otros productos siguen vencidos, vuelve a agendarse enseguida. ¿Se prefiere esperar un tiempo tras comprar?
7. **Inactividad.** 5 meses (ajuste del tema) hasta 24; el chat **no emite cupón** (el correo de inactividad sí crea uno). ¿Quién va primero, el correo o el chat?
8. **Orden con el correo.** Si el correo ya salió por ese pedido, el chat no repite. Pero si el chat avisa primero y el correo sale **en otra semana**, la persona recibe dos avisos: la reserva es por semana y el correo de recompra recomienda otros productos a los 90 días. Hace falta que el tema consulte si el chat ya avisó por ese origen (el filtro `bsc_cart_reminder_allowed` ya recibe el sujeto).
9. **Plantilla de WhatsApp.** El aviso y la reactivación son comerciales y salen de la ventana de 24 horas: necesitan texto aprobado por Meta. Los textos son propuesta.
10. **Solo cuentas verificadas.** Una invitada sin cuenta no tiene historial para el chat: ninguna de las tres operaciones le aplica.

## Lo que no funcionó / decisiones mías

- **Origen de la compra posterior.** Primero usé como origen la compra más reciente de lo que cubre el aviso: con eso el plan recalculado se cancelaba a sí mismo en bucle (cualquier pedido posterior lo marcaba como compra). Lo corregí: el origen es la última compra de la persona y la huella del plan la incluye, así que una compra nueva cambia el trabajo (se cancela el viejo, se crea otro) y la que llega después de leer la ve la reserva.
- **Fallos que sobrevivieron.** M2 sobrevivió la primera vez porque la mutación estaba mal escrita (precedencia de `&&`/`||`); la reescribí y se detecta. **M13 sobrevivía de verdad**: la relectura con la reserva en la mano de la reactivación no estaba probada; añadí el escenario del aplazamiento en la carrera y ahora se detecta.
- **Línea de lectura de la carrera.** Mis primeros ganchos de «llega una compra a mitad de camino» disparaban antes de la reserva (no contaba la lectura del propio `plan`). Los ganchos ahora cuentan lecturas relativas al momento de llamar.
- **Reservas de prueba sin fecha.** Mi doble de reservas trataba toda reserva enviada como reciente, aunque fuera de hace un mes; ahora guarda la fecha y respeta los 7 días.
- **Un error mío en el entorno.** Lancé `python -` por descuido (no se debía, ni `python3`): se quedó leyendo la entrada estándar, no ejecutó nada, y lo detuve. Un script de edición con ruta relativa creó además un `OUT07.php` vacío en la raíz del repo; **lo borré** (comprobado con `git status`). El resto de scripts temporales vivieron en el scratchpad o en `$TEMP` y se borraron.
- `PHPCS` forzó cambiar `list<int>` por `array<int,int>` y reescribir un `for` con `count()`.
- **Nombre con salto de línea.** Mi prueba de «nombre hostil» usaba un salto de línea; `ProductOffer` lo rechaza (la línea es de una sola línea), así que el producto salía como «no disponible». Es el comportamiento correcto del catálogo; ajusté la prueba (el nombre con `<b>` y `{{total}}` sí llega limpio).

## Riesgos y no probado

- **Sin plantillas registradas nada sale** (`unknown_template` → `error`) y `CON01` falla hasta integrarlas.
- **Adaptador contra WordPress/WooCommerce reales:** probado solo con dobles. No se probó HPOS, pedidos con reembolsos parciales (un reembolso parcial sigue contando como compra pagada), variaciones reales ni la clave `_bsc_product_variant_key` de pedidos reales. Solo un reembolso total saca el pedido del historial.
- **Lectura por request.** `history` lee hasta 30 pedidos por llamada y `plan` se llama en cada evento: conviene medirlo antes de enchufar el barrido diario sobre toda la base.
- **Una marca que falla tras enviar** (`mark_notified`, `mark_reactivated`) no deshace el envío; la reserva ya quedó consumida, pero la semana siguiente el mismo producto podría avisarse otra vez. Está probado que la reserva queda enviada; el escenario de la repetición no.
- **Los metadatos de usuario** (`_bsc_chat_repurchase_prefs`, `_jobs`) se leen, modifican y escriben sin bloqueo: dos procesos que aplacen productos distintos a la vez podrían pisarse un valor. El riesgo es bajo (una conversación por cuenta) y el error siempre resulta en un aviso de más o de menos, nunca en saltarse una baja.
- **Cancelación propia.** Se cancela escribiendo el trabajo por `FollowupStore` (como OUT04); un fallo al cancelar se ignora y `before_send` vuelve a evaluar. La causa de cancelación `attention_pending` es una razón de la política; no hay adaptador real que confirme que el almacén la admite.
- **Sin hilos múltiples por cuenta.** `job_ref` guarda un trabajo por casilla y cuenta, no por hilo: si una cuenta tiene dos hilos verificados, el último `plan` gana. Con un hilo por persona (la regla actual de SALE06) no pasa.
- No probado: transporte real, MySQL, `Module::periodic()`, la integración con SALE para armar el carrito de `repeat`.

## Reversión

Borrar los seis archivos nuevos. Sin migraciones, opciones, ganchos ni rutas; nada los referencia fuera de la prueba. Los tres metadatos de usuario solo existen si alguien los escribe (nada se conectó). No quedó ningún archivo suelto en la raíz del repo.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré las plantillas reorder y reactivation y amplié la ficha. Pendiente: los adaptadores reales de FollowupStore y ContactFacts (no existen) y la conexión; evitar el aviso doble entre el chat y el correo de recompra del tema; las 10 decisiones de negocio de la evidencia.
