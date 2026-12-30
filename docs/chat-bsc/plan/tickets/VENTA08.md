# VENTA08 · Recoger envío y perfil opcional en checkout

R1 · Venta y práctica · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Usar campos obligatorios de la tienda y calcular envío antes del pago si afecta el total. Tras el pago completar solo datos pendientes por sesión verificada. Ofrecer cuenta opcional.

## Entradas

- [VENTA05](VENTA05.md) Validar y canjear la bolsa en WooCommerce
- [VENTA07](VENTA07.md) Verificar identidad y pedido exacto
- [SALE04](SALE04.md) Vincular checkout y pedido con reservas existentes
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CRM01](CRM01.md), [NEG04](NEG04.md), [CAT04](CAT04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/BindOrder.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php`
- `plugins/bsc-chat/src/Application/Sales/ProfileChoice.php`
- `plugins/bsc-chat/tests/integration/VENTA08.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA08.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Sales/RedeemCart.php` y `plugins/bsc-chat/src/Application/Sales/QuoteCart.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh SALE04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [PAGO01](PAGO01.md), [ENV01](ENV01.md).

## Criterios de aceptación

- [ ] Recoger datos sensibles solo en la tienda protegida. El mensaje por canal nunca pide documentos completos, credenciales ni números financieros. No repetir datos recibidos espontáneamente en trazas o en el modelo.
- [ ] Invitada completa sin perfil. Al aceptar verificar correo antes de asociar, sin tomar una cuenta existente por coincidencia.
- [ ] Cambio de dirección posterior que altera tarifa, pedido preparado o sobrepago requiere revisión. Sin direcciones en prompts.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA08`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA08.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
