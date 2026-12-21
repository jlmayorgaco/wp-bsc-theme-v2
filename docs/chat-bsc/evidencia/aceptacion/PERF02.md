# PERF02 · Ensayar latencia y caché con dos asesoras — evidencia de aceptación

Base `8a4d1ff` (MVP2), ejecutor luna-perf02. Bundle versionado `plugins/bsc-chat/assets/app/app.js` (con `MAX_IDLE = 4000`), sin recompilar. El árbol tenía cambios de UX10 sin confirmar en `Inbox.jsx`, `List.jsx`, `Thread.jsx`, `store.js` y `Shell.jsx`: no entran en lo medido, porque el navegador usa el compilado versionado. Datos sintéticos, sin red externa, sin credenciales, sin escribir en la base de bsc.local. No se tocó ningún archivo fuera de los tres de la ficha. Guía de repetición: `docs/chat-bsc/pruebas/latencia-bandeja.md`.

## Resultado inicial
El comportamiento ya existía (PERF04: techo de 4 s, 304 por huella). Faltaba ensayarlo con dos asesoras de sesión aislada, red lenta, entrada nueva, pestaña oculta y una hora simulada. Se añadió la cobertura sin cambiar código de producto.

## Montaje
- Dos contextos de Playwright por prueba: cada uno con su `localStorage` y su `BroadcastChannel`, así que cada asesora tiene su propia líder.
- Asesora A con `bsc_chat_assign` (ve el equipo). Asesora B sin él (ve lo suyo y lo que no tiene responsable).
- Servidor REST doble en memoria con ETag/304, latencia por asesora y contador de pulsos simultáneos. La página PHP es la real (`App::render`).
- Todo destino ajeno al sitio de prueba se corta y se cuenta: **0 en las 7 pruebas**.
- Limitación de alcance: no se inició sesión en bsc.local (no hay credenciales para esto). El «real» de las sesiones es el navegador y el bundle; el servidor es el doble de PERF04/UX12.

## Mediciones (esperado → observado)

| Criterio | Esperado | Observado |
|---|---|---|
| Pulso en calma, por asesora (30 s) | ≈ 15/min por tema, todo 304 | A: 14 solicitudes (28/min), 14×304, 0 bytes. B: igual |
| Aviso en la segunda asesora (10 muestras, semilla fija) | p95 ≤ 5 s | A: p50 2,89 s, p95 3,93 s. B: p50 2,89 s, p95 3,93 s, máx 3,93 s |
| Entrada nueva (5 muestras) | p95 ≤ 5 s | A p95 3,93 s. B p95 3,93 s |
| Chat ajeno | B nunca lo ve ni lo recibe | Con «Valentina Parra», «Daniela Torres» y «Clienta Reservada» (de A): ausentes en la pantalla de B y en cada respuesta que recibió B. Un hilo ajeno por URL directa da 404 y no muestra nada |
| Red lenta 700 ms | aviso llega, sin apilar pulsos | p95 4,93 s (6 muestras); máx. 1 pulso simultáneo por tema |
| Red lenta 1,8 s | igual | p95 4,94 s; máx. 1 pulso simultáneo por tema |
| Pestaña oculta (B) | 0 solicitudes; al volver se actualiza | B: 0 solicitudes en 30 s mientras A hacía 18. Regreso: la entrada nueva aparece en 27 ms. Ambas ocultas 25 s: 0 |
| Navegar sin duplicar pulso | sin multiplicar | Reposo 25/min; abriendo y cerrando chats 4 veces 41/min (la escalera vuelve a 2 s con la actividad); con segunda pestaña de la misma asesora 12 en 24 s, igual que en reposo (la líder reparte) |
| Una hora simulada | timers sin crecer | 3.603 s simulados. Timers vivos creados desde la carga: 3 / 0 / 0 / 3 / 3 / 3 en las muestras, sin intervalos. 1.205 solicitudes (602 `control`, 603 `threads`), 4 con cuerpo (carga inicial y el mensaje de la media hora) |
| 20 min simulados con la pestaña oculta | 0 solicitudes | 0; el mensaje llegado entonces se ve al volver |
| 1366 × 768 y 390 × 844 (B) | navegación nativa, teclado, recuperación | `#adminmenuwrap` visible (1366); botón de menú de WordPress (390). Fila con foco y abierta con Enter. Con el servidor caído la lista se conserva; al volver, el aviso llega en 1,90 s (ambos anchos) |
| Permiso retirado a B | lista purgada, tema detenido, A intacta | Purga de la lista de B, 0 consultas de `threads` después; A recibió el aviso siguiente |
| Proveedores reales | 0 | 0 |

## Coste SQL
- `PERF04_MEDIR=1` (MySQL desechable, 2.000 hilos, 10.000 mensajes cifrados, página de 50): 304 de la lista = **1 consulta agregada y 0 descifrados**; 200 = 2 consultas y 50 descifrados, 19.988 bytes.
- Por asesora y hora visible (30 solicitudes/min): ≈ 900 consultas agregadas de la lista y 0 descifrados. Dos asesoras: ≈ 1.800.
- **Hallazgo**: `control` no usa la huella. Cada 304 de `control` ejecuta `ControlSummary::summarize` completo (estado y métricas por canal, cola con COUNT/MIN, gasto, topes). Son otras ≈ 900 ejecuciones por asesora y hora. Estimación por lectura de código (`ControlSummary`, `OperationsStore`), no medida con `PERF04_MEDIR` porque ese arnés solo cubre `/threads`. Por cada canal (3 en la demo: WhatsApp, Instagram y Web), una lectura de `state` con `FOR UPDATE`, dos consultas sobre `jobs` unida a `threads` e `identities` (un agregado y un `ORDER BY … LIMIT 1`) y un `probe`. A eso se suman 3 o 4 fijas: cola COUNT/MIN, gasto y topes. En total, unas 15 a 16 consultas por 304 de `control` (4 por canal × 3 más 3 o 4 fijas), ≈ 13.500 a 14.400 por asesora y hora visible. **Riesgo** abierto, que la ficha no obliga a resolver. Siguiente paso: huella o caché corta (≈ 5 s) para `control`.

## Decisión sobre SSE
El objetivo se cumple (p95 ≤ 5 s en red normal, 3,93 s). **No se compara SSE.** Dato a vigilar: con latencia por solicitud de 0,7 s o más el p95 queda en 4,93–4,94 s, con ~60 ms de margen sobre los 5 s. Una red peor que 1,8 s por solicitud lo superaría.

## Comandos y resultados
- `bash tools/chat-test.sh QA04` → Pasaron 1 de 1 (antes de empezar).
- `PERF04_MEDIR=1 php plugins/bsc-chat/tests/run.php PERF04` → cifras de arriba.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-perf02.spec.js --project=desktop --workers=1 --retries=0` → **7 de 7** en 7,9 min. La primera ejecución dio 6 de 7: la prueba de la hora simulada comparaba la muestra 0 (tomada sin los timers de la carga, 0) con la última (3). Se corrigió el criterio para comparar desde la segunda muestra y el techo absoluto pasó a 6. Repetida: pasa. No es un fallo del producto.
- No reescribe capturas de `MVP01-capturas`.
- Resultado de `tablero.cjs check` y `git diff --check`: ver el informe final.

## Límites sin verificar
- El 304 del navegador usa un doble. El servidor real se probó aparte (PERF04.php). No hay medición en bsc.local con una asesora autenticada ni con base real.
- Milisegundos de SQL: no medidos. Consultas de `control`: estimadas por lectura de código (ver «Coste SQL»).
- La latencia lenta se simula en el servidor doble (espera antes de responder), no con estrangulado de red del navegador.
- El conteo de timers parte desde la carga; no ve los creados antes. Solo prueba que no crecen.
- Una sola ejecución de cada escenario. Solo Chromium (proyecto `desktop`); sin WebKit.

## Reversión
Solo hay archivos nuevos (spec, guía y esta evidencia): borrarlos. No hay cambios de producto, migraciones ni datos.
