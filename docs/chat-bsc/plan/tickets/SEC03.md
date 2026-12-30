# SEC03 · Entregar responsable y ventana reales por hilo

R0 · Atención y protección · ola 22 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Calcular permiso de respuesta, dueño y window_until en servidor por canal y cuenta. Revalidar al escribir y al entregar.

## Entradas

- [SEC01](SEC01.md) Autorizar la bolsa en cada lectura y escritura
- [META06](META06.md) Política de salida y vencimiento del canal
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [IN02](IN02.md), [CX07](CX07.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`
- `plugins/bsc-chat/src/Application/Inbox/WindowStatus.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/app/src/sections/conversations/Composer.jsx`
- `plugins/bsc-chat/tests/integration/SEC03.php`
- `tests/e2e/smoke/bsc-chat-sec03.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SEC03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Http/Routes.php` y `plugins/bsc-chat/src/Http/InboxController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh META06`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SEC04](SEC04.md), [SUP02](SUP02.md), [PERF03](PERF03.md), [CONTR01](CONTR01.md).

## Criterios de aceptación

- [ ] Probar un segundo antes y después de vencer, cambio de responsable y reloj cliente desviado. Nunca sale texto no elegible.
- [ ] Si falta el dato bloquear solo el envío sujeto a ventana. Permitir nota privada autorizada y explicar la alternativa.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SEC03`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sec03.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEC03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
