# Nequi en el checkout de BSC

La pantalla de pago conserva el botón de Wompi. El acceso de Nequi usa el mismo medio de WooCommerce (`wompi`) y la [API de Nequi de Wompi Colombia](https://docs.wompi.co/docs/colombia/metodos-de-pago/). No se usa Cobre ni se envían recordatorios.

## Activación

- Con Wompi en pruebas y sus cuatro llaves configuradas, el botón se muestra por defecto en el checkout clásico en COP si Wompi está disponible. La apertura verifica que el comercio acepte Nequi.
- En producción el botón está desactivado por defecto. Después de la revisión de [despliegue](../DEPLOYMENT.md), se puede habilitar con `define( 'BSC_NEQUI_PUSH_ENABLED', true );` en la configuración de WordPress del entorno correspondiente. Para ocultarlo, establecer la constante en `false`. Se siguen conciliando las transacciones que ya se enviaron.
- Verificar antes de publicar la habilitación comercial, el webhook del comercio y el regreso desde la app en un teléfono real. No introducir llaves en el tema ni compartir los enlaces privados de los pedidos.

## Prueba sin dinero real

1. En el entorno de pruebas, ingresar datos sintéticos completos y revisar el total con envío.
2. Comprobar que **Pagar con Nequi** muestra el primer dígito y los dos últimos del celular de contacto. Al pulsarlo se despliegan las autorizaciones en el mismo formulario. **Cancelar** debe volver al estado inicial sin crear un pedido. **Cambiar** permite indicar otro celular únicamente para el pago.
3. Para simular aprobación usar `3991111111`. Para rechazo usar `3992222222`, en otro pedido. Son [números de prueba de Wompi](https://docs.wompi.co/docs/colombia/datos-de-prueba-en-sandbox/). No se recibe una notificación en un teléfono real.
4. Revisar los [dos documentos de Wompi](https://docs.wompi.co/docs/colombia/tokens-de-aceptacion/), marcar ambas casillas y pulsar **Confirmar pago** con el importe del pedido. El botón indica que está enviando la solicitud y luego muestra **Confirma desde tu celular**. Una aprobación verificada abre el comprobante automáticamente. Un rechazo ofrece reintentar el pago del mismo pedido en Wompi. Verificar la reserva de inventario.
5. Al repetir con el botón **Continuar a Wompi**, comprobar que se abre el flujo habitual y que no se envía una solicitud directa a Nequi.

## Controles y pruebas

El servidor asocia las dos autorizaciones, el total y la bolsa a una referencia de un solo uso por diez minutos. Hay un intervalo de un minuto entre solicitudes al mismo celular. El número alternativo no se guarda en el pedido. Ante una respuesta incierta se consulta la transacción, sin repetir el cobro. Si falta el identificador se consulta la referencia privada. Una respuesta vacía y válida después de dos minutos permite volver a elegir un medio de pago. Un resultado desconocido requiere seguir verificando.

La página consulta el estado durante cinco minutos y al volver de Nequi. Cuando se pierde la conexión o se agota la espera, ofrece consultar el pedido. Al recargar la página de espera, el servidor recupera el último pedido durante una hora si coincide con el de la sesión de WooCommerce. El webhook y las tareas del servidor funcionan de forma independiente. Para investigar una discrepancia, seguir [la guía de conciliación](pagos-wompi.md).

- `node --test tests/nequi-checkout.js` prueba Chromium y WebKit sin enviar solicitudes. Usa el jQuery de WordPress, PHP local y las dependencias del tema.
- `tests/wompi-woocommerce-integration.php` incluye los casos de Nequi con HTTP interceptado. Requiere el entorno local de integración de BSC con correo y llamadas externas bloqueados.
