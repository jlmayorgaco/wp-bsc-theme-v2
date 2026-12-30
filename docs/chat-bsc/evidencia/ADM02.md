# Evidencia ADM02 · Autonomía por intención y canal

Estado: **parcial**, entregado para revisión. Cumple el contrato REST, la interfaz y la política. Quedan para la ficha de integración `$ledger` y `$examples`, el `handler` de las rutas y la conexión en `Module`. No se marca como aprobado.

## Resumen

Pantalla «Autonomía» (sección Asistente, slug `bsc-chat-autonomy`, capacidad `bsc_chat_configure`) y sus tres rutas. Muestra, por intención y canal, el nivel vigente, la aceptación de 30 días con tamaño de muestra, el motivo por el que no puede subir y el historial de cambios con quién y cuándo.

- **Elegir no aplica.** Cada celda tiene un selector y, al cambiarlo, aparecen «Aplicar» y «Descartar» (las flechas del teclado no envían nada).
- **Bajar** se aplica con un clic y surte efecto desde el siguiente turno. Queda en el historial con la persona.
- **Subir** abre un diálogo con tres ejemplos recientes (se piden al abrir). Sin ejemplos o con error de carga no se puede confirmar. El cuerpo lleva `confirmed: true`.
- **Respeta IA15.** Solo `greeting`, `stock`, `explore` y `compare_sizes` tienen selector. Las demás (`human`, `buy`, `price_concern`, `lower_spend`, `pause`, `decline_offer`, `other`) salen como «Siempre asesora» con su motivo, y un texto fijo explica que salud, reclamos, dinero y lo que no tiene fuente nunca son automáticos. El servidor rechaza subirlas (400). Las opciones que no cumplen muestra o tasa salen desactivadas con el motivo, y forzar el valor desde el DOM no envía nada. La pantalla muestra el muestreo 1 de N y el máximo de N-1 seguidas.
- **Versión y 409.** Cada celda tiene una `version` (cantidad de cambios registrados). Si no coincide, 409. La pantalla relee, conserva lo elegido y ofrece «Aplicar sobre la versión actual» (clave de idempotencia nueva, versión nueva) o «Descartar mi cambio».
- **Error del servidor.** Con 5xx o error de red la elección sigue en la celda como «Sin aplicar» con «Reintentar», que reutiliza la misma `Idempotency-Key`. Un 403 de escritura no bloquea la pantalla; si la lectura también da 403 se oculta todo.

El controlador no decide el umbral: delega en `AutonomyPolicy::change()`. Solo añade permiso y equipo del `Actor`, versión, confirmación y lista cerrada de campos.

## Archivos (todos propios, todos nuevos)

- `plugins/bsc-chat/src/Http/AutonomyController.php`: `bind()`, `matrix()`, `change()`, `examples()`.
- `plugins/bsc-chat/routes/autonomy.php`: `Autonomy_matrix` (GET `/autonomy`), `Autonomy_examples` (GET `/autonomy/examples?intent&via`), `Autonomy_change` (POST `/autonomy/levels`). Sin `handler`. El canal de los ejemplos se llama `via` porque `channel` está reservado al contrato inicial (solo WhatsApp e Instagram).
- `plugins/bsc-chat/screens/autonomy.php`, `views/autonomy.php`, `assets/js/autonomy.js` (solo `textContent`, sin estilos inline).
- `sass/plugins/bsc-chat/assets/css/autonomy.scss`, `assets/css/autonomy.css` y `.css.map` (`npx --no-install sass sass/plugins/bsc-chat/assets/css/autonomy.scss plugins/bsc-chat/assets/css/autonomy.css --style=expanded --source-map`).
- `tests/e2e/smoke/bsc-chat-adm02.spec.js`, `docs/chat-bsc/contratos/ADM02.yaml`, `plugins/bsc-chat/tests/integration/ADM02.php` (ronda 2).
- Capturas sintéticas: `docs/chat-bsc/evidencia/ADM02-capturas/ADM02-390.png` y `ADM02-1366.png` (con `BSC_ADM02_SHOTS=<carpeta>`; muestran un cambio sin aplicar).

Sin modificar archivos existentes. No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `openapi.yaml`, `generated/copy.php`, tablero, `backlog.json` ni `estado.json`. OPS03 y F09 no cambian por estas rutas: `F09` pasa con los descriptores nuevos.

## Comandos y resultados

PHP 8.2.29 de Local en `BSC_PHP`.

- Rojo previo: con solo el spec, `--project=desktop`: **18 failed** (no existían vista, JS, CSS, controlador ni descriptores).
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm02.spec.js --workers=1`, dos pasadas: **54 passed** y **54 passed** (18 casos × mobile, tablet, desktop). Una tercera pasada, tras convertir a LF: 54 passed.
- `npm run lint:js` OK · `npm run lint:inline-styles` OK · `npm run lint:scss` OK (incluye `autonomy.scss`) · `stylelint autonomy.scss` OK.
- `bash tools/chat-test.sh --php -l` sobre los 4 PHP: sin errores. PHPCS (`phpcs.xml.dist`) sobre los 4 PHP: 0 errores y 0 avisos. PHPStan sobre el controlador: `[OK] No errors`.
- `bash tools/chat-test.sh` (suite completa): **Pasaron 76 de 76** (F09 incluido, con las rutas y la pantalla nuevas aceptadas).
- Finales de línea LF en todos los archivos nuevos.

## Criterios

1. **Bajar surte efecto en el siguiente turno y queda en el historial:** «bajar a sugerencia envía el cuerpo esperado, queda en el historial y persiste» (cuerpo, clave, nonce, entrada del historial con persona, persistencia tras remontar). El efecto real lo da `AutonomyPolicy::level()` en `ProcessTurn` al consultar el almacén en cada turno (IA15). El historial lo escribe `AutonomyStore::set_level()`.
2. **Sin muestra suficiente dice por qué:** «una intención sin muestra o con aceptación baja no puede subir…» (12 de 20; 72 % frente a 80 %; forzar desde el DOM). En PHP, «el aviso de pantalla coincide con lo que IA15 acepta» compara `raise_blocked` con `AutonomyPolicy::change()` en 5 casos de borde (0, 19, 20, 16+4, 79/100).
3. **Estados y accesibilidad:** carga, vacío, error recuperable (503 con Reintentar), éxito, sesión vencida (401) y permiso retirado (403 de lectura; 403 de escritura sin bloqueo); teclado (flechas, Tab a Aplicar, Enter, diálogo con foco contenido, Escape devuelve el foco, anillo de 2 px, orden de Tab); nombres accesibles en todos los selectores y botones; objetivos ≥ 44 px; sin desbordamiento a 320, 390, 412, 768, 1024, 1366 y 1536 px; diálogo dentro de 390 px.

Adversos: conflicto 409, error 5xx y 400 sin perder lo elegido, doble clic (un POST), texto con HTML del servidor pintado como texto, ausencia de secretos, `human` a `drafted` (400), intención inexistente `health` (400), canal desconocido, subida sin confirmar (400), versión repetida (409), actor sin capacidad (403) y de otro equipo (403), ejemplos recortados a 3 y 280 caracteres.

## Pruebas PHP

Ahora viven en `plugins/bsc-chat/tests/integration/ADM02.php` y las ejecuta `tools/chat-test.sh` (ver «Ronda 2»). El spec de Playwright ya no lanza PHP salvo para pintar la vista.

## No probado

- Nada contra WordPress, REST ni MySQL reales: la pantalla usa un servidor doble y el controlador un almacén en memoria. No hay prueba de carrera entre dos conexiones.
- Lector de pantalla y WebKit.
- `Routes::bind()` y `Idempotency-Key` reales (`RequestGuard`): solo se comprueba que el descriptor lo admite (F09) y que la pantalla envía la clave.
- Autoactualización: la pantalla no relee sola; lee al abrir y tras cada escritura o 409.

## Dependencias y plan de conexión (el coordinador, fuera de mis archivos)

1. **`Module`**: construir `AutonomyController( $policy, $store, $clock, $ledger, $examples, $channels, $thresholds, $actor, $account, $team, $channel )` y llamar `->bind( $routes )`. `$policy` es la misma `AutonomyPolicy` de IA15 (con `AutonomyStore`, reloj, `UnitOfWork` y aviso). `$thresholds` debe repetir sus valores: `min_sample`, `min_rate`, `window_days`, `sample_every`. `$channels`: `['whatsapp','instagram','web']` o los conectados. El `$actor` es el mismo cierre que usan `TeamController` y `KnowledgeController`.
2. **Dos lecturas que `AutonomyStore` no ofrece** (puerto o consulta nueva, en un ticket que lo liste):
   - `$ledger( int $limit )`: `{ versions: { "intención:canal": n_cambios }, changes: [ {intent, channel, from, to, reason, actor_name|null, at} ] }` a partir de `autonomy_changes` (migración 008) y del nombre de usuario. `actor_id` 0 es el sistema.
   - `$examples( intent, channel, limit )`: texto de las sugerencias aceptadas. `autonomy_outcomes` solo guarda `sha256(hilo:secuencia)`, que no se invierte: hace falta guardar la referencia al mensaje o consultarlo por otra vía. Mientras no exista, el diálogo no deja confirmar una subida (por diseño), así que la pantalla solo baja.
3. **Estadísticas:** la matriz llama a `stats()` y `last_auto_demotion()` por celda (4 intenciones × canales). Está acotado, pero una consulta agregada en el puerto evitaría ese N+1.
4. **Versión:** ver «Ronda 2». La afirmación de la primera entrega, de que la ventana entre la lectura y el cambio se cubría por el nivel, era falsa: se corrigió en la ronda 2.
5. **Pantalla:** `screens/autonomy.php` se descubre solo. `OPS03` no necesita cambios. `ADM01` (inicio) y la barra de navegación la muestran bajo «Asistente».
6. **Aviso en `IN04`:** `RecordSuggestionOutcome::record()` sigue pendiente de IA15 para que haya muestra real.

## Riesgo y reversión

Riesgo bajo mientras no se conecte en `Module`: las rutas y la pantalla quedan inertes o sin datos. Al conectar, el riesgo principal es que `$thresholds` difiera de la política (la pantalla diría que se puede subir y el servidor daría 409; hay prueba que lo detecta si divergen). Reversión: borrar los 10 archivos nuevos y las capturas. No hay migraciones ni cambios en archivos existentes.

## Ronda 2 (veredicto CORREGIR)

Archivos propios ampliados por el coordinador: `plugins/bsc-chat/src/Application/Assistant/AutonomyPolicy.php` (IA15, cambio compatible) y `plugins/bsc-chat/tests/integration/ADM02.php`. Pruebas escritas primero: la suite nueva falló con `subida sobre un estado que no se vio: "ok" en lugar de "conflict"` (la suite en memoria ya pasaba).

1. **(media) Versión y nivel leídos fuera de la transacción.** Era cierto y la evidencia anterior lo negaba sin razón.
   - `AutonomyPolicy::change( $intent, $channel, $to, $actor, ?AutonomyLevel $expected_from = null, bool $confirmed = true )`. Tras `lock()`, si `$expected_from` no coincide devuelve `level_changed` sin escribir. Una subida con `$confirmed` falso devuelve `confirmation_required`, decidida con el nivel bloqueado y antes de medir la muestra. Los valores por defecto conservan el comportamiento de IA15. Usé el enum `AutonomyLevel` en lugar de `string` por tipado.
   - `AutonomyController::change()` lee el nivel y después la versión (un cambio ajeno entre ambas altera la versión), y pasa ese nivel y `confirmed` a la política. Quité su comprobación previa de `$to === $from` y de `confirmed`. `confirmation_required` da 400; `level_changed`, 409. Una intención bloqueada que ya está en sugerencia sigue sin escribir.
   - `tests/integration/ADM02.php`, con la base desechable y dos conexiones reales (A: controlador; B: otra persona que cambia justo tras el control de versión, mediante el `$ledger`):
     - B sube `explore:web` a plantilla y A intentaba subir a redactado: A recibe 409, queda un solo cambio, de B.
     - Bajada de redactado a plantilla de A mientras B baja a sugerencia: A recibe 409 y no se escribe una subida sin confirmar.
     - La política, directa: subida con `confirmed=false` es `confirmation_required`, nivel esperado distinto es `level_changed`, y sin los parámetros nuevos se comporta como antes.
   - Límite: B actúa entre lecturas de forma secuencial con conexiones reales, no con dos procesos solapados a la vez. El bloqueo `FOR UPDATE` de la fila es el de IA15 y ya tiene su prueba de carrera en `IA15.php`. Persiste el caso A→B→A entre la lectura y el bloqueo: deja el mismo nivel y se aplica, lo que es coherente con lo que la persona vio.
2. **Pruebas PHP movidas** a `tests/integration/ADM02.php` y quitadas del spec (matriz, cambios adversos, coincidencia con IA15, ejemplos, permisos, equipo ajeno y descriptores). Las ejecuta `chat-test.sh`.
3. **Evidencia corregida:** el ticket queda **parcial**. Pendiente para la ficha de integración:
   - `$ledger` y `$examples`, con su migración o puerto (`autonomy_outcomes` solo guarda el hash);
   - el `handler` en las rutas (hoy son inertes);
   - la conexión en `Module`.
4. **(baja) Contraste:** caso nuevo «contraste» del spec. Mide la razón WCAG de todo el texto habilitado con el fondo efectivo, en reposo, con un cambio sin aplicar y con el diálogo abierto: todo ≥ 4,5:1. Comprobado que mide: con el umbral en 7 falla (p. ej. 5,35 y 5,60).

### Comandos y resultados (ronda 2)

- `bash tools/chat-test.sh ADM02 IA15 F03 F09 OPS03`: **Pasaron 5 de 5**. Rojo previo de ADM02 como arriba.
- `bash tools/chat-test.sh` (suite completa): **Pasaron 78 de 78**.
- Playwright `--workers=1`, dos pasadas: **45 passed** y **45 passed** (15 casos × 3 proyectos; los 4 de PHP salieron del spec y el de contraste entró).
- `lint:js`, `lint:inline-styles`, `lint:scss` OK. PHPCS sin errores en `AutonomyPolicy.php` y `AutonomyController.php` (`ADM02.php` queda fuera del alcance de PHPCS). PHPStan sin errores sobre ambos. `php -l` OK en los tres PHP. LF en los archivos nuevos y sin cambios de finales de línea en `AutonomyPolicy.php`.

### No probado en esta ronda

- Dos procesos realmente simultáneos sobre `change()` con la nueva comprobación.
- Revisión manual de contraste con herramientas externas y con el tema de alto contraste de Windows.

### Reversión

Restaurar `AutonomyPolicy.php` desde Git (los parámetros son opcionales: nada más depende de ellos salvo el controlador), borrar `ADM02.php` y revertir el controlador y el spec a la primera entrega.

## Integración del coordinador

- **Revisión estándar.**
  - Ronda 1: CORREGIR. La versión y `$from` se leían fuera de la transacción, y la evidencia describía mal la ventana de carrera. Además, las pruebas PHP estaban dentro del spec.
  - Ronda 2: APTO, con la ficha parcial.
- **Ampliación de archivos propios, decidida por el coordinador:** `Application/Assistant/AutonomyPolicy.php` (de IA15), con parámetros opcionales compatibles, y `tests/integration/ADM02.php`. Ambos quedan registrados en la ficha y en `backlog.json`.
- **Caso A→B→A:** queda aceptado como riesgo bajo.
- **Ficha parcial.** Pasan a la ficha de integración de H3:
  - `$ledger` y `$examples`, con su migración o puerto;
  - el `handler` de las rutas;
  - la conexión en `Module`.

  Hasta entonces la pantalla no puede subir niveles.
