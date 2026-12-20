# MKT16 · Ofertas, contexto de respuesta y plantillas simuladas

R3 · Operación y fidelización · ola 34 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Revisar variables y texto antes de proponer plantilla. Resolver origen por mensaje, versión y vigencia y aplicar descuento solo con motor autorizado.

## Entradas

- [CNX02](CNX02.md) Completar ciclo y coste de campaña
- [IA28](IA28.md) Ensayar, comparar y publicar con confirmación
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [MKT09](MKT09.md), [MKT12](MKT12.md), [MKT13](MKT13.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/TemplateRegistry.php`
- `plugins/bsc-chat/src/Application/Outreach/DraftCopy.php`
- `plugins/bsc-chat/src/Application/Assistant/CampaignContext.php`
- `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx`
- `plugins/bsc-chat/tests/integration/MKT16.php`
- `tests/e2e/smoke/bsc-chat-mkt16.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/MKT16.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx` y `plugins/bsc-chat/src/Http/CampaignsController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh MKT09`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM07](SIM07.md), [CNX08](CNX08.md).

## Criterios de aceptación

- [ ] Duplicado idéntico concilia. Mismo nombre con contenido distinto exige revisión. Responder referencia la oferta correcta.
- [ ] Vencida, sin stock o con otra identidad no aplicar ni cobrar precio normal a ciegas.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh MKT16`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-mkt16.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/MKT16.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
