# ADM16 · Constructor de campañas

P3 · Seguimiento · ola 15 · revisión especializada · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM16 acredita su alcance original. Para continuar «Constructor de campañas» revisar [UX09](UX09.md) (Dividir ajustes largos en pasos recuperables), [CNX02](CNX02.md) (Completar ciclo y coste de campaña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** A 390 px se llega al primer control y a la acción de cada paso sin atravesar otros formularios.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Cuatro pasos: cuándo, a quién, qué mensaje y qué límites. Recetas listas, tamaño de audiencia en vivo, vista previa con una clienta real, costo estimado y envío de prueba al número propio.

Solo ofrece los canales que la receta admite según las reglas de Meta. No permite activar sin plantilla aprobada, sin prueba enviada o con audiencia sin autorización.

## Entradas

- [ADM07](ADM07.md) Campañas: lista y ciclo de vida
- [MKT10](MKT10.md) Convivencia, topes y grupo de control
- [MKT12](MKT12.md) Oferta de campaña
- [Roadmap](../ROADMAP.md), hito H6. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

Tras APP05 ya no hay vistas PHP. Esta pantalla es una sección de la aplicación (`#/…`), con el contrato de [APP.md](../APP.md): rutas REST existentes, estilos en `app.scss` y la redirección si había una `page=` antigua. Donde abajo se habla de descriptor de pantalla F09, `Menu.php` o `Assets.php`, aplica la navegación de la aplicación.


- `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `tests/e2e/smoke/bsc-chat-adm16.spec.js`
- `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx`
- `tests/e2e/smoke/bsc-chat-adm07.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Armar una campaña de recompra, enviarse la prueba y programarla la deja en la lista con audiencia y costo.
- [ ] Elegir Instagram para una receta fuera de ventana no es posible y se explica. Una audiencia de cero bloquea la activación.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm16.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
