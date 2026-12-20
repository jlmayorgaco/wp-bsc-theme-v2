# META04 · Adaptador de Instagram

P1 · Canales · ola 4 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META04 acredita su alcance original. Para continuar «Adaptador de Instagram» revisar [CAN02](CAN02.md) (Conectar Instagram con identidad propia), [LAN07](LAN07.md) (Habilitar Instagram de forma independiente). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos cuentas con mismo alias nunca comparten hilo. Eco no genera respuesta y reintento no duplica.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Distinguir mensaje directo, referencia de historia, comentario con padre, reacción y eco. Vincular la cuenta profesional y el remitente de ese ámbito. Conservar referencia publicitaria solo si llega.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [META02](META02.md) Contrato de canal y transporte de prueba
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/Instagram.php`
- `plugins/bsc-chat/tests/fixtures/ig/direct.json`
- `plugins/bsc-chat/tests/fixtures/ig/comments.json`
- `plugins/bsc-chat/tests/unit/META04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un lote de mensaje y comentario en la misma publicación genera objetos separados. Una respuesta a historia conserva el origen permitido.
- [ ] Un eco no crea bucle. Comentario público no abre automáticamente un DM. Evento no reconocido se registra como no admitido sin filtrar texto.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [META05](META05.md).
