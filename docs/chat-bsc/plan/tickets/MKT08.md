# MKT08 · Secuencias de dos pasos

P3 · Seguimiento · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT08 acredita su alcance original. Para continuar «Secuencias de dos pasos» revisar [MKT15](MKT15.md) (Calendario, disparadores y secuencias consentidas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Primer envío simulado más respuesta cancela el segundo. Reprogramación mantiene un solo trabajo vigente.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Un mensaje, una espera y como máximo un segundo intento.

Se detiene si la persona compra, responde, pide la baja o abre un reclamo. Nunca más de dos mensajes.

## Entradas

- [MKT07](MKT07.md) Disparadores por comportamiento
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/Sequence.php`
- `plugins/bsc-chat/src/Application/Outreach/AdvanceSequence.php`
- `plugins/bsc-chat/tests/integration/MKT08.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Sin respuesta al primero, el segundo sale tras la espera.
- [ ] Una respuesta entre ambos cancela el segundo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT08`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
