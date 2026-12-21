# CAN05 · Recuperar mensajes, acuses y borradores al reconectar

Base: rama `MVP2`, `b0e830d` más el árbol de trabajo sin confirmar. Datos sintéticos, sin red externa ni base real.

## Qué cambió

- **Servidor.** `GET /threads/{id}/messages?sync=<cursor|start>` (`Inbox_history`). `SyncConversation` lee solo por `InboxQueries::history`, así que hereda permisos, equipo y ocultación de notas y avisos internos. Devuelve ascendente con `cursor` firmado (HMAC de equipo, persona e hilo), `snapshot` y, si no pudo unir, `gap`. El cursor es `<secuencia>.<cambio>.<HMAC>`: lleva también la posición del registro de cambios. Con cursor válido devuelve lo posterior y los mensajes cuyo estado de entrega cambió desde esa posición, aunque sean muy antiguos (se leen uno a uno por la lectura autorizada); además repite 20 secuencias como red de seguridad. Si hay más cambios de los que caben (100), responde con instantánea y `gap`, sin prometer lo que no envía. Un cursor ajeno, alterado o a más de 200 mensajes produce una instantánea con `gap` y `next_cursor` para paginar lo anterior. La ruta conserva ETag y 304 de PERF04.
- **Cliente.** Cursor por hilo en `session.sync` (memoria; lo borran `purgeSession`, `purgeThreadDrafts` y la purga por permiso). Solo aplica la lectura de historial más reciente (ticket). `mergeMessages` no baja un acuse (misma regla que `Delivery::apply_receipt`). Al reconectar relee lista, historial por cursor y bolsa. Antes de confirmar el envío cortado pide `GET threads/{id}` al servidor (la lista solo trae la primera página) y solo lo reenvía, con su misma clave, si el hilo sigue en atención y es mío y el editor conserva el mismo texto. La guarda de versión del servidor (CAN03) queda como respaldo. Indicador `aria-live` «Sin conexión» / «Reconectando…» y aviso de hueco, con el estilo de `bsc-conv__demo`.
- **`MessageDeliveryStore.php`:** solo se añade `delivery_changes` (lectura de secuencias con cambio de entrega desde un punto del registro; sin contenido). La conciliación y la monotonía de acuses ya existían (`Delivery::apply_receipt`, `recover_uncertain`). El archivo no tenía cambios ajenos sin confirmar (`git diff`: un único bloque, el nuestro). `Module.php` pasa el lector a `SyncConversation` (una línea).

## Resultados (criterio → observado)

| Criterio | Prueba | Resultado |
|---|---|---|
| Acuse de un mensaje muy antiguo (60 secuencias atrás, con notas y avisos en medio) | `CAN05.php` 3b y SQL real (sección 10): llega una vez, los cambios sobre secuencias ocultas se ignoran, demasiados cambios dan `gap` | Pasa |
| Estado actual del hilo antes de reenviar, hilo fuera de la primera página | e2e «hilo fuera de la primera página» ×2: si otra lo tomó no hay POST; si sigue siendo mío sale una vez con la misma clave | Pasa |
| Convergencia sin duplicados ni retrocesos, acuses en orden inverso | `CAN05.php` 3 y 4; e2e «pestaña oculta», «lecturas fuera de orden», reglas del cliente | Pasa |
| Nota privada nunca sale | `CAN05.php` 1 (sin `note` ni `event`) | Pasa |
| Corte a mitad de envío, respuesta perdida | e2e 1: efecto 1, dos POST con la misma clave | Pasa |
| Sin red desde el inicio | e2e 2: texto conservado, un solo efecto | Pasa |
| Dos asesoras: otra tomó el hilo | e2e 3: no hay POST nuevo, aviso de toma | Pasa |
| Permiso retirado durante la recuperación | e2e 7: vista y borrador purgados; `CAN05.php` 6 | Pasa |
| Otra persona no hereda cursores | `CAN05.php` 4; e2e 8 (`createSession`, `purgeSession`) | Pasa |
| Cursor vencido: hueco indicado | `CAN05.php` 5; e2e 6 | Pasa |
| Indicador accesible | e2e 2 (`role=status`, `aria-live=polite`) | Pasa |

## Comandos

- `bash tools/chat-test.sh CAN05 CAN03 PERF04 UX08 MSG02 QA07 F03 META05 META06` → 9 de 9.
- `bash tools/chat-test.sh APP02` → falla solo la comprobación «lo compilado coincide con las fuentes»: `assets/app/*` no se recompila aquí (lo hace el coordinador).
- `node tools/check-chat-contracts.cjs --strict` → queda una divergencia, `SIMULACION` (`ProjectViews.php` importa `PromptCatalog`), ajena a CAN05.
- e2e con el bundle compilado en el scratchpad (`BSC_*_BUNDLE`), `--workers=1`: can05 10/10, ux10 20/20, msg02 5/5. De dos en dos (`--workers=2`): ux10+msg02 25/25, app02+can03 21/21. Con el bundle versionado antiguo, 7 de 8 de can05 fallan (la prueba discrimina).
- `node docs/chat-bsc/plan/tablero.cjs check` → válido. `git diff --check` sin errores (solo avisos de CRLF).

## Límites sin verificar

- Si `GET threads/{id}` falla al reconectar (sin 404/403), no se reenvía y el borrador queda; la persona reintenta a mano con la misma clave.
- No se probó con Meta real ni con dos navegadores distintos; las «dos pestañas» comparten líder y `BroadcastChannel` como en PERF02.
- El e2e usa un servidor doble: la ruta real con MySQL se cubre en `CAN05.php` solo para la consulta de `delivery_changes`, `InboxController::project` y `Routes::valid_query`.

## Reversión

Quitar `sync` de `Routes::valid_query` y de `InboxController` (parámetro opcional `$sync`), el argumento en `Module.php` y los tres campos de `MessagePage`; borrar `SyncConversation.php`, el contrato, el spec y esta nota. El cliente vuelve a leer el historial sin cursor porque el servidor antiguo ignora `sync` solo si la ruta lo acepta: revertir ambos lados a la vez.
