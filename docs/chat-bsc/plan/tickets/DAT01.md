# DAT01 · Retirar vínculos, exportar y borrar por finalidad

R3 · Operación y fidelización · ola 37 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Enlazar herramientas de privacidad WP, cola, datos de ensayo, medios, índices y exportaciones. Documentar conservación configurable y excepciones autorizadas.

## Entradas

- [BI16](BI16.md) Medir satisfacción y ensayos de guion
- [SEC05](SEC05.md) Privacidad de suscripciones y permisos de administración
- [CRM04](CRM04.md) Ficha verificada, preferencias y notas internas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OPS02](OPS02.md), [ADM13](ADM13.md), [BI02](BI02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/settings/Privacy.jsx`
- `plugins/bsc-chat/src/Application/Operations/PrivacyJobs.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/DAT01.php`
- `tests/e2e/smoke/bsc-chat-dat01.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/DAT01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/reports/Reports.jsx` y `plugins/bsc-chat/src/Infrastructure/Db/NotifyStore.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OPS02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM07](SIM07.md).

## Criterios de aceptación

- [ ] Tras procesar una retirada, reinyectar un evento ya procesado y recargar una pestaña antigua. No debe reaparecer el cuerpo, adjunto o vínculo eliminado. Probar restauración de copia y reaplicación de las restricciones de borrado antes de habilitar lecturas.
- [ ] Borrado reanudable interrumpido dos veces no restaura etiquetas ni campañas. Verificar trazabilidad por ID opaco.
- [ ] Identidad sin verificar bloquea exportar. Conservar supresión mínima y separar contabilidad de marketing.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh DAT01`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-dat01.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/DAT01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
