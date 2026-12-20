# CAN06 · Mostrar capacidades por canal y degradar formatos con claridad

R2 · Canales y asistencia · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../CANALES.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

En Web, WhatsApp e Instagram mostrar solo acciones respaldadas por la cuenta, permiso, tipo de conversación, ventana y versión. Asegurar salida comprensible si queda un adjunto sin soporte.

## Entradas

- [CAN02](CAN02.md) Conectar Instagram con identidad propia
- [IA31](IA31.md) Adjuntos de prueba con consentimiento y alternativa
- [MSG02](MSG02.md) Ordenar ráfagas y conservar la versión que se respondió

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/ChannelPolicy.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/InteractiveCodec.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/EventCodec.php`
- `plugins/bsc-chat/src/Application/Assistant/HandleMedia.php`
- `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`
- `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Composer.jsx`
- `docs/chat-bsc/contratos/CapacidadesCanal.yaml`
- `plugins/bsc-chat/tests/integration/CAN06.php`
- `tests/e2e/smoke/bsc-chat-can06.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CAN06.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh IA16`
- `bash tools/chat-test.sh META05`
- `bash tools/chat-test.sh APP02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Modelar texto, contexto de respuesta, multimedia, eventos de lectura, reacción, edición, retirada, historia, anuncio, comentario y respuesta privada según la matriz de canales. Separar recepción, presentación y envío.
2. Mostrar el mensaje citado o su indisponibilidad sin cruzar conversaciones. Tratar ecos y reacciones como eventos, no como nuevas preguntas. Una respuesta nativa del equipo debe detener la automatización en conflicto.
3. Probar formatos salientes permitidos, incluidos botones y plantilla cuando proceda. Si hay una nota de voz sin transcripción, ofrecer un único acuse autorizado y una alternativa humana.

## Criterios de aceptación

- [ ] Registrar una matriz por versión y cuenta con motivo para cada formato no admitido. Comprobar producto no elegible, archivo caducado y rechazo de identificadores completos en una conversación de pago.
- [ ] La cuenta sin una capacidad ofrece texto seguro o revisión humana y explica el límite. Sin permisos de salida, tampoco se envía la alternativa.
- [ ] Probar el mismo ID visible en las tres fuentes, una historia caducada, una reacción a mensaje ausente y un tipo desconocido sin perder los otros eventos del lote.
- [ ] Un comentario público no crea permiso general de DM. La actividad fuera de ventana no reactiva mensajes comerciales.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh CAN06`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-can06.spec.js --project=desktop --workers=1 --retries=0`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/CAN06.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [SIM06](SIM06.md), [OPS13](OPS13.md). Solicitar revisión sin cerrar la propia ficha.
