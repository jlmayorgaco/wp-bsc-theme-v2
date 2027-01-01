# Embudo propio por sesión (BI-02)

Informe en **BSC → Informes → Embudo de compra**, con rango de fechas. Código en `inc/analytics/funnel.php`. Interruptor: opción `bsc_funnel_enabled` (activa por defecto).

## Canal y campaña de entrada

Cada episodio conserva el canal y la campaña de su primera visita con permiso. El informe reconoce las combinaciones de origen y medio de Enlaces de campaña y solo muestra nombres que están en la lista al entrar. Una etiqueta desconocida se agrupa sin guardar el texto de la URL. El canal WhatsApp indica el origen del enlace web y por sí solo no prueba asistencia humana.

El desglose comienza con esta versión. Las etapas anteriores siguen en los totales por dispositivo. El pedido conserva la etiqueta de entrada para atribuir un regreso tardío o una aprobación cuando ya caducó la sesión. Cada etapa figura en el día en que se registra, por lo que una venta puede aparecer en un intervalo posterior a la visita.

## Conciliación con GA4 y Meta

En Conversión, carga la cifra de cada proveedor por separado. Un cero confirmado se distingue de una cifra pendiente. Si hay registros sin pagos web acreditados de Wompi, revisa la fecha local, el tráfico de prueba y los duplicados. Si el proveedor recibe menos compras que las enviadas, revisa sus recibos antes de registrar la resolución. No se reenvían pedidos ni cobros. La comparación por proveedor usa la muestra mínima y solo admite diferencias enteras dentro del porcentaje configurado.

## Definiciones

- **Sesión con permiso.** Cookie propia `bsc_ep` (24 caracteres aleatorios, HttpOnly, 30 min de inactividad). Solo se crea si la persona aceptó la analítica. Sin permiso no se crea cookie ni se guarda nada. Los pedidos y las ventas siguen en WooCommerce.
- **Episodio.** Una oportunidad de compra: la sesión hasta que el pedido vuelve de Wompi. La página de gracias borra la cookie y la siguiente visita abre otro episodio.
- **event_id.** `hash(episodio | etapa | referencia)`. La referencia es el pedido en las etapas de pago. Impide contar dos veces recargas, pestañas o reintentos.

## Etapas y fuente

| Etapa | Señal |
|---|---|
| Sesión, ficha, bolsa, checkout | Servidor, al servir la página con permiso |
| Tarifa de envío mostrada | Servidor, al mostrar una tarifa en el checkout |
| Pedido creado para pagar con Wompi | Servidor, al crear el pedido |
| Error | Validación del checkout o pedido en estado fallido |
| Regreso de Wompi | Navegador al volver con la llave del pedido. El estado de la URL no se usa |
| Pago aprobado | `bsc_wompi_payment_verified` y `bsc_analytics_order_is_paid`. Es la única venta |

## Privacidad y retención

Se guardan contadores por día y dispositivo (`bsc_funnel_days`) y marcas seudónimas con hash (transitorios de 7 días). El pedido guarda solo el hash del episodio y el dispositivo. No hay correo, celular, IP ni dirección. Los contadores se podan según `bsc_metrics_retention_days`. Se excluyen administradores y editores, bots, precargas y el filtro `bsc_funnel_internal_traffic` (pruebas y automatizaciones).

## Cómo leerlo

La **cobertura de enlace** es pagos ligados a una sesión con permiso ÷ pagos web acreditados por WooCommerce en las mismas fechas. El resto compró sin permiso, desde otro dispositivo o antes de activar la medición. Las etapas no son sesiones de GA4 ni eventos: cada una cuenta sesiones. WhatsApp y talleres quedan fuera. Si hay caché de página que elimine `Set-Cookie`, la sesión no se abrirá en esas páginas.
