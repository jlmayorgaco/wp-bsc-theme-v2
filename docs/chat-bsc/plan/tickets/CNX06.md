# CNX06 · Avisos privados y resumen operativo

R2 · Canales y asistencia · ola 29 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Registrar worker limitado al módulo con suscripción voluntaria. Alertar sin contenido personal, enlazar a cola autorizada y programar resumen diario.

## Entradas

- [SEC05](SEC05.md) Privacidad de suscripciones y permisos de administración
- [OPS10](OPS10.md) Escalar por turno, espera y disponibilidad
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM12](ADM12.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/assets/js/notify-worker.js`
- `plugins/bsc-chat/assets/js/notify.js`
- `plugins/bsc-chat/src/Application/Operations/NotifyTeam.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CNX06.php`
- `tests/e2e/smoke/bsc-chat-cnx06.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CNX06.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/NotifyStore.php` y `plugins/bsc-chat/src/Http/NotifyController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh ADM12`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [UX14](UX14.md).

## Criterios de aceptación

- [ ] Caso sin dueño supera umbral, llega un aviso simulado y se cancela al tomar. Resumen diario único en hora de tienda.
- [ ] Revocar permiso elimina endpoint. Navegador sin push conserva aviso interno. Ningún worker controla la tienda pública.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh CNX06`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx06.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX06.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
