# SEC03 · Responsable y ventana reales por hilo — evidencia de aceptación

Base `12b324b` (MVP2), ejecutor sonnet-sec03. Datos sintéticos, base MySQL desechable, sin red externa.

## Hallazgo inicial (antes del cambio)
- `InboxQueries::project()` no proyectaba `window_until` ni el nombre del responsable; la app solo bloqueaba si el hilo traía `window_until` (`store.js::windowState`, "sin dato no se bloquea nada").
- `SendReply` aceptaba y guardaba texto libre fuera de ventana; solo la entrega (`DeliverMessage`) lo frenaba después, con la respuesta ya guardada.

## Qué cambia
- `InboxQueries` (`list` y `get`): cada hilo trae `owner {id,name}` y `window {state: open|closed|unknown, until, can_send, reason}`, más `window_until` (compatibilidad). Los cierres son opcionales (constructor) y un fallo del cálculo da `unknown`, sin tumbar la bandeja. Una sola consulta de ventanas por página.
- `WindowStatus::public_view()`: forma pública. `open` incluye el cierre próximo y la web (sin ventana, `until` null). Sin dato o política ausente: `unknown`.
- `Module::thread_windows()` usa la misma política que la entrega (`delivery_policy` + `ChannelPolicy`, 86400 s) y el último mensaje entrante procesado. `Module::assert_window_open()` rechaza en `SendReply` (dentro de la transacción: no queda mensaje ni trabajo) con `DomainException('window_closed')` → HTTP 422 `bsc_chat_window_closed` (`Errors.php`). La entrega sigue revalidando.
- `InboxController::project_item` deja pasar `owner` y `window`.
- `Composer.jsx`: usa `thread.window`; con `closed`/`unknown` no hay textarea ni botón de envío, explica que WhatsApp exige plantilla aprobada (no existe envío de plantillas desde el chat: se indica) o que Instagram exige que la clienta escriba, y ofrece «Dejar una nota privada». Con ventana abierta muestra hasta cuándo. «Atiende X» usa `owner.name` del servidor. Sin `window` (servidor anterior) cae a `window_until`.

## Resultados (esperado → observado)
| Criterio | Observado |
|---|---|
| Un segundo antes / en el segundo del vencimiento | `open` a +86399 s; `closed` (`can_send: template`) a +86400 s; envío 202 a +86399 s y 422 a +86400 s (PHP, `sec03_proyeccion_y_borde`, `sec03_servidor_rechaza_fuera_de_ventana`) |
| Texto no elegible nunca sale | 422, 0 mensajes y 0 trabajos nuevos; el error no repite el texto. Mutación (quitar `assert_window_open`) hace fallar la suite |
| Cambio de responsable | `owner` cambia en la lectura siguiente; la anterior responsable recibe 403 y no guarda nada |
| Falta el dato | WhatsApp sin mensaje entrante conocido: `closed` y 422; fallo del cálculo: `unknown`; solo se bloquea el texto sujeto a ventana, la nota privada se guarda con ventana cerrada |
| Web | sin ventana: `open`, `until` null |
| Reloj del cliente desviado ±3 días | e2e: manda el estado del servidor (cerrada sigue cerrada, abierta sigue abierta) |
| 1366×768 y 390×844, teclado, recuperación | e2e: aviso y botón de nota dentro del viewport, barra y menú de WordPress presentes, sin desborde; «Dejar una nota privada» por teclado; ventana vencida durante la escritura → el servidor rechaza, el texto se conserva |
| Proveedores reales | 0 solicitudes externas (e2e comprueba `request`) |

## Comandos
- `bash tools/chat-test.sh SEC03` → pasa (5 escenarios en ambos órdenes + matriz QA07: 110 filas, 93 rutas).
- `bash tools/chat-test.sh META06 IN04 META05 QA07 SEC01 OPS07 CX07 IN03 HTTP02` → pasan. `APP02` falla: «lo compilado no coincide con las fuentes» (esperado: las fuentes React cambiaron, y también las de BOL01; el coordinador recompila).
- e2e: bundle compilado en el scratchpad (`build()` de `tools/build-bsc-chat-app.cjs`), `BSC_SEC03_BUNDLE=… BSC_WP_ROOT=… playwright test tests/e2e/smoke/bsc-chat-sec03.spec.js --project=desktop --workers=1 --retries=0` → 9 pasan. No escribe capturas del repo.

## Límites sin verificar
- No se ejecutó contra WhatsApp/Instagram reales ni en producción; el envío de plantillas fuera de ventana no existe todavía (la UI lo dice).
- La app muestra un fallo genérico ("No se confirmó el envío") cuando el servidor responde 422 `window_closed` y no refresca el hilo (`Inbox.jsx`, archivo de BOL01): conviene mapear ese código a refrescar el hilo y mostrar el mensaje.
- `store.js::windowState` no lee `window`; solo el Composer lo hace. Otros consumidores del estado de ventana (p. ej. listas) siguen con `window_until`.
- El harness e2e (MSG01) con `BSC_WP_ROOT` en barras `/` no sirve archivos de WordPress (`startsWith`); SEC03 usa `path.resolve`. Con WordPress 7.1 hace falta cargar `react-jsx-runtime`; SEC03 lo añade. MSG01 no se tocó y falla en este entorno por eso.

## Reversión
Revertir los cambios de `InboxQueries.php`, `WindowStatus.php`, `Module.php` (`thread_windows`, `assert_window_open`, `owner_names`, cierres del constructor, `use`), `Errors.php`, `InboxController.php` y `Composer.jsx`, y recompilar. No hay datos ni esquema nuevos.
