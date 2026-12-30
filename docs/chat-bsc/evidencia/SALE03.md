# SALE03 · Canje seguro en el navegador de la tienda

Estado: ronda de corrección tras la revisión (veredicto CORREGIR) entregada para nueva revisión especializada (dinero y carrito). No está marcado como aprobado. Certificado solo con dobles en memoria.

## Resumen

El enlace que SALE02 entrega al cliente (`<base>/<token de 64 hex>`) ahora tiene un destino con tres garantías:

1. GET solo muestra una revisión. No reclama el enlace, no escribe en base de datos y no toca el carrito.
2. Solo un POST con desafío de sesión (derivado con HMAC del identificador de sesión de tienda y una sal del servidor), origen comprobado y huella de lo visto agrega al carrito.
3. El canje es atómico y de un solo uso (`shared` a `claimed` a `applied`). La misma sesión recupera el resultado en un doble clic o segunda pestaña. Otra sesión recibe la misma respuesta genérica que un enlace inexistente o vencido.

Precio y disponibilidad se releen del catálogo de WooCommerce en cada revisión y justo antes de reclamar. Cada revisión produce una huella (enlace, líneas, precio actual, disponibilidad y carrito existente). El POST solo procede si la huella enviada coincide con la actual. Si algo cambió, se devuelve la revisión con el precio cotizado tachado y el actual, y la persona debe aceptar de nuevo. Un carrito existente no se pisa: se muestra aparte y se exige elegir `merge` o `keep`. El stock se valida sobre el total combinado. Si la aplicación falla a mitad, se restaura el carrito previo y se libera el reclamo. Un reclamo huérfano (caída del proceso) lo recupera solo la misma sesión tras 60 s. Antes del primer `add` se escribe un marcador «en curso» con la copia previa del carrito (`StoreCart::begin`); la recuperación restaura esa copia y vuelve a aplicar, así que las líneas ya agregadas no se duplican.

Decisión sobre el token: el GET llega por la ruta que ya fija SALE02 (token en la ruta, no en fragmento). La página responde con `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex` y CSP restrictiva. El formulario envía el token en el cuerpo POST a una URL limpia (sin token), y el éxito redirige 303 al checkout, también limpio. Quedó sin usar el fragmento `#` de API.md; ver pendientes.

## Archivos

Propios de la ficha, nuevos:

- `plugins/bsc-chat/src/Application/Sales/RedeemCart.php`
- `plugins/bsc-chat/src/Http/CartPage.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php`
- `plugins/bsc-chat/views/cart-review.php`
- `plugins/bsc-chat/assets/css/customer.css` (CSS plano; no existe fuente Sass ni mapa)
- `plugins/bsc-chat/tests/integration/SALE03.php`

Fuera de la lista de la ficha (cuatro piezas de contrato imprescindibles que la ficha no asigna; todas nuevas y aditivas, sin editar ningún archivo existente; el coordinador debe confirmarlas):

- `plugins/bsc-chat/src/Ports/RedeemLinks.php` (lectura por digest, `claim`, `complete`, `release`)
- `plugins/bsc-chat/src/Ports/StoreCart.php` (carrito Woo de la sesión)
- `plugins/bsc-chat/src/Domain/Sales/RedeemableLink.php`
- `plugins/bsc-chat/src/Domain/Sales/Redemption.php`

No se modificó `Routes.php`, `Menu.php`, `Assets.php`, `Schema.php` ni ningún archivo existente. Tampoco `CheckoutStore.php`, `LinkController.php` ni los casos de uso de SALE02.

## Ronda de corrección

| Hallazgo | Cambio | Prueba |
|---|---|---|
| H1 clave vacía | `RedeemCart` devuelve `UNAVAILABLE` sin clave. `CartPage` ya no recibe un cierre propio: usa `StoreCart::session_key()` (única fuente) y responde 404 genérico, idéntico al de enlace inválido, antes del limitador, el desafío y el GET/POST. Si la tienda lanza, también falla en cerrado. | `usecase_empty_session_key`, `page_empty_session_key_fails_closed` |
| H2 `APPLIED` en GET | La vista tiene rama `APPLIED` con mensaje y enlace «Ir al pago» al checkout limpio (sin token ni formulario). La página responde 200. | `page_get_applied_shows_checkout` |
| H3 copia y restauración | La copia (`snapshot`) y el marcador previo se leen antes de reclamar, dentro de un `try`: si fallan, `FAILED` sin reclamo. Tras reclamar, `roll_back` restaura y libera; si `restore` o `release` lanzan, el reclamo queda `claimed` (revisión explícita, recuperable tras 60 s) y se devuelve `FAILED`. | `snapshot_throws_nothing_claimed`, `restore_throws_stays_claimed`, `restore_throws_then_recovered_no_duplicates` |
| H4 precio en la última lectura | La relectura previa al reclamo reconstruye la revisión completa (precio incluido) y compara la huella con la aceptada. Si difiere o hay bloqueo, devuelve esa revisión sin reclamar. | `last_read_price_change_returns_review` |
| H5 reclamo huérfano | Puerto `StoreCart::begin/pending`: marcador «en curso» con la copia previa, persistido antes del primer `add` (`WooCheckout` llama `save_data()` de la sesión). La recuperación restaura esa copia y reaplica. `mark_applied` lo borra. | `orphan_with_partial_lines_not_duplicated`, `orphan_within_window_busy`, `restore_throws_then_recovered_no_duplicates` |
| H6 origen | Con `Origin` se exige igualdad exacta con el origen de `page_url` (esquema, host, puerto; el parámetro `host` desapareció). `same-site` sin `Origin` se rechaza. La ausencia total de cabeceras se mantiene aceptada: solo protege el desafío HMAC de sesión (navegadores sin `Origin` ni `Sec-Fetch-Site`). | `origin_exact_required`, `same_site_without_origin_blocked`, `exact_origin_accepted`, `origin_checked`, `cross_site_blocked` |

Los cambios de puerto (`begin`, `pending`) y de constructor (`CartPage` recibe `StoreCart`, sin `host` ni cierre de sesión) son aditivos o internos; `Routes.php` aún no cablea esta página, así que no hay otros llamadores.

## Comandos y salida

```
$ bash tools/chat-test.sh SALE03 SALE02 SALE01 F03     (dos veces seguidas)
Pasaron 4 de 4.

$ bash tools/chat-test.sh --php -l <cada PHP tocado>      (archivos PHP tocados en esta ronda: RedeemCart, CartPage, WooCheckout, cart-review, StoreCart, SALE03)
No syntax errors detected   (todos)

$ bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <8 archivos de src y views>
sin errores ni avisos en los 5 archivos de src y views de esta ronda (la prueba SALE03.php no se lista como escaneada por el estándar del proyecto)

$ bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php
sin salida, código de salida 0
```

Prueba de mutación (copia en el directorio temporal; el árbol real no se tocó). Cada mutación hace fallar la suite:

| Mutación | Falla en |
|---|---|
| quitar la comprobación de huella | `price_change_shown` |
| desactivar el retorno idempotente | `double_click_idempotent` |
| ignorar `LOST` del reclamo | `race_loser_adds_nothing` |
| no restaurar el carrito tras el fallo | `partial_failure_rolls_back` |

## Criterios de aceptación

1. Previsualizador y recarga no consumen el enlace: `preview_has_no_effects` (tres GET, uno de otra sesión: 0 escrituras en el registro, 0 `add`, estado `shared`) y `get_no_effects` a nivel de página. Doble POST de la sesión ganadora aplica una vez: `double_click_idempotent` y `page_double_post_once` (2 `add` totales, no 4). Diferencias antes de aceptar: `price_change_shown`, `price_change_not_applied`, `price_change_accepted`, `second_change_requires_new_acceptance`, `cart_change_requires_review`.
2. Sesión distinta tras el canje: `other_session_cannot_reapply`, `other_session_preview_hidden`, `foreign_claim_blocked`. Enlace vencido: `expired_generic` (idéntico a desconocido, sin escrituras). Fallo parcial: `partial_failure_rolls_back` y `retry_after_failure` (carrito previo íntegro, enlace reutilizable). Carrera simultánea: `single_winner` y `race_loser_adds_nothing` (la otra sesión gana entre lectura y reclamo; la perdedora no agrega nada). Misma sesión en dos pestañas: `claimed_not_reapplied_in_flight` (BUSY, 0 `add`); recuperación de reclamo huérfano: `orphan_claim_recovered_once`, `recovered_then_idempotent`. Carrito previo: `existing_cart_not_overwritten`, `keep_leaves_cart_and_link`, `merge_sums_lines`, `combined_stock_checked`. Sin stock: `stock_blocks`, `unavailable_blocks` (no se reclama el enlace).
3. Camino normal y adverso con datos sintéticos; cada escenario construye su entorno con `sale03_env()` y el token aleatorio de la ejecución, sin estado compartido ni residuos, y la suite no escribe fuera de memoria. Se ejecutó dos veces seguidas con el mismo resultado. Además: CSRF obligatorio y atado a la sesión (`csrf_required`, `csrf_missing`, `csrf_bound_to_session`), origen (`origin_checked`, `cross_site_blocked`), limitador (`rate_limited`), error genérico idéntico para token mal formado y enlace ajeno (`generic_error_page`), redirección sin token (`redirect_clean`), cabeceras (`get_headers`), formulario hacia URL sin token (`form_posts_to_clean_url`), módulo apagado inerte (`module_off_inert`: 404 vacío antes de tocar nada).

## Lo no probado

- No hay WordPress ni WooCommerce en las suites. `WooCheckout` (usa `WC()->cart`, `WC()->session`, `add_to_cart`, `set_cart_contents`, `bsc_cart_item_has_enough_stock` y `bsc_build_product_variant_cart_item_data`) solo pasó sintaxis y estilo. Comprobar en un sitio real: cookie de sesión de invitado, rollback con `set_cart_contents`, línea matriz con `bsc_product_variant_key` y carrito persistente tras el POST.
- La atomicidad del reclamo se modela en memoria. Falta la implementación SQL de `RedeemLinks` (UPDATE condicional sobre `bsc_chat_links` con `state`, `used_at`, `session_key`) y su prueba con dos conexiones reales en la base desechable.
- No se verificó el desafío con una sesión de invitado real de Woo, ni la CSP frente a la plantilla del tema.
- No se ejecutó Playwright ni `npm run lint`; en esta ronda no se tocó el CSS (sin stylelint).
- `begin()` persiste con `WC()->session->save_data()`: comportamiento no comprobado con la sesión real de Woo. La restauración del marcador en recuperación descarta cambios que la persona hiciera en el carrito entre la caída y el reintento.

## Integración pendiente

1. Implementar `RedeemLinks` en `Infrastructure/Db` (nuevo archivo; no existía en la lista de ningún ticket) con `find` por `UNHEX(sha256(token))` sin bloqueo y `claim`/`complete`/`release` con UPDATE condicional. El estado `claimed` y el marcador de sesión usan `state`, `session_key` y `used_at` ya presentes en `bsc_chat_links` (sin migración nueva). Prueba de dos conexiones.
2. Registrar la ruta pública (`<base>/<token>` GET y POST limpio) y los servicios en `Module`/`Routes`, con `enabled` atado al interruptor del módulo, y encolar `customer.css` en esa página. Esos archivos no son de este ticket.
   Propuesta corregida (H8): la sesión del reclamo NO va en `bsc_chat_links.session_key`. SALE02 ya usa esa columna como vínculo de contexto (`CheckoutStore.php:121,140,210`), así que escribirla chocaría. Se añade una columna nueva (p. ej. `redeem_session` BINARY(32) NULL, más `claimed_at` para la ventana de 60 s) mediante migración compatible y reanudable, sin tocar `session_key`.
3. Decidir si se añade el fragmento `#` de API.md además de la ruta (requeriría un archivo JS).
4. Al pasar el estado de enlace a `applied`, enlazar con el estado del carrito `redeemed` (SALE04).

## Riesgos

- Dinero: el precio mostrado y el aceptado salen del catálogo Woo, pero el precio final, impuestos, envío y cupones los calcula Woo en el carrito y el checkout. Si cambian entre la revisión y el pago, el checkout muestra el total vigente.
- Fallo del proceso entre `mark_applied` y `complete`: el carrito queda aplicado y el reclamo `claimed`; se recupera al reintentar (marcador presente devuelve `APPLIED`). Si la sesión Woo no persiste (fallo en el cierre de la petición), el reintento tras 60 s restaura la copia previa si hay marcador «en curso» (H5) y vuelve a aplicar; sin ese marcador el carrito tampoco cambió.
- Un POST con cambios devuelve la revisión en la misma respuesta (sin patrón post-redirect-get), para no persistir el secreto en la URL ni en sesión; recargar reenvía el formulario, y es seguro por la huella.
- Origen: si el navegador no envía `Origin` ni `Sec-Fetch-Site` solo protege el desafío HMAC por sesión.
- La CSP `default-src 'none'` es estricta; si la página se renderiza dentro de la plantilla del tema con scripts propios, se debe ajustar.
- H7 (decisión pendiente del usuario, sin cambio): el token sigue en la ruta del GET, no en fragmento. Queda expuesto a registros de acceso del servidor y proxys; mitigado por cabeceras sin referer ni caché y por uso único ligado a sesión.
- Un enlace aplicado por una sesión cuyo carrito se vació después no se puede reaplicar (decisión conservadora); se debe pedir uno nuevo.

## Reversión

Eliminar los diez archivos nuevos listados arriba. No hay migraciones, opciones, hooks ni rutas registradas, así que no queda efecto en el checkout ni en el módulo apagado. SALE02 y sus pruebas no cambian.

## Integración del coordinador

- Segunda revisión: APTO (revisor-SALE03), con condición para el ticket que implemente `RedeemLinks` en SQL.
- **R1, requisito de la implementación SQL:** `claim` debe fijar un instante o nonce, y `release` y `complete` solo actúan si coincide. Sin eso, un POST de más de 60 s que falla tarde puede liberar el reclamo de la recuperación y dejar el mismo enlace aplicable en dos carritos (sin cobro ni reserva). Probar con dos conexiones reales.
- Observaciones abiertas, no bloqueantes: con marcador «en curso», calcular la revisión sobre la copia (evita el `blocked` espurio) y avisar de que el carrito volverá al estado previo; la tercera lectura de `RedeemCart.php:106-113` debería reutilizar las ofertas de la revisión final; `WooCheckout.php:131` no avisa si el manejador de sesión carece de `save_data`.
- H7 (token en la ruta del GET) pendiente de decisión del usuario.
- La pieza no está cableada: nada referencia `CartPage`, `RedeemCart`, `WooCheckout` ni `customer.css` fuera de las pruebas.
