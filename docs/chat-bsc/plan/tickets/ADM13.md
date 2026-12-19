# ADM13 · Auditoría y privacidad desde la interfaz

P1 · Operación · ola 10 · revisión especializada · trabajo local · hito H7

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
