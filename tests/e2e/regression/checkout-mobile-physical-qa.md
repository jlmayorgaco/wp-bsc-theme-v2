# Guía de certificación física de checkout móvil

Esta lista complementa las pruebas automatizadas con equipos físicos. No registra datos de clientes ni autoriza compras de producción. Ejecutar aprobación, rechazo o interrupción únicamente con una tienda de ensayo y credenciales de sandbox. Sin sandbox disponible, detener el recorrido antes de pagar.

## Registrar antes de probar

Completar una fila por equipo. Anotar la versión de la aplicación y la ruta de apertura (Instagram → navegador integrado, Safari o Chrome). No capturar nombre, teléfono, correo, dirección, código de pedido, token, URL de pago ni información bancaria.

| Fecha y hora local | Entorno y commit publicado | Equipo / modelo | Sistema y versión | Aplicación / versión | Ruta y navegador abierto | Resultado / referencia sintética |
|---|---|---|---|---|---|---|
| Pendiente |  | iPhone | iOS | Instagram | Instagram → navegador integrado |  |
| Pendiente |  | iPhone | iOS | Safari | Safari directo |  |
| Pendiente |  | Android | Android | Instagram | Instagram → navegador integrado |  |
| Pendiente |  | Android | Android | Chrome | Chrome directo |  |

## Preparar el celular

Usar la misma ficha de ensayo por HTTPS en las cuatro rutas. Confirmar la versión de MVP2 y el modo **Sandbox** con quien administra el entorno. Si solo se dispone de la web pública, detenerse antes de crear el pedido. Una dirección local del ordenador no garantiza acceso desde el teléfono.

Para probar Instagram, abrir el enlace de la ficha dentro de la aplicación. Si falla la ventana de pago, anotar la etapa y probar el menú de Instagram para abrir en Safari o Chrome. Si se pierde la sesión, consultar el primer pedido antes de iniciar otro. Anotar el tipo de red y si la prueba se hizo solo con analítica, con ambos permisos o sin ellos. Verificar que el cambio de permisos no vacíe la bolsa ni abra un segundo pago.

## Recorrido

Usar un producto de ensayo disponible y valores ficticios admitidos por el entorno. Repetir los pasos 1–7 como invitado y con una cuenta de ensayo recurrente. Usar otra dirección de envío solo en el caso indicado. No completar ni conservar información de personas reales.

1. Abrir la ficha desde Instagram y agregar el producto. Confirmar que “Pagar” permanece visible y que la bolsa conserva producto y cantidad.
2. En checkout, probar autocompletado del dispositivo para nombre, correo, celular y dirección. Confirmar que los valores quedan en los campos correctos. Mantener el código postal vacío.
3. En el caso de dirección alternativa, activar “Enviar a otra dirección”, completar campos de envío sintéticos y confirmar que el resumen recalcula el costo con esa dirección. Desactivarla y confirmar que vuelve a usar la dirección de facturación.
4. Provocar errores de formato de correo y celular. Confirmar mensaje junto al campo, foco en el primer error y que todavía no se envió el formulario. Corregir los campos y comprobar que el error desaparece.
5. Cambiar departamento y ciudad. Esperar el recálculo antes de pagar. Interrumpir una respuesta de recálculo si la tienda de ensayo lo permite. Verificar que aparece una acción para reintentar y que no se crea un pedido.
6. En sandbox, iniciar Wompi y probar aprobación, rechazo e interrupción por separado. Confirmar retorno al pedido correcto. Tras el retorno, comprobar el estado actualizado por el servidor. Para reintentar, reutilizar el mismo pedido elegible y verificar que no se inicia otro cobro en paralelo.
7. Repetir desde Instagram y desde el navegador directo. Anotar solo resultado, etapa y referencia sintética del ensayo.

## Casos de pago en Sandbox

| Caso | Acción de prueba | Resultado que verificar |
|---|---|---|
| Cierre | Cerrar el módulo antes de confirmar y consultar el estado. | El importe se conserva. Si hay un intento pendiente o incierto, se bloquea el cobro adicional. |
| Rechazo y reintento | Usar la tarjeta de prueba `4111 1111 1111 1111`. Una vez confirmado el rechazo, reintentar en el mismo pedido cuando se habilite la opción. | Mensaje comprensible y ningún pago reconocido por el intento rechazado. |
| Aprobación | Usar la tarjeta de prueba `4242 4242 4242 4242`. Regresar y recargar la confirmación. | El pedido y el total coinciden. El servidor confirma una sola aprobación y una sola reserva consumida. |
| Retorno tardío | En otro ensayo, cambiar de aplicación después de confirmar y volver más tarde. Consultar antes de reintentar. | La notificación del proveedor permite confirmar el pago incluso sin retorno inmediato. |

Solo para las [tarjetas de Sandbox de Wompi](https://docs.wompi.co/docs/colombia/datos-de-prueba-en-sandbox/), usar fecha futura y tres dígitos ficticios. Para el botón de Nequi seguir la [prueba específica](../../../docs/nequi-push.md). Las simulaciones de Nequi no prueban la apertura de la aplicación bancaria real.

## Comprobar GA4 por separado

Las aprobaciones de Wompi Sandbox quedan fuera de las ventas y de `purchase` en el tema. El recorrido de ensayo se puede comprobar con las solicitudes interceptadas. Para validar la recepción en Google, usar una propiedad de ensayo y un emisor de pruebas aislado o revisar una compra legítima con permiso en la tienda publicada. No reenviar pedidos antiguos ni cambiar el entorno de la pasarela para forzar un evento.

Verificar ficha, bolsa, inicio de pago, envío y aceptación del pedido. Confirmar una única compra tras la aprobación, con la moneda, los artículos, la sesión y la campaña esperados. Sin permiso o tras retirarlo, la compra debe seguir funcionando sin enviar la conversión a GA4. La [validación de formato](https://developers.google.com/analytics/devguides/collection/protocol/ga4/validating-events) no registra ventas ni verifica la credencial.

## Cierre y evidencia

Anotar una línea por caso con este formato.

```text
Fecha y hora Bogotá | modelo y versión del sistema | aplicación y versión | red | invitado o recurrente | permisos | caso | mismo total y pedido | resultado visible | resultado verificado en el servidor
```

- Guardar fecha, versiones y resultado de cada fila. Distinguir claramente equipo físico de emulación.
- Registrar fallos por etapa (`form_validation`, `city_load`, `order_review`, `order_submission` o la respuesta visible de pago) sin copiar texto que contenga información personal.
- Adjuntar únicamente capturas recortadas y anonimizadas del comportamiento de interfaz. No adjuntar URLs de retorno, formularios llenos, transacciones ni datos bancarios.
- Una fila vacía o una emulación no certifica un dispositivo físico. Los escenarios de compra se consideran completos solo cuando la prueba controlada verifica estado del pedido en servidor.

## Cobertura automatizada local de esta revisión

La suite `checkout-autofill.spec.js` usa campos y valores ficticios. Comprueba invitado, cliente recurrente, pistas de autocompletado, dirección alternativa y conservación de valores. `checkout-review.spec.js` cubre bolsa, transporte, errores de recálculo y validación de checkout sin enviar pedidos. `checkout-analytics.spec.js` cubre señales sintéticas de retorno Wompi sin invocar el proveedor. Ninguna de estas suites sustituye las cuatro filas físicas ni acredita una transacción aprobada.
