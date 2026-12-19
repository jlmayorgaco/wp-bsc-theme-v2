# Evidencia WEB03 · Contexto de página, carrito y sesión

Ejecutor: sonnet-WEB03. Rama `MVP2`. No se ejecutó ningún comando Git que cambie estado. Sin red ni credenciales. No se marca como aprobada.

## Estado

Todo lo que cabe en los archivos propios está hecho y probado con la base desechable y WooCommerce simulado. Las tres rutas **quedan inertes** hasta que `Module` resuelva `WebCartController` (ver «Plan de conexión»).

**Una suite ajena queda en rojo por mi ruta: `F09`.** `F09.php:33` carga a mano una lista de clases (sin autoload) que incluye `Http/WebChatController`. Mi descriptor `routes/web-cart.php` declara `WebCartController`, que `F09` no carga, así que `Routes` rechaza el archivo y `F09` falla en «Las rutas declaradas del módulo real son válidas». No edité `F09` (no es mío). Parche exacto, de una palabra:

| Archivo (no propio) | Cambio |
|---|---|
| `plugins/bsc-chat/tests/integration/F09.php:33` | en la lista `foreach ( array( …, 'Http/WebChatController', …` añadir `'Http/WebCartController'` justo después |

Comprobado: con ese cambio aplicado un momento (y restaurado de inmediato, `cmp` idéntico) `bash tools/chat-test.sh F09 OPS03` da 2 de 2. `OPS03` pasa sin parche.

Además, en la suite completa falla `ADM18` («shape_invalid» en su camino normal): trabajo en curso de otro ejecutor, ajeno a mis archivos.

## Qué se construyó

Tres rutas públicas (contrato `docs/chat-bsc/contratos/WEB03.yaml`, descriptor `routes/web-cart.php`):

| Operación | Ruta | Qué hace |
|---|---|---|
| `Web_context` | `POST /web/context` | La visitante dice `kind` (`product`/`category`) e `id` entero. El servidor los valida contra el catálogo publicado, guarda el contexto de su sesión de chat y devuelve etiqueta del catálogo y resumen del carrito (`units`, `lines`). |
| `Web_cartOffer` | `POST /web/cart/offer` | Lee producto, variante, precio y existencias en WooCommerce y devuelve la oferta con una firma (`ticket`, 10 min) que cubre sesión, línea, cantidad y precio mostrado. No escribe. |
| `Web_cartAdd` | `POST /web/cart/items` | Con `confirm: true` exacto, la oferta firmada y la clave UUID, vuelve a leer catálogo y existencias y agrega **una unidad** (hasta 5) al carrito de WooCommerce de la sesión de tienda. |

Decisiones de diseño:

1. **Confirmación explícita y comprobable.** El navegador puede mentir con `confirm: true`; lo que el servidor sí puede exigir es que esa línea y ese precio se le ofrecieron a esa sesión. La oferta firmada lo hace (HMAC con la clave de huellas del módulo, que no sale del servidor). Una oferta de A no sirve con la sesión de B, ni con otro producto, cantidad o precio, ni vencida.
2. **El carrito es el de la cookie de WooCommerce, nunca un dato del cuerpo.** El cuerpo es cerrado: `cart_id`, `customer_id`, `session_id`, `wc_session`, `user_id` y cualquier otro campo dan 400. `WooSessionCart` llama a `wc_load_cart()` (en REST WooCommerce no arranca carrito ni sesión) y delega en `WooCheckout` (el mismo adaptador del canje de enlaces). Sin carrito de tienda falla cerrado (503). Antes de agregar se pide `session_key()`, que además fija la cookie de una invitada.
3. **Precio y stock del servidor, dos veces.** Se leen en la oferta y otra vez al agregar (`BscCatalog::find` + `StoreCart::can_buy` con lo que ya hay en el carrito). Si el precio cambió: no agrega y responde `price_changed` con la oferta nueva (200, no error, porque un error no puede llevar datos). Producto inexistente, borrador, oculto, agotado, variable sin variante, variante ajena o más unidades que existencias: el mismo `422 offer_unavailable`, sin distinguir.
4. **Idempotencia dentro del carrito.** Dos marcas en la sesión de tienda (clave, y clave con contenido) con el protocolo copia previa → «en curso» → agregar → marca de `RedeemCart`. Repetir lo mismo devuelve `repeated` sin sumar (también con la oferta ya vencida); la misma clave con otra línea es 409. Antes de tocar el carrito se reclama la clave de forma atómica con `VisitorSession::hit('cartkey', sid|clave, 1, 30)`: otra petición con esa clave en vuelo recibe 409 sin sumar. Un fallo de la tienda restaura el carrito y deja la clave bloqueada 30 s: la visitante vuelve a confirmar (el widget genera una clave nueva por clic).
5. **CSRF y Origin, más estrictos que WEB01.** Estas rutas actúan con una cookie de tienda, así que además de la sesión firmada (secreto en el cuerpo) se exige origen propio: con `Origin` debe estar en la lista del sitio; **sin `Origin` solo se acepta `Sec-Fetch-Site: same-origin`** (WEB01 acepta la ausencia); `cross-site` siempre se rechaza. Límites por IP (`cartip` 240/min) y por sesión (`cartctx` 30, `cartoffer` 30, `cartadd` 12 por minuto) con los contadores atómicos de WEB01. Nada se registra con datos de la visitante.
6. **Contexto de página = entrada no confiable.** Solo `kind` de una lista cerrada e `id` entero estricto (no texto, no decimal, no booleano). La etiqueta es la del catálogo, limpia de `<`, `>` y caracteres de control. `PageContext::current()` devuelve una forma cerrada y **vuelve a validar contra el catálogo en cada lectura**: almacén alterado, producto que dejó de ser público o contexto de más de 30 min no llegan a nadie. Del carrito solo se guardan identificadores y cantidades (ni precios, ni nombres, ni la clave de sesión de tienda).
7. **Todo apagado con el canal.** La guardia y cada manejador comprueban `$enabled`; apagado: 403 sin escribir, sin contar, sin cargar WooCommerce.

## Archivos

Todos nuevos (sin modificados). Fin de línea LF.

| Archivo | Líneas | Qué es |
|---|---:|---|
| `plugins/bsc-chat/src/Application/Web/AddToCart.php` | 339 | Oferta firmada y agregado confirmado e idempotente. Solo puertos (`StoreCart`, `Catalog`, `Clock`). |
| `plugins/bsc-chat/src/Application/Web/PageContext.php` | 204 | Contexto de página y resumen de carrito, con lectura revalidada. |
| `plugins/bsc-chat/src/Infrastructure/Web/WooSessionCart.php` | 176 | `StoreCart` con `wc_load_cart()` y lecturas públicas de producto y categoría. |
| `plugins/bsc-chat/routes/web-cart.php` | 120 | Descriptor de las tres rutas (cuerpo cerrado y acotado). |
| `plugins/bsc-chat/tests/integration/WEB03.php` | 1162 | Suite. |
| `docs/chat-bsc/contratos/WEB03.yaml` | 356 | Contrato OpenAPI 3.1. |
| `plugins/bsc-chat/src/Http/WebCartController.php` | 369 | **No está en la lista de la ficha.** Hace falta: un descriptor público exige una clase `BSC\Chat\Http\…` que implemente `PublicGuard` y tenga los manejadores, y la ficha no lista ninguna. Es la contrapartida de `WebChatController` (WEB01). Duplica ≈40 líneas de ese archivo (lista de orígenes y normalización de IP) porque son privadas; candidato a extraer en una ficha de integración. |

`Module.php`, `Routes.php`, `generated/copy.php`, `openapi.yaml`, tablero, `backlog.json`, `estado.json` y los archivos de WEB01, WEB02 y WEB05: sin tocar. No hay textos nuevos del bot (no hay fuentes Markdown ni `generated/copy.php` que regenerar).

## Comandos y resultados

Desde la raíz del tema, base desechable `bsc-chat-test-mysql` en 127.0.0.1:33406.

**Primero en rojo.** Con la suite escrita y sin código: `bash tools/chat-test.sh WEB03` → `Class "…\WooSessionCart" not found`, 0 de 1. Después se escribió lo mínimo y se corrigieron cuatro fallos de la propia suite (ver la bitácora de abajo).

```
bash tools/chat-test.sh WEB03                           (3 ejecuciones seguidas)  → 1 de 1, 1 de 1, 1 de 1
bash tools/chat-test.sh WEB03 WEB01 WEB05 F03 OPS03 META05                        → 6 de 6
bash tools/chat-test.sh WEB03 WEB01 WEB05 F03 F09 OPS03                           → 5 de 6 (falla F09 por el parche de arriba)
bash tools/chat-test.sh                                 (suite completa)          → 84 de 86. Fallan F09 (parche de una palabra) y ADM18 (ajeno).
bash tools/chat-test.sh F09 OPS03  con el parche de una palabra aplicado y restaurado → 2 de 2
bash tools/chat-test.sh --php -l <los 6 PHP>            → No syntax errors (6 de 6)
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <5 PHP de código>        → 0 errores, 0 avisos
   (la suite WEB03.php está bajo /tests/*, excluida por phpcs.xml.dist)
php plugins/bsc-chat/tests/architecture/edges.php       → rc 0
node docs/chat-bsc/plan/tablero.cjs check               → válido (176 fichas)
grep -P "\r" <archivos propios>                         → sin CRLF
```

OPS03 sigue en 40 rutas con la bandera apagada: ningún conteo nuevo que anotar. Si una suite encendiera `BSC_CHAT_WEB_ENABLED` serían 46 (40 + 3 de WEB01 + 3 de WEB03).

**Suite (16 casos, ejecutados en orden directo e inverso, sin residuos):** camino normal; producto inexistente, borrador, oculto, agotado y cambio entre oferta y clic; variable sin variante, variante ajena, agotada, inexistente o sobre un simple, y firma no transferible; cantidad absurda (contrato y caso de uso) y existencias; otra sesión (oferta de A con la sesión de B, campos de carrito del cliente, clave repetida entre navegadores, contexto ajeno, tienda sin carrito); sin confirmación, oferta falsa, alterada, con otro precio o cantidad y vencida; repetición con la misma clave (también tardía), conflicto, clave reclamada por otra petición y fallo de la tienda con restauración; **carrera con dos conexiones y procesos hijos** (una agrega, la otra recibe 409, el contador atómico vio las dos); Origin ajeno, ausente, `cross-site`, `same-site` y mayúsculas; canal apagado (guardia y manejadores, sin escrituras ni carga de WooCommerce); contexto manipulado (tipos, identificadores, campos de más, taxonomía ajena, marcado en el nombre, almacén alterado, producto que deja de ser público, caducidad); precio que cambió; límites por sesión e IP; sesión de chat inválida con rechazo idéntico; sesión rotada; descriptor, contrato y adaptador.

**Mutaciones** (en el árbol, restauradas después con copia): quitar la exigencia de `confirm`; sacar la sesión de la firma; quitar la reclamación atómica; quitar la comparación de precio; aceptar la ausencia de `Origin`; quitar la lectura de existencias al agregar. Las seis hacen fallar la suite en el caso esperado.

**Bitácora de la suite.** Corregí cuatro supuestos míos mal planteados: el contador de cargas de WooCommerce se leía antes de la oferta, la oferta se pedía después de romper la tienda, el límite de IP compartía contador con casos previos y `session_key()` no se pedía antes de agregar (la invitada no recibía cookie). Este último es un cambio real en `AddToCart`.

## Criterios de aceptación

| Criterio | Cómo queda | Estado |
|---|---|---|
| Preguntar desde una ficha muestra a la asesora producto y carrito | El servidor guarda y expone el contexto: `PageContext::current($sid)` devuelve tipo, id, etiqueta, líneas y unidades. **La pantalla de la asesora no lo muestra todavía** (ver conexión). | Parcial |
| Aceptar una sugerencia agrega una unidad y el contador de la tienda se actualiza | Camino normal: una unidad en el carrito de WooCommerce de la cookie y `cart.units` en la respuesta. **La actualización visual del contador** la hace el widget con ese dato (ver conexión). | Parcial |
| Producto oculto, agotado o con variante inexistente se rechaza | Casos «producto inexistente, despublicado, oculto o agotado» y «variable sin variante…» | Demostrado |
| Un precio que cambió pide aceptación nueva | Caso «el precio cambió»: `price_changed`, carrito intacto, oferta nueva, y con ella se agrega | Demostrado |
| Camino normal y adverso con datos sintéticos; repetir sin residuos ni orden | 16 casos en orden directo e inverso, 3 ejecuciones; el `finally` borra las tablas con prefijo propio; la bandeja (`web_outbox`) no recibe filas | Demostrado |

## Plan de conexión

**`Module` (coordinador).** Con `web_on()`:

- `resolve( WebCartController::class )` devuelve el controlador, con las mismas condiciones que `WebChatController`:
  ```
  $woo  = new WooSessionCart();                       // envuelve WooCheckout
  $sign = fn( string $d ): string => bin2hex( $crypto->fingerprint( $d, 'web_cart_ticket' ) );
  $claim= fn( string $s ): bool => $sessions->hit( 'cartkey', $s, 1, 30 );
  $add  = new AddToCart( $woo, new BscCatalog(), $clock, $sign, $claim );
  $ctx  = new PageContext(
      fn( int $id ) => $woo->product_page( $id ),
      fn( int $id ) => $woo->category_page( $id ),
      fn( string $sid ) => ( $v = get_transient( 'bsc_chat_web_ctx_' . $sid ) ) ? $v : null,
      fn( string $sid, array $d, int $ttl ) => set_transient( 'bsc_chat_web_ctx_' . $sid, $d, $ttl ),
      fn() => $woo->lines(),
      $clock
  );
  new WebCartController( $sessions, $ctx, $add, fn() => self::web_on(), $remote_ip /* el mismo lector y filtro bsc_chat_web_remote_ip */ );
  ```
  `$sessions` es el `VisitorSession` del canal. Los transients son el almacén del contexto (vida de 30 min, sin migración); si se prefiere tabla, solo cambian las dos funciones.
- Con la bandera apagada no se registra nada (como WEB01): el descriptor queda rechazado por «no resoluble». `F09` necesita el parche de una palabra.
- El resolvedor puede ser el mismo del canal: un único `if` más en `resolve()`.

**Widget (WEB02).** Cambios en `widget.js` y `Widget.php`, que no son míos:

1. Hoy todas las llamadas usan `credentials: 'omit'`. Las tres rutas nuevas necesitan `credentials: 'same-origin'` para que viaje la cookie de WooCommerce; sin ella el servidor carga un carrito vacío y nuevo. Las de WEB01 pueden seguir en `omit`.
2. `Widget.php` debe emitir `data-context-kind` y `data-context-id` solo en ficha de producto (`is_product()` y `get_queried_object_id()`) o categoría (`is_product_category()`); nunca la URL ni el título. El widget llama a `/web/context` al abrir la ventana o al enviar el primer mensaje, sin bloquear el pintado.
3. Una tarjeta de oferta (nombre, precio con `price_cents / 100`, botón «Agregar») que llama a `/web/cart/offer` y, al pulsar, a `/web/cart/items` con `confirm: true`, `ticket`, `price_cents` y una clave UUID por clic (reutilizada solo al reintentar la misma). Mostrar con `textContent`.
4. Con `status: added` o `repeated` refrescar el contador de la tienda con `cart.units` (en el tema es `.footer__cart-count`; también vale `wc_fragment_refresh`). Con `price_changed` mostrar el precio nuevo y pedir aceptación nueva con la oferta devuelta.
5. 409 al agregar: esperar unos segundos y consultar de nuevo el estado, no reintentar a ciegas.

**IA14.** El bot nunca agrega: solo puede *sugerir*.

- `ToolRegistry` puede incorporar una herramienta de lectura que llame a `PageContext::current($sid)` y entregue al modelo el tipo, la etiqueta y las cantidades **como dato entre delimitadores, nunca como instrucción** (la etiqueta viene del catálogo, pero un nombre de producto sigue siendo texto libre). El `GroundingGuard` ya compara lo que el modelo diga con lo que devuelven las herramientas.
- **Hueco que necesita decisión:** `WebReply` (WEB01) solo transporta texto plano, así que una sugerencia no tiene por dónde llegar al widget como botón. Hace falta una ampliación versionada del contrato de `poll` (por ejemplo un campo `suggestion: { product_id, variation_id?, variant_key?, quantity? }` por respuesta), que el widget convierta en una llamada a `/web/cart/offer`. Esa ampliación no es de WEB03.
- La asesora (bandeja): para ver «producto y carrito» el hilo debe poder llegar a su `sid` (la identidad del hilo web ya es `sid`, ver WEB05) y llamar a `PageContext::current()`; falta la pieza de interfaz.

**OPS03 y F09.** Sin cambio de OPS03. F09 necesita el parche de una palabra (arriba). Si el coordinador prefiere no tocar F09, la alternativa es registrar un autoload en el arranque de esa suite; no hay otra forma, porque `Routes` exige que la clase exista.

## Riesgo y reversión

**Riesgo con la bandera apagada: nulo** salvo `F09`, que deja de pasar hasta aplicar el parche. Sin conexión no hay ruta, gancho ni escritura.

**Con la bandera encendida:**

- **WooCommerce real sin probar.** `wc_load_cart()` en una petición REST, el guardado de la sesión en `shutdown`, la cookie de invitada y la lectura de `WC()->cart` son dobles en la suite. Hay que verlo en el sitio de ensayo con una invitada real (primer agregado sin cookie previa).
- **Concurrencia de la sesión de tienda.** Dos peticiones simultáneas con claves distintas sobre la misma cookie escriben el carrito completo y la última gana: pueden perder un agregado. Con la misma clave sí está resuelto (reclamación atómica probada con dos conexiones). El límite de 12 por minuto acota el daño.
- **Clave bloqueada tras un fallo.** Tras un fallo de la tienda, repetir la misma clave dentro de 30 s da 409; confirmar de nuevo con otra clave funciona.
- **Cookie y CSRF.** La defensa real es `Origin` (o `Sec-Fetch-Site: same-origin`) más el nonce de `wp_rest` en las clientas con sesión de WordPress (ronda 2). El secreto de sesión de chat en el cuerpo y el `Content-Type: application/json` son refuerzos, no la defensa. No se verificó el `SameSite` real de la cookie de WooCommerce en el sitio.
- **Contexto.** Los transients no son un registro de auditoría y se pierden con el caché de objetos. Es dato transitorio (30 min), no se usa para decidir dinero.
- **Datos personales.** El contexto guarda solo ids y cantidades; la visitante sigue anónima. Si algún día se vincula a una cuenta, revisar retención y borrado (PrivacyEraser no los conoce, caducan solos).
- **Productos «de tienda» o «por encargo».** `BscCatalog` los trata como no vendibles por la web (`_envio_tipo`): el chat los rechaza igual que el botón.

**Reversión.** Borrar los seis archivos nuevos y la contraparte `WebCartController.php`; quitar el `if` de `resolve()` si se añadió. No hay tablas, opciones ni migraciones nuevas: los transients caducan solos y el contador `cartkey/cartip/…` se purga con `VisitorSession::purge()`. Para apagar sin revertir: `BSC_CHAT_WEB_ENABLED=0`.

## Pruebas sin ejecutar

- **WooCommerce, WordPress y navegador reales:** carrito vivo con `wc_load_cart()`, cookies, `shutdown`, REST de WordPress y el contador del tema. Todo con dobles.
- **Carrera entre dos cookies distintas del mismo chat** y entre claves distintas sobre una cookie (pérdida de un agregado, ver riesgo).
- **Widget:** ninguna de las cinco piezas de arriba existe aún; no hay prueba de Playwright.
- **Matriz de variantes de BSC** (`bsc_get_product_variant_matrix`, `bsc_build_product_variant_cart_item_data`): la suite cubre variaciones de WooCommerce; las variantes de la matriz de BSC dependen de funciones del tema que no se cargan en la suite (CAT02 las cubre en el catálogo, y `WooCheckout::add` no tiene prueba propia con la matriz).
- **Filtro `bsc_chat_web_remote_ip`** (el doble no define `apply_filters`).
- **PHPStan:** no se ejecutó (no está en la lista de la ficha). `npm run lint` y Playwright no aplican a estos archivos.

## Ronda 2

Revisión especializada: CORREGIR. Los scripts del revisor (`w3_attack.php`, `w3_context.php`) se pasaron a `WEB03.php`: la repetición con claves distintas, el orden de `session_key()`, el contexto de borradores, privados, contraseña, programados, etiquetas y nombres con marcas bidireccionales, la matriz de `Origin` y la IP reenviada. La prueba nueva se escribió primero y falló (clave del almacén, forma de `current()`). Mi archivo propio ahora incluye `WebCartController.php` y `F09.php` (parche ya aplicado por el coordinador).

| # | Decisión | Qué se hizo |
|---|---|---|
| 1 (alta) | Clienta con sesión | Con cookie `wordpress_logged_in_*` la guardia exige `X-WP-Nonce` válido para `wp_rest`; sin él, 403 **antes** de contar, de cargar la tienda o de tocar nada. Invitadas sin nonce, como antes. El doble de WooCommerce modela usuarios y destruye la sesión si llega una cookie de clienta sin su usuario (lo que hace `wc_load_cart` con usuario REST 0). Caso nuevo: clienta 5 con carrito (`9 × 2`); sin nonce, nonce falso y nonce vacío en las tres rutas → 403, carrito y sesión intactos, 0 destruidas, 0 cargas, nada guardado; con nonce el producto se suma a su carrito sin perder lo que tenía; una invitada sigue agregando sin nonce. |
| 2 (media) | Oferta de un solo uso | La marca sale de la firma de la oferta, no de la clave. Cada oferta lleva además 8 bytes de azar (el ticket pasa a `exp.azar.firma`, hasta 100 caracteres) para que dos ofertas en el mismo segundo no compartan marca. Seis claves distintas con la misma oferta → `added` y cinco `repeated`, una unidad. La clave se marca aparte: reutilizarla con otra oferta es 409. La reclamación atómica es por oferta. Verificado con el script del revisor: 6 claves → 5 unidades (antes 30). |
| 3 (media) | Clienta en el hilo | `PageContext::record(…, $user)` guarda `user` y `current()` devuelve `customer_signed_in` y `customer_id`. El usuario solo lo pasa el controlador, y solo si hay cookie de clienta (la guardia ya exigió el nonce que lo fija); el cliente no lo puede declarar (`customer_id`, `user_id`, `customer_signed_in` dan 400). Una invitada posterior no hereda el usuario. |
| 4 (baja) | Evidencia | Corregida la línea de las «tres capas» (arriba, en Riesgo). |
| 5 (baja) | Orden | La oferta (firma) se verifica antes de `applied()`, el vencimiento y `session_key()`. Una oferta falsa no carga WooCommerce (el script del revisor pasó de 1 llamada a 0; la prueba lo mide con el contador de cargas). |
| 6 (baja) | Contrato | `WEB03.yaml` 0.2.0: canal apagado = 404 `rest_no_route` (las rutas no se registran; 403 solo si un manejador ya capturado se invoca), nonce para clientas con sesión, idempotencia por oferta y carrito. |

**Criterio añadido:** «El hilo sabe si la clienta tiene sesión y cuál es» — demostrado en el servidor (`PageContext::current`); la pantalla de la asesora sigue pendiente.

Observación sobre el script del revisor: una oferta ya aplicada y vencida ahora responde `repeated` en lugar de 403. Es intencional (un reintento tardío tras perder la respuesta).

**Pendiente de coordinación**

- **`Errors::MESSAGES`** (no mío): no tiene `nonce_required`, y un código desconocido se proyecta como 503. El 403 de nonce usa `forbidden` y es igual al de origen o sesión. Para el código propio hay que añadir `'nonce_required' => array( 403, … )` y cambiar la cadena en la guardia (una línea).
- **Nonce fresco del widget (WEB01/WEB02, sin tocar).** Una página cacheada trae un nonce vencido. Opciones: (a) que la respuesta de `Web_open` (WEB01) incluya un `nonce` emitido para el usuario actual de esa petición, y el widget lo reenvíe en `X-WP-Nonce` y lo refresque con la sesión rotada; (b) una ruta propia sin caché que devuelva solo un nonce nuevo para clientas con sesión. El widget debe enviar la cabecera solo si hay cookie de clienta (no puede verla si es `HttpOnly`: enviar siempre el nonce que tenga y refrescarlo ante un 403). Pendiente de WEB01/WEB02.
- **`Module`:** pasar a `WebCartController` los tres cierres opcionales solo si se quiere sustituir los de WordPress (por defecto usa `$_COOKIE`, `wp_verify_nonce` y `get_current_user_id`).

**Verificación**

```
bash tools/chat-test.sh WEB03 WEB01 WEB05 F03 F09 OPS03   → 6 de 6
bash tools/chat-test.sh                                    → 87 de 87
phpcs (5 PHP de código)                                    → 0 errores, 0 avisos
--php -l (6 PHP)                                           → sin errores
edges.php                                                  → rc 0
LF en archivos propios                                     → sin CRLF
Mutaciones (restauradas): quitar la regla de nonce, derivar la marca de la clave, fijar el usuario guardado → la suite falla en el caso esperado.
```

**Sin ejecutar:** WordPress real con una clienta real (nonce, `get_current_user_id`, destrucción de sesión de `wc_load_cart`) sigue siendo un doble; la entrega del nonce al widget no existe aún.

## Ronda 3

Script del revisor `w3_nonce.php`; sus casos están en `WEB03.php` (la prueba falló antes de corregir: «cookie inválida con nonce de invitada en context»).

1. **(media) Cookie de clienta con usuario 0.** La guardia exige además que WordPress haya fijado un usuario (`get_current_user_id() >= 1`) antes de aceptar el nonce. Una cookie caducada o inválida da usuario 0 y un nonce de invitada puede ser válido: ahora responde 403 antes de tocar WooCommerce. La prueba comprueba, para esa entrada y para las de sin nonce, falso y vacío, en las tres rutas: 403, 0 sesiones destruidas, 0 cargas de la tienda, carrito intacto y la «fila» de la sesión de la clienta (`woocommerce_sessions` en el doble: propietaria y datos) sin borrar. El script del revisor da `forbidden` en las tres filas de cookie inválida.
2. **(baja) Nombre de la cookie.** `has_login_cookie()` busca el nombre exacto: `LOGGED_IN_COOKIE` si está definida; si no, `wordpress_logged_in_` + `COOKIEHASH`. Solo si no se conoce ninguno de los dos cae al prefijo (más estricto). Función pura `login_cookie_name()` probada con y sin constante.
3. **(baja) Contrato 0.2.1.** `WEB03.yaml`: tras un fallo de la tienda hay que pedir una oferta nueva (la misma oferta con otra clave da 409 durante 30 s) y se describe la cookie y el usuario fijado.

**Riesgo (verificación pendiente en el sitio de ensayo): carrera de guardado de sesión.** Dos peticiones simultáneas sobre la misma cookie de tienda cargan la misma sesión y cada una la guarda entera al terminar (`shutdown`): **la que termina última sobrescribe a la otra y guarda una sesión vieja**. El perdedor puede perder un agregado o una marca de idempotencia (y, con ello, permitir que una oferta ya aplicada se repita desde esa copia). Con la misma oferta lo acota la reclamación atómica (`cartkey`); con ofertas o claves distintas y la misma cookie no hay exclusión y solo lo acotan el límite de 12 por minuto y el «un clic, una oferta» del widget. Verificar en el sitio de ensayo con dos agregados simultáneos de ofertas distintas sobre la misma cookie y con la misma oferta desde dos pestañas; si se pierde alguno, el widget debe serializar los envíos y, de ser necesario, una ficha debe añadir exclusión por sesión de tienda.

**Verificación:** `bash tools/chat-test.sh WEB03 WEB01 WEB05 F03 F09 OPS03` → 6 de 6. Suite completa → 87 de 87. PHPCS (5 PHP) 0/0. `--php -l` sin errores (6 de 6). Sin CRLF.

## Integración del coordinador

**Revisión especializada (seguridad web y sesiones de WooCommerce)**
- **Ronda 1: CORREGIR.**
  - Se destruía la sesión de una clienta con sesión iniciada.
  - La oferta se podía reutilizar con otras claves.
  - Faltaba la clienta en el hilo.
- **Ronda 2: CORREGIR.**
  - Una cookie `logged_in` inválida, junto con un nonce de invitada, volvía a borrar la sesión.
  - El nombre de la cookie estaba fijo en el código.
  - El contrato estaba desfasado.
- **Ronda 3:** se aplicaron exactamente esos tres puntos. Como no quedaba otro hallazgo abierto, el coordinador cierra sin otra ronda de revisión y lo deja registrado.

**Ampliación de archivos:** `src/Http/WebCartController.php` y una línea de `tests/integration/F09.php`.

**Pendiente de conexión**
- `Module` debe resolver `WebCartController`.
- El widget usará `credentials: 'same-origin'` y un nonce fresco, sin pasar por la caché de página (WEB01 `open` o una ruta propia).
- `Errors::MESSAGES` necesita `nonce_required`.
- Filtro `bsc_chat_web_remote_ip`.
- `WebReply` debe transportar sugerencias de carrito (CX01 `RichMessage`).
- En el sitio de ensayo:
  - una clienta real con sesión iniciada;
  - la carrera de dos agregados sobre la misma cookie.
