# SIM09 · Conectar las ocho secciones a una sesión demo aislada

R1 · Venta y práctica · ola 24 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../SIMULACION.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Preparar la fuente de datos que consumirá SIM03. Una sección abierta en demo debe leer y modificar únicamente la ejecución del actor. Reutilizar las vistas actuales.

## Entradas

- [SIM02](SIM02.md) Exponer escenarios y comandos de simulación
- [SIM08](SIM08.md) Generar una tienda ficticia coherente y reproducible
- [SEC04](SEC04.md) Purgar datos al perder permisos durante la sesión

## Archivos propios

- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `plugins/bsc-chat/app/src/sections/simulation/DemoClient.js`
- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/src/Application/Simulation/ProjectViews.php`
- `plugins/bsc-chat/src/Http/SimulationController.php`
- `docs/chat-bsc/contratos/Simulacion.yaml`
- `tests/e2e/smoke/bsc-chat-sim09.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SIM09.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh APP01`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-bi11.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Encapsular cliente, suscripciones, caché, difusiones, cursores, peticiones en vuelo y borradores por sitio, rol, ejecución y generación. Desmontar recursos anteriores antes de montar la siguiente fuente.
2. Definir proyecciones y comandos explícitos por área en el contrato de SIM02. Cubrir las ocho áreas. Ajustes y credenciales de proveedor se representan con datos ficticios. Una operación ausente queda desactivada con motivo, sin respaldo a REST comercial.
3. Instrumentar interceptores de red y mostrar recuperación ante caducidad. Cubrir dos pestañas en ámbitos distintos, salida, Atrás, recarga y revocación.

## Criterios de aceptación

- [ ] Navegar por las ocho áreas con los componentes de producción y verificar que el importe de un mismo pedido coincide en hilo, campaña e informe.
- [ ] Cambiar de ámbito con respuesta tardía y señal entre pestañas no mezcla datos. Una sesión vencida no cambia silenciosamente a la tienda.
- [ ] Cambiar una pausa, programar una campaña y preparar un pago de prueba produce efectos solo en la simulación. Los centinelas reales permanecen idénticos y no se leen secretos.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim09.spec.js --project=desktop --workers=1 --retries=0`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/SIM09.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [SIM03](SIM03.md). Solicitar revisión sin cerrar la propia ficha.
