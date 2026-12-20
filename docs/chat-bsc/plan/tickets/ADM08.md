# ADM08 · Automatizaciones con interruptor y embudo

P3 · Seguimiento · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM08 acredita su alcance original. Para continuar «Automatizaciones con interruptor y embudo» revisar [MKT15](MKT15.md) (Calendario, disparadores y secuencias consentidas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Primer envío simulado más respuesta cancela el segundo. Reprogramación mantiene un solo trabajo vigente.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Una tarjeta por automatización: carrito, pago fallido, recompra, no compró, bienvenida, reactivación, puntos por vencer, cumpleaños, reseña, reposición y contraentrega. Cada una con interruptor, espera, mensaje, canal y embudo.

Todas arrancan apagadas. Encender exige que exista plantilla aprobada cuando el canal la requiere. El embudo distingue enviados, entregados, respuestas y ventas.

## Entradas

- [OUT08](OUT08.md) Panel de seguimiento y motivos de bloqueo
- [MKT07](MKT07.md) Disparadores por comportamiento
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H6. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

Tras APP05 ya no hay vistas PHP. Esta pantalla es una sección de la aplicación (`#/…`), con el contrato de [APP.md](../APP.md): rutas REST existentes, estilos en `app.scss` y la redirección si había una `page=` antigua. Donde abajo se habla de descriptor de pantalla F09, `Menu.php` o `Assets.php`, aplica la navegación de la aplicación.


- `plugins/bsc-chat/app/src/sections/automations/Automations.jsx`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `tests/e2e/smoke/bsc-chat-adm08.spec.js`
- `plugins/bsc-chat/src/Application/Outreach/AutomationQueries.php`
- `plugins/bsc-chat/routes/automations.php`
- `docs/chat-bsc/contratos/ADM08.yaml`
- `plugins/bsc-chat/app/src/sections/automations/Followups.jsx`
- `plugins/bsc-chat/tests/integration/ADM08.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Encender una automatización la deja activa para nuevos casos y apagarla cancela lo agendado.
- [ ] Una automatización sin plantilla aprobada no se puede encender y explica qué falta.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm08.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
