# META01 · Verificación de webhooks y reto literal

P1 · Canales · ola 5 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META01 acredita su alcance original. Para continuar «Verificación de webhooks y reto literal» revisar [CAN01](CAN01.md) (Conectar WhatsApp mediante transporte inyectado). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Evento repetido crea un turno y una salida. Acuses enviados, entregados y leídos fuera de orden no retroceden.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Dos rutas de Meta con secret y token por cuenta. En GET devolver el reto literal y en POST verificar firma sobre bytes crudos con comparación segura antes de normalizar. Límite de tamaño y cuenta permitida.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `GET /webhooks/whatsapp` · Modo subscribe, token propio del canal, reto acotado · 200 texto plano o 403 · `Meta_verify_whatsapp` → `Http/WebhookController::challengeText`
- `GET /webhooks/instagram` · Modo subscribe, token propio del canal, reto acotado · 200 texto plano o 403 · `Meta_verify_instagram` → `Http/WebhookController::challengeText`

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/Signature.php`
- `plugins/bsc-chat/src/Http/WebhookController.php`
- `plugins/bsc-chat/tests/integration/META01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Reto correcto devuelve texto sin comillas. Lote firmado de prueba entra una vez al receptor inyectado antes de responder.
- [ ] Token errado, firma alterada, cuerpo grande o cuenta ajena no persisten datos. Error de almacenamiento deja al emisor reintentar.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [META05](META05.md).
