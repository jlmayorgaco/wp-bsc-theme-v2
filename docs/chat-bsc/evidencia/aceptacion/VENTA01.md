# VENTA01 · Confirmación inequívoca ligada a una propuesta

Ejecutor: `sonnet-venta01`. Base de la ficha: `1139530` (rama `MVP2`; durante el trabajo `HEAD` avanzó a `b600e53` por otros ejecutores). Datos inventados, sin red, sin credenciales, sin tocar la tienda ni la base de bsc.local.

## Resultado inicial (antes del cambio)

| Hallazgo de la auditoría | Verificado | Observado |
|---|---|---|
| `simulated_quote` escribe la cotización antes de `live()`, fuera de la transacción de `AssistCheckout` y antes de `accepts_bot_reply` | Sí (`Module.php` ~4218, `ProcessTurn::sell`) | Un turno atrasado o con una asesora al mando dejaba una cotización huérfana |
| «¿Sí?», «Dale?», «Sí 👎», «Sí ❌» se toman como aceptación | Sí, con la versión de `HEAD` de `ConfirmSelection::affirms` | `affirms()` devolvía `true` para las cuatro (se quitaban `?` y emojis antes de comparar) |
| «No quiero comprar el aceite» se toma como compra | Sí, en la demo: `SimulatedAssistant::topic` da `buy` | La propuesta de compra se abría sin mirar la negación |
| Tras «No, quiero quitar el tónico» el «sí» revive la propuesta | Sí | La propuesta solo se invalidaba por mensajes salientes, no por el rechazo de la clienta |
| Un «sí» repetido se descarta en silencio | Sí (`ProcessTurn::sell` → `default: 'discarded'`) | Sin respuesta |
| La plantilla `buy` dice «Te paso con una asesora» sin traspaso real | **No se reproduce** | `Intent::Buy` no está en `AutonomyPolicy::ALLOWED`, así que el nivel nunca es automático (ni con un nivel fijo): el texto no sale y el hilo pasa a una asesora con la sugerencia interna (`ProcessTurn.php`, rama de sugerencia). No se cambió; la prueba `buy_handoff` fija este comportamiento |

`bash tools/chat-test.sh SALE08` antes del cambio: pasa (1 de 1).

## Qué cambia

- **`ConfirmSelection`**
  - `affirms()` exige un mensaje limpio: solo letras, números, puntuación suave y emojis de visto bueno (👍 ✅ 🙌 😊 …). Con `?`, `¿` o cualquier otro símbolo deja de ser aceptación.
  - `doubtful()` (nuevo): tiene forma de «sí» pero con pregunta o símbolo ambiguo. No aprueba. Con la propuesta vigente de la misma cotización y versión se vuelve a pedir la confirmación («¿Lo confirmo así?») renovando la marca de propuesta (id + versión + generación + hora); sin propuesta vigente se aclara (`no_context`); sin cotización no es asunto de la venta; ya aprobada no escribe nada.
  - `rejects()` (nuevo): negación, corrección o aplazamiento («no…», «sin…», «quitar», «cambiar», «mejor», «espera», «aún no»…). Un mensaje de la clienta así, posterior a la propuesta, la deja sin efecto (`state()`); un «sí» aislado después se aclara.
  - Compra nueva (`proposal = ['quote' => [...]]`): `seed()` valida la forma, rechaza negaciones, exige que no haya cotización viva y que la oferta exista, tenga existencias y coincida. No escribe nada.
  - `state()` devuelve además `settled` (una asesora o un segundo mensaje saliente ya hablaron tras la aprobación) para responder «ya quedó aprobada» una sola vez.
- **`AssistCheckout`**: la compra nueva se cotiza (`QuoteCart`, versión 0) dentro de su transacción y después de `accepts_bot_reply(generación, versión)`. El «sí» repetido a una selección ya aprobada responde con la sección `duplicate` una vez; si la plantilla compilada aún no la tiene o ya habló una asesora, no escribe nada (como antes).
- **`ProcessTurn::sell`**: una propuesta `quote` no exige cotización viva; el resultado `duplicate` se traduce a `pending`/`suggested` si hubo texto, o `discarded` si no.
- **`Module::simulated_quote`** (compartido, edición mínima): ya no cotiza; devuelve `['quote' => [línea]]`.
- **`messages/es_CO/confirm-selection.md`**: sección nueva `@@ duplicate` («Tu selección ya quedó aprobada…»).
- **`tests/integration/SALE08.php`** (compartido, ver abajo): 2 asertos ajustados.

## Resultados por criterio

| Criterio | Esperado | Observado |
|---|---|---|
| Orden causal; respuesta retrasada no publica la cotización anterior; misma hora y dos trabajadores | Turno atrasado o con asesora: sin cotización, marca ni mensaje. Dos trabajadores con la misma revisión: uno escribe | `late`: descartado, 0 cotizaciones, sin carrito (retraso por mensaje nuevo y por toma de la asesora). Dos trabajadores: `proposed` + `discarded`, 1 cotización, 1 marca, 1 mensaje. `process`: el mismo caso pasando por `ProcessTurn` |
| «¿Sí?», «Dale?», «Sí 👎», «Sí ❌» piden aclarar, sin aprobación, enlace ni evento de venta | Sin aprobación, hilo con el asistente, sin aviso, sin cotización nueva | `doubtful` (9 frases): `proposed/ambiguous_yes`, 0 aprobaciones, 0 «venta detenida», 0 avisos, 0 cotizaciones, un mensaje «¿Lo confirmo así?». Un «sí» limpio después aprueba una vez |
| Tras «No, quiero quitar el tónico» el sí aislado no revive; repetir el sí válido causa un efecto | `clarify/no_context`; una aprobación | `rejected`: aclara; la corrección propone v2; su «sí» aprueba (1 aprobación, 1 cotización); el sí repetido responde «ya quedó aprobada» una vez y la tercera no escribe nada |
| Repetir desde estado limpio y tras una interrupción | Firmas iguales, sin efectos duplicados | La lista corre directa, invertida y directa otra vez con firmas idénticas. `interrupted`: el guardia rechaza el texto, nada queda (ni la cotización de la compra nueva); el reintento propone una sola vez |

Extras cubiertos: `negation` (7 negaciones no abren compra; 3 compras sí; 8 formas inválidas o sin existencias y una cotización viva no cotizan), `corpus` (aceptaciones, dudas, negaciones y no-negaciones), `version` (otra versión, otra cotización o propuesta vencida no se aprueban), `old_template` (plantilla compilada sin `duplicate`: silencioso, sin fallo), `suggest` (con autonomía de sugerencia no sale nada ni se escribe marca de propuesta), `buy_handoff`.

## Comandos y resultados

- `bash tools/chat-test.sh VENTA01` → pasa (12 escenarios, directo, invertido y repetido).
- `bash tools/chat-test.sh SALE08` → pasa tras ajustar dos asertos (ver riesgos).
- `php -l` de `ConfirmSelection.php`, `AssistCheckout.php`, `ProcessTurn.php`, `Module.php`, `VENTA01.php`, `SALE08.php` → sin errores.
- Suite completa `bash tools/chat-test.sh`: 156 de 164. Fallan APP01–APP05 (artefacto compilado de la app desfasado por otros ejecutores), CON01 (catálogo de plantillas: falta regenerar tras la sección `@@ duplicate`, a cargo del coordinador), OPS05 y OPS07 (sin relación con estos archivos; tocan operaciones y esquema que otros ejecutores editan). SALE08, QA07 y el resto de la venta pasan.
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta; `git diff --check` sobre los archivos tocados → sin avisos.

## Para VENTA02

Resultados observables de `AssistCheckout::handle`: `proposed` (con `reason` `new_selection`, `selection`, `unchanged`, `price_changed`, `ambiguous_yes`), `clarify`, `approved`, `duplicate` (con `delivery` `sent`/`suggested` la primera vez, `none` después), `handoff`, `discarded` (`stale_turn`), `conflict`, `failed`. La aprobación sigue sin preparar ni compartir enlaces.

## Límites sin verificar

- No se corrió la prueba de dos procesos sobre MySQL desechable para la compra nueva; la carrera se probó en memoria con la misma revisión (el control es el `assert_version` del hilo, el mismo que cubre SALE08 con dos procesos para el «sí» y la propuesta).
- La sección `duplicate` está en el `.md` pero el compilado (`MarkdownReplies`) hay que regenerarlo; hasta entonces el sí repetido es silencioso en producción.
- `rejects()` es deliberadamente amplia («mejor», «sin», «no» en cualquier lugar): un mensaje no relacionado con «no» entre la propuesta y el «sí» obliga a confirmar otra vez. Falla hacia pedir confirmación, nunca hacia aprobar.
- La renovación de la marca de propuesta tras una duda («¿Sí?») es un evento interno `Propuesta de selección`; no es aprobación, enlace ni venta.
- No se probó la demo en el navegador ni con DeepSeek.

## Reversión

Revertir los cambios de `ConfirmSelection`, `AssistCheckout`, `ProcessTurn`, `Module::simulated_quote`, la sección `@@ duplicate` y los dos asertos de SALE08 devuelve la implementación anterior. Las marcas ya escritas (`Propuesta de selección · cotización ID vN gG tT`, `Selección aprobada…`, `Venta detenida…`) conservan su formato, así que las claves de deduplicación y las aprobaciones ya confirmadas siguen siendo válidas.
