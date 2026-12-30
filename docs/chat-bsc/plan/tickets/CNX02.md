# CNX02 · Completar ciclo y coste de campaña

R3 · Operación y fidelización · ola 33 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Ofrecer editar, duplicar, pausar, reanudar y archivar por versión. Mostrar audiencia descontando exclusiones, control, coste y prueba dirigida a sumidero local.

## Entradas

- [MKT14](MKT14.md) Convivencia entre canales y grupo de control
- [APP05](APP05.md) Automatizaciones en la aplicación y retiro de vistas PHP
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM07](ADM07.md), [ADM16](ADM16.md), [MKT01](MKT01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx`
- `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx`
- `plugins/bsc-chat/src/Http/CampaignsController.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CampaignStore.php`
- `plugins/bsc-chat/tests/integration/CNX02.php`
- `tests/e2e/smoke/bsc-chat-cnx02.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CNX02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Outreach/ChooseChannel.php` y `plugins/bsc-chat/src/Application/Outreach/ScheduleCampaign.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP05`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app05.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [MKT15](MKT15.md), [MKT16](MKT16.md).

## Criterios de aceptación

- [ ] Duplicar no copia envíos ni aprobaciones. Pausar durante lote cancela pendientes y concilia en curso.
- [ ] Plantilla sin aprobar, presupuesto ausente, límite excedido o versión vieja bloquean programar en servidor.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh CNX02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx02.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
