# VENTA04 · Recomendar dentro del presupuesto

R1 · Venta y práctica · ola 18 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Resolver tope del combo en COP, distinguir menos de y hasta, y preguntar si incluye envío. Mostrar alternativa y fundamento verificable.

## Entradas

- [VENTA03](VENTA03.md) Cotizar varias líneas, variantes y cantidades
- [CAT06](CAT06.md) Recomendación y combo dentro del presupuesto
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CAT05](CAT05.md), [NEG02](NEG02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/WithinBudget.php`
- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/tests/integration/VENTA04.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Actions/RecommendProducts.php` y `plugins/bsc-chat/src/Application/Actions/BuildBundle.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CAT06`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA05](VENTA05.md), [IA29](IA29.md), [IA30](IA30.md).

## Criterios de aceptación

- [ ] Con «menos de $50.000» y opciones 48.000, 50.000 y 62.000 solo mostrar 48.000. «Hasta» admite el límite.
- [ ] Dos artículos individualmente baratos que exceden el total no forman combo. Sin opción pedir permiso para ampliar.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA04`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
