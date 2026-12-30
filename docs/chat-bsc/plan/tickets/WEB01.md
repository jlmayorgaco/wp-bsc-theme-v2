# WEB01 · Adaptador del canal web y sesión firmada

P1 · Canales · ola 6 · revisión especializada · trabajo local · hito H2

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de WEB01 acredita su alcance original. Para continuar «Adaptador del canal web y sesión firmada» revisar [CAN04](CAN04.md) (Continuidad Web a WhatsApp con verificación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** En móvil transferir conserva productos y asunto, sin notas, dirección o token de pago en enlace.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Tercer canal sobre `ChannelAdapter`. Una visitante anónima recibe una sesión firmada, envía mensajes por REST y lee respuestas por consulta incremental. El ingreso usa el mismo registro idempotente que Meta.

Ruta pública con límite de frecuencia por sesión e IP seudonimizada, tamaño máximo de mensaje y sin HTML interpretado. No expone hilos de otra sesión ni datos del equipo.

## Entradas

- [META02](META02.md) Contrato de canal y transporte de prueba
- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [DB02](DB02.md) Transacción y registro de entrada único
- [F05](F05.md) Cifrado, seudónimos y redacción
- [F09](F09.md) Puntos de extensión por descriptor
- [Roadmap](../ROADMAP.md), hito H2. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Web/WebChannel.php`
- `plugins/bsc-chat/src/Infrastructure/Web/VisitorSession.php`
- `plugins/bsc-chat/src/Http/WebChatController.php`
- `plugins/bsc-chat/routes/web.php`
- `plugins/bsc-chat/migrations/006_web.php`
- `plugins/bsc-chat/tests/integration/WEB01.php`
- `docs/chat-bsc/contratos/WEB01.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. Migración reanudable y compatible, con el número reservado en esta ficha. No borra datos al desactivar.

## Criterios de aceptación

- [ ] Enviar dos veces el mismo mensaje con la misma clave crea una sola entrada. La respuesta de la asesora llega a la sesión correcta y a ninguna otra.
- [ ] Sesión manipulada, vencida o de otro sitio recibe rechazo sin detalle. Superar el límite devuelve 429 y no encola trabajo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php WEB01`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [WEB02](WEB02.md).
