# Correos de pedido y tareas de BSC

## Qué comprueba el panel

En WordPress abre Monitoreo de BSC. El panel lee la programación y las cantidades de tareas al abrir la página. No ejecuta trabajos, no contacta compradores y no envía alertas fuera de WordPress.

| Indicador | Cuándo investigar | Primera comprobación |
| --- | --- | --- |
| Ejecución de tareas | Falta la entrada de WP-Cron o lleva cinco minutos de retraso | Confirmar si el servidor ejecuta la cola por su cuenta y a qué hora terminó la última ejecución. |
| Reintentos de Wompi | Tarea pendiente o en curso durante al menos cinco minutos desde su vencimiento o inicio | Conciliar en Wompi el estado y el importe con el pedido antes de intervenir. |
| Correos en cola | La demora alcanza quince minutos | Verificar el estado actual del pedido, el último intento y la aceptación del proveedor antes de reenviar. |
| Envíos a GA4 y Meta | La demora alcanza quince minutos | Verificar consentimiento, identificador del evento y recepción en destino antes de repetir. |
| Correos de pedido de BSC | Falla un intento de la muestra de hasta 50 registros en las últimas 24 horas | Comprobar si un intento posterior tuvo éxito. La ausencia de actividad no confirma la entrega. |

Los tres indicadores de cola cuentan también las tareas que Action Scheduler marcó como fallidas en las últimas 24 horas. Un error ya ocurrido puede seguir visible aunque la cola se recupere. Los plazos son umbrales iniciales de monitoreo. Un reintento programado para más tarde no está vencido.

## Cómo investigar una alerta

1. En WooCommerce abre Estado y luego Acciones programadas. Filtra por estado y busca el nombre de la tarea. En el servidor comprueba además que los eventos de WP-Cron se estén atendiendo. Las tareas de respaldo de WP-Cron no aparecen en la tabla de Action Scheduler.
2. Para el cobro busca `bsc_wompi_retry_transaction`. Para el correo busca `bsc_order_email_job` y `woocommerce_send_queued_transactional_email`. Para medición busca `bsc_ga4_deliver_order_event` y `bsc_meta_send_wompi_purchase`.
3. Separa las demoras de los fallos de transporte y de las notificaciones ya obsoletas. No ejecutes la cola completa para investigar una tarea. El trabajador de correo de BSC reintenta a los 60, 120, 240 y 480 segundos. Tras cinco intentos sin éxito deja una nota en el pedido. El correo nativo de WooCommerce tiene su propio proceso.
4. Tras corregir la causa, comprueba el historial del pedido, el proveedor y las tareas aún pendientes. Revisa la recuperación en Monitoreo. Evita reenvíos manuales si no sabes si el proveedor ya aceptó el mensaje. Una interrupción entre la aceptación del proveedor y la escritura de la marca local requiere conciliación.
5. Deja constancia en el registro privado de incidencias de la hora, el tipo de tarea, el resultado, el responsable y la hora de recuperación. Si no se puede resolver, escala al responsable de operación y al administrador del proveedor por el canal interno acordado. Queda pendiente asignar estos contactos y probar el canal.

## Prueba controlada antes de publicar

En una copia de ensayo con datos sintéticos, transporte de prueba y buzones controlados, compara el intento en WooCommerce, la aceptación del proveedor y la llegada al buzón. Verifica remitente y dominio efectivos, SPF, DKIM y DMARC en las cabeceras recibidas. Comprueba el selector con el proveedor y el dominio de retorno usado para rebotes. Si se confirma ZeptoMail, sigue su [guía de verificación del dominio](https://www.zoho.com/zeptomail/help/domains.html). Confirma qué otros sistemas envían desde el dominio antes de modificar el DNS.

| Caso de ensayo | Resultado esperado |
| --- | --- |
| Intento fallido repetido | Un aviso al comprador y otro al equipo según la configuración, sin repetir destinatario dentro del mismo tipo de aviso. |
| Pago recuperado antes de procesar el fallo | Se descarta el aviso fallido atrasado. El comprador recibe la confirmación de pago que corresponda. |
| Cancelación | El comprador recibe el mensaje de BSC y se conserva el aviso operativo de WooCommerce al equipo. |
| Reembolso parcial y segundo reembolso | Cada reembolso válido se notifica una vez. Si el pedido o el reembolso indicado ya no existe, se descarta el evento pendiente. |
| Preparación, envío y entrega | Verificar cada plantilla y su enlace de seguimiento. La entrega exige la evidencia definida por BSC. |
| Prueba de rechazo o rebote | Verificar el rechazo en el canal de ensayo del proveedor y confirmar que el equipo lo puede consultar. |
| Cola atrasada | Hacer aparecer la alerta en ensayo y verificar que se retira al resolver la demora. |

Registrar solo resultados y horas. Mantener credenciales, cabeceras, direcciones, identificadores de compradores y argumentos de tareas fuera del repositorio.

## Regresión local

Desde la raíz del tema, `php -n tests/transactional-queues.php` simula fallos, caducidad y recuperación. Para la integración usa PHP de Local con la base de ensayo, HPOS y la variable de proceso `BSC_LOCAL_INTEGRATION=1`. El comando `php tests/transactional-emails-integration.php` bloquea el transporte de WordPress y las peticiones HTTP. Los registros temporales se revierten al terminar. Estas pruebas no acreditan entrega a buzones externos.
