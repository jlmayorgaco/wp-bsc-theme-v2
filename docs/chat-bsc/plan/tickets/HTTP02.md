# HTTP02 · Controladores REST de la bandeja

P1 · REST · ola 7 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de HTTP02 acredita su alcance original. Para continuar «Controladores REST de la bandeja» revisar [SEC01](SEC01.md) (Autorizar la bolsa en cada lectura y escritura), [CONTR01](CONTR01.md) (Inventariar contratos activos y corregir diferencias). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Solo lectura y un identificador ajeno dan denegación sin líneas, importe ni diferencia de existencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Registrar los 14 métodos Inbox y Notes a partir de los casos de uso de IN02 a IN04. Serializar las proyecciones exactas, nonce y no-store. Mantener separada la ruta de notas.

Aplicar el contrato registrado. Probar cookie, nonce, capacidad efectiva, equipo, permiso de objeto e idempotencia según operación. Serializar únicamente campos permitidos.

## Entradas

- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [IN03](IN03.md) Listas, historial, agentes y lecturas
- [IN04](IN04.md) Respuesta de asesora y nota privada
- [API](../../API.md), invariantes, ejemplos de comandos y errores. [Contrato HTTP](../../openapi.yaml).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Http/InboxController.php`
- `plugins/bsc-chat/src/Http/NotesController.php`
- `plugins/bsc-chat/tests/integration/HTTP02.php`
- `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`
- `plugins/bsc-chat/src/Infrastructure/Db/InboxReader.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

Usar el ámbito del servidor al resolver cuenta, equipo y responsable. El lector de cambios incluye la propiedad vigente para filtrar sin consultas adicionales. Mantener la ruta de notas separada. El montaje de rutas se realiza en OPS03.

## Criterios de aceptación

- [ ] Ejecutar un contrato por operación, incluyendo respuesta 202 de envío y 201 de nota, paginación, traspaso y conflicto.
- [ ] Probar un usuario sin notes, un agente no asignado y acceso de otro equipo por URL directa. No exponer campos internos de Woo ni contenido cifrado.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php HTTP02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [UI03](UI03.md), [UI04](UI04.md).
