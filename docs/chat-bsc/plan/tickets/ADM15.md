# ADM15 · Calendario de campañas

P3 · Seguimiento · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM15 acredita su alcance original. Para continuar «Calendario de campañas» revisar [MKT15](MKT15.md) (Calendario, disparadores y secuencias consentidas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Primer envío simulado más respuesta cancela el segundo. Reprogramación mantiene un solo trabajo vigente.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Vista de mes con fechas comerciales, campañas programadas y automatizaciones activas. Cada fecha comercial avisa con la anticipación configurada y abre el constructor con su receta.

Las fechas vienen del calendario de MKT06 y se pueden agregar propias. En móvil la vista es una lista por fecha.

## Entradas

- [ADM07](ADM07.md) Campañas: lista y ciclo de vida
- [MKT06](MKT06.md) Calendario comercial y campañas de temporada
- [Roadmap](../ROADMAP.md), hito H6. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

Tras APP05 ya no hay vistas PHP. Esta pantalla es una sección de la aplicación (`#/…`), con el contrato de [APP.md](../APP.md): rutas REST existentes, estilos en `app.scss` y la redirección si había una `page=` antigua. Donde abajo se habla de descriptor de pantalla F09, `Menu.php` o `Assets.php`, aplica la navegación de la aplicación.


- `plugins/bsc-chat/app/src/sections/campaigns/Calendar.jsx`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `tests/e2e/smoke/bsc-chat-adm15.spec.js`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx`
- `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx`
- `plugins/bsc-chat/tests/integration/ADM15.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Una fecha próxima sin campaña muestra el aviso y lleva al constructor con la receta de temporada.
- [ ] Dos campañas el mismo día para la misma audiencia muestran advertencia de solapamiento.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm15.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
