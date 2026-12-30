# SUP02 · Mostrar el alcance exacto del interruptor

R0 · Atención y protección · ola 23 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Devolver lista efectiva de destinos. Nombrar WhatsApp e Instagram cuando Web siga activo. Añadir pausa Web independiente con estado desconocido seguro.

## Entradas

- [SUP01](SUP01.md) Reconciliar una pausa de resultado incierto
- [SEC03](SEC03.md) Entregar responsable y ventana reales por hilo
- [UX01](UX01.md) Verificar la carga integrada en el administrador
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM01](ADM01.md), [OPS07](OPS07.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/shell/Header.jsx`
- `plugins/bsc-chat/app/src/shell/InboxControls.jsx`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Http/ChannelsController.php`
- `plugins/bsc-chat/tests/integration/SUP02.php`
- `tests/e2e/smoke/bsc-chat-sup02.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SUP02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/settings/Channels.jsx` y `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app04.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [UX06](UX06.md), [CAN01](CAN01.md), [OPS10](OPS10.md).

## Criterios de aceptación

- [ ] Con WhatsApp pausado y Web activo, cada acción enumera lo afectado y el encabezado concuerda con el servidor.
- [ ] Cambio parcial o estado no consultado nunca muestra «Todos pausados». Registrar actor y alcance sin contenido.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SUP02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sup02.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SUP02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
