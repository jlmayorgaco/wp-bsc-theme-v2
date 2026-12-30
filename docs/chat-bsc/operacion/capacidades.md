# Capacidades del chat por rol: mapa versionado y comprobación de salud

Ficha SEC05 (F5 de la auditoría). Las capacidades `bsc_chat_*` **no se conceden en el código**: se asignan a los roles de
WordPress al instalar (`wp bsc-chat install` con concesiones explícitas, que usa `migrations/002_capabilities.php`) o desde un
administrador de roles. Este documento fija el mapa recomendado y dice cómo comprobarlo. No cambia los roles de ningún sitio.

## Mapa recomendado

La fuente versionada y probada es `plugins/bsc-chat/tests/fixtures/privacy/matrix.json` (clave `roles`): la suite QA07 la cruza
con cada ruta del módulo, así que un cambio de permisos exige cambiar el mapa y revisarlo. Tabla equivalente:

| Capacidad | Para qué | Asesora | Supervisora | Administradora |
| --- | --- | :---: | :---: | :---: |
| `bsc_chat_read` | Ver la bandeja y los hilos propios o disponibles | sí | sí | sí |
| `bsc_chat_reply` | Responder en hilos propios | sí | sí | sí |
| `bsc_chat_notes` | Notas internas de hilos propios | sí | sí | sí |
| `bsc_chat_sell` | Bolsa de compra y catálogo en hilos propios | sí | sí | sí |
| `bsc_chat_orders` | Pedidos de hilos propios | sí | sí | sí |
| `bsc_chat_assign` | Asignar hilos y ver los ajenos | no | sí | sí |
| `bsc_chat_followup` | Seguimiento y campañas | no | sí | sí |
| `bsc_chat_monitor` | Monitoreo y analítica | no | sí | sí |
| `bsc_chat_privacy` | Exportar y borrar datos de una titular | no | sí | sí |
| `bsc_chat_configure` | Asistente, automatizaciones y claves de proveedores | no | no | sí (y `manage_options` para las claves) |
| `bsc_chat_simulate` | Ejecuciones de simulación aisladas con datos ficticios (SIM02). Exige además `BSC_CHAT_SIMULATION_RUNS`. No concede nada sobre pedidos, clientas ni proveedores reales | no | no | sí |

Una persona sin ninguna de estas capacidades (una clienta con cuenta) no recibe datos del chat: toda ruta responde 403 antes de
validar el cuerpo o buscar el objeto, igual con un identificador existente que inexistente. Las rutas de la bolsa de compra
responden 404 uniforme (SEC01).

## Comprobación de salud

`Module::health()['capabilities']` (y `Module::capability_health()`) devuelve `state` `ok`, `missing` o `unknown`, y
`unassigned`: las capacidades del módulo que **ningún rol** de WordPress tiene. `missing` significa que alguna función del chat
no la puede usar nadie; se corrige concediéndola con `install` o desde el administrador de roles. Es de solo lectura y nunca
concede nada. `unknown`: WordPress no expuso los roles (por ejemplo, en una prueba aislada).

No detecta que una capacidad esté en el rol equivocado: eso lo cubre la revisión del mapa de arriba con la titular.
