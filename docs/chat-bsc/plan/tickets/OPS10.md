# OPS10 · Escalar por turno, espera y disponibilidad

R2 · Canales y asistencia · ola 28 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Resolver horario en zona de la tienda, feriados, responsable disponible, espera y escala por equipo. Conectar datos reales a la política.

Resolver [QA07-H03](../../evidencia/QA07.md) antes de habilitar un segundo equipo. Sustituir el equipo constante en Module::member y Module::agents por pertenencia explícita, comprobada también al asignar. Mantener un solo equipo hasta completar la transición.

## Entradas

- [SUP02](SUP02.md) Mostrar el alcance exacto del interruptor
- [OPS09](OPS09.md) Medir salud y recuperar cola estancada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM11](ADM11.md), [IN02](IN02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/tests/integration/QA07.php`
- `plugins/bsc-chat/src/Infrastructure/Db/TeamStore.php`
- `plugins/bsc-chat/src/Http/TeamController.php`
- `plugins/bsc-chat/src/Ports/TeamAccess.php`
- `plugins/bsc-chat/src/Admin/TeamPolicy.php`
- `plugins/bsc-chat/src/Application/Operations/NotifyTeam.php`
- `plugins/bsc-chat/app/src/sections/team/Team.jsx`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/OPS10.php`
- `tests/e2e/smoke/bsc-chat-ops10.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/OPS10.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/shell/Header.jsx` y `plugins/bsc-chat/app/src/shell/InboxControls.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh ADM11`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CNX06](CNX06.md).

## Criterios de aceptación

- [ ] Dos asesoras con idénticas capacidades y equipos A y B no se ven en listados ajenos ni pueden recibir sus hilos. Una persona sin pertenencia no hereda el equipo 1.
- [ ] Cierre del viernes y primer turno hábil calculan espera hábil y total. Asignación concurrente conserva un dueño.
- [ ] Ausencia de equipo deja pendiente sin respuesta de bot tras traspaso y sin avisos duplicados.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- Repetir `bash tools/chat-test.sh QA07` y actualizar solo la aserción de caracterización del hallazgo corregido, manteniendo el resto de la matriz.
- `bash tools/chat-test.sh OPS10`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops10.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/OPS10.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
