# SIM06 · Ensayar caídas de proveedor y traspaso

R2 · Canales y asistencia · ola 29 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Añadir controles de entrega, pausa, toma concurrente, fuera de horario, ventana vencida, eco y coste con reloj falso.

Consultar el [contrato de esta entrega](../SIMULACION.md) y conservar los flujos ya probados.

## Entradas

- [SIM05](SIM05.md) Reproducir compra, cobro y entrega sin CLI
- [IA29](IA29.md) Copiloto de ventas y traspaso explicado
- [IA31](IA31.md) Adjuntos de prueba con consentimiento y alternativa
- [CX09](CX09.md) Tarjetas de producto y ayuda visible en Web
- [IA34](IA34.md) Probar límites de tema y autoridad en el flujo completo
- [CAN05](CAN05.md) Recuperar mensajes, acuses y borradores al reconectar
- [CAN06](CAN06.md) Mostrar capacidades por canal y degradar formatos con claridad
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM06](ADM06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Simulation/ChannelScenario.php`
- `plugins/bsc-chat/app/src/sections/simulation/ChannelEvents.jsx`
- `plugins/bsc-chat/tests/integration/SIM06.php`
- `tests/e2e/smoke/bsc-chat-sim06.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SIM06.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/assistant/Assistant.jsx` y `plugins/bsc-chat/app/src/sections/assistant/Knowledge.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP03`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app03.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM07](SIM07.md).

## Criterios de aceptación

- [ ] Contemplar desconexión y dos pestañas de CAN05, degradación de CAN06, límites y captura con texto no confiable de IA34. Los resultados inciertos quedan visibles para revisión.
- [ ] Un turno de cada canal llega a una bandeja sin mezclar identidades. Error de IA crea borrador o deriva sin inventar precio.
- [ ] Interrumpir durante envío y repetir evento nunca produce doble salida. Informe incluye decisiones y cero llamadas reales.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SIM06`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim06.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM06.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
