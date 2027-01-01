# Pagos Wompi en caja y en la tienda

## Cada turno de caja

Abre **WooCommerce → Pagos Wompi**. Comprueba el entorno en el título. Se requieren los permisos de gestión de WooCommerce y edición de pedidos. Coteja cada operación con [Transacciones de Wompi](https://comercios.wompi.co/transactions) y el registro de caja. Usa el ID de transacción, importe, moneda y estado. Nunca pidas datos completos de tarjeta, claves ni códigos.

| Aviso | Qué hacer |
|---|---|
| Enlace independiente o referencia externa | Busca el movimiento por ID y confirma su venta o concepto en caja. Si es anterior a la instalación, usa **Buscar en Wompi**. Se consulta el ID en privado. Ningún pedido se marca pagado por este camino, aunque coincidan los números. |
| Aprobación sin conciliar | Suspende cualquier solicitud de otro pago. Verifica la referencia exacta, el importe, COP y el estado del pedido. Revisa la tarea de conciliación. Si persiste, escala a operaciones antes de despachar. |
| Varias aprobaciones o anulación | Verifica los movimientos y la entrega con caja y soporte de la pasarela. Mantén el bloqueo hasta resolver la discrepancia. |
| Pendiente o verificación inconclusa | Pide consultar el estado. Si el cliente ve un débito, coteja el movimiento antes de sugerir otro intento. |
| Rechazo confirmado sin débito | Ofrece retomar el mismo pedido. Para autenticación, completar el paso en el banco. Para tarjeta restringida o medio no disponible, elegir otro medio habilitado. Respeta el rechazo voluntario. |

**Ya lo cotejé** archiva el aviso y registra operador y hora. El estado del pedido, los bloqueos, el inventario y los reintegros permanecen intactos. Una anulación posterior requiere otra revisión. Registra los casos pendientes en el sistema privado de caja antes de que venza el historial de 30 días. El panel conserva hasta 1.500 operaciones por entorno desde su detección. No incluye automáticamente el historial anterior.

## Cómo leer el panel

Los reenvíos del mismo ID se cuentan una vez. Varios intentos de un pedido pueden tener distintos ID. Cada desglose cuenta los mismos intentos web. El banco aparece solo si se identifica de forma explícita. El dispositivo y la última etapa corresponden a la última señal autorizada de los últimos 100 pedidos Wompi. Una ventana cerrada o la ausencia de señales no demuestran rechazo ni abandono. Para contar ventas, consulta los pedidos con pago registrado y conciliado.

## Verificación de la versión

1. En un entorno de ensayo con credenciales de [sandbox](https://docs.wompi.co/docs/colombia/ambientes-y-llaves/), probar el primer pago de una invitada y de una cuenta. Verificar que el botón y la alternativa en la web de Wompi consulten el servidor antes de abrir. Excluir las páginas de pago y el AJAX de caché.
2. Confirmar que una referencia vacía de intentos devuelve una lista vacía y que una referencia conocida devuelve únicamente sus operaciones. Un reintento comprueba referencia, moneda, total, estado, permiso y bloqueos. Hay 90 segundos de espera entre aperturas. Un pedido fallido sin evidencia del intento queda bloqueado. Una respuesta incompleta o una caída de API detienen el reintento.
3. Probar la misma aprobación por [evento firmado](https://docs.wompi.co/docs/colombia/eventos/) duplicado y retorno del navegador. Verificar una sola reserva, nota y acreditación. Cerrar la pestaña antes del retorno. Confirmar que los pedidos web nuevos sin fecha de pago se consulten a los 10 minutos, 4 y 24 horas mediante WP-Cron. Las horas son objetivos sujetos a la ejecución de cron.
4. Revisar en Acciones programadas el grupo `bsc-wompi` y la tarea `bsc_wompi_retry_transaction`. Una aprobación localizada por referencia requiere una nueva consulta privada por ID para conciliarse. Varias aprobaciones quedan para revisión. Verificar en el registro de WooCommerce los avisos `approved_not_recorded`, `inbox_failed`, `audit_schedule_failed` y `retry_exhausted`.
5. Probar el enlace independiente, un rechazo, un pendiente, una anulación y la indisponibilidad de la API. Comprobar en iPhone y en el navegador interno de Instagram el regreso al mismo pedido. Seguir [el flujo de despliegue](../DEPLOYMENT.md) para publicar o revertir. Al revertir, conservar las tareas y alertas para cotejo manual.

### Vencimiento y cotejo de ensayo

Cuando Wompi confirma que un intento está pendiente, WooCommerce y la tarea de inventario usan el mismo límite. Se calcula desde el primer pendiente verificado y la suma de los intervalos de conciliación. Repetir el aviso no extiende ese plazo. Al agotarse, una reserva que ya venció puede liberarse. Una aprobación posterior debe recuperar la unidad una sola vez.

En la copia local `bsc.local`, con el plugin Wompi en Sandbox, ejecuta desde WordPress la siguiente comprobación mientras se conserven los pedidos de ensayo.

```sh
wp --skip-themes eval-file wp-content/themes/wp-bsc-theme-v2/tests/wompi-sandbox-audit.php
```

La comprobación lee hasta veinte pedidos de prueba identificados, consulta la referencia y verifica cada ID mediante GET. Compara moneda, importe, estado, pago registrado y marcas de asignación o reposición. Solo imprime contadores. Las referencias sin coincidencia, las devoluciones locales y los resultados inciertos requieren revisión. Una matriz incompleta devuelve error. La prueba no crea pedidos ni movimientos y no certifica la entrega del webhook ni el extracto de caja.

En GitHub Actions, **Compra móvil en ensayo** usa una tienda temporal con HPOS y transporte interceptado. Comprueba reserva, caducidad, aprobación tardía, avisos repetidos y correo único. Repite tres veces la proyección contable de una venta con devolución parcial y su entrega simulada a GA4. El ensayo en equipos físicos sigue la [matriz de Instagram, Safari y Chrome](../tests/e2e/regression/checkout-mobile-physical-qa.md).

## Recordatorio opcional

Queda apagado de fábrica. Requiere una cuenta identificada, el módulo de carrito abandonado habilitado, permiso vigente del proveedor mediante `bsc_abandoned_cart_email_consent`, `bsc_cart_reminder_allowed` y `bsc_cart_reminder_outcome`, además de la casilla voluntaria del propio pedido. Antes de habilitarlo, validar la baja, el límite de contacto y la entrega con una cuenta controlada y transporte de correo interceptado.

La opción de WordPress `bsc_wompi_reminders_enabled` solo admite activación con `yes` en producción. Para detenerlo, dejarla en `no`. El control de las cuatro horas solo considera pedidos fallidos con rechazos verificados. Excluye rechazos voluntarios, otras compras o pedidos posteriores, cambios de stock o total y operaciones dudosas. Vuelve a verificar antes de reservar un único envío. El correo remite a **Mi cuenta → Pedidos** sin incluir claves de pedido ni enlaces directos de pago. Una respuesta incierta del transporte no provoca reenvíos.
