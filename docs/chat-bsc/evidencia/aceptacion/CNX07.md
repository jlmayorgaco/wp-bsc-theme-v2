# CNX07 · Estados de entrega y errores que permiten actuar

Base `adbe28f` (MVP2), ejecutor luna-cnx07. Todo dato es sintético; el spec comprueba cero solicitudes fuera del origen de prueba.

## Cambios
- `app/src/api.js`: `ApiError.key` (clave de idempotencia de la escritura que falló; nunca cuerpo ni trazas). `post(..., { withStatus: true })` devuelve `{ status, data, key }` para distinguir 202. Ayudas nuevas `recovery(error)` (`renew` 401, `purge` 403, `gone` 404, `refresh` 409, `wait` 429, `retry` 5xx, `offline`, `rejected`), `waitUntil(error)` (Retry-After o 30 s) e `isUncertain(error)`. `classify` e `isFatal` no cambian.
- `Link.jsx`: `deliveryLabel` (pending, queued e in_flight se muestran «En cola»; «Entregado», «Leído» solo con acuse). `LinkStatus` muestra «En cola · Pendiente de acuse», avisos para `failed` y `uncertain`, y los estados de pedidos `error`, `forbidden` y datos desactualizados.
- `Cart.jsx`:
  - Compartir: un 202 dice «Enlace enviado a la cola…» (no «a la clienta»).
  - Tras un corte, antes de repetir se consulta `threads/{id}/messages`: si ya hay un enlace nuevo no se vuelve a enviar; si no, se repite con la misma clave. Si la consulta falla, no se reenvía y se pide comprobar otra vez.
  - 401 conserva lo editado y la clave. 403 borra borrador, enlace y órdenes pendientes, y bloquea. 404 limpia lo local y relee la bolsa, así Inbox retira el chat y vuelve a la lista. 409 relee y conserva lo editado. 429 bloquea las acciones hasta `Retry-After`, con la misma clave. 5xx y red dejan el resultado incierto con la misma clave.
  - Pedidos: un fallo ya no es «sin pedidos». 503 y otros muestran un aviso con «Reintentar» (o conservan los últimos pedidos con un aviso). 429 espera. 403 dice que ya no hay permiso. 404 retira el hilo.
- `Thread.jsx`: los mensajes salientes usan `deliveryLabel`, con texto para lector de pantalla en cola y fallido.
- `tests/e2e/smoke/bsc-chat-cnx07.spec.js` (nuevo): arnés copiado de APP06 (servidor doble con idempotencia, cortes antes y después del efecto, Retry-After, acuse).

## Resultado inicial (antes)
Spec contra el bundle comprometido (`assets/app/app.js`): 12 fallan, 1 pasa (404). Sin 202 «En cola», sin consulta previa al reintento, sin error de pedidos, sin espera por 429, 403 conserva el borrador.

## Después (bundle y CSS compilados en el scratchpad, no en `assets/`)
`BSC_CNX07_BUNDLE=<app.js> BSC_CNX07_CSS=<app.css> npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx07.spec.js --project=desktop --workers=1 --retries=0` → 13/13.

| Criterio | Esperado | Observado |
|---|---|---|
| 202 al compartir | «En cola» hasta el acuse; luego «Entregado» | Cumple (`pending`→`delivered` tras el acuse) |
| Corte tras aplicar | consulta y no repite; clave conservada | 1 POST, efecto 1 |
| Corte antes de aplicar | consulta, ve que no salió, repite con la misma clave | 2 POST con la misma clave, efecto 1, orden POST → consulta → POST |
| Consulta fallida | no reenvía; pide comprobar | Cumple |
| `failed` y `uncertain` | dicen qué hacer; no se reenvían solos | Cumple |
| 401, 403, 404, 409 | 401 conserva y reintenta con la misma clave; 403 borra y bloquea; 404 vuelve a lista; 409 relee y conserva | Cumple |
| 429 con Retry-After 3 s | botones bloqueados; luego reintento con la misma clave (≥ 2,5 s) | Cumple |
| 503 | reintento de lectura de pedidos; escritura con la misma clave | Cumple |
| Pedidos con error | no se confunde con vacío | Cumple (`orders-error`; `orders-empty` ausente) |
| 1366×768 y 390×844 | barra y menú nativos, teclado (Enter sobre «Reintentar», «Preparar», «Enviar»), sin desborde, objetivos ≥ 44 px, cero solicitudes externas | Cumple |

Regresiones con el mismo bundle: `bsc-chat-app06.spec.js` 23/24 y `bsc-chat-msg01.spec.js` 10/10 (corrida conjunta de los tres: 48 pasan, 1 falla).

### Fallo que no es regresión de producto: APP06 «respuesta perdida al enviar»
`bsc-chat-app06.spec.js:732` espera 2 POST a `cart/share` tras perder la respuesta. CNX07 exige consultar antes de repetir; al encontrar el enlace ya aplicado, no repite el POST. El efecto sigue siendo 1 y la misma clave se conserva. La aserción de APP06 describe el comportamiento anterior y debe pasar a `toHaveLength(1)`; ese archivo no es de CNX07 y no lo toqué. Decisión de la revisión: confirmar esto, o repetir siempre el POST con la misma clave para recibir el acuse idempotente (riesgo: si la clave caducó en el servidor, se duplicaría el envío).

También cambió el texto: APP06 comprueba «Enlace enviado» (se conserva dentro de «Enlace enviado a la cola…») y «Pendiente» (se conserva dentro de «En cola · Pendiente de acuse»).

## Comandos
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta (303 fichas).
- `git diff --check` sobre mis archivos → sin hallazgos.
- No se tocó PHP.

## Límites sin verificar
- 401 no renueva la sesión: la aplicación no tiene cómo renovar el nonce de una escritura. Conserva lo escrito y la clave, y pide iniciar sesión de nuevo.
- La identificación del enlace tras el corte compara la secuencia del último mensaje `link` del hilo (últimos 20) antes y después. Dos envíos de otra persona en el mismo hilo durante el corte podrían tomarse por el propio, aunque el chat es de una sola titular.
- El servidor es un doble: la real idempotencia de `cart/share` y su ventana de caducidad de clave no se probaron aquí.
- Sin WordPress real, sin otros navegadores, sin móvil físico. Las capturas quedaron en el scratchpad, no en el repo.
- El 429 de lecturas por sondeo (bolsa e historial) lo gestiona `live.js` e `Inbox.jsx`, que no son de esta ficha.

## Para MSG02, UX05 y UX07
Estados observables: `data-link-delivery` (`pending|queued|in_flight` = «En cola»), `data-state` = `link-failed`, `link-uncertain`, `orders-error`, `orders-forbidden`, `orders-stale`, `cart-alert`, `cart-notice`. `ApiError.key` y `recovery()` quedan disponibles.

## Reversión
Revertir `api.js`, `Cart.jsx`, `Thread.jsx` y `Link.jsx` al commit `adbe28f`, recompilar `assets/app` y borrar el spec. No hay datos ni permisos que migrar.
