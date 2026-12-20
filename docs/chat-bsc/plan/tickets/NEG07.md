# NEG07 · Modo regalo

P3 · Venta consultiva · ola 11 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG07 acredita su alcance original. Para continuar «Modo regalo» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Con presupuesto y destinataria, proponer dos opciones de regalo disponibles.

Sin suposiciones sobre la piel de la destinataria.

## Entradas

- [CRM03](CRM03.md) Regalos, fidelización y recomendaciones compartibles
- [IA17](IA17.md) Asesoría de rutina guiada
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/GiftFinder.php`
- `plugins/bsc-chat/messages/es_CO/gift.md`
- `plugins/bsc-chat/tests/integration/NEG07.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un presupuesto y una ocasión devuelven dos opciones dentro del monto.
- [ ] Sin opciones dentro del presupuesto lo dice y ofrece la más cercana.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG07`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
