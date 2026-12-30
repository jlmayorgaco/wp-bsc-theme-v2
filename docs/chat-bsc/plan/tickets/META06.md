# META06 · Política de salida y vencimiento del canal

P1 · Canales · ola 4 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META06 acredita su alcance original. Para continuar «Política de salida y vencimiento del canal» revisar [SEC03](SEC03.md) (Entregar responsable y ventana reales por hilo). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Probar un segundo antes y después de vencer, cambio de responsable y reloj cliente desviado. Nunca sale texto no elegible.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Decidir si responder según cuenta, permiso, último mensaje elegible, tipo de comunicación, ventana y plantilla autorizada. Parámetros de política versionados por canal. Devolver razón legible.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [META02](META02.md) Contrato de canal y transporte de prueba
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Ports/ChannelPolicy.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/ChannelPolicy.php`
- `plugins/bsc-chat/tests/unit/META06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Con reloj fijo, probar inmediatamente dentro y fuera de la ventana configurada, incluyendo exactamente el límite y una plantilla válida cuando proceda.
- [ ] No abrir ventana por eco, lectura o comentario. Instagram no usa excepción humana desde bot. Política desconocida bloquea y deja sugerencia interna.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META06` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OUT02](OUT02.md), [META07](META07.md).
