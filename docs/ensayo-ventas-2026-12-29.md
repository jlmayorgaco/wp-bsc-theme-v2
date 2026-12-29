# Ensayo de compra del 29 de diciembre de 2026

El ensayo usa la copia local de MVP2 y un lote aislado sobre main 8f944aa1. La revisión de despliegue pertenece a OPS-05. Ningún resultado de este documento acredita una publicación o un cobro real.

## WEB-04 y WEB-02 · Wompi Colombia

Se crearon nueve intentos de COP 119.900 para ocho pedidos sintéticos de WooCommerce con HPOS. Las cuatro claves eran de prueba. Se comprobó el comercio, el ID de transacción, el método, la moneda, el importe y la referencia con lecturas privadas a Sandbox. No se usaron datos de compradores. El transporte solo admitió el host de pruebas con TLS verificado y sin redirección.

| Caso en Sandbox | Resultado del proveedor | Resultado en WooCommerce aislado |
| --- | --- | --- |
| Nequi rechazado | DECLINED | Fallido. Se liberó la reserva. |
| Reintento de Nequi sobre el mismo pedido | APPROVED | En proceso. Un único descuento de stock y una nota de verificación. |
| Tarjeta aprobada y posterior anulación | APPROVED y VOIDED | Se conservó el historial del pago y la reserva para revisión manual. |
| Tarjeta rechazada | DECLINED | Fallido. Se liberó la reserva. |
| Nequi sin retorno del navegador | APPROVED | Se confirmó con el manejador local y la consulta privada. |
| Nequi con número de error del simulador | ERROR | Fallido. Se liberó la reserva. |
| PSE aprobado | APPROVED | En proceso. Un solo descuento de inventario. |
| PSE rechazado antes de registrar la espera | DECLINED | El retorno inicial dejó el pedido pendiente hasta procesar la notificación de ensayo. |
| PSE rechazado tras la corrección | DECLINED | El retorno pasó directamente a fallido. Se recuperó todo el stock. |

Cada creación devolvió HTTP 201. En los nueve casos se observó PENDING en la creación. Tras consultar el estado final, el manejador recibió dos notificaciones construidas localmente con la misma transacción y consultó la API de Sandbox. Las repeticiones conservaron estado y existencias. Ningún pedido de prueba contó como ingreso. La anulación de tarjeta se verificó con una lectura posterior de VOIDED. La devolución parcial por COP 10.000 se registró solo en el pedido Nequi de ensayo con la opción de devolver dinero por la pasarela desactivada.

La entrega de notificaciones desde Wompi a una URL del comercio sigue sin comprobar. También faltan la prueba física desde Instagram en iOS y Android, el cotejo con el extracto y el procedimiento de devolución parcial del proveedor. Si el navegador integrado bloquea el pago, abrir el menú de Instagram y elegir abrir en el navegador externo. Antes de reintentar, comprobar el estado del pedido con su enlace privado.

Las regresiones de conciliación cubren el rechazo inmediato y la llegada tardía de un rechazo mientras otra transacción espera al banco. El panel de ventas y los nuevos envíos de GA4 y Meta excluyen una anulación marcada para revisión. Esto no revierte eventos ya enviados. Caja debe revisar la entrega y la devolución antes de liberar un pedido anulado.

Referencias de Wompi Colombia para [simulación](https://docs.wompi.co/docs/colombia/datos-de-prueba-en-sandbox/), [transacciones y anulación](https://docs.wompi.co/docs/colombia/transacciones/) y [eventos](https://docs.wompi.co/docs/colombia/eventos/).

## OPS-06 y WEB-01 · Reversión y recibos

El lote actualizado de 18 archivos se retiró del árbol de ensayo hasta recuperar main sin diferencias de contenido. Al aplicarlo otra vez se obtuvo el mismo parche. Se compararon los pedidos, los identificadores de los nueve intentos, los totales, las existencias, la devolución y la configuración en los tres estados. La verificación de sintaxis usó PHP 8.3.38. La integración de WooCommerce 11.1.2 con HPOS y MySQL usó PHP 8.2.29.

Los recibos abiertos sin sesión en Chromium y WebKit mostraron el importe correcto para aprobación, rechazo y anulación. Solo el rechazo ofreció otro intento. El enlace incorrecto ocultó el importe. Las ocho respuestas incluyeron la directiva de caché no-store. Una anulación detiene la confirmación pendiente de BSC. Estos ensayos no comprobaron los correos que ya hubiera entregado un proveedor externo.

## WEB-05, WEB-06, WEB-10 y WEB-12 · Tienda en ensayo

- La bolsa conservó el ícono y mostró únicamente la cifra. Se verificaron doble toque, errores de red y ocupación, límite de solicitudes, incremento hasta la última unidad, eliminación y retorno. El conteo de eventos se probó en el navegador con la salida a publicidad bloqueada.
- La búsqueda encontró protectores solares, priorizó el adecuado para piel grasa y reconoció la errata de booster. Al cambiar el inventario se invalidó la caché. En los dos motores se abrió una ficha 345 con teclado y otra por tacto. La marca agotada no se ofreció como disponible.
- El catálogo descartó productos agotados, por encargo, virtuales o sin precio. Al reservar la única unidad de una categoría, la vista vacía permitió quitar los filtros. Al liberar la unidad reapareció el producto.
- Mis puntos conservó el destino tras un ingreso fallido y mostró el saldo de la cuenta de ensayo. Al finalizar la sesión y volver con Atrás no se mostró el saldo anterior. Una segunda cuenta inició con cero puntos. Los destinos externos y desconocidos volvieron a Mi cuenta.

## OPS-07 · Prueba móvil y atención de incidentes

Operaciones de tienda revisa la señal. QA reproduce el fallo en la copia aislada. Ingeniería decide la reversión con el responsable de publicación. Como pauta propuesta, ejecutar al abrir y cerrar el turno de tienda, inmediatamente antes y después de publicar, a los cinco y quince minutos de publicar y cada quince minutos durante el turno. Usar hora de Bogotá. Mantener un solo proceso por entorno. La programación en el alojamiento y las notificaciones fuera del equipo de prueba quedan para OPS-05.

1. Usar Node y Playwright con Chromium instalado. Elegir un directorio privado y persistente fuera del sitio. En PowerShell, preparar la carpeta con `New-Item -ItemType Directory -Force -Path "$env:LOCALAPPDATA\BSC-monitor"`.
2. Ejecutar `node tools/bsc-storefront-probe.cjs public "$env:LOCALAPPDATA\BSC-monitor\public.json"` para revisar portada, categoría y botón de compra con lecturas públicas. El recorrido se detiene antes de modificar la bolsa. Usar `local` y `local.json` únicamente con el servidor de ensayo en 127.0.0.1, puerto 18717, producto crema-bsc-qa y total Bogotá de COP 129.900. El ensayo revisa bolsa, tarifa y Wompi sin enviar el pedido.
3. Revisar el estado JSON y el buzón interno contiguo con sufijo `.events.ndjson`. Ante el primer fallo repetir a los dos minutos. El segundo fallo consecutivo abre un incidente con señal `alert`. Mientras siga abierto, el proceso termina con código 2. Un fallo del ejecutor devuelve 1 y requiere revisión del propio monitor. Una muestra agotada se registra como `stock` y no resuelve una alarma previa.
4. En un móvil sin sesión, revisar la etapa indicada y otra referencia disponible. Comprobar el importe y la disponibilidad de la pasarela en ensayo. No registrar nombres, direcciones, credenciales ni enlaces privados. Si el fallo comenzó con el despliegue y se reproduce con dos productos, o si el total es incorrecto, detener el lanzamiento y recuperar el último código verificado por el flujo de DEPLOYMENT.md. Conservar los pedidos y la base de datos. Si falla el proveedor, escalar a soporte de pagos y evitar reintentos de compras pendientes.
5. Confirmar el SHA servido y repetir el recorrido completo con caché renovada. Comprobar una sola entrada `recovered` y anotar la hora del restablecimiento. Revisar aparte las compras pendientes de conciliación.

El ensayo con Chromium a 390 px reprodujo en orden un agotado, dos portadas vacías con HTTP 200, botón inactivo, otro agotado, pasarela ausente, tarifa fallida y recuperación. El archivo de eventos recibió exactamente una alerta y una recuperación. Las pruebas del estado y del acceso permitido se ejecutan con `node --test tests/bsc-storefront-probe.test.cjs`.
