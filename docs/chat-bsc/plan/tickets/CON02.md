# CON02 · Asistente simulado y herramientas conectadas

P3 · Integración · ola 15 · revisión especializada · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CON02 acredita su alcance original. Para continuar «Asistente simulado y herramientas conectadas» revisar [VENTA02](VENTA02.md) (Respetar negación, riesgo y temas ajenos). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «No quiero comprar el aceite», «No me envíen el enlace de pago» y «No quiero cambiar mi dirección» dejan bolsa y pedido intactos.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

En modo simulación no hay proveedor de IA: el clasificador de `Module` devuelve null y todo lo que `LocalRules` no resuelve va a una asesora. Para la demostración local y las pruebas de punta a punta:

- **Proveedor simulado determinista** (puerto existente de clasificación y redacción), activo solo con `mode=simulation`: reconoce intenciones por reglas (saludo, producto, precio, comparar, presupuesto, rutina, envío, puntos, estado de pedido, comprar, hablar con asesora) y redacta solo con plantillas y herramientas, nunca texto libre. Con modo supervisado o automático se usa el proveedor real o ninguno, como hoy.
- **Acciones** para las intenciones huérfanas de `LocalRules` (`stock`, `price_concern`, `compare_sizes`, `lower_spend`) y la intención de estado de pedido.
- **`ComposeReply` y `ToolRegistry`** construidos en `Module::process_turn()` con Catalog, Knowledge, Shipping, `OrderTool` (NEG03) y `PointsTool` (NEG05); `[[kb:]]` acepta `order` y `points` en `ComposeReply` y `GroundingGuard`.
- **Autonomía en simulación**: `Drafted` por defecto para que la demostración responda sola; supervisado y automático siguen la configuración de ADM02.

Prioridad vigente: [ROADMAP §2.1](../ROADMAP.md). Inventario de conexión pendiente en las evidencias de las fichas de entrada.

## Entradas

- [CON01](CON01.md)
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Application/Assistant/ActionRegistry.php`
- `plugins/bsc-chat/src/Infrastructure/AI/LocalRules.php`
- `plugins/bsc-chat/src/Application/Assistant/Tools/ToolRegistry.php`
- `plugins/bsc-chat/src/Application/Assistant/ComposeReply.php`
- `plugins/bsc-chat/src/Infrastructure/AI/GroundingGuard.php`
- `plugins/bsc-chat/tests/integration/CON02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] En simulación, preguntas de producto, precio, envío, puntos y estado de pedido reciben respuesta sin asesora y con datos de herramientas; salud, reclamos y dudas sin fuente siguen yendo a una asesora.
- [ ] Con modo supervisado o automático el comportamiento no cambia respecto de hoy (prueba de paridad).
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, PHPCS, `npm run lint`. Evidencia en `docs/chat-bsc/evidencia/CON02.md`.
