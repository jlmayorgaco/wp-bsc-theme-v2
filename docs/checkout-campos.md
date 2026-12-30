# Inventario del checkout

La matriz documenta el checkout web de WooCommerce y distingue los requisitos de BSC de los datos que utiliza Wompi. La comprobación en teléfonos físicos sigue pendiente.

## Facturación y contacto

| Campo | Estado | Dependencia verificable | Autocompletado / teclado |
|---|---|---|---|
| Nombres y apellidos (`billing_first_name`, `billing_last_name`) | Obligatorios por la configuración de direcciones de WooCommerce. El tema los muestra siempre. | Identidad que se guarda en el pedido. [Wompi puede completar el nombre del pedido si falta](../inc/payments/wompi-compat.php). | WooCommerce conserva su token si existe. [checkout.js añade `given-name` y `family-name` de la sección billing si faltan](../js/checkout.js). |
| Documento (`billing_cedula`) | BSC lo declara obligatorio en [inc/woocommerce.php](../inc/woocommerce.php#L1262). El tema le pone `inputmode=numeric`. | El checkout y el tema guardan el campo. El flujo de pedido de WhatsApp lee `billing_cedula` del perfil en [WhatsAppOrder.php](../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php). No se encontró un lector de este campo en el módulo de pago Wompi del tema. No retirar sin confirmar la dependencia fiscal/operativa del negocio. | Teclado numérico. No hay token HTML estándar para cédula. |
| Correo (`billing_email`) | Obligatorio por WooCommerce y validado por formato en el navegador antes de enviar. | Contacto del pedido y cuenta opcional. El registro del checkout es optativo ([checkout-account.php](../inc/checkout-account.php)). | WooCommerce puede definir `email`. El tema completa `section-billing email` solo si falta. |
| Teléfono (`billing_phone`) | Obligatorio por BSC. El servidor valida y normaliza a celular colombiano de 10 dígitos, aceptando el prefijo `+57`. | La etiqueta indica coordinación de entrega. Se guarda en el pedido y Wompi puede completar el teléfono si el pedido no lo tiene ([checkout-fields.php](../inc/checkout-fields.php), [wompi-compat.php](../inc/payments/wompi-compat.php)). | `autocomplete=tel`, `inputmode=tel`. La validación de formulario está en [checkout.js](../js/checkout.js). |
| País de facturación (`billing_country`) | Fijo en Colombia. La interfaz muestra un selector deshabilitado y envía `CO` en un campo oculto. | País usado para dirección y paquetes de envío ([class-bsc-checkout-form-view.php](../components/checkout/class-bsc-checkout-form-view.php), [inc/woocommerce.php](../inc/woocommerce.php)). | No editable. El script asigna `section-billing country` al campo oculto si falta el atributo de autocompletado. |
| Departamento y ciudad (`billing_state`, `billing_city`) | Requeridos por el flujo de dirección de WooCommerce. Ciudad se crea con la configuración de campo de WooCommerce. | Carga de ciudades por país/departamento y tarifa por destino. El servidor usa la dirección enviada para sincronizar el cliente y calcular envío ([checkout-actions.php](../inc/ajax/checkout-actions.php), [inc/woocommerce.php](../inc/woocommerce.php), [shipping-rates.php](../inc/shipping-rates.php)). | Si falta, el tema añade `address-level1`/`address-level2`. Ciudad se selecciona en una lista específica del departamento. |
| Dirección principal (`billing_address_1`) | Requerida por WooCommerce para pedidos con envío. El tema la cambia a “Dirección de facturación” si el carrito no requiere envío. | Dirección de entrega cuando no se activa un destino alternativo. El pedido conserva por separado facturación y entrega. | Token `address-line1` de la sección billing si falta. |
| Código postal y empresa | Se retiran del checkout en `bsc_trim_checkout_fields`. | La tarifa se calcula por departamento y ciudad. La prueba de invitado verifica que se omite el código postal en la solicitud. | No aplica. |
| Complemento (`billing_address_2`) | Opcional y **no se imprime** en la vista personalizada de facturación actual. Está en el mapa de placeholders, pero `render()` no lo invoca. | Ninguna dependencia de envío o pago demostrada para la versión visible de facturación. | La asignación JS existe si el control llega a renderizarse. Verificar antes de reutilizarlo en una vista nueva. |
| Notas (`order_comments`) | Opcional. | Instrucciones del pedido. No condiciona cálculo de envío ni apertura de pago. | Sin token de autocompletado específico. |

## Dirección de envío alternativa

WooCommerce solo muestra el bloque de envío cuando el carrito necesita dirección (`WC()->cart->needs_shipping_address()`). La casilla `ship_to_different_address` activa el bloque. El servidor prioriza sus campos para cotizar la tarifa cuando está marcado. Lo confirma [form-shipping.php](../woocommerce/checkout/form-shipping.php), [inc/woocommerce.php](../inc/woocommerce.php) y la función de resumen [checkout-review-summary-helpers.php](../inc/checkout-review-summary-helpers.php).

| Campo alternativo | Estado/dependencia | Autocompletado |
|---|---|---|
| Nombre y apellidos (`shipping_first_name`, `shipping_last_name`) | Campos estándar de WooCommerce dentro del bloque condicional. Corresponden al destinatario. | `section-shipping given-name` / `family-name` si el campo no trae token. |
| Dirección (`shipping_address_1`) | Dirección de entrega cuando se marca la casilla. Participa en la dirección del pedido. | `section-shipping address-line1` si falta. |
| Complemento, empresa, teléfono de envío y código postal | Se retiran en `bsc_trim_checkout_fields`. Se conserva el celular de contacto de facturación. | No aplica. |
| Departamento y ciudad (`shipping_state`, `shipping_city`) | El destino alternativo debe usarse en la cotización. | Confirmar el recálculo al activar una dirección distinta. |
| País (`shipping_country`) | Campo estándar del bloque condicional. El destino de la tienda se normaliza a Colombia en el cálculo. | `section-shipping country` si falta. |

## Invitado, cuenta y autocompletado

- Para permitir la compra como invitado, [inc/checkout-account.php](../inc/checkout-account.php) activa registro y marca que no es obligatorio. Una persona invitada puede optar por crear cuenta. Recibe un enlace para definir contraseña. La opción de registro solo aparece si no inició sesión y WooCommerce tiene habilitado el registro ([class-bsc-checkout-form-view.php](../components/checkout/class-bsc-checkout-form-view.php)).
- Para una persona recurrente, el formulario usa `WC()->checkout()->get_value()` al renderizar. WooCommerce puede precargar datos del cliente. La prueba `checkout-autofill.spec.js` usa un valor de cuenta sintético, no una cuenta real. [checkout-account-integration.php](../tests/checkout-account-integration.php) cubre el flujo de cuenta local.
- [checkout.js](../js/checkout.js) completa indicaciones de autocompletado estándar solo cuando faltan y vuelve a aplicarlas tras `updated_checkout`. No rellena cédula ni reemplaza un valor `autocomplete` puesto por WooCommerce.
- La validación de navegador respeta `required`/`validate-required` de WooCommerce y añade la validación local del teléfono y el formato de correo. El servidor sigue validando teléfono y campos requeridos.

## Evidencia existente y medición pendiente

- `npm run test:checkout` ejecuta las pruebas móviles de bolsa e invitado en Chromium y WebKit contra una tienda local de ensayo. Comprueba la ausencia de código postal, las tres tarifas, los errores de revisión y la recuperación de ciudades. Las peticiones de compra se interceptan. No apuntar a producción.
- `checkout-autofill.spec.js` cubre valores sintéticos de invitado y recurrente, indicaciones de autocompletado de facturación, la casilla de dirección distinta y indicaciones de autocompletado/campos de envío en Chromium móvil/tablet y WebKit iPhone. Es emulación y no demuestra que el gestor de autocompletado de Safari, Chrome o Instagram rellene los controles físicos.
- La guía [checkout-mobile-physical-qa.md](../tests/e2e/regression/checkout-mobile-physical-qa.md) mantiene vacía la matriz de dispositivos reales. Faltan fecha, commit publicado, modelo, versiones de iOS/Android, Instagram, Safari y Chrome. Pruebas físicas de autocompletado y destino alternativo. Y verificación de aprobación, rechazo, interrupción y retorno Wompi en sandbox.
- Para cerrar #94 faltan tiempos comparables desde inicio hasta pago, errores por etapa y proporción de pedidos pagados por inicio de checkout, separados por invitado/recurrente y destino. La salida de GA4 requiere permiso de medición y no cubre visitas sin consentimiento. Conciliar pedidos pagados con el servidor antes de atribuir conversión.
