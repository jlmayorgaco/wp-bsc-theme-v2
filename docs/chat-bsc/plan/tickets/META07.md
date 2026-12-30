# META07 · Entregar con protección de generación

P1 · Canales · ola 7 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META07 acredita su alcance original. Para continuar «Entregar con protección de generación» revisar [CAN03](CAN03.md) (Evitar envíos tardíos tras toma o pausa). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Tomar o pausar entre generación y entrega cancela la respuesta del bot. Dos workers compiten y solo uno entrega.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Reservar la salida, releer pausa, titular, autorización y generación inmediatamente antes del transporte. Persistir ID y fecha. Autorizar una sola cortesía de traspaso. Distinguir rechazo recuperable de resultado incierto.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [META05](META05.md) Ingreso confirmado y procesamiento ordenado
- [META06](META06.md) Política de salida y vencimiento del canal
- [IN04](IN04.md) Respuesta de asesora y nota privada
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/DeliverMessage.php`
- `plugins/bsc-chat/tests/integration/META07.php`
- `plugins/bsc-chat/src/Application/Data/MessageDeliveryContext.php`
- `plugins/bsc-chat/src/Ports/MessageDeliveryStore.php`
- `plugins/bsc-chat/src/Ports/TemplateChannelAdapter.php`
- `plugins/bsc-chat/src/Infrastructure/Db/MessageDeliveryStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

Usar Worker con el mismo wpdb para reservar la entrega. El HMAC del identificador externo se calcula por canal y cuenta. Aportar permisos, pausa y ventana actuales en la transacción. Ejecutar la recuperación de reservas vencidas. La cortesía requiere un evento asociado. Las plantillas requieren un adaptador compatible.

## Criterios de aceptación

- [ ] Con un envío aceptado y un acuse repetido hay un solo mensaje exterior. Un cambio de dueña invalida una salida pendiente.
- [ ] Timeout después de enviar se muestra como incierto. Ni el trabajador ni el panel reenvían por defecto. Una nota privada jamás se puede entregar.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META07` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [IA08](IA08.md), [OPS01](OPS01.md), [SALE02](SALE02.md).
