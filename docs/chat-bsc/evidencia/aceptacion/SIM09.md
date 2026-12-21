# SIM09 · Evidencia de aceptación

Las ocho secciones leen y escriben sobre una sesión demo aislada. Ejecutor `sonnet-sim09`. Base `7707028` (rama `MVP2`), con cambios sin confirmar de otras fichas en el árbol. Todos los datos son ficticios («Lab Ficticio», teléfonos `57000555xxxx`).

## Qué cambió

| Archivo | Cambio |
|---|---|
| `src/Application/Simulation/ProjectViews.php` (nuevo) | Proyecta cada ruta de lectura de producción (Inicio, Conversaciones, Campañas, Reportes, Asistente, Ajustes, Automatizaciones, Equipo) con la forma exacta que consumen las vistas, a partir de la ejecución. Aplica una lista cerrada de comandos y reconstruye la superposición desde los eventos. |
| `src/Http/SimulationController.php` | `view()` y `command()`; genera la tienda ficticia (`SeedShop`) y se la pasa a `ProjectViews` (Application no importa Infrastructure). |
| `routes/simulation.php` | `GET /simulation/runs/{run_id}/read` y `POST /simulation/runs/{run_id}/commands`. |
| `app/src/sections/simulation/DemoClient.js` (nuevo) | Cliente con la interfaz `{get,post,put,del,conditional}` que solo habla con `simulation/runs/<id>/…`. Escrituras → comandos; el resto, desactivado con motivo (422 `demo_unavailable`). 404 de la ejecución = caducada. |
| `app/src/shell/Shell.jsx` | Estado demo por pestaña, aviso «Demostración» con «Salir de la demostración», estado caducado sin cambio silencioso, purga de SEC04 que también cierra la demo. |
| `app/src/live.js` | Parámetro `scope`: la demo tiene su propia concesión, canal y ETag; solo la señal `purge` de la tienda cruza. Además, una suscripción nueva recibe la última lectura buena (con ETag el servidor contestaba 304 y la vista no se pintaba al volver a ella). PERF04 y SEC04 se conservan. Tras la revisión: `reset()` descarta lo leído sin señal; la tienda se reinicia al entrar y al salir de la demo, y toda purga con demo abierta también purga `storeLive` (canal de la tienda). El cambio de persona olvida la demo de la anterior. |
| `app/src/api.js` | Sin cambios. |
| `docs/chat-bsc/contratos/Simulacion.yaml`, `registro.json`, `API.md` | Dos operaciones nuevas (`Simulation_view`, `Simulation_command`). |
| `tests/integration/SIM09.php` (nuevo), `SIM02.php` (conteo de rutas 6 → 8) | Pruebas de integración. |
| `tests/e2e/smoke/bsc-chat-sim09.spec.js` (nuevo) | Página PHP real, bundle compilado en memoria, controlador de simulación real detrás de la API; la tienda es un doble con nombres «Tienda Real …». |

## Criterios

| Criterio | Resultado |
|---|---|
| 1. Navegar las 8 áreas con componentes de producción; mismo importe en hilo, campaña e informe | Navegador: todas las pestañas cargan sin estado de error, solo con peticiones a `simulation/…` (0 a la tienda). PHP (`SIM09.php`): el pedido de referencia aparece con el mismo importe en el hilo y la campaña y el informe `reports/campaigns` repite el `net` de cada campaña. |
| 2. Cambio de ámbito con respuesta tardía y señal entre pestañas | Navegador: una lectura de la tienda retenida y liberada tras entrar a la demo no pinta nombres reales; dos pestañas usan ámbitos distintos; un 403 en la pestaña de la tienda cierra la demo de la otra; una demo caducada lo dice, ofrece «Abrir otra» o «Volver a la tienda» y no hace ni una petición a la tienda. |
| 3. Pausa, campaña y pago de prueba solo en la simulación; centinelas reales idénticos | Navegador: pausa y programar campaña producen comandos `pause` y `campaign_schedule`, efectos solo de adaptadores falsos (meta, ia, correo, analítica y red en 0), 0 escrituras y 0 peticiones externas a la tienda. Pago de prueba: `SIM09.php` (efecto solo `woo` ≥ 1 en el mundo falso, sin proveedores, centinela SQL solo de tablas de la prueba). No se leen secretos. |

## Comandos y resultados

```
bash tools/chat-test.sh SIM09 SIM02 QA07 F03                 -> Pasaron 4 de 4 (SIM08 y SIM01 antes del cambio: pasan)
bash tools/chat-test.sh APP01                                -> falla solo «recompilación coincide con lo versionado»:
                                                                 el fuente cambió y assets/app/* lo regenera el coordinador
node tools/check-chat-contracts.cjs --strict                 -> Sin divergencias
playwright test bsc-chat-sim09.spec.js (desktop, 1 worker)   -> 8 de 8
playwright test bsc-chat-app01 | app02 | bi11 (desktop)      -> 16, 20 y 16 pasan (app01 repetido tras la revisión: 16)
playwright test bsc-chat-perf04 | sec04 (desktop)           -> 7 y 16 pasan (sec04 repetido tras la revisión: 16)
php -n -l en cada archivo PHP tocado                         -> sin errores
```

El spec de SIM09 no escribe en `docs/chat-bsc/evidencia/MVP01-capturas` ni en `assets/`.

## Revisión

- Fuga de caché real: corregida en `Shell.jsx` y `live.js`; e2e nuevos de 403 y de cambio de persona originados dentro de la demo, sin filas reales anteriores.
- QA07: filas `Simulation_view` y `Simulation_command` en `tests/fixtures/privacy/matrix.json`; el conteo de `QA07.php` pasó de 116 a 118.
- `view()`: tipos erróneos en el `json` anidado devuelven 400 (`TypeError`/`ValueError`/`InvalidArgumentException` capturados); prueba en `SIM09.php`.

## Límites

- **Desactivado en demo, con motivo en pantalla:** vista previa de guías y de extensiones, campañas nuevas y audiencia, mensajes y notas libres, asignar, carrito desde el hilo, conocimiento, guías, autonomía, proveedores, privacidad (salvo la revisión), alta de canal y equipo.
- **Lecturas por POST:** `audit/privacy/review`, `settings/{n}/simulate` y `playground/turn` viajan como lectura con `params=json=…` (≤ 1900 caracteres).
- Entrar o salir de la demo descarta el borrador del Asistente y los nombres en memoria.
- Cada lectura regenera la tienda ficticia en PHP: rendimiento sin medir.
- Si otra pestaña pierde el permiso, la demo se cierra y se vuelve a la tienda, pero el aviso «Se cerró la demostración porque tu acceso cambió» no llegó a verse en la prueba (la salida voluntaria sí muestra el suyo). Pendiente de revisar.
- El pago de prueba no está cubierto en el navegador (sí en PHP).
- `config.mode` en demo: el Playground exige `mode: 'simulation'`; en la prueba de navegador se usó el modo normal y la sección Asistente cargó, pero el ensayo del Playground no se ejercitó.
- **SpecialOrder (nota de SIM08):** `Domain/Loyalty/SpecialOrder.php:119` solo acepta `+57` con móvil `3[0-5]…` o fijo `60[1-8]…`. Los teléfonos de `SeedShop` (`57000555xxxx`, sin `+`) no pasan esa validación. SIM09 no crea encargos, así que no se tocó; un encargo desde la demo (SIM03 o posterior) los rechazaría.
- No se midió la demo con el sitio real de `bsc.local` (no se tocó su base).

## Reversión

Revertir los archivos de la tabla. Sin migraciones ni opciones nuevas: las ejecuciones demo viven en la tabla de SIM02 y caducan solas (30 min de inactividad, 4 h máximo). El coordinador debe regenerar `plugins/bsc-chat/assets/app/*` (cambió el fuente React).

## Entrega a SIM03

El evento `window.dispatchEvent(new CustomEvent('bsc-chat:demo', { detail: { action: 'enter'|'exit', scenario, seed? } }))` entra y sale de la demo. El indicador es `[data-banner="demo"]` y el botón de salida, `[data-demo-exit]`.
