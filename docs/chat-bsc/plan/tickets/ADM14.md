# ADM14 · Activación guiada de canales

P1 · Canales · ola 10 · revisión estándar · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM14 acredita su alcance original. Para continuar «Activación guiada de canales» revisar [SUP01](SUP01.md) (Reconciliar una pausa de resultado incierto). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** POST aplicado y respuesta perdida muestra «Comprobando» y luego Activo. Una sola escritura incluso al cambiar de cuenta.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Lista de pasos por canal con estado comprobado: configuración presente, webhook verificado, plantillas aprobadas, mensaje de prueba recibido y enviado. Indica el siguiente paso.

Los secretos siguen fuera del panel y nunca se muestran. La pantalla solo informa si están presentes y son válidos.

## Entradas

- [META01](META01.md) Verificación de webhooks y reto literal
- [OPS01](OPS01.md) Observabilidad, pausa, reintento y recuperación
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H4. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/channels.php`
- `plugins/bsc-chat/assets/js/channels.js`
- `sass/plugins/bsc-chat/assets/css/channels.scss`
- `plugins/bsc-chat/assets/css/channels.css`
- `plugins/bsc-chat/assets/css/channels.css.map`
- `plugins/bsc-chat/screens/channels.php`
- `tests/e2e/smoke/bsc-chat-adm14.spec.js`
- `plugins/bsc-chat/src/Application/Operations/ChannelChecklist.php`
- `plugins/bsc-chat/routes/channel-setup.php`
- `docs/chat-bsc/contratos/ADM14.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Con el reto del webhook superado el paso aparece cumplido. Con una clave ausente el paso indica el nombre del ajuste que falta.
- [ ] Un canal no se puede activar con pasos pendientes.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm14.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
