# ADM06 · Campo de pruebas con explicación

Ejecutor: sonnet-ADM06. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca como aprobado.

## Qué se construyó

Pantalla «Campo de pruebas» (sección Asistente). Una asesora escribe como si fuera una clienta y, al lado, ve por qué decidió el asistente:

- **Intención** y de dónde salió (reglas locales, clasificador simulado o salida a asesora).
- **Nivel de autonomía** y su efecto; si esa intención no puede subir de sugerencia, lo dice.
- **Herramientas usadas** (catálogo, conocimiento, envío).
- **Fuente**: lo que el redactor tuvo delante, con su origen y su enlace.
- **Guardias aplicados** con su motivo. Si el guardia de fundamentación descarta la respuesta, muestra los códigos de violación y el **texto descartado** («La clienta no lo vio»).
- **Costo estimado** (el que calculó `ComposeReply` con `GuardBudget`), llamadas y tokens. Avisa si algún consumo no se pudo medir.
- **Versiones probadas**: personalidad y guías, cada una publicada o borrador.

Además: elegir borrador o publicada por separado para personalidad y guías (la opción que no existe se ve, deshabilitada y dice por qué), elegir canal, empezar de nuevo con confirmación y **guardar un turno como caso del corpus** (categoría, ruta esperada, barrera crítica; valores sugeridos desde la explicación).

Lo que no hace: no crea hilos, clientes, pedidos, reservas ni envíos; no llama a proveedores reales. Con `BSC_CHAT_SIMULATE` apagado (`$mode !== 'simulation'`) la pantalla lo dice, bloquea el campo y **no hace ninguna llamada**.

## Archivos (todos nuevos; ningún archivo existente se modificó)

| Archivo | Líneas | Papel |
|---|---|---|
| `plugins/bsc-chat/src/Application/Assistant/ExplainTurn.php` | 537 | F03. Observa un turno y arma la explicación. Ver diseño abajo. |
| `plugins/bsc-chat/views/playground.php` | 167 | Estructura y rótulos fijos. |
| `plugins/bsc-chat/assets/js/playground.js` | 410 | UI. Solo `textContent`; reintento con la misma clave. |
| `sass/plugins/bsc-chat/assets/css/playground.scss` | 327 | Estilos con los tokens del módulo. |
| `plugins/bsc-chat/assets/css/playground.css` y `.css.map` | 270 | `npx --no-install sass sass/plugins/bsc-chat/assets/css/playground.scss plugins/bsc-chat/assets/css/playground.css --style=expanded --source-map`. |
| `plugins/bsc-chat/screens/playground.php` | 26 | Descriptor F09: sección `asistente`, `bsc_chat_configure`, orden 18. |
| `plugins/bsc-chat/routes/playground.php` | 87 | 3 descriptores F09 sin `handler`. |
| `docs/chat-bsc/contratos/ADM06.yaml` | 325 | OpenAPI 3.1 de las 3 rutas (está en los archivos propios de la ficha). |
| `tests/e2e/smoke/bsc-chat-adm06.spec.js` | 881 | Playwright (20 casos de pantalla) + 1 caso PHP de `ExplainTurn` con las piezas reales. |
| `docs/chat-bsc/evidencia/ADM06-capturas/` | 6 PNG | Sintéticas: vacío, respuesta y guardia a 390 y 1366 px. |

No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, `openapi.yaml`, el tablero, `backlog.json` ni `estado.json`.

## Diseño de `ExplainTurn`

Una instancia por turno. Implementa dos puertos y se inyecta en `ComposeReply` sin tocarlo:

1. **`ReplyWriter`**: envuelve al redactor (simulado en la pantalla). Anota los resultados de herramientas que vio y el último borrador, que es el texto que el guardia puede descartar.
2. **`UsageStore` en memoria**: reserva y concilia sin tocar tablas. Garantiza por construcción que probar no gasta el presupuesto del día ni deja filas de uso. Respeta el tope de cuatro llamadas por turno. El costo sale de lo que `ComposeReply` ya calculó con `GuardBudget`; no se recalcula.
3. **`explain(array $turn)`** junta eso con lo que devuelven las demás piezas: intención y origen, `AutonomyLevel`, el resultado de `ComposeReply` y la decisión de `EscapeHatch` (`request` o `identity`). Lista cerrada de hechos; entradas inválidas lanzan `invalid_turn`.
4. **`to_case()`** arma el caso del corpus con la forma que valida `RunCorpus`. El `id` sale del contenido (`pg-` + 16 hex), así que guardar el mismo turno dos veces no duplica.

El guardia de fundamentación se usa tal cual: `ComposeReply` ya devuelve sus códigos. No hay lógica de decisión duplicada; solo etiquetas en español.

### Dependencias de lo que las piezas no exponen

- **`ComposeReply` no dice cuál comprobación disparó `sensitive`.** `ExplainTurn` vuelve a preguntar con las mismas funciones públicas (`RoutineQuestion::is_health()`, `is_persistent()`, `ToolRegistry::is_directive()`); si ninguna coincide, dice «dato sensible» (el minimizador de IA12). Ajuste mínimo en `ComposeReply`: devolver `sensitive_kind` junto a `reason`. Es de IA25/IA14, no se tocó.
- **`ComposeReply` no devuelve el texto descartado ni las fuentes que no son de conocimiento** (`citations` solo trae entradas de conocimiento). Se obtienen del redactor envuelto.
- **`RunCorpus::ROUTES` es privada.** `ExplainTurn::ROUTES` repite las cuatro rutas. Ajuste mínimo: volver pública `RunCorpus::ROUTES`.

## Comandos y resultados

PHP 8.2.27 de Local en `BSC_PHP`. Desde la raíz del tema.

- **Rojo primero.** Con el spec escrito y `views/playground.php`, `playground.js` y `ExplainTurn.php` apartados: `playwright test … bsc-chat-adm06.spec.js --workers=1 --project=desktop --retries=0` → **21 failed**. Después se restauraron y se implementó.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm06.spec.js --workers=1 --retries=0`, tres pasadas (390, 768 y 1440; 21 casos cada una): **63 passed**, **63 passed**, **63 passed** (la primera con capturas).
- `bash tools/chat-test.sh F09 OPS03 F03` → **Pasaron 3 de 3** (los descriptores nuevos de ruta y pantalla son válidos y la capa F03 se cumple).
- `bash tools/chat-test.sh` (completa) → **Pasaron 89 de 90; falla ADM18** en «ningún texto libre cambia el bloque… ComposeReply le quita los corchetes». Es ajeno: `ComposeReply.php` aparece modificado en el árbol por IA25 (en curso, se ignora por indicación). ADM06 no toca ese archivo.
- `npm run -s lint:js` OK · `lint:inline-styles` OK · `lint:scss` OK (`playground.scss`) · `stylelint playground.scss` OK · `lint:encoding` OK.
- `npm run -s lint:css-build` falla por `plugins/talleres/admin.css` y `talleres.css` (sin Sass); no menciona `playground`. Previo y ajeno.
- `bash tools/chat-test.sh --php -l` sobre los 4 PHP → sin errores de sintaxis.
- PHPCS (`phpcs.xml.dist`) sobre los 4 PHP → limpio (se aplicó `phpcbf` solo a `ExplainTurn.php`).
- PHPStan (`--memory-limit=1G`) sobre `ExplainTurn.php` → `[OK] No errors`.
- Finales de línea: ningún archivo nuevo tiene CR.

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Una conversación de prueba no deja filas en las tablas de chat. Guardarla agrega un caso al corpus. | **PHP (spec):** con `ComposeReply`, `GroundingGuard`, herramientas y `KnowledgeStore` reales, `ExplainTurn` hace de `UsageStore` en memoria (`reserve` tope de cuatro; `settle` solo anota) y el almacén de conocimiento de la prueba lanza si se intenta `record_gap`. Capas: el archivo no menciona `Infrastructure`, `wpdb` ni funciones de WordPress. **UI:** la conversación solo llama `GET playground` y `POST playground/turn` (asserts sobre la lista de llamadas, incluida la petición de asesora). **Guardar:** `POST playground/cases` con `{text, channel, category, expect_route, critical}`, clave de idempotencia y nonce; un caso repetido responde `created:false` y la pantalla lo dice. `to_case()` produce la forma de `RunCorpus` con id estable. **Falta** el controlador real que escribe el caso (ver conexión): la afirmación «no deja filas» se prueba en `ExplainTurn`, no contra MySQL. |
| Una respuesta rechazada por el guardia muestra el motivo y el texto descartado. | PHP: «quiero un descuento» con un redactor que contesta «Cuesta $99.000 con 30% de descuento.» → `ungrounded`, `discarded` con ese texto, violaciones `price` y compañía con etiqueta, respuesta = plantilla de traspaso sin el importe. UI: caso «una respuesta que el guardia descarta…» muestra los códigos, «Texto descartado» y «La clienta no lo vio». La respuesta visible no contiene el texto descartado. |
| Carga, vacío, error recuperable, éxito y permiso retirado. | Carga y error de lectura inicial con reintento. Vacío: registro y explicación. Error recuperable: 503 en el turno conserva el mensaje y reintenta con la misma clave; 503 al guardar conserva la selección. Éxito: respuesta, guardar. Permiso retirado: 403 al cargar y a mitad de conversación, y 401 (sesión vencida); en todos el contenido se retira y no se envía nada. Simulación apagada de dos formas: al cargar (cero llamadas) y 409 a mitad. |
| Teclado y foco. | Orden de Tab, Enter envía y Mayús+Enter no, Escape cierra el diálogo y devuelve el foco al botón de origen, foco inicial en el diálogo, `aria-pressed`/`aria-controls` en «Ver por qué», registro `role=log`, grupo y región rotulados, descripción accesible del campo. |
| Capturas de escritorio y móvil sin datos reales. | `docs/chat-bsc/evidencia/ADM06-capturas/`: vacío, respuesta y guardia a 390 y 1366 px, todos con datos sintéticos. |

Cobertura adicional en el mismo spec: sin desbordamiento de 320 a 1536 px y objetivos de 44 px (también con un texto de 300 caracteres sin espacios), contraste 4,5:1 en vacío, respuesta, guardia, aviso y diálogo, datos del servidor pintados como texto (HTML y `javascript:` en respuesta, fuentes y texto descartado), sin estilos en línea, respuestas anteriores que conservan sus versiones, opciones de versión inexistentes deshabilitadas, y el PHP de `ExplainTurn` (salud sin llamar al modelo, nivel de plantilla, intención bloqueada, proveedor caído, sin evidencia, consumo no informado, salida a asesora, presentación, intención «human», entradas inválidas, reserva con tope, casos válidos e inválidos y capas).

## Pruebas sin ejecutar y límites

- **Nada contra WordPress, REST ni MySQL reales.** La UI usa un servidor sintético; el PHP usa dobles en memoria. No hay controlador (ver conexión).
- La afirmación «no deja filas» está probada en `ExplainTurn`; falta comprobarla extremo a extremo con el controlador (contar filas de tablas de chat antes y después de un turno).
- Prueba PHP permanente: el caso PHP vive en el spec porque `tests/integration/ADM06.php` no está entre los archivos propios. **Falta** una suite `chat-test.sh ADM06` con el mismo contenido y con MySQL cuando exista el controlador.
- WebKit/Safari y lectores de pantalla reales: no se probaron.
- `ComposeReply` y `ProcessTurn` están siendo modificados por IA25. `ExplainTurn` solo lee la forma documentada del resultado (`status`, `reason`, `violations`, `tools`) y `ComposeReply::MAX_TOOLS`; si IA25 cambia esa forma, el caso PHP del spec lo detecta.
- La explicación muestra las fuentes que el redactor tuvo delante, no solo las que acabaron en el texto.
- El selector de guías muestra «N tipos de pregunta» y no un número de versión: las guías se versionan por intención (ADM18).

## Riesgo y reversión

Riesgo bajo: todo es nuevo, las rutas no tienen `handler` (inertes) y la pantalla no se ve hasta que el módulo la descubra. Riesgo de producto al conectar: el controlador debe armar el turno **con transporte y modelo simulados**; si alguien lo cableara con el redactor real, una prueba gastaría presupuesto y llamaría a un proveedor. La pantalla no puede impedirlo; por eso el controlador debe devolver 409 cuando `Module::configuration()['simulate']` sea falso.

Reversión: borrar los 10 archivos de la tabla, la carpeta de capturas y esta evidencia. No hay migraciones.

## Plan de conexión (sin tocar archivos de otros)

1. **Pantalla.** `Screens` la descubre por `screens/playground.php`; la vista usa `$mode`, `$rest_url`, `$nonce` y `$back_url` (como las demás). Nada que editar en `Menu.php` ni `Assets.php`.
2. **Rutas.** Falta un `PlaygroundController` y `Routes::bind()` para `Playground_state`, `Playground_turn` y `Playground_save`, todas con `bsc_chat_configure` y `TeamPolicy` (equipo, cuenta y sesión), nonce e idempotencia como el resto.
   - `Playground_state`: `simulate` = `Module::configuration()['simulate']`; versiones de personalidad (`ConfigStore`: activa y borrador), guías (`PlaybookStore`: cuántas intenciones tienen guía publicada y en borrador) y total del corpus.
   - `Playground_turn`:
     1. 409 si la simulación está apagada o si la versión pedida no existe.
     2. `$context = new SafeContext(...)` con `history` y `text` minimizados (`ContextBuilder`).
     3. `EscapeHatch::is_request()` / `asks_identity()`: si responde, `hatch` = `request`|`identity`, sin `ComposeReply` y sin llamar a `handle()` (que escribe).
     4. Intención: `LocalRules::classify()`, y si es nula, un clasificador simulado (origen `classifier`).
     5. Nivel: `AutonomyPolicy::level($intent->value, $channel)` (lectura; no usar `track()`, `decide()` ni `sampled()`).
     6. Si el nivel es `drafted` o `suggest`: `$explain = new ExplainTurn($writer_simulado)` y `new ComposeReply($explain, $tools, $guard, $copy, $explain, $clock, $budget, $minimizer, 'simulado', 'reply-1', $guidance)`; `$guidance` sale de `ApplyPlaybook::guidance()` con el lector de guías **publicadas o borrador** según `guides`, y la personalidad de ADM05 según `personality`. Las herramientas deben leer de la tienda, no escribir (`KnowledgeTool` ya consulta sin registrar brecha).
     7. Si el nivel es `template`: la plantilla de la acción (`ActionRegistry::execute()` pide un `Conversation`; usar uno en memoria sin guardar) y `route` = `clarify`/`decline`/`reply` según la plantilla.
     8. Responder `{reply: {status, text}, explanation: $explain->explain([...])}`. Guardar la respuesta por `Idempotency-Key` unos minutos en un transitorio para que un reintento no vuelva a llamar al modelo.
   - `Playground_save`: `ExplainTurn::to_case()` tras minimizar el texto con `ContextMinimizer::minimize()`; agregar al almacén del corpus (hoy el corpus es `tests/fixtures/corpus/casos.json` empaquetado: **falta** un puerto y una tabla de casos, p. ej. `corpus_cases` con `id` único, para que IA21 lea de ahí) y devolver `created:false` si el `id` ya existe.
3. **Doble de redactor.** Falta un `ReplyWriter` simulado determinista para el campo de pruebas (no hay uno en `src/`; los de pruebas viven en `tests/`). Debe devolver pasos con el mismo formato (`tool`/`reply`) y `usage()`.
4. **Personalidad.** ADM05 aún no guarda `personality` en el servidor (dependencia propia de ADM05). Mientras tanto `personality` sin borrador aparece como «sin borrador».

## Ronda 2 (CORREGIR, medio)

Pruebas escritas primero en el spec (caso PHP de `ExplainTurn`). Rojo: con la prueba nueva y sin el código, el caso PHP fallaba (`Unknown named parameter $minimizer`, constructor sin minimizador); 3 de 63 (uno por proyecto). Después, el cambio mínimo.

1. **(media) Motivo de `sensitive`.** `ExplainTurn` recibe el `ContextMinimizer` (segundo argumento del constructor) y comprueba en el mismo orden que `ComposeReply`: minimizador, salud, persistente, dirigir al asistente. El texto por defecto ya no habla de teléfonos: «Salud, medicación, embarazo o menores…». Pruebas con las piezas reales: «Mi hija de 8 años quiere una crema» → `sensitive`, motivo «menores», sin «teléfono» ni «correo» y sin llamar al modelo; «llámame al 3001234567» → sin guardias y con una llamada al modelo. **Deuda (IA25):** `ComposeReply` debe devolver `sensitive_kind`; no se tocó.
2. **(baja) Rutas.** El spec compara por reflexión `RunCorpus::ROUTES` (privada) con `ExplainTurn::ROUTES`: iguales.
3. **(baja) `to_case()`** recibe el minimizador y lo aplica antes de validar. Un teléfono y un correo no llegan al caso. El minimizador además neutraliza marcado y caracteres de control («<b>hola</b>» → «b hola /b»), así que esos dos ya no son un `invalid_case` sino texto saneado; el spec lo afirma. El controlador pasa su `ContextMinimizer`.

Verificación: Playwright ADM06, 63 de 63 (una pasada completa); `chat-test.sh F03 F09 OPS03` → 3 de 3; `lint:js`, `lint:inline-styles`, `lint:scss` OK; PHPCS, PHPStan y `php -l` limpios sobre `ExplainTurn.php`; LF.

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. La explicación de `sensitive` divergía de `ComposeReply`. Las rutas estaban duplicadas sin aserción y `to_case()` no minimizaba.
- Ronda 2: se aplicaron los tres puntos tal como se pidieron. No quedó ningún hallazgo medio ni alto, así que el coordinador cierra sin otra ronda y lo registra aquí.

**Pendiente para ADM19 (conexión)**
- Controlador y `Routes::bind`.
- Menú.
- `Playground_turn` debe responder 409 si no está en simulación.
- El controlador pasa `ContextMinimizer`.
- Puerto y tabla del corpus guardado.
- Redactor simulado determinista en `src/`.
- Prueba PHP permanente `tests/integration/ADM06.php`.

**Deuda**
- `ComposeReply` debe devolver `sensitive_kind` para no reconstruirlo.
- Faltan las pruebas con WebKit y con lector de pantalla.
