# ADM01 · Centro de control y navegación del módulo

P1 · Experiencia · ola 9 · revisión estándar · trabajo local · hito H1

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM01 acredita su alcance original. Para continuar «Centro de control y navegación del módulo» revisar [SUP02](SUP02.md) (Mostrar el alcance exacto del interruptor), [UX06](UX06.md) (Una entrada en BSC y navegación por tareas), [UX08](UX08.md) (Inicio que prioriza trabajo pendiente). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Con WhatsApp pausado y Web activo, cada acción enumera lo afectado y el encabezado concuerda con el servidor.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Pantalla de inicio de Chat BSC y barra de navegación común descrita en PANEL. Muestra estado de cada canal, modo actual, chats en espera con el más antiguo, gasto de IA frente al tope y alertas. Botón de pausa del bot global y por canal.

La pausa exige permiso de configuración y confirmación, y queda en auditoría. Ningún secreto ni dato de clienta en esta pantalla.

## Entradas

- [UI01](UI01.md) Base visual BSC y navegación del administrador
- [UI02](UI02.md) Cliente REST, estado y sincronización
- [OPS01](OPS01.md) Observabilidad, pausa, reintento y recuperación
- [IA05](IA05.md) Límites por conversación y presupuesto
- [F09](F09.md) Puntos de extensión por descriptor
- [Roadmap](../ROADMAP.md), hito H1. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/home.php`
- `plugins/bsc-chat/assets/js/home.js`
- `sass/plugins/bsc-chat/assets/css/home.scss`
- `plugins/bsc-chat/assets/css/home.css`
- `plugins/bsc-chat/assets/css/home.css.map`
- `plugins/bsc-chat/screens/home.php`
- `tests/e2e/smoke/bsc-chat-adm01.spec.js`
- `plugins/bsc-chat/views/partials/nav.php`
- `plugins/bsc-chat/src/Application/Operations/ControlSummary.php`
- `plugins/bsc-chat/routes/control.php`
- `docs/chat-bsc/contratos/ADM01.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Pausar un canal detiene las respuestas automáticas y la pantalla lo refleja tras recargar. Reanudar no reenvía lo pendiente sin revisión.
- [ ] Con la cola atrasada o un canal caído aparece la alerta con su causa. Sin permiso de configuración el botón de pausa no se ofrece.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm01.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM02](ADM02.md), [ADM03](ADM03.md), [ADM05](ADM05.md), [ADM06](ADM06.md), [ADM07](ADM07.md), [ADM08](ADM08.md), [ADM11](ADM11.md), [ADM12](ADM12.md), [ADM13](ADM13.md), [ADM14](ADM14.md).
