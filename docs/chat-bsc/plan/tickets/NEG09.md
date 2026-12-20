# NEG09 · Demanda perdida y objeciones

P4 · Analítica · ola 15 · revisión estándar · trabajo local · hito H7

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG09 acredita su alcance original. Para continuar «Demanda perdida y objeciones» revisar [CNX05](CNX05.md) (Reportes de ventas, demoras y retención). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dataset de semana con cambio de día local y devolución cuadra con libro. Diferenciar cero, oculto, sin dato y fallo temporal.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Reporte de lo que las clientas piden y no hay, productos agotados más consultados y objeciones más frecuentes por periodo.

Solo datos agregados, sin texto de clientes. Una muestra pequeña se indica.

## Entradas

- [BI10](BI10.md) Consultas de reportes y exportación agregada
- [IA13](IA13.md) Base de conocimiento con fuente
- [Roadmap](../ROADMAP.md), hito H7.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

Tras APP05 ya no hay vistas PHP. Esta pantalla es una sección de la aplicación (`#/…`), con el contrato de [APP.md](../APP.md): rutas REST existentes, estilos en `app.scss` y la redirección si había una `page=` antigua. Donde abajo se habla de descriptor de pantalla F09, `Menu.php` o `Assets.php`, aplica la navegación de la aplicación.


- `plugins/bsc-chat/src/Application/Analytics/LostDemand.php`
- `plugins/bsc-chat/src/Application/Analytics/ObjectionReport.php`
- `plugins/bsc-chat/app/src/sections/reports/Demand.jsx`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/tests/integration/NEG09.php`
- `plugins/bsc-chat/routes/demand.php`
- `plugins/bsc-chat/app/src/sections/reports/Reports.jsx`
- `tests/e2e/smoke/bsc-chat-neg09.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`.

## Criterios de aceptación

- [ ] Varias consultas por un producto agotado aparecen agrupadas con su conteo.
- [ ] Un periodo sin datos no se dibuja como cero.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG09`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
