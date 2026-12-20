# VENTA06 · Enlace accionable seguro en el widget Web

R1 · Venta y práctica · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Representar una acción estructurada de checkout emitida por servidor con destino HTTPS de la tienda, sin interpretar HTML ni linkificar texto del modelo.

## Entradas

- [VENTA05](VENTA05.md) Validar y canjear la bolsa en WooCommerce
- [WEB02](WEB02.md) Widget de chat en la tienda
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CX01](CX01.md), [WEB03](WEB03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/assets/js/widget.js`
- `plugins/bsc-chat/src/Application/Web/CheckoutAction.php`
- `plugins/bsc-chat/src/Http/WebCartController.php`
- `plugins/bsc-chat/tests/integration/VENTA06.php`
- `tests/e2e/smoke/bsc-chat-venta06.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/VENTA06.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Storefront/Widget.php` y `plugins/bsc-chat/src/Application/Sales/RedeemCart.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh CX01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM05](SIM05.md), [ACC01](ACC01.md), [CX09](CX09.md).

## Criterios de aceptación

- [ ] En 390×570 y 1366×768 se activa por teclado y toque. Enlace revocado explica cómo pedir otro.
- [ ] Texto arbitrario, javascript, host ajeno y acción de otra sesión quedan inertes. No registrar el token en telemetría.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA06`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-venta06.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA06.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
