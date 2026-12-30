# PAGO01 · Conciliar cobros y devoluciones una sola vez

R1 · Venta y práctica · ola 24 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Conectar evento verificado del adaptador Wompi y transición Woo por referencia, moneda, importe y estado. Registrar clave única para confirmación y libro.

## Entradas

- [VENTA08](VENTA08.md) Recoger envío y perfil opcional en checkout
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [BI04](BI04.md) Libro de cobros, devoluciones y líneas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [BI09](BI09.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Analytics/ReconcilePayments.php`
- `plugins/bsc-chat/src/Application/Sales/ReconcileOrder.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/PAGO01.php`
- `docs/chat-bsc/evidencia/aceptacion/PAGO01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Sales/BindOrder.php` y `plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh SALE05`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [PAGO02](PAGO02.md), [BI14](BI14.md), [QA06](QA06.md).

## Criterios de aceptación

- [ ] Aprobado dos veces y pendiente tardío dejan un pedido pagado y una confirmación. La frase «ya pagué» nunca sustituye el evento.
- [ ] Importe incorrecto o firma inválida a revisión sin despacho. Reembolso parcial y total no duplican ingresos ni remensajes.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh PAGO01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PAGO01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
