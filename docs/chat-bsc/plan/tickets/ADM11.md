# ADM11 · Equipo, horarios y asignación

P1 · Bandeja · ola 10 · revisión estándar · trabajo local · hito H1

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM11 acredita su alcance original. Para continuar «Equipo, horarios y asignación» revisar [OPS10](OPS10.md) (Escalar por turno, espera y disponibilidad). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Cierre del viernes y primer turno hábil calculan espera hábil y total. Asignación concurrente conserva un dueño.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Definir quién atiende y cuándo: horario por persona, disponibilidad, asignación automática opcional por turno y carga, y tiempo máximo de espera antes de avisar a supervisión.

La asignación automática nunca quita un chat ya tomado. Fuera de horario nadie recibe asignación.

## Entradas

- [IN02](IN02.md) Toma, traspaso, asignación y cierre
- [F04](F04.md) Acceso por capacidad y equipo
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H1. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/team.php`
- `plugins/bsc-chat/assets/js/team.js`
- `sass/plugins/bsc-chat/assets/css/team.scss`
- `plugins/bsc-chat/assets/css/team.css`
- `plugins/bsc-chat/assets/css/team.css.map`
- `plugins/bsc-chat/screens/team.php`
- `tests/e2e/smoke/bsc-chat-adm11.spec.js`
- `plugins/bsc-chat/src/Domain/Inbox/Shift.php`
- `plugins/bsc-chat/src/Application/Inbox/AutoAssign.php`
- `plugins/bsc-chat/src/Infrastructure/Db/TeamStore.php`
- `plugins/bsc-chat/migrations/010_team.php`
- `plugins/bsc-chat/routes/team.php`
- `plugins/bsc-chat/tests/integration/ADM11.php`
- `docs/chat-bsc/contratos/ADM11.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios. Migración reanudable y compatible, con el número reservado en esta ficha. No borra datos al desactivar.

## Criterios de aceptación

- [ ] Con dos asesoras en turno, dos esperas se reparten y cada una queda con una.
- [ ] Sin nadie en turno la espera queda en Por revisar y sale el aviso de supervisión al vencer el tiempo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM11`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
