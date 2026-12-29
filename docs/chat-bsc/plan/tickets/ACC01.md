# ACC01 · Accesibilidad completa de tienda y panel

R1 · Venta y práctica · ola 29 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Evaluar WCAG 2.2 AA en recorridos con teclado y lector de pantalla. Añadir detección automática por estado, orientación y movimiento reducido.

## Entradas

- [QA08](QA08.md) Fijar referencias visuales aprobadas en WordPress
- [VENTA06](VENTA06.md) Enlace accionable seguro en el widget Web
- [SIM04](SIM04.md) Conducir la misma historia desde tres roles
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [WEB02](WEB02.md), [UI06](UI06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/pruebas/accesibilidad.md`
- `tests/e2e/smoke/bsc-chat-acc01.spec.js`
- `plugins/bsc-chat/assets/js/widget.js`
- `docs/chat-bsc/evidencia/aceptacion/ACC01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Http/WebCartController.php` y `plugins/bsc-chat/src/Storefront/Widget.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [QA11](QA11.md), [QA10](QA10.md).

## Criterios de aceptación

- [ ] Hacer una compra y una transferencia sin ratón. Errores identifican el campo, turno entrante anunciado una vez y foco vuelve al origen.
- [ ] Reflujo a 320 px y zoom 200 %, sin contenido tapado por WordPress. Documentar y bloquear por defectos críticos pendientes.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-acc01.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/ACC01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
