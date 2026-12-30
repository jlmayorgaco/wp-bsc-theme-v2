# Embudo propio por sesión (BI-02)

Informe en **BSC → Informes → Embudo de compra**, con rango de fechas. Código en `inc/analytics/funnel.php`. Interruptor: opción `bsc_funnel_enabled` (activa por defecto).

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
