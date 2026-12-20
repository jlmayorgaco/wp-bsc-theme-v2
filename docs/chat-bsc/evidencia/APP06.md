# APP06 · Bolsa y enlace de pago en Conversaciones

Ejecutor: sonnet-APP06. Rama MVP2. Sin commits ni push. Probado en `https://bsc.local` (simulación, sin pagar).

## Resultado

En Conversaciones, el panel derecho muestra la bolsa del chat con líneas, variante, cantidad, subtotal y «Envío · Por calcular». La asesora toma el chat, edita cantidades, guarda, abre «Preparar enlace de pago» y confirma con «Enviar enlace». Después ve el estado del enlace y, si hay, el del pedido. La clienta recibió el enlace en el mismo widget. No se pagó.

## Qué se hizo, por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx` | Reescrito. Cabecera de solo lectura con el motivo; edición (+/−, quitar, agregar desde el catálogo) con borrador local; «Guardar cambios» (PUT), «Preparar enlace de pago» (POST `cart/link`), estado y pedidos. Una acción a la vez (`busyRef`, el doble clic no repite). La orden (cuerpo y clave) se fija la primera vez y se repite igual si el resultado es incierto (red, 5xx). Conflicto 409: conserva el borrador, relee, avisa y el segundo guardado usa la versión nueva. 403: bloquea solo ese chat. |
| `…/conversations/Link.jsx` (nuevo) | `LinkDialog`: `<dialog>` nativo con `showModal()`, con destinataria, canal (destino enmascarado si el hilo lo trae), caducidad, resumen, subtotal, cambios de precio y «Enviar enlace» como paso final. `LinkStatus`: último mensaje `kind: link` del historial con su entrega, caducidad y pedidos. |
| `…/conversations/Inbox.jsx` | Pasa a `Cart` el hilo, la usuaria, el cliente REST, el historial, `onReload`, `onThread` y `announce`. +11 líneas. |
| `…/conversations/store.js` | `isOwner`, `lockReason`, `draftLine`, `wireLines` (solo identidad y cantidad, nunca importes), `sameLines`, `subtotalOf`, `maskDestination`, `dateTime`, `PAYMENT`, `ORDER_STATE`. `lineKey` usa `variation_id \|\| ''` para que el catálogo y el servidor den la misma clave. |
| `…/conversations/demo.js` | La demostración soporta `put`, `products`, `cart/link`, `cart/share` y `orders`. |
| `plugins/bsc-chat/app/src/api.js` (**fuera de la lista**) | `put()` en el cliente. `wp.apiFetch` lo envía como POST con `X-HTTP-Method-Override`, que el servidor ya acepta. +4 líneas. |
| `sass/plugins/bsc-chat/assets/css/app.scss` | Estilos de bloqueo, cantidad, catálogo, acciones, diálogo y estado. +~200 líneas, sin estilos en línea. |
| `plugins/bsc-chat/assets/css/app.css` y `.map` | Recompilados con `sass app.scss:app.css --source-map --style=expanded`. |
| `plugins/bsc-chat/assets/app/app.js`, `.map`, `app.asset.php` | `npm run build:app`. |
| `tests/e2e/smoke/bsc-chat-app06.spec.js` (nuevo) | 11 casos por proyecto, sobre la carcasa y el servidor doble de APP02 con rutas de venta añadidas. |
| `docs/chat-bsc/evidencia/APP06-capturas/` | Capturas, `app06-demo.cjs` (guion real) y `app06-demo.log.txt`. |

## Decisiones

- Edición solo con `state = human`, titular = la usuaria y permiso de vender. Motivos de solo lectura: sin permiso de vender, chat resuelto, de otra persona, o «Toma el chat…».
- Se conservaron los textos y los `data-state` de APP02 («No puedes ver la bolsa de este chat», «Sin acceso al detalle de venta»), y se añadió el motivo debajo.
- «Preparar» y «Enviar» son dos llamadas. «Enviar enlace» vive solo en el diálogo.
- El diálogo es un `<dialog>` nativo porque `container-type: inline-size` del contenedor hace que un `position: fixed` se coloque respecto del contenedor y no de la ventana.
- Si el borrador cambia mientras la bolsa del servidor avanza, se avisa («La bolsa cambió en el servidor…»). Guardar manda la versión sobre la que se editó; si el servidor la rechaza, se conserva todo.
- La entrega del enlace, el pedido y la caducidad: la entrega sale del mensaje `link` del historial (se relee con la versión del hilo). La caducidad solo se conoce en la sesión que preparó el enlace.

## Comandos y resultados

| Comando | Resultado |
|---|---|
| `npm run build:app` | OK (app.js 83 360 B). |
| `npm run lint:app-build` | OK. |
| `npm run lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles` | OK. |
| `npx playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --workers=1 --retries=0` | 33 pasan (11 × desktop, tablet y mobile). |
| `…bsc-chat-app02.spec.js --workers=1 --retries=0` | 54 pasan. Con `--workers=2` junto a APP01 y APP06, dos casos de «tomar el chat» fallaron por carga; solos pasan. |
| `bash tools/chat-test.sh APP01 APP02` | Pasaron 2 de 2. |
| `node docs/chat-bsc/evidencia/APP06-capturas/app06-demo.cjs <cookie> <carpeta>` (real) | Pasa. Ver `app06-demo.log.txt`: take 200, PUT 200 (un solo POST aunque hubo doble clic), link 201, share 202 (uno solo), la clienta recibe `https://bsc.local/bsc-compra/<token>`. |

Casos del spec: solo lectura sin tomar (y de otra asesora, y resuelto); 403 del servidor antes de tomar; sin permiso de vender; flujo completo con doble clic en Guardar, Preparar y Enviar (una llamada cada uno, Escape cierra sin enviar, pedido y estado visibles); catálogo y cuerpo sin importes; catálogo sin tomar el chat (sin botón Agregar); conflicto de versión; cambio de precio que bloquea preparar; respuesta perdida al enviar (misma clave, un solo efecto); 403 al preparar; 390 px sin desbordamiento y con objetivos de 44 px.

## Capturas (`APP06-capturas/`)

`00` clienta aprueba (390) · `01` sin tomar, 1440 · `02` bolsa editable · `03` editado sin guardar · `04` catálogo · `05` confirmación · `06` enlace enviado con el estado abajo · `07` 390 bolsa con estado · `08` 390 confirmación · `09` 390 la clienta recibe el enlace. La `09` muestra el token de un enlace local, sin pagar y ya caducado.

## Lo que no funcionó o queda abierto (servidor, para el coordinador)

1. **Antes de tomar el chat el servidor niega todo, también la lectura.** `GET /threads/{id}/cart` y `GET /products` dan 403 hasta que la usuaria es la titular: con `assignee ≠ actor` la política de `bsc_chat_sell` rechaza. Por eso en «revisión» la interfaz solo puede mostrar el motivo («Toma el chat…»). Para ver la bolsa antes de tomar, `Sales_quote` y `Sales_orders` tendrían que autorizar con lectura (`bsc_chat_sell` sin titularidad).
2. **`GET /products` da 403 siempre**, incluso con el chat tomado: la ruta no lleva `thread_id`, el alcance sale con `assignee = null` y la política lo rechaza. En real se ve «El servidor no autorizó la búsqueda de catálogo para este chat.» (capturas `04` y `06`). El catálogo funciona en el spec y en la demostración, no contra el servidor real. Hace falta que `Sales_search` autorice por capacidad o reciba el hilo (`?thread=`).
3. `Sales_replace` no exige `state = human` (ya anotado en CON03); la interfaz lo exige.
4. El destino del canal (`thread.destination`) no viene en el hilo; el diálogo muestra solo el canal. Si llega, lo enmascara.
5. Una orden de guardado/envío pendiente se pierde al recargar la página (vive en memoria); tras un envío incierto hay que mirar el historial.
6. Un `PUT` nuevo con cart vacío usa `cart_version: 0`; no se probó contra el servidor real (no hay chat sin bolsa en la demo).
7. `lint:css-build` ya fallaba antes por otros CSS; `app.css` no figura.
8. Datos creados en Local: tres hilos web de prueba más (el último con la administradora como titular y un enlace enviado). Sin pedidos.
9. En el spec, `app01` falla con «No encontramos esta sección» tanto con mi `app.js` como con el de HEAD (copiado temporalmente y devuelto): viene del `Module.php` en curso de CON04, no de este ticket. `chat-test.sh APP01 APP02` sí pasa.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con `api.js` (`put()`) y `demo.js`.

Quedan dos huecos del servidor, a resolver después de CON04 porque esa ficha tiene `Module.php` en curso:
- `GET /products` responde siempre 403.
- La bolsa no se puede ver en solo lectura antes de tomar el chat.
