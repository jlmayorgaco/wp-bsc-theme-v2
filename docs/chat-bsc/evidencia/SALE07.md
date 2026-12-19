# Evidencia SALE07 · Panel de compra, cotización y confirmación

Estado: entregado para revisión estándar. No está marcado como aprobado. Ejecutor: sonnet-SALE07.

## Resumen

`BscChat.Cart` es un módulo independiente, sin PHP, que pinta el panel de compra de la asesora sobre un contenedor. Recibe `root`, `client` (`request`), `thread()`, `can()`, `user`, `announce()` y `now()`. Métodos: `mount`, `show(thread)`, `refresh`, `focus`, `tick`, `reset`, `destroy`.

**No está conectado a la bandeja.** `app.js`, `Assets.php` y `inbox.php` no son de esta ficha. Hasta que un ticket de integración los toque, el panel solo existe en la prueba (ver «Dependencias»).

Rutas usadas (todas existen en `openapi.yaml` y `SalesController`/`LinkController`):

| Acción | Ruta |
|---|---|
| Buscar | `GET products?query=` |
| Leer compra | `GET threads/{id}/cart` (404 = compra vacía) |
| Guardar y actualizar precios | `PUT threads/{id}/cart` con `{version, cart_version, lines}` |
| Preparar enlace | `POST threads/{id}/cart/link` con `{version, cart_version}` |
| Enviar enlace | `POST threads/{id}/cart/share` con `{version, link_id, cart_version}` |
| Pedidos | `GET threads/{id}/orders` (solo con capacidad `orders` e identidad verificada) |

Conducta:

- **Contenido.** Búsqueda, ficha con variante y diferencia de precio frente a la presentación base, cantidades (1–20), subtotal. Sin guardar, el subtotal se rotula «estimado, sin guardar». El PUT nunca envía importes.
- **Bloqueo hasta la toma.** Solo edita si `state === 'human'` y `owner_id === user`. Si no, la búsqueda y los botones están deshabilitados, las líneas son de solo lectura y un aviso dice qué falta («Toma el chat…», «Este chat lo atiende otra persona.», «resuelto»).
- **Preparar y Enviar** son botones y llamadas distintas. Se muestran canal, destino enmascarado (teléfono `••• 4567`, usuario `@c•••`; el valor completo nunca llega al DOM) y caducidad. Un único botón principal por decisión.
- **Idempotencia.** Una clave por acción (`replace`, `link`, `share`), ligada a hilo y cuerpo. Se reutiliza si el resultado es incierto (red, 5xx, 429). Se renueva tras éxito y tras un rechazo definitivo (4xx). Un envío incierto muestra «Reintentar envío» con la misma clave. Una acción a la vez por hilo: el doble clic y el reintento durante la espera no producen una segunda llamada.
- **Bloqueos del envío.** Cambios sin guardar, cambio de precio (detectado al releer o recotizar, o por 422 en enlace/envío), producto agotado, enlace caducado, otra dueña, estado no `human`, permiso retirado, canal cambiado. Cambio de precio: «Actualizar precios» (PUT con las mismas líneas), región «Cambios de precio» (antes, ahora y diferencia), «Aceptar el nuevo precio». Eso descarta el enlace anterior y obliga a preparar otro.
- **Pedidos.** Sin pago acreditado no se muestra despacho: «No se despacha mientras el pago siga en revisión.» Con pago acreditado se muestra el texto de bodega más «Una guía no confirma la entrega.». Nunca aparece «entregado» salvo confirmación del canal sobre el enlace.
- **Estados.** Carga (`aria-busy`), vacío, error recuperable (alerta con «Reintentar» y borrador intacto), éxito (aviso `role=status`), sesión caducada (borrador intacto), 409 (conserva lo escrito, relee la compra y emite `bsc-cart:conflict`) y permiso retirado (403: descarta borradores, no vuelve a llamar, emite `bsc-cart:denied`).
- **Contexto y foco.** Cada hilo guarda su borrador, búsqueda, ficha, enlace y clave. Cambiar de hilo o canal no mezcla datos. Una respuesta tardía de otro hilo no pinta sobre el activo. El foco permanece en el control editado tras cada redibujo, pasa al siguiente control al quitar una línea y `focus()` lo devuelve al sitio previo. Tras guardar va a «Preparar enlace»; tras preparar, a «Enviar enlace».
- **Seguridad.** Solo `textContent`; los mensajes de error salen de una lista propia, nunca del servidor. Sin estilos en línea. Sin red distinta de las rutas anteriores.

## Archivos

Nuevos, todos propios de la ficha:

- `plugins/bsc-chat/assets/js/cart.js` (938 líneas)
- `plugins/bsc-chat/assets/css/cart.css` (CSS plano, igual que `customer.css`; no hay fuente Sass en `sass/plugins/bsc-chat/`)
- `tests/e2e/smoke/bsc-chat-sale07.spec.js` (25 casos; el de capturas solo corre con `BSC_SALE07_SHOTS`)
- `docs/chat-bsc/evidencia/SALE07.md` y `docs/chat-bsc/evidencia/SALE07-capturas/` (cuatro PNG)

No se tocó ningún archivo existente.

## Comandos y resultados

Primero en rojo: con `cart.js` ausente, los 25 casos fallaron.

```
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sale07.spec.js --workers=1 --retries=0
  73 passed, 2 skipped (el caso de capturas, en mobile y tablet)  — proyectos mobile, tablet y desktop
npx --no-install playwright test ... --project=desktop, con BSC_SALE07_SHOTS
  25 passed (incluye el caso de capturas)
npm run -s lint:js            → 0
npm run -s lint:inline-styles → OK
npm run -s lint:scss          → OK
bash tools/chat-test.sh       → Pasaron 96 de 96.
Finales de línea: 0 CR en los tres archivos (LF).
```

`BSC_PHP` no hizo falta: esta spec no ejecuta PHP.

`npm run lint:css-build` ya falla antes de este ticket (`admin/bsc-products.css`, `admin/bsc-showroom.css`, `customer.css`, `bsc-chat-demo`, `talleres`). `cart.css` está sin seguimiento y aún no figura, pero se sumará a la lista de CSS sin Sass cuando se rastree, igual que `customer.css`. Ver «Dependencias».

Prueba de mutación (copia temporal, restaurada y verificada con `cmp`). Cada mutación hace fallar la suite:

| Mutación | Falla en |
|---|---|
| clave de idempotencia nueva en cada reintento | «respuesta perdida…» y «el guardado perdido…» |
| quitar el bloqueo por cambio de precio | «un cambio de precio bloquea el envío…» |
| mostrar el destino sin enmascarar | «preparar y enviar son acciones separadas…» |
| tratar todo pedido como pagado (despacho) | «un pago en revisión no se presenta como despacho…» |

## Criterios de aceptación

1. **Pantallas 01, 02, 06, 07 y 09; dos artículos, edición y cambio de canal.**
   - 01/02 (espera → tomada): «la edición queda bloqueada hasta que la asesora toma el hilo…».
   - 06/07 (móvil, bolsa y confirmación: referencia, cantidad y precio, envío pendiente, canal y vigencia; preparar no envía): «preparar y enviar son acciones separadas…», «sin desbordamiento… a 320, 390 y 768 px».
   - 09 (Instagram y pedido): «un pago en revisión…».
   - Contexto y foco: «dos artículos y edición: el foco vuelve a su sitio…», «al cambiar de canal cada hilo conserva su borrador…» y «teclado…».
2. **Cambio de precio, permiso revocado y enlace expirado bloquean el envío; el pago en revisión no es despacho.** «un cambio de precio bloquea…», «permiso retirado a mitad del envío…», «un enlace caducado bloquea…», «un cambio de canal o de dueña invalida el enlace…» y «un pago en revisión…». En cada una se afirma que no hay POST de envío.
3. **Estados y capturas.**
   - Carga, vacío y búsqueda: «carga, vacío y búsqueda…». Error recuperable, sesión caducada y permiso retirado: «error recuperable al cargar…». Éxito: avisos «Compra guardada.» y «Aviso registrado…». Sin capacidad: «sin capacidad de venta…».
   - Capturas sin datos reales en `docs/chat-bsc/evidencia/SALE07-capturas/`: `SALE07-compra-1366.png`, `SALE07-compra-390.png`, `SALE07-precio-1366.png`, `SALE07-precio-390.png`. Revisadas a ojo; en la primera corrida se corrigieron un punto doble tras la hora y una etiqueta de pago a todo el ancho.
4. **Duplicados, reintento y versión.** Doble clic con respuesta demorada (un solo POST de enlace y uno de envío), respuesta perdida de envío y de guardado con la misma clave (una sola reserva de efecto en el servidor doble) y conflicto de versión (otra clave, versión vigente y borrador conservado).
5. **Consultas no alteran inventario.** «las consultas no alteran nada»: buscar, ficha, recargar y cambiar de hilo solo hacen GET; efectos del servidor en cero.
6. **Texto seguro.** «los datos del servidor se pintan como texto…»: HTML en el nombre del producto no crea nodos ni ejecuta nada.
7. **Teclado y viewports.** Flujo completo sin ratón; 320, 390 y 768 px sin desbordamiento y con objetivos de al menos 44 × 44 px. Foco visible de 2 px.

## No probado

- **Integración real.** La prueba usa un servidor doble que reproduce idempotencia, versiones y precio. No hay WordPress ni WooCommerce, ni se montó en la bandeja real.
- **Reserva (`ReserveForPickup`).** No hay ruta REST ni operación en `openapi.yaml`; el panel no ofrece reserva.
- **Cancelar compra** (`Sales_cancel`) existe en el contrato pero no se pidió en la ficha. No se incluyó. Tampoco se puede vaciar una compra guardada con ese contrato (el PUT exige al menos una línea).
- Sin WebKit, lector de pantalla ni teclado virtual reales. Contraste no medido con herramienta; los colores son los de `INTERFAZ.md`.
- Las pruebas de captura se ejecutan solo con `BSC_SALE07_SHOTS`.

## Riesgos y reversión

- **Riesgo.** El enlace preparado solo vive en memoria del panel: tras recargar la página se pierde y hay que preparar otro. La clave de idempotencia también. Un envío cuyo resultado se perdió antes de recargar no se puede reintentar con su clave y hay que revisar el historial del chat (el aviso lo indica).
- **Riesgo.** Mientras no haya un código de error legible (ver dependencia 3), todo 422 en enlace o envío se trata como «cambió el precio o un producto dejó de estar disponible» y exige actualizar precios. Es conservador: bloquea de más, nunca de menos.
- **Reversión.** Borrar `cart.js`, `cart.css`, `bsc-chat-sale07.spec.js`, esta evidencia y `SALE07-capturas/`. No hay migraciones, rutas ni cambios en archivos existentes.

## Dependencias y decisiones para el coordinador

1. **Integración en la bandeja.** Hace falta un ticket que sea dueño de `app.js`, `Assets.php` y `views/inbox.php`: encolar `cart.js` y `cart.css` (después de `api.js` y `tokens.css`), crear `new BscChat.Cart({...})` sobre el contenedor de la bolsa, llamar a `show(thread)` en cada apertura o actualización del hilo (con la versión y el `owner_id` vigentes), a `focus()` al abrir «Bolsa» y a `reset()` al cambiar de equipo. Escuchar `bsc-cart:shared`, `bsc-cart:conflict` y `bsc-cart:denied` para refrescar el hilo y el historial. Sustituir `drawDetail` de `app.js` (hoy solo lista líneas). Los tests de F09 que cuentan scripts y estilos de la bandeja cambiarán de número.
2. **Sass.** `lint:css-build` exige un `.scss` por cada CSS rastreado. Falta `sass/plugins/bsc-chat/assets/css/cart.scss` (el contenido de `cart.css` compila casi idéntico; solo normaliza `1 / -1` a `1/-1` y las comillas del atributo) más `cart.css` y `cart.css.map` regenerados. No estaba en mi lista, así que no lo toqué.
3. **Código de error legible.** `api.js` descarta el cuerpo del error: solo expone `status` y `retryAt`. El panel ya lee `error.code` si existe (`bsc_chat_price_changed`). Basta con que `Client.request` lo agregue desde `code` del cuerpo para distinguir precio de disponibilidad.
4. **Datos del hilo.** `Thread` no incluye destino. El panel acepta `thread.destination` (lo enmascara siempre) y, si falta, muestra «Este chat de WhatsApp». Mejor que el servidor entregue ya un destino enmascarado (`destination_mask`) para no enviar el teléfono completo a la bandeja.
5. **Estado del enlace tras recargar.** No hay ruta para leer el enlace vigente de un hilo ni la clave de un envío en vuelo. Si se quiere persistir el estado entre recargas, hace falta un campo `link` (id, caducidad, estado) en `Sales_quote`.
6. **Reserva.** Si la reserva de recogida va en el panel, falta exponer `ReserveForPickup` en `openapi.yaml` y en `SalesController`.
7. **Decisión SALE03 (token del enlace en GET).** No afecta a este panel: nunca ve ni muestra el token, solo el host público y la caducidad.

## Ronda 2 (revisión: CORREGIR)

Pruebas primero en rojo (7 casos fallaban con el código anterior), luego el cambio mínimo.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Alta: el servidor real responde 409 `conflict` (`LinkRules::check`) en enlace y envío, no 422 | El doble devuelve 409. En link y share, un 409 marca la compra como desactualizada, descarta el enlace preparado y bloquea Preparar y Enviar. Aparece «Recotizar» (`PUT cart` con las líneas y la versión vigentes) y el aviso «La compra cambió (precio, disponibilidad o caducidad). Recotiza antes de enviar.». Se quitó la rama 422 de link y share; el 422 de `PUT` se mantiene | «un 409 al preparar o enviar…», «un cambio de precio bloquea…» |
| 2 | Media: no todo 403 es permiso retirado | Un 403 en una acción o lectura bloquea solo ese hilo («Ya no puedes actuar en este chat (cambió la dueña o el estado).»), emite `bsc-cart:forbidden` para que la bandeja relea el hilo y se levanta cuando llega otra versión del hilo. No se descartan los borradores de otros hilos. El aviso global de permiso retirado se eliminó: no hay forma de comprobarlo desde el panel, así que todo 403 se trata como del hilo. Solo la falta de capacidad `sell` bloquea todo, sin llamadas | «un 403 en el hilo…», «un 403 al leer la compra…», «sin capacidad de venta…» |
| 3 | Media: hilo y canal tras el `await` | `prepare` y `send` fijan el hilo, su versión y su canal antes de esperar; la respuesta se aplica al contexto que la pidió | «la respuesta de preparar se aplica al hilo que la pidió…» |
| 4 | Baja: avisos de otro hilo | `say()` guarda el aviso en su contexto y solo anuncia y pinta si es el hilo activo | mismo caso (el anunciador no recibe el aviso del hilo inactivo) |
| 5 | Media: estado del pedido sin pago | Sin pago acreditado solo se muestra el pago y su nota, sin estado ni total del pedido. Un `state` fuera del mapa se muestra como «Pedido en proceso» | «un pago en revisión…» (estados «Despachado hoy» y «Entregado») |
| 6 | Baja: fecha inválida | `formatDate` usa `try/catch` y se muestra «Caducidad no disponible». `prepare` rechaza un `expires_at` no válido y no deja enlace | «una caducidad no válida…» |
| 8 | Sass | Nuevo `sass/plugins/bsc-chat/assets/css/cart.scss` como fuente. `cart.css` y `cart.css.map` regenerados con `npx --no-install sass sass/plugins/bsc-chat/assets/css/cart.scss:plugins/bsc-chat/assets/css/cart.css --source-map --style=expanded`. `lint:scss`, `lint:scss-quality` y `lint:stylelint` pasan, y `lint:css-build` no menciona `cart` | n/a |

Archivos de esta ronda: `cart.js`, `cart.css`, `cart.css.map` (nuevo), `cart.scss` (nuevo) y `bsc-chat-sale07.spec.js` (31 casos; 5 nuevos o reescritos). Sigue sin tocarse ningún archivo existente.

Comandos:

```
playwright test tests/e2e/smoke/bsc-chat-sale07.spec.js --workers=1 --retries=0   (una pasada, mobile+tablet+desktop, con BSC_SALE07_SHOTS)
  85 passed, 2 skipped (caso de capturas en mobile y tablet)
npm run -s lint:js / lint:inline-styles / lint:scss / lint:scss-quality / lint:stylelint → 0
bash tools/chat-test.sh → ver resultado final abajo
LF: 0 CR en cart.js, cart.css, cart.scss y el spec
```

### Dependencia nueva (punto 7)

- **`Sales_replace` no verifica dueña ni estado `human`.** `QuoteCart::handle` no recibe actor y `SalesController` pasa solo `version`, `cart_version` y `lines`. Hay que comprobar en el servidor que la persona sea la dueña del hilo y que esté en `human` (como hace `LinkRules::check` para enlace y envío) y, si falta, añadirlo al conectar. Hoy el panel solo impide editar desde la interfaz.
- **No hay ninguna instancia de `SalesController` ni de `LinkController`** en `Module`/`Routes`: las rutas de compra no están registradas. El panel no se puede usar de extremo a extremo hasta que lo haga el ticket de integración.
- La dependencia 2 de la sección anterior (Sass) queda resuelta. La 3 (código de error legible) ya no es necesaria para link y share; sigue siendo útil para distinguir 422 de `PUT`.

Resultado de `bash tools/chat-test.sh` en la ronda 2: falla solo `SALE04`, el ticket paralelo (`BindOrder`, `WooOrders`, `OrderStore`) que estaba en curso. SALE07 no toca PHP, así que el fallo no viene de este cambio. En la ronda 1 la suite pasó 96 de 96.

## Integración del coordinador

**Revisión estándar**
- **Ronda 1: CORREGIR.** Hallazgos:
  - El doble respondía 422 donde el servidor real responde 409, y no había forma de recotizar.
  - Cualquier 403 se trataba como un permiso global retirado.
  - El canal se capturaba después del `await`.
  - Se anunciaban mensajes de otro hilo.
  - El estado del pedido salía como texto libre junto a un pago en revisión.
  - Una fecha inválida no estaba controlada.
- **Ronda 2:** se aplicaron todos los puntos como se pidieron, incluida la fuente Sass. Como no quedan hallazgos medios ni altos, el coordinador cierra sin otra ronda y lo registra aquí.
- **Verificación del coordinador:** Playwright 84 pasados y 3 omitidos; lints js y scss en OK.

**Dependencias de conexión**
- Hay que crear instancias de `SalesController` y `LinkController`.
- `Sales_replace` debe verificar en el servidor la dueña del hilo y el estado `human`.
- El panel tiene que montarse en la bandeja: `app.js`, `Assets.php` e `inbox.php`.
- Faltan rutas para leer el enlace vigente y para reservar.
- `api.js` debería exponer el cuerpo del error.
