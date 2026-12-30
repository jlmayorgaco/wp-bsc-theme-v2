# VENTA05 · Validar y canjear la bolsa en WooCommerce

R1 · Venta y práctica · ola 22 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Revalidar línea, precio, reserva dual, método y revisión antes de emitir y canjear token efímero. Resolver carrito existente con confirmación.

## Entradas

- [VENTA04](VENTA04.md) Recomendar dentro del presupuesto
- [BOL01](BOL01.md) Aislar la bolsa al cambiar de conversación
- [SEC01](SEC01.md) Autorizar la bolsa en cada lectura y escritura
- [SALE03](SALE03.md) Canje seguro en el navegador de la tienda
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [SALE01](SALE01.md), [CON03](CON03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/RedeemCart.php`
- `plugins/bsc-chat/src/Application/Sales/QuoteCart.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php`
- `plugins/bsc-chat/tests/integration/VENTA05.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php` y `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh SALE03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA06](VENTA06.md), [VENTA08](VENTA08.md), [CRM05](CRM05.md).

## Criterios de aceptación

- [ ] Precio distinto o última unidad vendida obliga a nueva cotización y aprobación. Ningún cambio silencioso.
- [ ] Canje duplicado no suma unidades. Expirado o de otra sesión no revela contenido. Volver preserva carrito anterior.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA05`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
