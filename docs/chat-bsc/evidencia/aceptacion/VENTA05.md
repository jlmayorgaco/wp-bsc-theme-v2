# VENTA05 · Validar y canjear la bolsa en WooCommerce

Base `7707028`, rama MVP2, cambios sin confirmar. Alias `sonnet-venta05`. Todo con dobles de WooCommerce; no se creó ningún pedido ni se tocó la base local ni se envió nada.

## Estado inicial (antes del cambio)
SALE03 ya cubría revisión sin efectos, huella, doble clic, sesión ajena, caducidad y fallo parcial. Brechas halladas:
1. `WooCheckout::can_buy` (que usa el canje) no aplicaba la reserva dual: una línea con 1 unidad en bodega y varias en la tienda física pasaba el canje aunque la cotización la rechaza (`Module::can_fulfill`).
2. `WooCheckout::add` no comprobaba que el precio que WooCommerce pondría en el carrito fuera el aceptado.
3. Si `links->complete()` fallaba tras marcar el carrito, la excepción salía sin controlar y el registro quedaba «claimed» sin cierre.

## Cambios
- `src/Infrastructure/Store/WooCheckout.php`: `can_buy` exige `_stock_bodega >= cantidad` en productos de stock dual sin matriz de variantes; `add` compara el precio del ítem agregado con el de la oferta (en centavos) y lanza `price_changed` si difiere, lo que provoca la restauración completa del carrito.
- `src/Application/Sales/RedeemCart.php`: el cierre del registro (`settle`) no propaga fallos; la petición siguiente de la misma sesión lo cierra sin tocar el carrito (solo si el estado es `claimed`, sin escrituras extra en doble clic).
- `QuoteCart.php`: sin cambios; ya revalida oferta, variante y existencias de bodega al cotizar, y `LinkRules` revalida precio exacto al emitir el enlace.

## Resultados por criterio
| Criterio | Esperado | Observado |
|---|---|---|
| Precio distinto | Nueva revisión visible, nada aplicado | REVIEW con 10000→12000, carrito vacío, enlace «shared»; solo la huella nueva aplica |
| Última unidad vendida / stock menor | Bloquea sin reclamar | BLOCKED, enlace sin reclamar |
| Reserva dual | Solo cuenta bodega | Bodega 1 < 2: BLOCKED; bodega 2: se aplica |
| Precio de WooCommerce ≠ aceptado | Sin cambio silencioso | FAILED, carrito y marcadores restaurados, reintento correcto tras corregir |
| Canje duplicado | No suma | Doble clic: 2 unidades, no 4 |
| Otro dispositivo / token desconocido / vencido | Mismo resultado genérico, sin contenido | UNAVAILABLE idéntico, sin líneas |
| Carrito previo | Pregunta, conserva o suma validando total | CHOOSE / KEPT / APPLIED; 2+4 > stock 5: BLOCKED |
| Interrupción | Sin duplicar | `complete()` falla: APPLIED; siguiente petición cierra a «applied», cantidades intactas |

## Comandos
- `bash tools/chat-test.sh VENTA05 SALE03 SALE01 CON03 VENTA03 VENTA04 WEB03` → Pasaron 7 de 7.
- `node tools/check-chat-contracts.cjs --strict` → Sin divergencias (no se tocaron rutas).
- `playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0` → 26 pasaron.
- `php -l` en los tres PHP tocados; `git diff --check` limpio.

## Decisión explícita: precio cambiado
El servidor produce la cotización nueva (`review`, con precio cotizado y actual). La aprobación es la huella que la clienta acepta en la página. La IA no interviene y no hace falta que la asesora vuelva a cotizar. Cualquier cambio posterior a esa huella vuelve a pedir aprobación.

## Fuente de precio (no verificada con WooCommerce real)
`BscCatalog.php:105` toma `(string) $product->get_price()` y el chequeo de `WooCheckout::add` toma `get_price()` del ítem del carrito: mismo método, pero sobre objetos distintos. Un filtro de precio dinámico aplicado solo al ítem del carrito (por ejemplo en cálculo de totales) provocaría un `price_changed` falso en todos los canjes. Los dobles no lo reproducen. **Riesgo para FIN02:** probar el canje contra WooCommerce real con los filtros de precio activos de la tienda.

## Pruebas añadidas tras la revisión
- Bolsa de 5 líneas con el adaptador real: falla en la línea 3 por `price_changed` y por `add_rejected`, con y sin carrito previo (fusión). Comprueba carrito idéntico, marcadores y pendientes restaurados, enlace `shared` y reintento que aplica una sola vez.
- Fusión con precio de carrito distinto sobre una línea existente del mismo producto: revierte y el reintento suma una vez.

## Límites sin verificar
- No se probó contra WooCommerce real (solo dobles), ni con `bsc_cart_item_has_enough_stock` real.
- La comprobación de precio en `add` se omite en productos con matriz de variantes (`variant_key`), cuyo precio lo fija el código de la tienda; allí sigue valiendo la revisión previa.
- Cupones: el canje no aplica ni crea cupones; los del carrito existente los revalida WooCommerce al recalcular totales. No hay prueba propia.
- Una carrera de dos dispositivos con la última unidad no la cierra el canje: WooCommerce no reserva stock hasta el pago.

## Reversión
Revertir los dos archivos PHP. Las claves de deduplicación (registro del enlace y marcadores de sesión) y los carritos ya aplicados no cambian de formato.
