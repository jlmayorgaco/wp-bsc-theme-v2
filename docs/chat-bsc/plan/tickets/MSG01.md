# MSG01 · Mantener el texto escrito durante un envío

R0 · Atención y protección · ola 20 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Separar petición y borrador por hilo, sesión, modo y revisión. Al aceptar limpiar solo la versión enviada. Conservar al ir a Inicio y volver.

Consultar el [contrato de esta entrega](../CANALES.md) y conservar los flujos ya probados.

## Entradas

- [APP02](APP02.md) Conversaciones en la aplicación
- [IN04](IN04.md) Respuesta de asesora y nota privada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [UI05](UI05.md), [UI08](UI08.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/conversations/Composer.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `tests/e2e/smoke/bsc-chat-msg01.spec.js`
- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `docs/chat-bsc/evidencia/aceptacion/MSG01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/conversations/List.jsx` y `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CNX07](CNX07.md), [MSG02](MSG02.md), [SEC04](SEC04.md), [UX10](UX10.md).

## Criterios de aceptación

- [ ] Reproducir OPE-2, OPE-3 y OPE-5 sobre la sesión en Shell.jsx. La navegación Atrás ya tiene cobertura parcial en APP02. Repetir con edición posterior, nota, nueva sesión y permiso retirado.
- [ ] Enviar A1, teclear A2 y recibir el acuse. A2 sigue visible. Enviar B1 mientras A sigue pendiente crea su propio comando.
- [ ] Nota nunca sale como mensaje. Al salir de sesión o perder acceso purgar memoria, sin guardar texto en disco.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-msg01.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/MSG01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
