# CON01 · Catálogo de textos completo y regenerado

P3 · Integración · ola 14 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CON01 acredita su alcance original. Para continuar «Catálogo de textos completo y regenerado» revisar [UX07](UX07.md) (Mensajes breves con acción siguiente). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Fallo al validar proveedor explica cómo reintentar o pedir acceso. Nunca muestra HTML crudo.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

`generated/copy.php` está vacío desde el origen y `node tools/build-bsc-chat-copy.cjs` falla porque `sources` lista cuatro archivos que nunca existieron (`prompts/report-intent.md`, `reminder.md`, `care.md`, `workshop.md`; pertenecen a fichas pausadas de H6). Sin catálogo, `MarkdownReplies::render()` falla y todo turno termina derivado.

- Quitar de `sources` las fuentes inexistentes (se añaden con su ficha). Registrar en `sources` y en `MarkdownReplies::MARKERS` todas las plantillas existentes de `messages/es_CO/` y `prompts/` con sus marcadores reales (incluidas `order-status`, `showroom`, `media-image`, `media-voice`, `rating`, `delivery`, `tracking`).
- Regenerar `generated/copy.php` y comprobar `--check`. El chequeo en `npm run lint` lo añade el coordinador al integrar (package.json está reservado por APP01).
- Las pruebas que usaban réplicas del compositor porque el catálogo estaba vacío pasan a usar el catálogo real donde sea posible; ninguna prueba debe depender de que esté vacío.

Prioridad vigente: [ROADMAP §2.1](../ROADMAP.md). Inventario de conexión pendiente en las evidencias de las fichas de entrada.

## Entradas

- [SALE08](SALE08.md)
- [NEG03](NEG03.md)
- [POS02](POS02.md)
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] `node tools/build-bsc-chat-copy.cjs --check` pasa y `copy.php` contiene todas las plantillas existentes; cada marcador usado en una plantilla está en su lista y viceversa.
- [ ] Toda plantilla pasa el `GroundingGuard` real sección por sección.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, PHPCS, `npm run lint`. Evidencia en `docs/chat-bsc/evidencia/CON01.md`.
