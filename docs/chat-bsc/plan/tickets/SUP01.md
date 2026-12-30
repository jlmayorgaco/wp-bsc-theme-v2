# SUP01 · Reconciliar una pausa de resultado incierto

R0 · Atención y protección · ola 20 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Capturar canal, cuenta, versión y clave al confirmar. Tras timeout bloquear el reenvío y consultar el estado autoritativo antes de ofrecer otra acción.

Consultar el [contrato de esta entrega](../CANALES.md) y conservar los flujos ya probados.

## Entradas

- [OPS01](OPS01.md) Observabilidad, pausa, reintento y recuperación
- [APP04](APP04.md) Ajustes y Equipo en la aplicación
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM14](ADM14.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/settings/Channels.jsx`
- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/src/Application/Operations/PauseChannel.php`
- `plugins/bsc-chat/tests/integration/SUP01.php`
- `tests/e2e/smoke/bsc-chat-sup01.spec.js`
- `plugins/bsc-chat/app/src/shell/Header.jsx`
- `docs/chat-bsc/evidencia/aceptacion/SUP01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/shell/Header.jsx` y `plugins/bsc-chat/app/src/sections/home/Home.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app04.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh APP01`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CNX07](CNX07.md), [SUP02](SUP02.md), [IA28](IA28.md).

## Criterios de aceptación

- [ ] La cabecera ya reconcilia la pérdida de acuse cuando la consulta siguiente funciona. Añadir pérdida también de esa consulta, éxito parcial y revocación durante el diálogo. No habilitar reenvío mientras siga incierto ni cambiar el alcance automáticamente.
- [ ] POST aplicado y respuesta perdida muestra «Comprobando» y luego Activo. Una sola escritura incluso al cambiar de cuenta.
- [ ] Sin can_pause no ofrecer botón. Ante 403 revocar acción y ante versión conflictiva refrescar sin confirmar por la usuaria.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SUP01`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sup01.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SUP01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
