# OPS12 · Instalar y actualizar sin depender del mu-plugin local

R0 · Atención y protección · ola 12 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Implementación y revisión independientes. [Contrato asociado](../ENTREGA.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Arrancar en una instalación vacía y en una existente con el mismo paquete que se entregará. Reutilizar Module::install y el guardián de esquema. Un fallo del chat debe dejar utilizable la tienda.

## Entradas

- [DB05](DB05.md) Migraciones pequeñas reanudables y compatibles
- [F01](F01.md) Arranque inerte y límites de configuración
- [OPS03](OPS03.md) Conectar el módulo supervisado y sus hooks

## Archivos propios

- `plugins/bsc-chat/bootstrap.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Infrastructure/Configuration.php`
- `plugins/bsc-chat/src/Admin/InstallCommand.php`
- `docs/chat-bsc/operacion/instalacion.md`
- `plugins/bsc-chat/tests/integration/OPS12.php`
- `docs/chat-bsc/evidencia/aceptacion/OPS12.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh F01`
- `bash tools/chat-test.sh DB01`
- `bash tools/chat-test.sh OPS03`

## Secuencia de trabajo

1. Resolver flags explícitas de configuración PHP y entorno. Especificar precedencia, validación y fallo seguro ante conflicto. Separar secretos y mostrar solo diagnóstico saneado.
2. Proveer comprobación previa de solo lectura y comando de instalación idempotente con entorno, prefijo y versión explícitos. Exigir autorización para aplicar. Instalar permisos mínimos, verificar la clave y preservar datos.
3. Comprobar arranque sin archivos de Local, programar un trabajo de prueba sin efectos y verificar su ejecución con el administrador cerrado. Documentar cron del sistema, respaldo de clave, reversión y recuperación.

## Criterios de aceptación

- [ ] Instalar dos veces y actualizar con bloqueo concurrente preserva conversaciones y permisos. No ejecutar DDL en la petición pública.
- [ ] Clave ausente, equivocada, esquema a medias o cron parado dejan diagnóstico sin revelar valores. El checkout sigue operativo y no se regenera una clave sobre datos existentes.
- [ ] En copia limpia sin mu-plugins, demostrar instalación, prueba de lectura de un registro sintético cifrado tras restaurar la clave y detención sin perder la cola.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh OPS12`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/OPS12.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [OPS09](OPS09.md). Solicitar revisión sin cerrar la propia ficha.
