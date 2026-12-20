# CRM04 · Ficha verificada, preferencias y notas internas

R3 · Operación y fidelización · ola 29 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Unificar enlaces de cliente y pedido con perfil voluntario. Separar etiquetas, notas de equipo y atributos aptos para segmentar.

## Entradas

- [CNX01](CNX01.md) Resolver hechos reales y programar contactos
- [VENTA07](VENTA07.md) Verificar identidad y pedido exacto
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CRM01](CRM01.md), [ADM09](ADM09.md), [ADM10](ADM10.md), [ADM19](ADM19.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/CustomerProfile.php`
- `plugins/bsc-chat/src/Admin/OrderLink.php`
- `plugins/bsc-chat/assets/js/customer-tab.js`
- `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`
- `plugins/bsc-chat/tests/integration/CRM04.php`
- `tests/e2e/smoke/bsc-chat-crm04.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CRM04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php` y `plugins/bsc-chat/src/Application/Assistant/Tools/OrderTool.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CRM01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CRM05](CRM05.md), [BI14](BI14.md), [DAT01](DAT01.md).

## Criterios de aceptación

- [ ] Mostrar dos canales solo tras verificar identidad y permitir desvincular. Las notas nunca salen en chat, prompt o segmentación.
- [ ] Borrado elimina preferencias y vínculos sin tocar contabilidad obligatoria. Sin acceso no hay vista previa.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh CRM04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-crm04.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CRM04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
