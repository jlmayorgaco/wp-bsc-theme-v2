# VENTA08 · Envío y perfil opcional en checkout · evidencia

Base: `4dddbac` (MVP2), árbol sin confirmar. Alias `sonnet-venta08`. PHP 8.2, MySQL desechable de `tools/chat-test.sh` (la suite nueva no usa base). Datos sintéticos; no se creó ningún pedido, no se escribió en la base de bsc.local y no se envió ningún correo.

## Estado inicial
`bash tools/chat-test.sh SALE04` → pasa (1 de 1). `BindOrder` no miraba el envío: una tarifa distinta entre dos intentos pasaba sin aviso, y no existía `ProfileChoice`.

## Qué cambia
- `src/Ports/CheckoutData.php` (nuevo, puerto): tarifa de envío en centavos + huella HMAC del destino, y memoria por sesión. Nunca expone la dirección.
- `WooCheckout` implementa `CheckoutData`: lee los totales que WooCommerce ya calculó con los campos obligatorios de la tienda (no recalcula ni fija precios). Guarda en la sesión solo centavos y huella.
- `BindOrder::validate()` (la misma ruta de `woocommerce_after_checkout_validation` que ya registra `WooOrders`): si la tarifa cambió desde la última vez devuelve `shipping_review` (pedido nuevo: avisa una vez, recuerda la tarifa nueva, el reintento pasa) o `shipping_hold` (pedido pendiente por reutilizar: no se recuerda, requiere revisión de una persona). Cambiar la dirección sin cambiar la tarifa no bloquea. Una lectura que falla deja pasar el checkout ordinario. Una tienda sin la capacidad conserva el comportamiento anterior.
- `WooOrders::MESSAGES`: dos mensajes propios (sin montos ni direcciones).
- `ProfileChoice` (nuevo): invitada por defecto; aceptar solo emite un desafío vía `VerifyCustomer::request` (una vez, con comparar-y-cambiar y plazo de 60 s para reanudar); el vínculo solo ocurre en `complete()` con la sesión autenticada y el correo coincidente con el destino del desafío, y solo si hubo consentimiento. Sin búsqueda de cuentas por correo o nombre. Solo recibe identificadores. Incluye `pending_fields()` (nombres de campo, solo con sesión verificada) y `asks_sensitive()` (control de textos de canal) con un aviso fijo.

## Cableado de punta a punta (segunda pasada)
`WooProfile` (nuevo, `Infrastructure/Store`): casilla sin marcar en `woocommerce_review_order_before_submit` solo con enlace del chat (`BindOrder::linked_session()`); consentimiento en el pedido en `woocommerce_checkout_create_order` (25); `ProfileChoice::choose()` en `woocommerce_payment_complete` y estados `processing`/`completed`; estado y desafío en metadatos del pedido; `VerifyCustomer` y `VerificationPage` construidos en `connect()`; ruta `<tienda>/verificar-chat/`; el vínculo es `customer_id` del pedido, sin buscar cuentas por correo. `Module.php`: `connect_profile()` y una línea en `connect_checkout()` (bloques propios). Prueba: checkout con consentimiento → pago por el doble → un solo desafío → confirmación con sesión → vínculo; y sin consentimiento no pasa nada. Mutaciones (quitar el chequeo de consentimiento y el de huella de correo) hacen fallar la suite.

## Cambios de la revisión
1. **Concurrencia.** `WooProfile::after_payment()` toma `GET_LOCK('bsc_chat_profile_<pedido>', 3)` (conexión de `Module::db()`) alrededor de todo el caso de uso; quien no lo obtiene sale y deja que otro gancho de pago repita. Prueba: 4 procesos PHP reales contra MySQL desechable, con el envío del correo y el guardado lentos para ampliar la ventana: un solo correo y estado `requested`. Control: con el bloqueo desactivado la misma prueba falla (más de un correo).
2. **Salida de `shipping_hold`.** `BindOrder` marca el pedido (`_bsc_chat_shipping_hold`, solo centavos, visible al equipo en el pedido) y avisa por `Module::shipping_hold_alert()`, que reutiliza `alert_supervisors` (una vez por pedido, sin dirección ni monto). `ShippingRelease` (nuevo) es la vía de liberación: acción `admin_post` con nonce, capacidad `bsc_chat_assign`, nota de auditoría con la persona y metadato `_bsc_chat_shipping_released_by`. Solo vale para la tarifa exacta marcada; otra tarifa vuelve a revisión; repetirla no duplica la nota. Prueba: aviso sin datos, sin capacidad no libera, liberación única, validación posterior pasa, nueva tarifa bloquea.
3. **Borrado.** `WooProfile::erase()`, conectado en `PrivacyEraser` (segundo argumento opcional) desde `Module::privacy_erasers()`: borra `DIGEST`, `EXPIRES`, `PRINT`, `CONSENT`, `STATE`, `CREATED` y las marcas de revisión de los pedidos de ese correo, y pone `customer_id` en 0 solo si el chat creó el vínculo (`_bsc_chat_profile_created`). Una cuenta previa y los pedidos de otra persona no se tocan; repetir no encuentra nada.
4. **Fallo de lectura del envío.** Si `CheckoutData::shipping()` falla o devuelve null, `BindOrder::validate()` deja pasar el checkout (no bloquea). Es deliberado: WooCommerce muestra y cobra el total real, que sigue siendo la autoridad; el chat solo añade un aviso cuando puede leer.

Mutaciones comprobadas (la suite falla): sin bloqueo, sin aviso de revisión y sin desvincular en el borrado.

## Resultados por criterio
| Criterio | Esperado | Observado |
|---|---|---|
| Datos sensibles solo en la tienda | El canal no pide documentos, claves ni tarjetas; ninguna dirección en lo registrado | `asks_sensitive` detecta 5 ejemplos y no marca el aviso fijo; ninguna dirección aparece en llamadas ni memoria de `BindOrder`; solo huellas de 64 hex |
| Invitada sin perfil / verificar antes de asociar | Rechazar no emite desafío; aceptar emite 1; token ajeno, correo distinto o sin consentimiento no vinculan | Cumplido; el vínculo correcto consume una vez y repetirlo es idempotente |
| Cambio de dirección con tarifa distinta | Revisión; sin direcciones en prompts | `REVIEW` una vez y luego pasa; `HOLD` persistente con pedido por reutilizar; misma tarifa no bloquea |
| Estado limpio e interrupción | Mismo resultado, sin efectos duplicados | La suite corre dos veces con almacenes nuevos y compara la traza; un emisor caído deja `requesting`, dentro del plazo no duplica y vencido reanuda con 1 desafío; carrera: quien pierde no emite |

Mutación: anulando la llamada a `shipping()` en `BindOrder`, `VENTA08` falla («Primera validación: una sola marca»). Restaurado.

## Comandos
- `bash tools/chat-test.sh VENTA08 SALE04 VENTA07 VENTA05 CON03` → 5 de 5.
- `bash tools/chat-test.sh F03 F02 QA07` → 3 de 3.
- `php -l` en los 6 PHP tocados → sin errores. `node tools/check-chat-contracts.cjs --strict` → sin divergencias. `node docs/chat-bsc/plan/tablero.cjs check` → correcto. `git diff --check` → sin errores de espacios en mis archivos.

## Límites sin verificar
- El cableado usa dobles de WordPress/WooCommerce (ganchos reales registrados por `WooProfile::connect()`, el mismo que usa `Module::connect_profile()`); la ruta `/verificar-chat/`, el `wp_mail` real y el hook de pago en una tienda viva no se ejercitaron. El estado en metadatos del pedido no es atómico entre procesos (comparar-y-cambiar a nivel de objeto).
- `WooCheckout::shipping()` se probó solo por contrato y sintaxis, no contra WooCommerce real: depende de que los totales y el cliente ya estén actualizados al validar (WooCommerce lo hace en `process_checkout`). Conviene un ensayo en Docker/WooCommerce.
- La primera tarifa vista es la de la primera validación; no hay referencia anterior a ella.
- La revisión del hilo no interviene en este camino (el pedido es la fuente).

## Reversión
Quitar la llamada `$this->shipping(...)` en `BindOrder::validate()` devuelve el comportamiento anterior; `CheckoutData`, `ProfileChoice` y los dos mensajes son aditivos. La clave de sesión `bsc_chat_shipping_seen` solo guarda centavos y huella y caduca con la sesión; las claves de deduplicación y los vínculos de pedido no se tocan.
