# MSG02 · Ordenar ráfagas y conservar la versión que se respondió

Base `f7050cb` (MVP2), ejecutor sonnet-msg02. Datos sintéticos, MySQL desechable de `tools/chat-test.sh`, transporte y asistente simulados, cero tráfico externo.

## Resultado inicial (antes)
`ProcessEvent` ya guardaba cada mensaje, pero el trabajo `assistant.turn` solo leía el texto del **último** evento (`turn_text`): una ráfaga «tienen stock del tónico / quiero dos / mejor una» contestaba solo a «mejor una». Cada mensaje cancelaba el turno anterior y creaba otro sin espera. Un mensaje fuera de orden (`occurred_at` anterior a `last_inbound_at`) se guardaba pero no abría turno y además invalidaba el turno pendiente por la versión: nadie respondía. No había forma de saber qué mensajes cubrió una respuesta ni de que dos trabajadores no la duplicaran.

## Cambios
- `src/Application/Inbox/ConversationTurn.php` (nuevo, puro): `fold` une las líneas sin responder (orden por hora escrita, desempate por llegada, una vez por id, tope de 12 líneas / 1900 caracteres con las más recientes, corte por baja); `due` calcula la espera con reloj inyectado y tope desde el primer mensaje sin responder; `is_late` decide si un mensaje fuera de orden entra todavía en la ráfaga (ventana 120 s).
- `src/Infrastructure/Db/TurnStore.php` (nuevo): `schedule` (turno con `due_at` = espera, reemplaza al pendiente), `late` (acepta o marca `stale`), `burst` (eventos del hilo con `result_ref` nulo, descifrados y unidos), `cover` (marca atómica bajo `GET_LOCK` por hilo; lanza `turn_already_covered` si otro ya los cubrió), `release` (marca `skipped` lo invalidado). No hay migración: la marca vive en `bsc_chat_events.result_ref` de los eventos `message.text`, columna que ningún otro código usa para ese tipo.
- `src/Application/Assistant/ProcessTurn.php`: parámetro opcional `$cover`, invocado dentro de la transacción de cada salida (final, `escape`, `hand_over`) justo tras revalidar versión/generación y antes de escribir la respuesta.
- `src/Module.php` (ediciones acotadas, ~130 líneas): servicio `turns()` y `turn_seconds()` (`BSC_CHAT_TURN_WAIT`=3, `BSC_CHAT_TURN_CAP`=15; en simulación 0 para no cambiar la demo ni IA25/OPS); `fresh` acepta lo fuera de orden dentro de la ventana; el callback `turn` usa `TurnStore::schedule` y despierta el trabajo vencido con `as_schedule_single_action`; `handle_job` de `assistant.turn` consolida la ráfaga, revalida generación/estado, pasa la versión vigente, cubre en la misma transacción y descarta/marca lo invalidado; se elimina `turn_text` (sin uso); se pasa `$cover` a `ProcessTurn`.
- `app/src/sections/conversations/Thread.jsx`: mensajes individuales en orden estable por posición y una vez cada uno (`ordered`); `coverage` calcula qué mensajes cubrió cada respuesta (bot, asesora o sugerencia; nota y evento interno no cuentan). La respuesta muestra «Respondió a N mensajes», los cubiertos «Incluido en la respuesta» (si N ≥ 2) con `data-answered-by`/`data-covers`. «Saltar al último» ancla al primer mensaje nuevo sin leer; al abrir un hilo con varios sin leer (`thread.unread` > 1) la lectura empieza en el primero. Sin clases ni SCSS nuevos.

## Pruebas
| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh MSG02` | OK (reglas puras + 9 casos de `Module` en proceso aparte) |
| `bash tools/chat-test.sh META05 IA25 VENTA02 OPS03 OPS07 OPS12 WEB05 WEB01 DB02` | 9/9 |
| `bash tools/chat-test.sh` (suite completa) | 170 de 175. Fallan APP01–APP05 por «build sync»: `assets/app/*` no se recompiló (lo hace el coordinador) |
| `BSC_MSG02_BUNDLE=<app.js en scratchpad> npx --no-install playwright test tests/e2e/smoke/bsc-chat-msg02.spec.js --project=desktop --workers=1 --retries=0` | 5/5 |
| Copia temporal de `bsc-chat-app02.spec.js` con el mismo bundle (borrada) | 20/20 |
| `bsc-chat-msg01`, `cnx07`, `sec03`, `sec04` con el bundle | 49/49 |
| `node docs/chat-bsc/plan/tablero.cjs check`, `git diff --check` | OK |

Controles negativos (mutantes, revertidos): ordenar solo por llegada → falla el caso 2; cobertura sin comprobar filas afectadas → falla el caso 6.

## Criterios
| Criterio | Esperado | Observado |
|---|---|---|
| Igual hora, fuera de orden y repetidos | cada uno una vez; la propuesta sigue a la última línea | Caso 2: reintento del webhook no duplica (4 mensajes = 3 + uno viejo); orden «quiero dos / del tónico / mejor una»; el mensaje de hace 10 min queda `stale` y no entra |
| Ráfaga de 3 en < 2 s | una espera, un turno, una salida | Caso 1: 1 turno vigente y 2 `superseded`, `due_at` = reloj + 3 s; antes de vencer no sale nada; al vencer, 1 salida y los 3 eventos con el mismo trabajo; repetir el trabajo no responde |
| Evento tardío tras responder | obliga a reconfirmar | Caso 9 (canal automático): el mensaje tardío abre su turno y recibe su propia entrega; la ráfaga anterior tuvo una sola entrega |
| Dos trabajadores y caída tras persistir | sin respuesta ni efecto duplicados | Caso 6: el segundo trabajador (versión vieja) queda `discarded`; el trabajo sin cerrar se reintenta y no escribe; un segundo `cover` lanza `turn_already_covered` |
| Otra conversación avanza | sin esperar | Caso 7: la vencida responde, la otra sigue pendiente y responde al vencer |
| Baja durante la espera | invalida la salida | Caso 3: 0 salidas, ambos `skipped`; lo anterior a la baja no reaparece en el turno siguiente |
| Toma humana durante la espera | invalida la salida | Caso 4: 0 salidas, `skipped`, el hilo sigue con la asesora |
| Mensaje durante la generación | sin salida con la versión vieja; una respuesta a la consolidada | Caso 5: `discarded` sin cubrir nada; el turno siguiente cubre los 3 con una sola salida |
| Eco, estado y nota | nunca abren turno | Caso 8 y `ProcessEvent` (META05): sin trabajos ni mensajes nuevos; UI: la nota y el evento interno no cuentan como respuesta |
| UI | mensajes individuales, orden estable, cobertura visible, ancla al primero sin leer | Spec e2e: 5/5, incluido el ancla con mensajes largos (desfase ≤ 24 px) |

## Límites sin verificar
- «Al reconectar, el cursor y el texto nuevo sobreviven»: se cubren por la lectura de eventos sin responder (persistida) y por el sondeo existente; no probé una reconexión real del navegador.
- La espera por el reloj real depende de `as_schedule_single_action` (Action Scheduler) o del barrido de 60 s; solo probé con reloj manual y trabajos invocados a mano. Con WP-Cron muy espaciado la respuesta puede tardar más que la espera.
- `result_ref` de `message.text` es el único cursor: si otra ficha lo usa para ese tipo de evento, hay que reubicarlo.
- Un mensaje tardío dentro de la ventana de 120 s abre turno aun si ya se contestó una ráfaga posterior; contesta solo a ese mensaje (no reconstruye la compra, que sigue siendo de `AssistCheckout`).
- Con más de 12 líneas o 1900 caracteres solo entran las más recientes; las demás quedan marcadas como cubiertas.
- No se probó en WordPress real ni con Action Scheduler real.

## Para el coordinador
- Recompilar `assets/app/*` (APP01–APP05 fallan hasta entonces) y los mapas.
- Sin plantillas nuevas en `messages/es_CO`.

## Reversión
Revertir `Thread.jsx`, `ProcessTurn.php` y `Module.php` y borrar `ConversationTurn.php`, `TurnStore.php`, `MSG02.php` y el spec. Los eventos ya marcados en `result_ref` no afectan a nada más; `UPDATE ... SET result_ref=NULL WHERE kind='message.text'` los devuelve al estado anterior.

## Ronda de cambios de la revisión
- `TurnStore::close`: con el hilo en espera, humano o resuelto, o al derivar por riesgo (`review`), lo sin responder se marca `skipped`; una entrada que reabre un hilo resuelto conserva solo su propio mensaje. Caso 10 de `MSG02.php`: 15 mensajes con riesgo al inicio quedan `skipped`; tras tomar y resolver, el turno nuevo cubre 1 id.
- `fold` devuelve `risky` calculado sobre todas las líneas cubiertas; `ProcessTurn::handle` lo recibe (`$risk`). Prueba pura (15 líneas, riesgo en la 2, fuera del texto) y caso 11 (ruta forzada: deriva sin responder).
- `tools/chat-test.sh MSG02 VENTA02 VENTA07 BAJA01 IA25 META05`: 6/6.
