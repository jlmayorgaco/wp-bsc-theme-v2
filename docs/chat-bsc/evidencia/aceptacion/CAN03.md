# CAN03 · Evitar envíos tardíos tras toma o pausa

Base: rama MVP2, árbol de trabajo con cambios sin confirmar de otras fichas (CAN02 incluido; se conserva `human`/HUMAN_AGENT). Datos sintéticos, MySQL desechable, transporte falso, sin red.

## Hallazgo inicial
`MessageDeliveryStore::start` ya bloqueaba trabajo, hilo, mensaje e identidad (`FOR UPDATE`), releía el estado vigente justo antes del transporte y cancelaba el mensaje con una fila de auditoría. Faltaban dos cosas: todos los motivos se auditaban como `authorization_denied` (salvo `session_expired`), y no había prueba de la carrera con dos conexiones.

## Cambio
- `MessageDeliveryStore.php`: nuevo `denial_reason(, devuelve el texto o null)`, calculado bajo el mismo bloqueo. Motivos: `session_expired`, `channel_paused`, `human_took_over` (bot con el hilo ya en manos de una persona), `superseded` (generación o secuencia vieja), `authorization_denied` (resto). Sin contenido del mensaje.
- `DeliverMessage.php`: sin cambios. Conserva CAN02 y la comprobación previa al transporte.
- `tests/integration/CAN03.php`: nueva.

## Resultados por criterio
| Caso | Esperado | Observado |
|---|---|---|
| Toma antes de arrancar el trabajo | Bot no sale; mensaje `cancelled` visible; motivo | OK, `human_took_over`; sigue en el historial |
| 429 y toma durante la espera | Reintento reprograma con el mensaje pendiente; tras la toma no sale | OK, `cancelled`, un solo envío total |
| Pausa del canal, luego reanudar | Cancelado; reanudar no lo revive | OK, `channel_paused` |
| Entrada nueva de la clienta antes del envío (desorden) | Respuesta vieja cancelada | OK, `superseded` |
| Carrera: reserva en curso | El hilo está bloqueado: `FOR UPDATE NOWAIT` desde otra conexión falla (3572) | OK; sin toma, sale una vez |
| Toma con el transporte ya en curso | Un solo envío registrado, toma conservada, sin duplicado | OK |
| Dos trabajadores, mismo trabajo | Solo uno entrega | OK |
| Mismo trabajo repetido | Sin reenvío | OK |
| Pausa Web (SUP02) | Asesora sigue; bot cancelado con motivo | OK. La regla de `Module.php` se verifica por texto; la prueba usa una política web de doble |
| Pausa Meta con mensaje de asesora | Se frena (pausa del canal entero) | OK |

## Comandos
- `bash tools/chat-test.sh CAN03 CAN01 CAN02 SUP02 MSG02 META04 META07 QA07 F01 F03 IA16 CX08 WEB05 IA19` → 14 de 14.
- `php -l` en los dos PHP tocados; `tablero.cjs check` correcto; `git diff --check` limpio en mis archivos.
- No existen suites `META04` ni `IA16`-relacionadas adicionales que fallen; `META04` se incluyó en el comando.

## Motivo visible para la asesora (ampliación)
- `InboxReader::messages` añade `cancel_reason` leyendo la auditoría de entregas solo de los mensajes cancelados de la página; `InboxQueries` y `InboxController::project_item` lo exponen; `openapi.yaml` (`Message.cancel_reason`, enum cerrado) lo declara.
- `Thread.jsx` muestra «No se envió: una asesora tomó la conversación» / «canal pausado» / «llegó un mensaje más nuevo» / «la visitante ya no tiene sesión» / «la respuesta ya no estaba autorizada», con el estilo de los avisos de entrega (`bsc-conv__time--uncertain`). Sin motivo (cancelaciones anteriores): «No se envió».
- Pruebas: `CAN03.php` comprueba la lectura; `bsc-chat-can03.spec.js` (servidor doble REST, bundle compilado en el scratchpad) → 1 de 1. MSG01, MSG02 y el resto de UX12/UX10 pasan; fallan solo 2 pruebas de funciones puras (UX10 purgeSession, UX12 funciones puras) porque el `store.js` sin confirmar de otra herramienta importa `assistant/stepDrafts.js`, ajeno a CAN03.
- `check-chat-contracts --strict`: 1 divergencia, de `ProjectViews.php` (simulación, ajena); CAN03 no añade ninguna.
- Aviso a la visitante con Web pausado: ninguna ficha de `plan/tickets` lo cubre (SUP02 solo hace la pausa independiente; ADM01, OPS07, LAN07 y SIM08 solo la mencionan).

## Límites sin verificar
- Los compilados `assets/app/*` no se regeneraron; la coordinación debe compilar para ver el motivo en producción.
- Timeout aplicado → conciliación y «repetir acuse no abre otro turno» pertenecen a CAN01/`recover_uncertain` y ya los cubren sus suites; CAN03 solo los ejecuta como regresión.
- Riesgo CAN02 (con Web pausado la visitante no recibe aviso): la ficha CAN03 no lo cubre. El bot queda cancelado en silencio para la visitante; requiere ficha propia (aviso de cortesía o derivación).
- El cableado real de la pausa web en `Module.php` solo se comprueba por texto.

## Reversión
Revertir el método `denial_reason()` y su llamada en `start()` devuelve el motivo único `authorization_denied`; no cambia claves de deduplicación ni datos confirmados.

## Aviso a la visitante con Web pausado (ampliación)
Ninguna ficha lo cubría. Comportamiento: con el bot web pausado, o con el hilo tomado por una asesora que aún no ha escrito desde el último mensaje del bot, cuando la visitante escribe el servidor deja en su bandeja «Recibimos tu mensaje. Una asesora te responderá en cuanto pueda.»

- `WebChannel::notice($sid, $texto)`: publica el aviso (texto del catálogo `web-hold`, sin IA ni presupuesto ni trabajos) bajo el bloqueo de la sesión; si la última entrada ya es el aviso no añade otro. Una respuesta de una persona o del bot reabre el aviso para la siguiente pausa.
- `WebChatController::send()`: parámetro opcional `hold` (`fn(string $sid): ?string`, devuelve el texto o null); tras registrar el mensaje deja el aviso. Un fallo del aviso nunca hace fallar el mensaje.
- `WebHold` (archivo nuevo, solo lectura): decide `hold`. Pausa web (estado desconocido = pausado) o hilo `human` sin mensaje de asesora posterior al último del bot.
- Sin plazos: el texto no promete tiempos. La variante por horario configurado **no** se implementó (el aviso es único).
- `widget.js`/`widget.scss`: sin cambios; el aviso llega como una respuesta más por `/web/poll`. El texto vive en `messages/es_CO/web-hold.md` (editable por BSC), registrado en `tools/build-bsc-chat-copy.cjs` y `MarkdownReplies::MARKERS`, y compilado en `generated/copy.php`.
- **Falta cablear en `Module.php`** (no tocado): snippet exacto en el scratchpad (`CAN03/module-wiring.md`). `CAN03.php` falla en «Module::web_controller() no pasa WebHold…» hasta aplicarlo.
- Pruebas: `CAN03` cubre un solo aviso para tres mensajes, aviso nuevo tras una respuesta, ninguno sin pausa, la toma sin respuesta y sin aviso tras la respuesta, y que no crea trabajos. WEB01, WEB03–05, SUP02, QA07, F01 y F03 pasan; `bsc-chat-web02.spec.js` 45 de 45.

**Corrección de revisión.** `WebHold` evalúa primero el hilo: si es humano y una asesora ya escribió después del último mensaje del bot, devuelve null aunque el bot web esté pausado. `CAN03.php` (11c) cubre pausa activa + asesora conversando + visitante que escribe = sin aviso; al liberar el hilo (`resume`) y seguir la pausa, el aviso vuelve una sola vez.
