# CON01 · Catálogo de textos completo y regenerado

Ejecutor: sonnet-CON01. Rama MVP2, sin Git que cambie estado y sin red.

## Diff por archivo

- `tools/build-bsc-chat-copy.cjs`: se quitan de `sources` `prompts/report-intent.md`, `messages/es_CO/reminder.md`, `care.md` y `workshop.md` (no existen; se añaden con su ficha, hay un comentario encima de `sources`). Se añaden `showroom.md` (`product`, `until`) y `order-status.md` (`order`, `tracking`, `url`). `checkout.md` pasa de `['url']` a `[]`: la plantilla no usa `{{url}}`.
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php` (`MARKERS`): mismas altas y bajas, más `media-image`, `media-voice` y `rating` (sin marcadores) que faltaban. `checkout` queda con `array()`.
- `plugins/bsc-chat/generated/copy.php`: regenerado con el script (48 entradas: 4 prompts y 44 mensajes). Nunca a mano.
- `plugins/bsc-chat/tests/integration/CON01.php`: prueba nueva.
- `plugins/bsc-chat/tests/integration/OPS03.php` (fuera de la lista): ver «Pruebas ajustadas».

## Comandos y resultados

- `node tools/build-bsc-chat-copy.cjs` y después `--check`: pasa. Dos ejecuciones seguidas dan el mismo MD5 (`02f3cb78…` con el estado previo a la corrección de `checkout`; se regeneró después y `--check` pasa).
- `bash tools/chat-test.sh CON01 F06 IA06 IA14 CX02 WEB04`: 6 de 6.
- `bash tools/chat-test.sh NEG02 NEG03 NEG05 NEG06 NEG07`: 5 de 5.
- `bash tools/chat-test.sh` (suite completa): 110 de 110. Antes del ajuste de OPS03 daba 109 de 110.
- PHPCS (`--php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist` sobre `MarkdownReplies.php`, `CON01.php` y `OPS03.php`): sin avisos (el estándar solo analiza el archivo de `src`). `--php -l` sobre `CON01.php`: sin errores de sintaxis.

## Plantillas y marcadores (`sources` = `MARKERS`)

| Fuente | Marcadores |
|---|---|
| `prompts/classify.md` | — |
| `prompts/recommend.md` | — |
| `prompts/extract-cart.md` | — |
| `prompts/reply.md` | — |
| `messages/es_CO/greeting.md` | `name` |
| `messages/es_CO/available.md` | `product`, `price` |
| `messages/es_CO/sold-out.md` | `product` |
| `messages/es_CO/clarify.md` | — |
| `messages/es_CO/scope.md` | — |
| `messages/es_CO/handoff.md` | — |
| `messages/es_CO/quote.md` | `product`, `price`, `quantity`, `total` |
| `messages/es_CO/checkout.md` | — |
| `messages/es_CO/paid.md` | `order` |
| `messages/es_CO/tracking.md` | `tracking`, `order` |
| `messages/es_CO/shipping.md` | — |
| `messages/es_CO/returns.md` | — |
| `messages/es_CO/price-concern.md` | — |
| `messages/es_CO/compare-sizes.md` | `best`, `price`, `unit`, `other`, `other_price`, `other_unit`, `volume` |
| `messages/es_CO/lower-spend.md` | `best`, `price`, `other`, `other_price` |
| `messages/es_CO/pause.md` | — |
| `messages/es_CO/decline-offer.md` | — |
| `messages/es_CO/explore.md` | — |
| `messages/es_CO/buy.md` | — |
| `messages/es_CO/delivery.md` | `order` |
| `messages/es_CO/media-image.md` | — |
| `messages/es_CO/media-voice.md` | — |
| `messages/es_CO/rating.md` | — |
| `messages/es_CO/showroom.md` | `product`, `until` |
| `messages/es_CO/order-status.md` | `order`, `tracking`, `url` |
| `messages/es_CO/routine-question.md` | `question` |
| `messages/es_CO/routine-proposal.md` | `options` |
| `messages/es_CO/compatibility.md` | `first`, `second`, `indication` |
| `messages/es_CO/compatibility-order.md` | `first`, `first_step`, `second`, `second_step` |
| `messages/es_CO/compatibility-tie.md` | `step` |
| `messages/es_CO/compatibility-separate.md` | — |
| `messages/es_CO/compatibility-pending.md` | — |
| `messages/es_CO/substitute.md` | `product`, `options` |
| `messages/es_CO/substitute-restock.md` | `product` |
| `messages/es_CO/bot-disclosure.md` | — |
| `messages/es_CO/wait-estimate.md` | `ahead`, `minutes`, `day`, `time` |
| `messages/es_CO/web-offline.md` | `code` |
| `messages/es_CO/nudge-free-shipping.md` | `amount` |
| `messages/es_CO/free-shipping-gap.md` | `gap` |
| `messages/es_CO/complete-routine.md` | `step`, `product` |
| `messages/es_CO/points.md` | `points`, `value`, `date`, `redeem_points`, `redeem_value`, `rest`, `missing` |
| `messages/es_CO/special-order.md` | `product`, `quantity`, `deposit`, `days`, `id` |
| `messages/es_CO/gift.md` | `occasion`, `options` |
| `messages/es_CO/confirm-selection.md` | `options` |

Registradas sin llamada literal en `src/` (se registran igual): `quote`, `returns`, `showroom`. `rating` y `media-*` se piden por clave calculada (`MediaKind::reply_key()`, propósito `rating`). `checkout` tampoco tiene `render('checkout')` en el código (los literales `'checkout'` de `src/` son de otro asunto); la prueba lo cuenta como sin referencia solo si no aparece ningún literal.

## Prueba `CON01`

Cinco casos, que corren directos e invertidos en el mismo proceso, sin base de datos:

1. Registro: las plantillas de `messages/es_CO/` y `prompts/` son exactamente las de `sources`; `MARKERS` coincide con las de mensajes; los marcadores usados por cada archivo son los declarados, sin repetidos; finales de línea LF.
2. Catálogo: `copy.php` trae todas las plantillas y ninguna más, con texto y SHA-256 iguales a los archivos.
3. Guardia: ver hallazgo.
4. `render()` con el catálogo real (`MarkdownReplies::bundled()`): compone cada clave con valores de ejemplo, el valor llega al texto, rechaza un marcador ajeno y la falta de uno (salvo `greeting`), y `reminder`, `care`, `workshop` quedan como clave desconocida.
5. Nota de plantillas sin referencia literal.

## Hallazgo: el GroundingGuard no aplica a todas las plantillas

El criterio «toda plantilla pasa el guardia» no se puede cumplir tal cual. Con valores de ejemplo (hechos como `[[name:..]]`/`[[price:..]]`), el guardia rechazó unas 60 de 150 secciones de mensajes. Son textos fijos que el código envía sin guardia: rechaza «BSC» en un saludo, «puntos», «envío gratis», «COP», plazos como «30 días», «pago» y «celular». El guardia es de borradores del modelo.

Por eso `CON01` lo aplica a las plantillas que declaran en su descripción que pasan por él: `confirm-selection`, `delivery`, `order-status`, `paid` y `tracking` (43 secciones, más un caso negativo con un precio escrito a mano que debe rechazar). Quedan exentas las notas internas (`team_note*`, `order_note*`, `suggestion`, `selection`) y `link_paying`, que es el texto de SALE04 que envía el servidor (misma excepción que ya tenía NEG03). La prueba falla si cambia el conjunto de plantillas con guardia. Si el coordinador quiere revisar las demás, hay que decidir qué cambiar del texto (copy de producto) o ampliar el guardia; no lo toqué.

## Pruebas ajustadas

- `OPS03.php`: comprobaba «sin catálogo compilado no hay sugerencia» con `1 === count(messages del hilo)`. Con el catálogo real el turno corre, deriva sin proveedor de IA y deja un evento interno (`author=system`). La aserción pasa a: un mensaje de la clienta y ninguno de `bot` ni `agent`. Se ajusta el comentario.
- `NEG02`, `NEG03`, `NEG05`, `NEG06`, `NEG07`: sin cambios. Eligen la réplica según `MARKERS` y, con los marcadores ya registrados, usan `MarkdownReplies` real (pasan 5 de 5). Siguen construyendo el catálogo desde los `.md`, no desde `copy.php`; pueden simplificarse en otra ficha. `POS01` aún prueba `MarkdownReplies(array())` para el caso de catálogo vacío, a propósito.

## Riesgo y reversión

- Riesgo: `reminder`, `care` y `workshop` dejan de ser claves válidas hasta que lleguen OUT04, POS03 y TAL03; esas fichas deben registrar fuente y `MARKERS`. `checkout` ya no admite `url` (nadie lo pasa). `report-intent.md` lo añade BI13.
- Con el catálogo lleno, `render()` ya no falla y los turnos reales avanzan hasta el proveedor de IA: es el efecto buscado.
- Pendiente del coordinador: añadir `node tools/build-bsc-chat-copy.cjs --check` a `npm run lint` (`package.json` es de APP01). Ampliar la ficha con `OPS03.php`.
- Reversión: restaurar los cuatro archivos de la lista y `OPS03.php` desde Git; `generated/copy.php` vuelve a `array()`. Regenerar con el script en cualquier estado.

## Integración del coordinador

- **Modo rápido aprobado por el usuario el 2026-12-19.** Mientras el trabajo sea solo local, cada ficha la verifica el coordinador: suite completa en un worktree y `--check`, sin revisor aparte. La revisión independiente se hará antes de producción.
- **Ficha ampliada** con `tests/integration/OPS03.php`, ajustado al catálogo real.
- **Pendiente antes de producción.** El `GroundingGuard` rechaza textos fijos legítimos, como «BSC», «puntos» o «COP», en unas 60 secciones. Hoy solo se aplica a las plantillas que declaran pasar por él. Hay que decidir si se reescriben esos textos o si se amplía el guardia.
- **Pendiente.** El chequeo de `copy` en `npm run lint` se añade cuando APP01 libere `package.json`.
