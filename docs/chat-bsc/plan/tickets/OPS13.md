# OPS13 · Guiar la conexión desde Ajustes y verificar cada cuenta

R2 · Canales y asistencia · ola 28 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../CANALES.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Guiar a una administradora desde una instalación limpia hasta una comprobación por proveedor, sin exponer secretos ni activar envíos como efecto de guardar una clave.

## Entradas

- [OPS09](OPS09.md) Medir salud y recuperar cola estancada
- [CAN05](CAN05.md) Recuperar mensajes, acuses y borradores al reconectar
- [CAN06](CAN06.md) Mostrar capacidades por canal y degradar formatos con claridad
- [IA26](IA26.md) Conectar DeepSeek con presupuesto y salida estructurada
- [SEC02](SEC02.md) Secretos protegidos y rotación verificable

## Archivos propios

- `plugins/bsc-chat/app/src/sections/settings/Channels.jsx`
- `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`
- `plugins/bsc-chat/src/Application/Operations/ConnectionCheck.php`
- `plugins/bsc-chat/src/Http/ChannelsController.php`
- `plugins/bsc-chat/src/Module.php`
- `docs/chat-bsc/operacion/conexiones.md`
- `plugins/bsc-chat/tests/integration/OPS13.php`
- `tests/e2e/smoke/bsc-chat-ops13.spec.js`
- `plugins/bsc-chat/src/Http/ChannelSetupController.php`
- `plugins/bsc-chat/src/Infrastructure/AI/ConnectionDiagnostics.php`
- `plugins/bsc-chat/routes/connection-check.php`
- `docs/chat-bsc/contratos/OPS13.yaml`
- `docs/chat-bsc/evidencia/aceptacion/OPS13.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh APP04`
- `bash tools/chat-test.sh ADM20`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app04.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Mostrar pasos recuperables de entorno, identidad, credenciales, permisos, callback, suscripción, cola, recepción y respuesta. Indicar qué verifica cada paso y qué exige una intervención del titular externo.
2. Incluir acciones distintas para validar localmente, comprobar acceso remoto con autorización, probar con destinatario permitido y habilitar modo supervisado. Separar canal, cuenta, entorno y finalidad.
3. Mostrar última verificación, caducidad, fallo con siguiente acción, rotación y desconexión por cuenta. Invalidar pruebas anteriores si cambia una credencial, versión o identidad.

## Criterios de aceptación

- [ ] Con dobles, un token válido pero cuenta incorrecta, permiso ausente, webhook sin verificar, cron detenido o plantilla rechazada bloquea solo lo correspondiente.
- [ ] Tras recargar continúa el mismo paso, sin secretos en HTML, API, consola, exportación ni historial. Un rol de lectura no puede probar o habilitar conexiones.
- [ ] Recorrer Web, WhatsApp, Instagram y DeepSeek desde Ajustes en móvil y escritorio. El flujo local intercepta toda red externa.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh OPS13`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops13.spec.js --project=desktop --workers=1 --retries=0`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/OPS13.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [QA12](QA12.md). Solicitar revisión sin cerrar la propia ficha.
