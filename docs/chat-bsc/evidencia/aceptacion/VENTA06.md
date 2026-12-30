# VENTA06 · Enlace accionable seguro en el widget Web

Base: `4dddbac` (MVP2) con cambios sin confirmar de otras fichas de la tanda. Ejecutor: `sonnet-venta06`. Todo con dobles: MySQL desechable de `tools/chat-test.sh` y un navegador sin red externa. No se creó ningún pedido ni se escribió en la base de bsc.local.

## Resultado inicial (antes del cambio)

- `bash tools/chat-test.sh CX01`: pasa. `bsc-chat-web02.spec.js`: 45 de 45.
- El widget solo pintaba la entrega del enlace (`Enlace de compra BSC: https://…/<64 hex>`) como texto plano. No había botón, y el secreto quedaba en el DOM y en `sessionStorage`. Es el hallazgo «URL presentada como texto sin acción segura».

## Qué cambió

- **Ruta nueva** `POST /web/cart/checkout` (`Web_cartCheckout`), pública, con la misma guardia que las otras rutas del carrito (origen, nonce de clienta, sesión firmada, límite 20/min por sesión). Cuerpo cerrado: `session` y opcionales `confirm`, `key` (UUID) y `after`. No acepta dirección, host ni carrito.
- **`CheckoutAction`** (Application): sin `confirm` informa `none`, `ready` (con `expires_in`) o `revoked`, y nunca devuelve la dirección. Con `confirm: true` y la `key` del clic entrega la dirección una vez (`go`); la misma clave da `repeated`. La dirección sale solo de la bandeja de la propia sesión: la última entrega con la forma exacta `Enlace de compra BSC: <base HTTPS del servidor><64 hex>`. Vale 15 minutos desde la entrega y se revalida en cada petición con `RedeemCart::preview` (lectura, sin efectos): vencida, canjeada por otra sesión de tienda o retirada es `revoked`.
- **`WebCartController::checkout`** y cableado en `Module::web_cart_controller()`, solo con `BSC_CHAT_CHECKOUT_LINK` encendido y la clave del módulo. Sin eso la ruta responde 503.
- **`widget.js`**: botón «Ir al pago seguro» (un `<button>`, sin `href`); la entrega con la forma del enlace se muestra como «Te enviamos tu enlace de compra…» y su texto no se pinta ni se guarda. Al pulsar, pide la dirección con una clave nueva, la valida (`https`, mismo origen, sin credenciales, consulta ni fragmento, último tramo de 64 hex) y navega con `location.assign`. Doble clic: el botón se deshabilita en el primer clic y el servidor rechaza la clave repetida. Enlace revocado o vencido: se retira el botón, aviso «Escríbele a BSC en este chat y te enviamos uno nuevo» y el foco vuelve al cuadro de texto. Tras un error de red o 5xx el botón se libera y reintenta con otra clave. Un `nonce` vacío ya no se envía como cabecera.

Archivos tocados: `plugins/bsc-chat/assets/js/widget.js`, `src/Application/Web/CheckoutAction.php` (nuevo), `src/Http/WebCartController.php`, `tests/integration/VENTA06.php` (nuevo), `tests/e2e/smoke/bsc-chat-venta06.spec.js` (nuevo) y esta evidencia. Compartidos, con ediciones pequeñas por la ruta nueva: `src/Module.php` (cableado, +23 líneas), `routes/web-cart.php`, `docs/chat-bsc/contratos/WEB03.yaml` (v0.3.0), `docs/chat-bsc/contratos/registro.json`, `docs/chat-bsc/API.md`, `tests/fixtures/privacy/matrix.json`, y los recuentos de `tests/integration/WEB03.php` (3→4 rutas) y `QA07.php` (118→119 filas).

## Criterios

| Criterio | Esperado | Observado |
|---|---|---|
| 390×570, 1366×768 y 390×844: teclado y toque | Botón visible, ≥44 px, sin desborde, dentro de la ventana; Mayús+Tab desde el cuadro llega al botón y Enter navega; el toque activa una vez | Cumple en las tres medidas (e2e). Toque con `hasTouch`: una petición y una navegación |
| Enlace revocado explica cómo pedir otro | Sin botón, aviso accionable, foco al cuadro, un enlace nuevo reactiva | Cumple; también al agotarse `expires_in` (2 s en la prueba) |
| Texto arbitrario, `javascript:`, HTML, host ajeno | Texto inerte: sin `a`, `img`, `iframe` ni botón; `window.__pwned` sigue en 0 | Cumple. En servidor: 13 variantes (host ajeno, subdominio engañoso, http, credenciales, consulta, fragmento, mayúsculas, 63 hex, texto añadido) no producen acción ni consultan el registro |
| Acción de otra sesión | Inerte | La otra sesión recibe `none`; cadena de sesión alterada o inventada, 403 |
| Dirección del servidor hostil | El widget no navega | 9 destinos inválidos (host ajeno, http, `javascript:`, `data:`, datos personales en consulta, fragmento, credenciales, ruta relativa) no navegan, se avisa y el botón se libera con otra clave |
| Sin datos personales en la URL | Solo el secreto de 64 hex | La URL no lleva consulta ni fragmento (el widget lo exige) |
| Caduca | 15 min | A los 899 s `ready`, a los 900 s `revoked`; la clave no se gasta contra una acción vencida |
| Reutilización en otra sesión | Revalida | Canjeado por otra sesión de tienda: `revoked`; la sesión de tienda que lo reclamó puede continuar |
| Doble clic | Sin duplicado | Una petición con `confirm`, una navegación; misma clave: `repeated` sin dirección |
| Token fuera de telemetría | No en DOM, almacenamiento, consola ni URLs de solicitud | Verificado en e2e; el estado `ready` no lo lleva; errores 503 sin el motivo interno |
| Cero solicitudes a proveedores reales | 0 | Todo origen distinto del de la tienda se corta y se cuenta: 0 |

## Comandos y resultados

- `bash tools/chat-test.sh VENTA06`: pasa. Mutaciones comprobadas: sin la revalidación del registro y sin el tope de 15 min la prueba falla.
- `bash tools/chat-test.sh CX01 VENTA05 WEB01 WEB03 QA07 SEC05 F03 HTTP02`: 8 de 8.
- `playwright test bsc-chat-venta06.spec.js bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0`: 58 de 58 (13 de VENTA06 y 45 de WEB02). Una mutación en `safeTarget` (sin comprobar el origen) hace fallar la prueba del destino hostil.
- `node tools/check-chat-contracts.cjs --strict`: sin divergencias. `node docs/chat-bsc/plan/tablero.cjs check`: correcto. `git diff --check` sobre lo tocado: limpio. `php -l` de cada PHP tocado: sin errores.
- `node tools/check-chat-assets.cjs` falla por `app.js`/`app.css` sin recompilar de otras fichas (UX10); el widget no se compila.

## Límites sin verificar

- La prueba PHP sustituye el registro de canje por un doble con su misma regla; el comportamiento real de `RedeemCart::preview` lo cubre VENTA05. No se ejecutó contra WooCommerce real ni con sesión de tienda real.
- Búsqueda del enlace: de la respuesta más reciente hacia atrás, en páginas de 100 y hasta 1000 respuestas (`CheckoutAction::PAGES`). Un enlace más antiguo se trata como inexistente (`none`); nunca se entrega uno anterior por error.
- Estilo `bsc-web__action` compilado solo en una carpeta temporal para el e2e; falta que el coordinador recompile `assets/css/widget.css`. Captura a 390 px: `VENTA06-390x844.png`.
- Sin pruebas en navegador móvil real ni en WebKit.

## Ampliación: el secreto no sale por `/web/poll`

- `WebChannel::replies()` (lo que lee `/web/poll`) devuelve la entrega con la forma exacta del enlace como `LINK_MARKER` («Tu enlace de pago está listo…»). El texto con el secreto sigue cifrado en la bandeja y solo lo lee `WebChannel::recent()`, que usa `CheckoutAction`. WhatsApp e Instagram no pasan por `WebChannel`: el enlace sigue en el texto. `ResolveLink` no cambió.
- Pruebas: VENTA06 (PHP) comprueba que `replies()` no contiene 64 hexadecimales ni la dirección; el e2e comprueba que ninguna respuesta de poll los contiene.
- Estilo: `.bsc-web__action` en `widget.scss` (tarjeta con margen, botón a todo el ancho de 48 px).
- Verificado: VENTA06, WEB01, WEB03, QA07, CX01 y VENTA05 (6 de 6); e2e de venta06 y web02, 58 de 58; `--strict` en 0.

## Reversión

Retirar `widget.js`, `CheckoutAction.php` y el método `checkout` con su cableado en `Module.php`, la operación `Web_cartCheckout` (descriptor, contrato, registro, `API.md`, matriz) y devolver los recuentos de WEB03 (3) y QA07 (118). Sin migraciones ni datos nuevos: el estado vive en la bandeja y el registro de canje ya existentes.
