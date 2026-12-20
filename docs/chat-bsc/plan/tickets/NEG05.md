# NEG05 · Bubble Points en el chat

P3 · Fidelización · ola 11 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG05 acredita su alcance original. Para continuar «Bubble Points en el chat» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Con identidad verificada: saldo, equivalencia en pesos, próximos vencimientos y canje dentro del enlace de compra.

El saldo y la equivalencia salen del sistema de puntos. El canje se aplica en el checkout.

## Entradas

- [CRM02](CRM02.md) Bubble Points y encargos del showroom
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [IA14](IA14.md) Respuesta redactada con herramientas de lectura
- [Roadmap](../ROADMAP.md), hito H5.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Assistant/Tools/PointsTool.php`
- `plugins/bsc-chat/src/Application/Loyalty/PointsValue.php`
- `plugins/bsc-chat/messages/es_CO/points.md`
- `plugins/bsc-chat/tests/integration/NEG05.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Una clienta verificada ve su saldo y su valor en pesos.
- [ ] Sin verificación solo se explica el programa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG05`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
