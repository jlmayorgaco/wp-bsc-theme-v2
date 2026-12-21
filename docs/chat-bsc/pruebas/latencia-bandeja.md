# Latencia y caché de la bandeja con dos asesoras

Guía de medición de PERF02 (cambio 922ed33 y PERF04). Sirve para repetir el ensayo y para UX11. Todo dato es sintético y no sale ninguna solicitud del sitio de prueba.

## Qué se mide y cómo

| Medida | Cómo | Objetivo |
|---|---|---|
| Pulso por asesora | Solicitudes a `control` y `threads` en una ventana en calma, por contexto de navegador | ≈ 15 por minuto y tema, todas 304 |
| Latencia de un aviso | Tiempo desde el cambio en el servidor hasta verlo en la fila, 10 muestras con esperas fijas | p95 ≤ 5 s |
| Entrada nueva | Igual, con una conversación nueva sin responsable | p95 ≤ 5 s |
| Red lenta | Latencia añadida por solicitud de 700 ms y 1,8 s | el aviso llega y no se apilan pulsos |
| Pestaña oculta | Solicitudes de la asesora con `visibilityState = hidden` | 0 |
| Navegar | Pulso con la lista en reposo frente a abrir y cerrar chats, y con una segunda pestaña | sin multiplicar el pulso |
| Hora simulada | Reloj de Playwright (`page.clock`) avanzado 3.600 s en pasos de 4 s, con 20 min de pestaña oculta | timers vivos sin crecer, 0 solicitudes ocultas |
| Coste SQL | `PERF04_MEDIR=1` (consultas y descifrados por petición) y solicitudes medidas en el navegador | 1 consulta agregada por 304 de la lista, 0 descifrados |

## Montaje

- Dos asesoras = dos contextos de Playwright (`browser.newContext`), cada uno con su `localStorage` y su `BroadcastChannel`. No comparten líder, ETag ni caché. La asesora A (`bsc_chat_assign`) ve todo el equipo. La asesora B no tiene `bsc_chat_assign`: ve solo lo suyo y lo que no tiene responsable.
- El servidor REST es un doble en memoria con ETag / `If-None-Match`, latencia por asesora y un contador de solicitudes simultáneas por tema. La página PHP es la real (`App::render`).
- Bundle: el versionado en `plugins/bsc-chat/assets/app/app.js` (con `MAX_IDLE = 4000`). No se recompila nada. `BSC_PERF02_BUNDLE` y `BSC_PERF02_CSS` permiten probar otro.
- Cada ejecución corta cualquier destino ajeno al sitio de prueba y lo cuenta.

## Comandos

```bash
export PATH="$(ls -d $HOME/AppData/Roaming/Local/lightning-services/php-8.2*/bin/win64|head -1):$PATH"
export BSC_WP_ROOT='C:\Users\walla\Local Sites\bsc\app\public'
NODE_PATH="$PWD/node_modules" npx --no-install playwright test tests/e2e/smoke/bsc-chat-perf02.spec.js --project=desktop --workers=1 --retries=0
# Coste SQL del servidor (MySQL desechable): ver el apartado siguiente.
PERF04_MEDIR=1 php plugins/bsc-chat/tests/run.php PERF04
```

El spec dura unos 8 minutos con un solo worker. Imprime líneas `MEDIDA etiqueta {json}` y las adjunta como anotaciones.

## Coste SQL

Con 2.000 hilos y 10.000 mensajes cifrados, página de 50 (`PERF04_MEDIR=1`):

| Petición de la lista | Consultas | Descifrados | Bytes |
|---|---|---|---|
| 200 completa | 2 (huella + página) | 50 | 19.988 |
| 304 con `If-None-Match` | 1 (agregada) | 0 | 0 |

Por asesora y hora visible, con el pulso medido (30 solicitudes por minuto, mitad `threads` y mitad `control`): 900 lecturas 304 de la lista = 900 consultas agregadas y 0 descifrados. Dos asesoras duplican la cifra, porque cada navegador tiene su líder.

`control` no tiene atajo por huella: cada solicitud, aunque termine en 304, ejecuta `ControlSummary::summarize` completo (estado por canal, métricas de los canales externos, la cola con COUNT/MIN de UX08, el gasto y los topes). Estimación por lectura de código (`ControlSummary`, `OperationsStore`), no medida con `PERF04_MEDIR` porque ese arnés solo cubre `/threads`. Por cada canal (3 en la demo: WhatsApp, Instagram y Web), una lectura de `state` con `FOR UPDATE`, dos consultas sobre `jobs` unida a `threads` e `identities` (un agregado y un `ORDER BY … LIMIT 1`) y un `probe`. A eso se suman 3 o 4 fijas: cola COUNT/MIN, gasto y topes. En total, unas 15 a 16 consultas por 304 de `control` (4 por canal × 3 más 3 o 4 fijas), ≈ 13.500 a 14.400 por asesora y hora visible. **Riesgo** abierto, que la ficha no obliga a resolver. Siguiente paso: huella o caché corta (≈ 5 s) para `control`.

## Cómo leer los resultados para UX11

- En calma el pulso es de unas 28 solicitudes por minuto por asesora, todas 304 y 0 bytes.
- Un aviso o una entrada nueva aparece entre 0,4 y 3,9 s. El máximo teórico en calma es el techo de 4 s más la latencia de la lectura.
- Con la pestaña oculta la asesora no consulta. Al volver, el dato nuevo se ve en decenas de milisegundos.
- Con red lenta el margen se estrecha: ver `evidencia/aceptacion/PERF02.md`.
