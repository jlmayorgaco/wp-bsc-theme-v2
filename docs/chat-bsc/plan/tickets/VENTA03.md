# VENTA03 · Cotizar varias líneas, variantes y cantidades

R1 · Venta y práctica · ola 17 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Sustituir simulated_quote de primera coincidencia por selección explícita de varias líneas. Reusar moneda, variante y stock dual sin reservar al preguntar.

Consultar el [contrato de esta entrega](../ASISTENTE.md) y conservar los flujos ya probados.

## Entradas

- [VENTA02](VENTA02.md) Respetar negación, riesgo y temas ajenos
- [CAT03](CAT03.md) Precio, disponibilidad y aclaración
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CAT01](CAT01.md), [CAT02](CAT02.md), [NEG01](NEG01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/BuildSelection.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/tests/integration/VENTA03.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php` y `plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CAT03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA04](VENTA04.md).

## Criterios de aceptación

- [ ] «Dos limpiadores y un tónico» conserva ambas líneas y tres unidades. Una variante sin especificar se pregunta antes de cotizar. Un cambio en ráfaga invalida la propuesta anterior.
- [ ] «Un protector solar suave y dos espumas calmantes» da dos líneas, tres unidades y suma exacta o pide la variante que falta.
- [ ] Sin stock suficiente no omitir artículos ni cambiar marca. Editar cantidad invalida la aprobación previa.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA03`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
