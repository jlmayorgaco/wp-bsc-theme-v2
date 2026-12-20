# TAL04 · Asistencia por QR y kit de la sesión

P3 · Talleres · ola 13 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de TAL04 acredita su alcance original. Para continuar «Asistencia por QR y kit de la sesión» revisar [TAL05](TAL05.md) (Registrar asistencia y entregar kit sin duplicar). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Repetir escaneo o guardar simultáneo entrega una vez y da estado verificable.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Separar QR público del kit y confirmación privada de asistencia por personal autorizado. Guardar lista curada por sesión. Pasar solo líneas elegidas al cotizador y marcar origen de taller.

La autoridad de cupos sigue en plugins/talleres. Usar funciones de store, checkout y orders. Separar entradas de productos físicos y comprobar dos intentos concurrentes.

## Entradas

- [TAL02](TAL02.md) Reserva por carrito y confirmación del taller
- [SALE08](SALE08.md) Cierre conversacional con aprobación explícita
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), cupos, reservas y asistencia. [Guía comercial](../../VENTAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Workshops/CheckIn.php`
- `plugins/bsc-chat/src/Application/Workshops/BuildSessionCart.php`
- `plugins/bsc-chat/src/Admin/WorkshopKits.php`
- `plugins/bsc-chat/src/Http/WorkshopPage.php`
- `plugins/bsc-chat/tests/integration/TAL04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un escaneo público no registra asistencia. Personal registra una vez. La clienta descarta productos que tiene y recibe nueva cotización.
- [ ] No inferir asistencia del pago. Variante agotada o retiro físico pendiente no se confirman automáticamente.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php TAL04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
