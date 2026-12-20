# MKT04 · Reseña y referida tras la entrega

Ejecutor: `sonnet-MKT04`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php` ni en el tema. No se editó ningún archivo existente (ni `tools/build-bsc-chat-copy.cjs`, ni `MarkdownReplies.php`, ni `CON01.php`).

## Qué hace

Construye sobre `RequestReview` (POS03), que sigue siendo dueña del estado de la solicitud, de las tres respuestas y del enlace único. No duplica la pregunta.

| Clase | Qué añade |
|---|---|
| `AskReview` | **Agenda** (`plan`): con la entrega confirmada y sin novedad, guarda un plan con la hora (confirmación + N días) y el **producto** al que quedará ligada la reseña (primera referencia vigente del pedido). **Envía** (`before_send` / `finished`): consulta a `ArbitrateSend` (MKT10), delega en `RequestReview::before_send` (todas sus revisiones y la reserva) y cambia el texto genérico por el de `review-ask.md` que nombra el producto. `review_url()` es el cierre que se entrega a `RequestReview` para que el enlace único sea el del producto del plan. `withdraw()` cancela el plan y el seguimiento si llega un reclamo. |
| `OfferReferral` | **Código de referida** (`attach` / `finished`): se añade a la respuesta que `RequestReview` ya da cuando la clienta elige «Dejar reseña» (estado `linked`) o cuando se agradece su opinión privada (estado `done`). No es un contacto nuevo: es la misma conversación. Un solo código por pedido (paso `referral`: nada → reservado → enviado). |

### Reglas (comprobadas por la prueba)

- **Una entrega confirmada agenda la solicitud**, ligada al producto (`plan.product_id = 11`) y para el día N. Agendar de nuevo devuelve `exists` y no crea otro plan.
- **Con reclamo abierto no se agenda**: reclamo del pedido, incidencia en la evidencia, devolución, baja, sin permiso, sin confirmar, reembolsado o recogida. Con reclamo, devolución o baja queda cancelado todo el seguimiento (`guide` y `review`). Un reclamo que llega **después** de agendar cancela el plan en el siguiente intento y no sale nada; `withdraw()` lo hace de inmediato.
- **Un contacto por pedido.** Pedida la reseña, ni el envío ni la agenda se repiten (`already_asked`).
- **Reseña ligada al producto.** El enlace único de POS03 sale de `review_url()`, que usa el producto del plan; la prueba comprueba `/producto/11/…` y que otro producto o ningún enlace no se promete (`no_link`).
- **Árbitro (MKT10)** antes de reservar: silencio (09:00–19:00 Bogotá → `deferred` con `retry_at`), tope semanal, prioridad frente a un carrito del mismo día. Nada de eso marca estado: se reintenta hasta `RequestReview::EXPIRES_DAYS` (90).
- **Sin incentivos condicionados a una reseña positiva.**
  - `OfferReferral::attach( order_id, reply )` **no recibe texto, puntaje ni contenido**; la prueba lo comprueba por reflexión y por el fuente (sin `rating`, `score`, `stars`, `sentiment`, sin leer `private_text`/`reply_text`).
  - La oferta es **idéntica** con una opinión negativa o elogiosa (se comparan los dos textos).
  - La frase del beneficio la pone el programa y se valida: se rechaza si menciona reseña, opinión, calificación, estrellas, positivo, premio, sorteo, rifa, «a cambio», «gana…», obligatorio, requisito, condición, enlaces, correos o más de 160 caracteres.
  - La plantilla de la oferta no menciona la reseña ni pide números, correos o nombres de terceros; la solicitud no menciona el código.
  - Quien dice «No, gracias» no recibe código ni otra solicitud.
- **Sin programa vigente, sin incentivo** (criterio de CRM03): si el cierre `program` devuelve nulo, un código mal formado o un beneficio inválido, la respuesta de la reseña sale tal cual.
- **Nunca con novedad abierta**: `OfferReferral` repite `OfferGuide::screen` antes y después de reservar; reclamo, incidencia o evidencia caída entre la respuesta y el código lo cancelan.
- **Conciliación** (patrón OUT04/OUT06): `failed`/`aborted` liberan, `ambiguous` deja `reserved` y nadie reenvía, un token forjado no cierra nada, cerrar dos veces no hace nada, si otro proceso ya reservó este no lo añade.
- **Sin dependencias nuevas de infraestructura**: ninguna de las dos clases usa `$wpdb`, `wc_*`, correo, red, archivos, ni abre casos.

## Archivos (todos nuevos)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Application/Outreach/AskReview.php` | 367 | Agenda, producto ligado, arbitraje y envío |
| `plugins/bsc-chat/src/Application/Outreach/OfferReferral.php` | 267 | Código de referida sin condiciones |
| `plugins/bsc-chat/messages/es_CO/review-ask.md` | 8 | 2 secciones (`ask`, `referral`), 4 marcadores |
| `plugins/bsc-chat/tests/integration/MKT04.php` | 1179 | 11 escenarios, en memoria, directa e invertida |

Sin diff sobre archivos existentes (`git status` los muestra como no rastreados). LF en los cuatro, 0 CR. Reversión: borrar los cuatro archivos y esta evidencia, y las tres entradas de abajo si ya se registraron.

## Comandos y resultados

```
bash tools/chat-test.sh MKT04 POS03 MKT10 MKT12      → Pasaron 4 de 4.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/run.php MKT04   → MKT04 ok (salida real; chat-test.sh oculta la salida si pasa)
bash tools/chat-test.sh --php -l <AskReview, OfferReferral, MKT04>   → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <AskReview, OfferReferral>   → 0 errores, 0 advertencias
bash tools/chat-test.sh CON01                          → FALLA (esperado, ver abajo)
```

PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). No ejecuté PHPStan ni la suite completa: otros ejecutores editan en paralelo.

**CON01 falla por la plantilla nueva, no por el código:** `Cada plantilla existente está en sources y viceversa: messages/es_CO/review-ask.md`. Falla hasta que el coordinador registre la plantilla (entradas siguientes). Antes de añadir el archivo pasaba.

## Entradas exactas para el coordinador (no las edité)

1. `tools/build-bsc-chat-copy.cjs`, objeto `sources` (junto a `care.md`):
   ```js
   'messages/es_CO/review-ask.md': ['order', 'product', 'code', 'benefit'],
   ```
2. `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, `MARKERS` (junto a `'care'`):
   ```php
   'review-ask'             => array( 'order', 'product', 'code', 'benefit' ),
   ```
3. `plugins/bsc-chat/tests/integration/CON01.php`, `c1_examples()`: **un solo marcador nuevo**, `benefit` (`order`, `product` y `code` ya existen):
   ```php
   'benefit'       => 'esa frase del programa',
   ```
   Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `M4Copy` y lo avisa por consola; sin registrar, `AskReview` devuelve `error/copy_failed` (y libera la reserva) y `OfferReferral` no añade nada.

## Fallos inyectados (copias en el scratchpad, el código real no se tocó)

Script: `…\scratchpad\mkt04\mutate.sh`. Base sin mutar: pasa. De 10 mutaciones, **9 detectadas** y 1 equivalente:

| # | Mutación | Resultado |
|---|---|---|
| M1 | un reclamo posterior no cancela el plan | FALLA «El plan queda cancelado» |
| M2 | quien rechaza también recibe el código | FALLA «Quien rechaza no recibe código» |
| M3 | se quita el filtro de beneficio condicionado a la reseña | FALLA «Beneficio condicionado o inválido» y «Un beneficio condicionado no se ofrece» |
| M4 | el enlace se liga a otro producto | FALLA «El enlace es el de evaluación del producto ligado» |
| M5 | el código ignora el árbitro | FALLA «Con el tope semanal agotado sale la reseña sin código» |
| M6 | agendar dos veces cuenta como plan nuevo | FALLA «Agendar otra vez no crea otro plan» |
| M7 | la solicitud sale antes de la hora (se quita el `not_due` propio) | **No detectada: equivalente.** `RequestReview::evaluate` repite el mismo control con los mismos días; la guarda de `AskReview` es redundante a propósito (falla segura si cambia la de POS03). |
| M8 | la solicitud ignora silencio y tope | FALLA «De madrugada espera» |
| M9 | el código no revisa reclamos ni hilo | FALLA «Ni la de otro hilo» (el reclamo se salvaba solo por un `TypeError` capturado; la guarda propia está y la prueba de hilo la ejerce) |
| M10 | un texto roto deja la reserva tomada | FALLA «Y no queda reserva» |

## Plan de conexión (no hecho; `Module.php` es ajeno)

1. **Bandera.** Colgar de la misma de POS02/POS03 (posventa), apagada por defecto. Apagada, no se instancia nada.
2. **Estado por pedido.** Reusar los cierres `read`/`move` de `OfferGuide`, con un paso nuevo `referral` (además de `guide` y `review`). El adaptador de POS03 (pendiente: `CareLedger`/`Store\Care`) debe aceptar ese nombre de paso.
3. **Plan.** Crear un almacén para `plan_read`, `plan_save` (inserción condicional por pedido, `true` solo si es nueva), `plan_cancel` (marca `cancelled`, no borra). Puede ser una fila por pedido en la misma tabla de cuidado.
4. **Montaje.** Orden y circularidad: `RequestReview` recibe como `review_url` un cierre que llama a `AskReview::review_url`, y `AskReview` recibe el `RequestReview`. Se resuelve con una referencia diferida (`fn(...) => $ask->review_url(...)` por referencia), como en la prueba.
5. **Disparo.** Al confirmarse la entrega (POS02) llamar `AskReview::plan( order_id )`. Un barrido periódico (el de POS03) llama `AskReview::before_send` para los planes vencidos, entrega `text`/`message` por el canal con la ventana de 24 h (ver decisión 6) y cierra con `AskReview::finished`. Resultados `skip` con `retry_at`/`deferred` se reintentan. Cuando entre un reclamo o devolución en el pedido, llamar `AskReview::withdraw( order_id, thread_id, motivo )`.
6. **Respuestas.** El manejador de botones/texto sigue llamando `RequestReview::reply` / `reply_text` / `private_text`. Con su resultado: `$reply = $referral->attach( $order_id, $reply );` y, al entregar, cerrar **los dos**: `RequestReview::finished( $reply, $outcome )` y `OfferReferral::finished( $reply, $outcome )`.
7. **Cierres de `OfferReferral`.** `program( order_id, order )` devuelve `['code'=>…, 'benefit'=>…]` del programa vigente o nulo (decisión 2). `contact( order_id )` la misma forma que en `AskReview`; **la historia de promociones no debe contar la solicitud de reseña del mismo pedido**.
8. **Enlace.** `product_url( product_id, order_id )` debe devolver un https de evaluación del producto sin datos personales; sin él no se agenda.
9. **Plantilla.** Registrar las tres entradas de arriba y regenerar `generated/copy.php`.

## Decisiones pendientes

1. **Origen del árbitro.** `FrequencyCap` no tiene un origen de posventa; uso `repurchase` (prioridad 70) para la solicitud y para el código. Propongo un origen propio (`review`) con prioridad baja, en ficha aparte. Tampoco está decidido si la solicitud de reseña cuenta para el tope semanal de promociones: hoy se arbitra como `marketing`, de modo que **sí cuenta si quien conecta la registra como envío promocional**; el código **no** debe ser bloqueado por esa misma marca (punto 7 del plan).
2. **Programa de referidas.** No existe en el repo un generador de códigos ni la definición del beneficio (CRM03 solo atribuye entradas con `Referral::record`). Hace falta que la tienda apruebe: cómo se obtiene el código de cada clienta, qué frase de beneficio se muestra y quién valida que no depende de la reseña. Hasta entonces `program` devuelve nulo y no se ofrece nada.
3. **Producto ligado.** Se liga la primera referencia vigente de las líneas. Alternativas: la de mayor valor, o la que la clienta elija. Un pedido de varias referencias recibe una sola solicitud (un contacto por pedido).
4. **Código tras opinión privada.** Se ofrece también al agradecerla (estado `done`). Si la tienda prefiere ofrecerlo solo con la reseña pública, basta quitar `DONE` de la lista en `OfferReferral::attach`.
5. **Pérdida del código por el árbitro.** Si el árbitro no deja salir el código en el momento de la respuesta, no se reintenta (la respuesta es única). Alternativa: ofrecerlo en otro mensaje, lo que sería un segundo contacto.
6. **Plantilla de Meta.** La solicitud sale días después de la entrega, normalmente fuera de la ventana de 24 h; necesita una plantilla aprobada (META06), igual que POS03.
7. **Días.** `days()` reusa el ajuste de POS03 (1 a 60). Falta decidir el valor por defecto.
8. **Página de reseña por producto** (heredada de POS03): debe existir para que `product_url` tenga a dónde apuntar.

## Lo que no funcionó

- Mi primer comando largo (escribir la prueba por *heredoc*) lo rechazó la herramienta por tamaño; escribí los archivos con `Write` y los uní.
- El escenario `template` falló la primera vez porque intenté cambiar por reflexión una propiedad `readonly` de `AskReview`; lo resolví reconstruyendo el mundo con un compositor sin plantillas (`M4World::build()`).
- El escenario `contract` falló porque busqué `reply_text`/`private_text` como texto en el fuente de `OfferReferral` y aparecían en su propio docblock; ahora busca las llamadas (`->reply_text(` …).
- Al guardar la cabecera de la prueba en el scratchpad sobrescribí sin querer un `head.php` que ya existía en la raíz del scratchpad de la sesión (un archivo de trabajo ajeno a esta ficha, sin relación con el repo). No afecta al repositorio; mis archivos temporales quedaron en `scratchpad\mkt04\`.
- M7 no se detecta porque es equivalente (ver arriba).
- No se probó contra MySQL ni WooCommerce: todo son dobles en memoria, no se creó nada en bsc.local.

## Riesgo y reversión

Riesgo bajo: archivos nuevos, sin conectar, apagados por defecto; no escriben en WordPress ni en WooCommerce. Los efectos son solo el estado por pedido y el plan que proveen los cierres. Reversión: borrar los cuatro archivos y esta evidencia.

Revisión recomendada, con un segundo responsable: la frase del beneficio (lista de palabras condicionales) y la decisión 1 sobre el tope semanal.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré la plantilla review-ask y amplié la ficha. Pendiente: un origen de posventa en FrequencyCap, quién define el programa de referidas (hoy no hay generador de códigos), la plantilla de Meta y la conexión.
