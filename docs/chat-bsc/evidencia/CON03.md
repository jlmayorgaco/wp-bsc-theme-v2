# CON03 · Venta conectada: carrito, aprobación, enlace y pedido

Ejecutor: sonnet-CON03. Rama MVP2. Sin commits ni push. Todo ocurrió en la máquina local.

## Resultado

La clienta pregunta por un producto en el widget y pide comprarlo. El asistente cotiza y ella responde «sí». La asesora toma el chat, prepara y comparte el enlace por REST. La clienta lo recibe en el widget, lo abre en `https://bsc.local/bsc-compra/<token>`, acepta y llega a `/checkout/` con el producto en el carrito. **No se pagó.** Capturas y bitácora en `docs/chat-bsc/evidencia/CON03-capturas/`.

## Qué se hizo, por archivo

| Archivo | Cambio |
|---|---|
| `includes/class-bsc-order-stock.php` | Gancho `woocommerce_remove_order_items` (prioridad 5) → `order_items_removed()` → `release( id, 'items-removed' )`. Devuelve una vez lo que la clase ya había descontado. +14 líneas. |
| `tests/order-stock-reuse.php` (nuevo) | Prueba con WordPress real: un pedido pendiente reutilizado descuenta el stock una sola vez. Sin el arreglo falla 5 de 9 comprobaciones; con él pasan 9 de 9 (`BSC_STOCK_REUSE_WITHOUT_FIX=1` lo desengancha). Borra sus pedidos y productos. |
| `plugins/bsc-chat/migrations/017_redeem.php` (nuevo) | Tabla nueva `redeem` (`link_id`, `redeem_session`, `claim_nonce`, `claimed_at`). Es tabla y no columnas de `links` porque `Schema` solo crea tablas nuevas. |
| `src/Infrastructure/Db/RedeemLinks.php` (nuevo) | Implementa el puerto `RedeemLinks` de SALE03 sobre MySQL: `find`, `claim` (WON/SAME/LOST, recuperación a los 60 s solo para la misma sesión), `complete` y `release` solo con el nonce del reclamo. |
| `src/Storefront/CartRoute.php` (nuevo) | Ruta pública `/bsc-compra/<token>` (GET) y `/bsc-compra/` (POST, token en el cuerpo) en `template_redirect`, sin reglas de reescritura. Envuelve el fragmento de `CartPage` en un documento con `customer.css`. |
| `src/Http/CartPage.php` | `same_origin()`: la página pide `Referrer-Policy: no-referrer` y por eso el navegador envía `Origin: null` en su propio formulario. Ahora se acepta `null` solo con `Sec-Fetch-Site: same-origin`. Era el 403 del envío real. +5 líneas. |
| `src/Application/Assistant/ProcessTurn.php` | Paso de venta tras `EscapeHatch` y antes de clasificar: `ConfirmSelection`/`AssistCheckout` solo con cotización viva, con `Clock`. `not_applicable` sigue el flujo normal; `conflict`/`failed` pasan a una asesora. |
| `src/Module.php` | Composición: `connect_checkout()` (ruta + `WooOrders->register( BindOrder )` tras `BSC_Order_Stock::init`), `bind_sales()` (los dos controladores se construyen antes de registrar), `resolve()` para `WebCartController`, `deliver()` con `ResolveLink::for_delivery`, `periodic()` con `recover_stale()`, `sales_turn()`, `simulated_quote()`, `cart_page()`, `web_cart_controller()`. Todo detrás de `BSC_CHAT_CHECKOUT_LINK`. Además: el aviso de cierre pasa a ser cortesía del evento cuando el hilo queda en espera; la regla de entrega de `LinkRules` exige la política completa si la actora tiene sesión viva y, en la cola (sin sesión), pertenencia + permiso de vender + ser la titular. |
| `plugins/bsc-chat/tests/integration/CON03.php` (nuevo) | Ver «Pruebas». |
| `plugins/bsc-chat/tests/integration/SALE04.php` (**fuera de la lista**) | El doble de prueba tiene ahora el gancho de la remoción y la afirmación «FALLO CONOCIDO DEL TEMA» pasó a exigir que el reintento descuente una sola vez. |
| `plugins/bsc-chat/tests/integration/WEB05.php` (**fuera de la lista**) | Con `WebCartController` conectado se registran 3 rutas web más (contexto, oferta, agregar): 6 en total, no 3. Se actualizaron los tres números. |
| `…/mu-plugins/bsc-chat-local.php` (fuera del repo) | `BSC_CHAT_CHECKOUT_LINK=1` en el arreglo de banderas locales. |

## Decisiones y desviaciones

- **No hay `routes/sales.php`.** Las siete operaciones `Sales_*` ya están en `Routes::OPERATIONS` con capacidad `bsc_chat_sell` (u `orders`). Un descriptor nuevo las duplicaría. Se conectan en `Module::rest()` con `bind_sales()`, y si falla algo no se registra ninguna (todo o nada).
- **«Enlace vigente» y «reservar» no están definidas en SALE07**, así que no se añadieron.
- `RedeemLinks` quedó en `Infrastructure/Db`, no en `Application/Sales`, siguiendo la recomendación de SALE03: es el adaptador del puerto.
- El panel de compra **no** se montó en la bandeja PHP; APP02 consume las rutas.
- **Interruptor `BSC_CHAT_CHECKOUT_LINK`** (apagado por defecto). Apagado, o con el chat apagado, no se registran ruta, ganchos de pedido, `recover_stale` ni paso de venta: paridad con el tema de siempre.
- **Solo demo local:** con `BSC_CHAT_SIMULATE_AUTONOMY=drafted` el cierre de venta usa nivel `Drafted` y `simulated_quote()` crea la cotización a partir de «quiero comprar X». En producción la cotización la hace la asesora.
- Vigencia de la cotización: 30 minutos. El enlace: 15.

## Contrato de rutas de venta para APP02

Base `…/wp-json/bsc-chat/v1`. Cabecera `X-WP-Nonce`. Las que cambian estado exigen `Idempotency-Key` (UUID). La usuaria debe ser la titular del hilo (`state = human`, `assignee = ella`); si no, 403.

| Operación | Método y ruta | Capacidad | Cuerpo | Respuesta |
|---|---|---|---|---|
| `Sales_search` | `GET /products?q=` | `bsc_chat_sell` | — | lista de ofertas (nombre, precio en centavos, disponible, url) |
| `Sales_quote` | `GET /threads/{id}/cart` | `bsc_chat_sell` | — | 200 `{id, thread_id, version, status, lines:[{product:{product_id,label,unit_cents,available,url}, quantity}], …}` |
| `Sales_replace` | `PUT /threads/{id}/cart` | `bsc_chat_sell` | `{version, cart_version, lines:[…]}` | 200 cotización nueva |
| `Sales_cancel` | `POST /threads/{id}/cart/cancel` | `bsc_chat_sell` | `{version, cart_version}` | 200 |
| `Sales_link` | `POST /threads/{id}/cart/link` | `bsc_chat_sell` | `{version, cart_version}` | 201 `{link_id, cart_version, expires_at, display_host}` |
| `Sales_share` | `POST /threads/{id}/cart/share` | `bsc_chat_sell` | `{version, link_id, cart_version}` | 202 mensaje `kind:"link"`, `delivery:"pending"` |
| `Sales_orders` | `GET /threads/{id}/orders` | `bsc_chat_orders` | — | pedidos ligados al hilo |

`version` es la del hilo (cambia con `take`, `link` y `share`); `cart_version` la de la cotización. Cada llamada que cambia el hilo devuelve la nueva. El texto del enlace nunca viaja por REST: se revela al entregar (`ResolveLink`) y la clienta lo recibe como `https://<tienda>/bsc-compra/<64 hex>`.

Tarea pendiente de APP02 si quiere: `Sales_replace` no comprueba `state = human` (solo la titularidad); lo exige el resto de la cadena, pero conviene validarlo en la interfaz.

## Pruebas

| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh CON03` | Pasa. Cubre: migración 017 aceptada por `discover_migrations`; apagado/cableado del módulo; orden en `ProcessTurn` (tras `EscapeHatch`, antes de clasificar) y `Clock`; rutas de `CartRoute`; `RedeemLinks` en MySQL real (find, WON/SAME/LOST, recuperación a 61 s solo por la misma sesión, complete/release de un dueño anterior sin efecto, carrera de dos conexiones, vencido); página completa: revisión, desafío, origen cruzado, huella desactualizada, aceptar → 303 a checkout, doble clic, otra sesión indistinguible de un enlace inexistente, cambio de precio, sin existencias. Sin residuos (borra sus tablas). |
| `bash tools/chat-test.sh CON03 CON02 SALE03 SALE04 SALE07 SALE08` | 5 de 6 pasan. **SALE07 no existe como suite** (no hay `SALE07.php`; el script responde «Suite not found»). Las demás pasan. |
| `bash tools/chat-test.sh` (todo) | Antes del ajuste de WEB05: 113 de 114, falla solo WEB05 (las 3 rutas web nuevas). Después: `WEB05 CON03` 2 de 2. No se repitió la suite completa tras ese último cambio. F01, OPS07 que fallaban en una corrida previa pasaron en la última. |
| `BSC_LOCAL_INTEGRATION=1 php tests/order-stock-reuse.php` (PHP de Local) | 9 de 9 con el arreglo; 5 de 9 fallan sin él. |
| `--php -l` | Sin errores en los 7 archivos de PHP tocados. |
| PHPCS | `RedeemLinks.php`, `CartRoute.php`, `CartPage.php`, `ProcessTurn.php`, `017_redeem.php`, `CON03.php`, `order-stock-reuse.php`: sin errores nuevos. `Module.php`: 36 errores, los mismos que en HEAD, más 8 avisos de alineación. `class-bsc-order-stock.php`: 95 errores y 28 avisos, idénticos a HEAD (de antes). |

Real en `https://bsc.local` (simulación, correos bloqueados): `node docs/chat-bsc/evidencia/CON03-capturas/con03-demo.cjs <cookie> <carpeta>` con `NODE_PATH=<tema>/node_modules`. Última ejecución completa: ver `con03-demo.log.txt` (POST del canje → 303 a `/checkout/`, el checkout contiene «Super Cica Toner», sin errores de página). Capturas: `01-pregunta-stock`, `02-cotizacion`, `03-aprobada`, `04-enlace-recibido`, `05-revision-carrito`, `06-checkout`.

## Errores encontrados y corregidos en el camino

1. Soy yo quien rompió ADM19/ADM20/IA25/OPS03 al principio: `bind_sales` lanzaba en el entorno de prueba y tumbaba todas las rutas. Ahora va en `try/catch` y construye los dos controladores antes de registrar.
2. `RedeemLinks::release` olvidaba el nonce aunque otra sesión intentara liberar. Solo lo olvida cuando de verdad liberó.
3. Tras «sí» el hilo pasa a `waiting` y el aviso del asistente se cancelaba: ahora sale como cortesía del evento del turno.
4. La entrega del enlace era cancelada con `authorization_denied`: `LinkRules` usaba la política con `session_active`, y la cola no tiene sesión. Ver la fila de `Module.php`.
5. El POST del canje daba 403 por `Origin: null` (ver `CartPage.php`).
6. La API de REST exige `Idempotency-Key` en los POST: el guion de la demo no la enviaba.

## Lo que quedó sin hacer o con riesgo

- No hay suite `SALE07`.
- `customer.css` no tiene fuente `.scss`; si `lint:css-build` lo exige, hay que crearla. La página de revisión se ve sin diseño propio (tipografía y tabla básicas).
- No se probó el pago ni la creación del pedido real desde el enlace (la instrucción era no pagar). `BindOrder`/`WooOrders` se conectan y se prueban en SALE04 con dobles; con WordPress real solo se probó el descuento de stock.
- `recover_stale()` se engancha a `periodic()` pero no se ejecutó contra datos reales.
- La paridad con el chat apagado se prueba por estructura (no se registra nada) y por `tests/order-stock-reuse.php`; no hay una corrida completa de checkout en el sitio con el chat apagado.

## Datos creados en la base local

- Varias conversaciones web de prueba (≈7 hilos «Hola, ¿tienen super cica toner?») con sus mensajes, trabajos, cotizaciones (`carts`/`lines`), enlaces (`links`) y filas de `redeem` de las corridas de la demo. El hilo de la última corrida quedó con la usuaria administradora (id 2) como titular y el enlace `applied`.
- Hilos anteriores de otras pruebas (CON02 y similares) no se tocaron.
- Tabla nueva `wp_bsc_chat_redeem` instalada con la migración 017.
- **Pedidos reales: ninguno.** `tests/order-stock-reuse.php` crea y borra sus pedidos y productos temporales. El carrito de WooCommerce de la clienta de la demo quedó con 1 «Super Cica Toner» en una sesión de navegador desechable.

## Integración del coordinador

**Verificación.** La ficha se hizo en modo rápido y solo en local, así que la verificó el coordinador y no un revisor independiente. La suite completa corrió en un worktree.

**Ficha ampliada** para incluir:
- `RedeemLinks`
- `CartRoute`
- `CartPage`: se acepta `Origin: null` solo si llega con `Sec-Fetch-Site: same-origin`.
- las pruebas SALE04 y WEB05
- la prueba del tema `order-stock-reuse.php`

**Antes de producción**
- Revisión especializada de:
  - el arreglo de stock del tema;
  - la regla de entrega laxa en la cola;
  - `Origin: null`;
  - que `Sales_replace` no exija hilo `human`.
- Darle a `customer.css` una fuente SCSS.
- Probar un pago real de punta a punta.
