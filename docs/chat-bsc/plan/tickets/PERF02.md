# PERF02 · Ensayar latencia y caché con dos asesoras

R0 · Atención y protección · ola 25 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Probar el cambio 922ed33 con dos perfiles aislados, red lenta, nueva entrada y pestaña oculta. Medir pulso, solicitudes y coste SQL.

## Entradas

- [PERF04](PERF04.md) Reducir el coste del refresco sin perder avisos
- [PERF01](PERF01.md) Comprobar dependencias de WordPress por pantalla
- [UX12](UX12.md) Buscar en toda la bandeja autorizada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [QA04](QA04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/pruebas/latencia-bandeja.md`
- `tests/e2e/smoke/bsc-chat-perf02.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/PERF02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/live.js` y `plugins/bsc-chat/src/Http/InboxController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [UX11](UX11.md).

## Criterios de aceptación

- [ ] Segunda asesora recibe aviso en p95 ≤5 s, sin exponer chat ajeno ni duplicar el pulso al navegar.
- [ ] Una hora simulada no acumula timers. Comparar SSE solo si falla el objetivo y dejar decisión con datos.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-perf02.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PERF02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
