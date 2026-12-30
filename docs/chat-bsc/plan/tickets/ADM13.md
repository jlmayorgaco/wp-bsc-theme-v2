# ADM13 · Auditoría y privacidad desde la interfaz

P1 · Operación · ola 10 · revisión especializada · trabajo local · hito H7

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM13 acredita su alcance original. Para continuar «Auditoría y privacidad desde la interfaz» revisar [UX09](UX09.md) (Dividir ajustes largos en pasos recuperables), [SEC05](SEC05.md) (Privacidad de suscripciones y permisos de administración), [DAT01](DAT01.md) (Retirar vínculos, exportar y borrar por finalidad). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** A 390 px se llega al primer control y a la acción de cada paso sin atravesar otros formularios.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Registro legible de cambios y accesos con filtros. Exportar o borrar los datos de una clienta desde la interfaz, usando los casos de uso de OPS02.

Borrar exige permiso específico, doble confirmación y queda en auditoría. La exportación caduca y no se envía por canales del chat.

## Entradas

- [OPS02](OPS02.md) Exportación, borrado y política de conservación
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H7. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/privacy.php`
- `plugins/bsc-chat/assets/js/privacy.js`
- `sass/plugins/bsc-chat/assets/css/privacy.scss`
- `plugins/bsc-chat/assets/css/privacy.css`
- `plugins/bsc-chat/assets/css/privacy.css.map`
- `plugins/bsc-chat/screens/privacy.php`
- `tests/e2e/smoke/bsc-chat-adm13.spec.js`
- `plugins/bsc-chat/src/Application/Operations/AuditQueries.php`
- `plugins/bsc-chat/routes/audit.php`
- `docs/chat-bsc/contratos/ADM13.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Buscar una acción de configuración muestra quién, cuándo y qué cambió, sin valores secretos.
- [ ] Sin el permiso de privacidad no se ofrece exportar ni borrar.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm13.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
