# WEB05 · Conectar el canal web al núcleo

P1 · Integración · ola 13 · revisión especializada · trabajo local · hito H2

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de WEB05 acredita su alcance original. Para continuar «Conectar el canal web al núcleo» revisar [CAN04](CAN04.md) (Continuidad Web a WhatsApp con verificación), [LAN03](LAN03.md) (Evaluar acceso Web limitado). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** En móvil transferir conserva productos y asunto, sin notas, dirección o token de pago en enlace.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar lo que WEB01 y WEB02 dejaron apagado para que un mensaje del widget llegue a la bandeja y la respuesta de la asesora vuelva a la visitante.

- El núcleo admite el canal `web` en `InboundEvent`, `Identity`, `InboxQueries`, `WindowStatus`, `CommandInput`, `TeamPolicy` y en el enum de canal de `Routes`.
- El trabajo `web_ingest` tiene consumidor.
- El despachador llama a `WebChannel::send()`.
- `Module::resolve()` devuelve el controlador de WEB01.
- El widget de WEB02 se registra en la tienda.
- `VisitorSession::purge()` cuelga del watchdog.

No cambian los contratos ni las reglas de WEB01 y WEB02. El canal web no tiene ventana de 24 horas ni plantillas de Meta. Con el canal apagado no queda ninguna ruta pública, el widget no se carga y no se escribe nada.

## Entradas

- [WEB01](WEB01.md) Adaptador del canal web y sesión firmada
- [WEB02](WEB02.md) Widget de chat en la tienda
- [OPS07](OPS07.md) Conectar el Centro de control, el equipo, los avisos y las herramientas de bandeja
- Evidencias de WEB01 y WEB02, sección de conexión. [Roadmap](../ROADMAP.md), hito H2.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Application/Data/InboundEvent.php`
- `plugins/bsc-chat/src/Domain/Inbox/Identity.php`
- `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`
- `plugins/bsc-chat/src/Application/Inbox/WindowStatus.php`
- `plugins/bsc-chat/src/Application/Data/CommandInput.php`
- `plugins/bsc-chat/src/Admin/TeamPolicy.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/tests/integration/WEB05.php`
- `plugins/bsc-chat/src/Infrastructure/Db/InboxReader.php`
- `plugins/bsc-chat/src/Infrastructure/Db/MessageDeliveryStore.php`
- `plugins/bsc-chat/src/Application/Operations/NotifyTeam.php`
- `plugins/bsc-chat/src/Infrastructure/Web/WebChannel.php`
- `plugins/bsc-chat/src/Infrastructure/Db/EventStore.php`
- `docs/chat-bsc/openapi.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Ampliar cada lista de canal sin abrirla a valores arbitrarios. `web` no se acepta donde la regla es propia de Meta, como la ventana, las plantillas o el contacto saliente. Las aserciones de otras suites que cuentan rutas o canales se actualizan solo si el cambio es legítimo, y se dejan anotadas.

## Criterios de aceptación

- [ ] En simulación, una visitante abre sesión y escribe. El hilo aparece en la bandeja con canal web, la asesora lo toma y responde, y la visitante recibe la respuesta en su consulta.
- [ ] Ningún mensaje se duplica con reintentos. Otra sesión no lee ese hilo. WhatsApp e Instagram siguen igual. Con el canal apagado no hay rutas ni widget y no se escribe nada.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos y dos conexiones reales en la base desechable. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php WEB05` y la suite completa. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar.
