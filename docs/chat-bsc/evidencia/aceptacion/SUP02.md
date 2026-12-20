# SUP02 · Alcance exacto del interruptor — evidencia

Base `adbe28f` (MVP2), árbol compartido con otras fichas. Ejecutor: luna-sup02.

## Cambios
- `plugins/bsc-chat/app/src/shell/Header.jsx`
  - El botón de pausa mantiene su nombre (`Pausar bot`, `Reanudar bot`, `Estado del bot`). Su descripción (`title`) enumera el estado por destino, p. ej. «WhatsApp en pausa · Instagram activo · Web activo». Sin lectura del servidor dice «Estado sin leer…» y no afirma ninguna pausa.
  - El diálogo añade `[data-affected]` con lo que cambiará («Se pausará: WhatsApp e Instagram. Web sigue activo: esta pausa no lo cubre.») y se actualiza al cambiar el alcance. La línea de Web dice «activo».
  - El aviso de éxito nombra los canales afectados («Bot en pausa en WhatsApp e Instagram. Web sigue activo.»). Ya no dice «todos los canales».
- `plugins/bsc-chat/src/Http/ChannelsController.php`: `GET /channels` añade `web: {channel:'web', pausable:false, paused:false}` (los `items` de Meta no cambian).
- `plugins/bsc-chat/src/Module.php` e `InboxControls.jsx`: sin cambios.
- Actor y alcance: ya los audita `OperationsStore::pause` (`channel.<canal>`, actor, `account_N.paused|resumed`), sin contenido.

## Pruebas
| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh SUP02` | OK (lista efectiva con Web no pausable; pausa parcial solo WhatsApp; Web no se pausa ni escribe) |
| `bash tools/chat-test.sh SUP01` | OK |
| `bash tools/chat-test.sh APP04` | FALLA solo en «lo compilado coincide con las fuentes»: el compilado debe regenerarse tras cambiar Header.jsx |
| `playwright bsc-chat-sup02.spec.js --project=desktop` | 5/5 (1366×768 y 390×844, teclado, error 503 y reintento, estado sin leer, cero solicitudes externas) |
| `playwright sup01 + app01 + ux01` | app01 y ux01 pasan; sup01 falla 2/14 por la redacción (ver límites) |
| `tablero.cjs check`, `git diff --check` | OK |

## Ampliación: pausa Web independiente (coordinador)
- `OperationsStore`, `HealthQueries`, `CommandInput`: Web admitido como canal de pausa. Web arranca **activo** (Meta sigue pausado de inicio).
- `PauseChannel`: Web se reanuda por versión, sin conciliar Meta (no tiene reservas ni trabajos de proveedor). Pausar sigue idempotente por versión.
- `ControlSummary`: Web aparece en el resumen; si no se lee queda `state:'unknown'`, `paused:null`, versión 0, sin ofrecer actuar.
- `ChannelsController`: `web` con `pausable:true`, `paused` real o nulo.
- `Module.php`: el resumen y `/pause` incluyen Web; la entrega de Web pasa `paused` solo si el autor es el bot y la pausa web está vigente **o no se puede leer** (`web_bot_paused`). Las respuestas de personas no se frenan. Pausar Web no escribe en Meta y viceversa.
- Auditoría: `channel.web` con actor y `account_N.paused|resumed`, sin contenido.
- `Header.jsx`: Web es destino pausable; las líneas de estado, el diálogo («No cambia: …»), el aviso y la descripción del botón lo nombran; «sin leer» no se ofrece ni se da por activo.
- Pruebas: `SUP02.php` (Web en pausa con Meta activo, independencia, idempotencia, conflicto, desconocido), `WEB05.php` (ruta real: pausa Web, bot callado, asesora sigue respondiendo, Meta intacto; dos aserciones antiguas sobre «Web no se pausa» actualizadas), e2e sup01 (textos), sup02 (7).
- Resultado: SUP02, SUP01, OPS07, WEB05, IA09, F02 OK; e2e sup01 + sup02 + app01: 32/32. ADM01 y WEB06 no existen como suite.

## Límites sin verificar
- Que el bot calle en un turno real de Web se comprueba por `web_bot_paused` y la regla de entrega; no hay un test que genere una respuesta del bot web con la pausa activa.
- La lectura fallida de Web se prueba en `ControlSummary` y `ChannelsController`; `web_bot_paused` devuelve verdadero ante cualquier excepción (sin prueba con base caída).
- Las métricas de cola y fallos de Web van en 0 (sin clave de cuenta web en `metrics`).
- `APP04` falla solo por compilado desactualizado: regenerar `assets/app/*`.
- Sin comprobar en un WordPress real.

## Reversión
Revertir los archivos listados y recompilar. El estado `bsc_chat_ops_<hash>` de Web queda como opción inerte; sin él Web vuelve a estar activo.
