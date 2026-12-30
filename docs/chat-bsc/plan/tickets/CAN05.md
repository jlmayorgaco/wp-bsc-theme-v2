# CAN05 · Recuperar mensajes, acuses y borradores al reconectar

R2 · Canales y asistencia · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../CANALES.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Dar continuidad a los tres canales en dos pestañas y con dos asesoras. No dar por entregado un mensaje porque el servidor aceptó el comando.

## Entradas

- [CAN03](CAN03.md) Evitar envíos tardíos tras toma o pausa
- [PERF04](PERF04.md) Reducir el coste del refresco sin perder avisos
- [MSG02](MSG02.md) Ordenar ráfagas y conservar la versión que se respondió

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/SyncConversation.php`
- `plugins/bsc-chat/src/Infrastructure/Db/MessageDeliveryStore.php`
- `plugins/bsc-chat/src/Http/InboxController.php`
- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `docs/chat-bsc/contratos/Sincronizacion.yaml`
- `plugins/bsc-chat/tests/integration/CAN05.php`
- `tests/e2e/smoke/bsc-chat-can05.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CAN05.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh APP02`
- `bash tools/chat-test.sh META05`
- `bash tools/chat-test.sh META06`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Definir cursor opaco limitado a la cuenta y revisión autorizadas, paginación incremental y recuperación por instantánea si caduca. Incluir movimientos de cola y eventos de salida, edición o retirada que admita cada canal.
2. Conciliar ID de intento, ID externo, eco y estados en un único renglón. Separar fallos definitivos de resultados inciertos. Una conexión rota después de enviar exige conciliación o revisión antes de repetir.
3. Cancelar lecturas obsoletas y unir por ID sin sobrescribir borradores nuevos ni teletransportar el scroll. Renovar permisos y dueño tras reanudación, caída o relevo de pestaña.

## Criterios de aceptación

- [ ] Dos pestañas, desconexión, reconexión, eco y estados en orden inverso convergen al mismo historial sin duplicados ni retrocesos. Nota privada jamás llega al canal.
- [ ] Revocar el hilo durante la recuperación purga vista y borradores afectados. Cambiar de usuario o sesión no hereda mensajes, cursores ni ediciones.
- [ ] Con cursor vencido o hueco, reconstruir desde registros propios autorizados e indicar lo irrecuperable. Nunca prometer historial de Meta que la API no ofrece.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh CAN05`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-can05.spec.js --project=desktop --workers=1 --retries=0`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/CAN05.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [SIM06](SIM06.md), [OPS13](OPS13.md). Solicitar revisión sin cerrar la propia ficha.
