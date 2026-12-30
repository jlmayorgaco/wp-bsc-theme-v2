# VENTA07 · Verificar identidad y pedido exacto

Base `57deea9` (rama MVP2), alias `sonnet-venta07`. Datos sintéticos, sin red, sin credenciales ni cambios en la tienda. Los números de pedido, guías y clientas de la prueba son inventados.

## Estado inicial (antes del cambio)

- `OrderTool` no admitía argumentos y, con identidad verificada, devolvía los últimos tres pedidos de la cuenta. La sesión 7 que pedía 5678 recibía también 1234 (su última compra): el número escrito no se usaba.
- El contexto del modelo enmascara los números (`[número]`), así que ni el asistente simulado ni un modelo real pueden ver el número pedido.
- «Necesito el código de rastreo» se clasificaba `other` por `LocalRules` (`codigo` sin excepción) y respondía fuera de alcance.
- Identidad hoy: la herramienta recibe la clienta de `LinkThreads::recognise()` (cuenta verificada con `verified_at` vigente y grupo de hilos con una sola clienta; un vínculo por código no identifica). `VerifyCustomer`, `IdentityController` y `VerificationPage` no tienen referencias fuera de sí mismos: la verificación de identidad **no tiene superficie HTTP** y hoy la prueba de cuenta solo existe si ya hay una identidad `account` verificada. Sin ella la respuesta es el acceso a «Mi cuenta» de WooCommerce. No se cableó `IdentityController`.
- Línea base: `SALE06`, `NEG03`, `CON02` pasan.

## Cambio

- `OrderTool` (+ `Module.php`): nuevo modo exacto, activado con un 7.º parámetro opcional `?Closure $reference`. Nulo conserva el comportamiento anterior (reversión). Con él:
  - Sin identidad verificada: respuesta de siempre (`login`), sin leer pedidos, idéntica con cualquier número, exista o no.
  - Con identidad: el estado solo sale si el número que la clienta escribió coincide exactamente con el número de un pedido **de su `customer_id`** (comparación con segunda barrera sobre la lectura del libro). Ajeno, de invitada, inexistente, oculto (borrador/papelera), sin número, mal formado o con dos números distintos: la misma sección `not_found`, sin ningún dato de otro pedido (ni el último).
  - Alcanza pedidos propios antiguos fuera de la lista reciente probando el identificador igual al número, siempre con la comprobación de titularidad.
  - El número lo extrae el **servidor** del mensaje original (`SimulatedAssistant::order_reference`, nuevo; `Module::$turn_text`, fijado y limpiado alrededor del turno). La herramienta sigue sin argumentos y el modelo no decide ni el número ni la identidad.
- `LocalRules`: excepción mínima de `codigo` para «código de rastreo / seguimiento / guía». (Archivo no listado en la ficha; ver informe.)
- Sin cambios en `WooOrders.php` (es el enlace de checkout, sin relación con la lectura de pedidos), `ToolRegistry`, plantillas ni compilados.

## Resultados (`bash tools/chat-test.sh VENTA07`)

| Criterio | Esperado | Observado |
|---|---|---|
| Sesión 7 pide 5678 | Solo 5678, nunca 1234 aunque sea la última | OK: texto con `#5678` y guía; sin `#1234`; formas `#5678`, ` 5678 `, `05678` equivalentes |
| ID ajeno e inexistente | Salida indistinguible | OK: 4321 (de la 8), 9000 (invitada), 9100 (borrador), 777777, marcado, largo, cero y vacío dan `===` el mismo resultado |
| Sin sesión | Sin estado, dirección, guía, documento, teléfono ni enlace de pedido | OK: 0 lecturas del libro y de la lista; respuesta `===` con cualquier número; identidades inválidas (0, -1, "7", 7.0, true) equivalen a visitante |
| Mismo nombre, dos clientas | No se cruzan | OK: solo cuenta `customer_id` verificado; la 8 no alcanza 5678/1234 y la 7 no alcanza 4321 |
| Turno completo | Reglas locales → simulado → registro → herramienta → guardia | OK: pide 5678 recibe 5678; ajeno e inexistente mismo texto; sin número no adivina; dos números no se adivinan; visitante pide verificar |
| «Necesito el código de rastreo» | Ya no fuera de alcance | OK: llega a la herramienta; sin número responde `not_found`; con «cómo va el rastreo de mi pedido 5678» devuelve la guía de ese pedido |
| Repetición / interrupción | Mismo resultado, sin efectos | OK: dos pasadas completas `===`; mundo nuevo a mitad de conversación da el mismo turno; el libro lanza ante cualquier escritura (la herramienta es de solo lectura) |
| Modo apagado | Comportamiento anterior | OK: lista los últimos pedidos; argumentos siguen rechazados (`tool_args`) |

Regresión: `SALE06`, `NEG03`, `CON02`, `CX04` pasan. Suite completa: 161 de 166; fallan APP01–APP05 (el compilado de la app no coincide con las fuentes React modificadas por otras fichas en paralelo; ajeno a VENTA07).

## Límites sin verificar

- No se probó contra WooCommerce real ni contra un hilo real: solo dobles y el flujo ComposeReply → herramientas reales.
- «Necesito el código de rastreo del pedido 5678» (con número en la misma frase) lo enmascara `HistoryContext` como `[dato]` y deriva a una asesora; es seguro pero no responde. Ajustar el enmascarado queda fuera de la ficha.
- Sin número, la respuesta reutiliza `not_found` («Revisa el número…»). Una sección propia que pida el número exige registrar plantilla (`order-status.md`, `build-bsc-chat-copy.cjs`, `MarkdownReplies::MARKERS`, CON01) y regenerar el compilado: seguimiento.
- Un número de pedido que no sea el identificador solo se alcanza si está entre los 10 pedidos más recientes (límite de `orders_query`); si no, `not_found` (falla seguro).
- El extractor solo reconoce «pedido/orden [N]» con dígitos. Números alfanuméricos de plugins de numeración no se extraen: `not_found`.
- Superficie HTTP de verificación: **seguimiento**. Faltaría cablear `IdentityController`/`VerificationPage` (ruta REST, nonce, página de la cuenta autenticada que llama a `VerifyCustomer::confirm`) y probar el correo con el canal real; sin ella un canal anónimo solo recibe el acceso a «Mi cuenta».

## Reversión

Pasar `null` (quitar el 7.º argumento en `Module::simulated_compose`) devuelve el comportamiento anterior; `$turn_text` inofensivo. Revertir la excepción de `LocalRules` restaura el `other` de «código de rastreo». No hay datos ni claves de deduplicación nuevos: la herramienta no escribe.
