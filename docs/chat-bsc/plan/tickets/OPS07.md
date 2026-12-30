# OPS07 · Conectar el Centro de control, el equipo, los avisos y las herramientas de bandeja

P1 · Operación · ola 12 · revisión especializada · trabajo local · hito H1

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS07 acredita su alcance original. Para continuar «Conectar el Centro de control, el equipo, los avisos y las herramientas de bandeja» revisar [SUP02](SUP02.md) (Mostrar el alcance exacto del interruptor). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Con WhatsApp pausado y Web activo, cada acción enumera lo afectado y el encabezado concuerda con el servidor.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar en el módulo las piezas de H1 que se aprobaron apagadas: el resumen y la pausa del Centro de control (ADM01), el equipo, los horarios y el reparto (ADM11), los avisos y el resumen diario (ADM12), y las respuestas rápidas, etiquetas, filtros y pospuestos (CX06). Cada pieza recibe su almacén, su controlador y su disparador. Las rutas declaradas por descriptor quedan registradas con su capacidad.

No cambia los contratos de esas fichas ni sus reglas. La pausa responde por WhatsApp e Instagram. La lista de la bandeja excluye los chats pospuestos y filtra por etiqueta. Un mensaje entrante despierta el pospuesto. Los reclamos de aviso son atómicos y caducan. Con el módulo apagado no queda superficie nueva.

## Entradas

- [OPS03](OPS03.md) Conectar el módulo supervisado y sus hooks
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [ADM11](ADM11.md) Equipo, horarios y asignación
- [ADM12](ADM12.md) Avisos al equipo y resumen diario
- [CX06](CX06.md) Productividad de la bandeja
- [Roadmap](../ROADMAP.md), hito H1. Integración pendiente registrada en las evidencias de ADM01, ADM11, ADM12 y CX06.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Http/OpsController.php`
- `plugins/bsc-chat/src/Http/ControlController.php`
- `plugins/bsc-chat/src/Http/TeamController.php`
- `plugins/bsc-chat/src/Http/InboxToolsController.php`
- `plugins/bsc-chat/src/Http/NotifyController.php`
- `plugins/bsc-chat/src/Infrastructure/Db/InboxReader.php`
- `plugins/bsc-chat/src/Infrastructure/Db/InboxToolsStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/NotifyStore.php`
- `plugins/bsc-chat/migrations/012_notify.php`
- `plugins/bsc-chat/routes/notify.php`
- `plugins/bsc-chat/tests/integration/OPS07.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas nuevas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. Migración reanudable y compatible, con el número reservado en esta ficha. No borra datos al desactivar. El reparto y el despertar de pospuestos corren fuera de una transacción exterior.

## Criterios de aceptación

- [ ] En simulación, un mensaje entrante pone el chat en espera, avisa una sola vez a quien está en turno, el reparto lo asigna sin pisar una toma manual y el Centro de control muestra la espera. Pausar todos los canales detiene WhatsApp e Instagram.
- [ ] Un chat pospuesto desaparece de la lista y vuelve al llegar un mensaje o a su hora. Dos pasadas concurrentes de reparto o de avisos no duplican asignaciones ni avisos. Apagar el módulo retira rutas, trabajos y avisos sin borrar datos.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos y dos conexiones reales en la base desechable. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS07` y la suite completa. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar.
