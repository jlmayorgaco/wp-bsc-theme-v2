# Ensayo local de venta

Desde la raíz del tema, ejecutar con PHP 8.2

```powershell
php plugins/bsc-chat/tests/integration/venta-local.php
```

El ensayo ejecuta QuoteCart, RedeemCart, OnPaid y PrepareShipment con puertos simulados en memoria. Comprueba cambios de precio y stock, restauración y reintento del carrito, pago rechazado, aprobación tardía, duplicados, segunda aprobación, solicitud única y conciliación de guía y eventos atrasados.

No conecta con WordPress, Wompi ni transportadoras. La aprobación tardía se simula sobre una fila existente. La entrega del transportista se registra como evento y requiere confirmación de la clienta para cerrar la entrega. No verifica persistencia concurrente, webhooks reales, integración del proveedor. El adaptador CarrierSandbox permanece sin red y no está habilitado para emisión real.

La segunda pasada incluye ReconcilePayments con compra y devolución repetidas y barrido. Verifica dos movimientos, dos líneas, saldo neto, prueba ausente y monto discrepante. Los dobles conservan claves de evidencia en memoria. Se ejecutaron BI09, BI10, PAGO01 y PAGO02 con la base de pruebas desechable disponible. Los ensayos de cobros incluyen reintentos y carreras de reserva.

El gancho bsc_order_tracking_saved se emite al guardar la guía en admin/bsc-orders-page.php. Module.php ya registra on_ship_guide con prioridad 5 antes de on_tracking_saved con prioridad 10. No se identificó un gancho de estado emitido por una transportadora. La conexión de observe requiere un proveedor contratado y eventos autenticados o sondeo mediante un adaptador real.
