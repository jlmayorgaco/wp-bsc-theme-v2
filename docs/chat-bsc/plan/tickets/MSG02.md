# MSG02 · Ordenar ráfagas y conservar la versión que se respondió

R0 · Atención y protección · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../CANALES.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Una compradora escribe «quiero dos», «del tónico», «mejor una». Guardar cada mensaje al recibirlo y producir una sola propuesta con la corrección. La baja y la petición de ayuda interrumpen el turno de inmediato.

## Entradas

- [MSG01](MSG01.md) Mantener el texto escrito durante un envío
- [CNX07](CNX07.md) Estados de entrega y errores que permiten actuar
- [META05](META05.md) Ingreso confirmado y procesamiento ordenado

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/ConversationTurn.php`
- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `plugins/bsc-chat/src/Infrastructure/Db/TurnStore.php`
- `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/MSG02.php`
- `tests/e2e/smoke/bsc-chat-msg02.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/MSG02.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh META05`
- `bash tools/chat-test.sh IA25`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Distinguir posición estable en el hilo, ID de proveedor y orden de proceso. Guardar cada entrada antes de agrupar. Acordar espera y tope configurables con reloj inyectado, sin dormir en HTTP.
2. Serializar por sitio, cuenta e hilo con versión y bloqueo recuperable. Un evento nuevo invalida el borrador automático anterior. Revalidar dueño, pausa y consentimiento justo antes de publicar.
3. Mostrar mensajes individuales en orden estable y anclar al primero sin leer. Una nota, un eco y un estado de entrega jamás abren un turno de clienta.

## Criterios de aceptación

- [ ] Mensajes con igual hora, fuera de orden y repetidos aparecen una vez cada uno. La propuesta sigue a la última línea incluida. Un evento tardío que cambia la compra obliga a reconfirmar.
- [ ] Con dos trabajadores y caída tras persistir, la recuperación no duplica una respuesta ni un efecto. Otra conversación avanza sin esperar.
- [ ] Una baja o toma humana durante la espera o durante la generación invalida la salida. Al reconectar, el cursor y el texto nuevo sobreviven.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh MSG02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-msg02.spec.js --project=desktop --workers=1 --retries=0`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/MSG02.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [CAN03](CAN03.md), [CAN05](CAN05.md), [CAN06](CAN06.md). Solicitar revisión sin cerrar la propia ficha.
