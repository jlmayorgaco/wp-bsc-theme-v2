# NEG09 · Demanda perdida y objeciones

P4 · Analítica · ola 15 · revisión estándar · trabajo local · hito H7

## Resultado y alcance

Reporte de lo que las clientas piden y no hay, productos agotados más consultados y objeciones más frecuentes por periodo.

Solo datos agregados, sin texto de clientes. Una muestra pequeña se indica.

## Entradas

- [BI10](BI10.md) Consultas de reportes y exportación agregada
- [IA13](IA13.md) Base de conocimiento con fuente
- [Roadmap](../ROADMAP.md), hito H7.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Analytics/LostDemand.php`
- `plugins/bsc-chat/src/Application/Analytics/ObjectionReport.php`
- `plugins/bsc-chat/views/demand.php`
- `plugins/bsc-chat/screens/demand.php`
- `plugins/bsc-chat/tests/integration/NEG09.php`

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
