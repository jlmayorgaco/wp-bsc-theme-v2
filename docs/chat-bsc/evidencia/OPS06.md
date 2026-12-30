# OPS06 · Acciones y pantallas adicionales con contrato explícito

Ejecutor: sonnet-OPS06. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca como aprobado.

## Qué se construyó

Un registro cerrado de cinco acciones internas (`workshop`, `routine`, `balance`, `alert`, `delivery_case`) con tres rutas fijas y una pantalla «Acciones internas». Cada acción pasa por **vista previa sin efectos → permiso → confirmación ligada a esa vista previa → aplicación única por clave → relectura del resultado**.

- **Lista cerrada.** `ExtensionActions::KEYS` es la única fuente de claves. El marcador `{action}` de la ruta solo se compara con ella (`array_key_exists`): una clave desconocida, con forma de clase (`BSC\Chat\Module`, `..\..\x`), con mayúsculas o espacios da `not_found` y no instancia nada. Los adaptadores entran solo por el constructor y una clave fuera de la lista lanza `InvalidArgumentException`. No hay método ni ruta que ejecute algo arbitrario.
- **Permiso por acción.** La ruta pide la capacidad base `bsc_chat_read`; dentro del caso de uso, cada acción exige la suya (`workshop`→`sell`, `routine`→`reply`, `balance`→`orders`, `alert`→`monitor`, `delivery_case`→`orders`). Sin ella, `forbidden` (403) en la vista previa y en la confirmación, aunque la persona llame a la ruta directamente. La lista solo muestra lo que su permiso alcanza.
- **Confirmación ligada a la vista previa.** La vista previa devuelve `version` y un `token` = `vencimiento.HMAC(persona|acción|digest de la entrada|versión|vencimiento)`, vigente 10 minutos. Confirmar vuelve a leer la versión en el adaptador: si cambió, o el token es de otra persona, acción, contenido o versión, o caducó, `conflict` (409) y no hay efecto.
- **Idempotencia con clave y versión.** La confirmación lleva una clave UUID (la misma de `Idempotency-Key`). El orden sigue API.md: primero el duplicado (se recupera el resultado con `replayed=true`, aunque la vista previa haya caducado), luego token y versión, y solo entonces se reserva la clave (`claim`) y se aplica. La misma clave con otro contenido o aún en curso da 409. Un rechazo conocido del adaptador libera la clave; un fallo incierto la deja reservada para conciliar y no se repite a ciegas. Además, `RequestGuard` ya aplica su recibo durable por `Idempotency-Key` a toda escritura del panel.
- **Resultado verificable.** Tras `apply` se relee con `verify(reference)`. Si no coincide, `status=unverified` y la pantalla manda a conciliar contra la tienda antes de repetir.
- **Atención manual.** Sin adaptador (o sin libro de repeticiones) la acción aparece como «Atención manual», la vista previa devuelve `mode=manual` sin token y confirmar da 409.
- **Función apagada.** `catalog()` devuelve `enabled:false` y `actions:[]`; vista previa y confirmación dan `unavailable` (503). `recent` sigue leyéndose (filtrado por capacidad) para conciliar. No se borra nada. Un secreto de firma ausente o menor de 32 bytes equivale a apagada.
- **Contrato separado.** `extensiones.openapi.yaml` (OpenAPI 3.1, v0.6.0) describe las tres operaciones. `openapi.yaml` (v0.1) no se toca; una prueba comprueba que no contiene `Extensions_`.

## Archivos

Propios de la ficha (todos nuevos):

| Archivo | Papel |
|---|---|
| `docs/chat-bsc/extensiones.openapi.yaml` | Contrato de `Extensions_list`, `Extensions_preview`, `Extensions_confirm`. |
| `plugins/bsc-chat/src/Http/ExtensionsController.php` | Adaptador HTTP: `list`, `preview`, `confirm` y `bind()`. |
| `plugins/bsc-chat/assets/js/extensions.js` | UI con `textContent`; reintento con la misma clave. |
| `plugins/bsc-chat/views/extensions.php` | Estructura y rótulos fijos. |
| `tests/e2e/smoke/bsc-chat-ops06.spec.js` | 27 casos × 3 proyectos; uno de ellos son las capturas, que solo corren en desktop con `BSC_OPS06_SHOTS`. |

**Archivos extra creados (los permitía la ficha para pantalla, CSS y prueba PHP; los dos de dominio son necesarios por las capas):**

| Archivo | Por qué |
|---|---|
| `plugins/bsc-chat/src/Application/Extensions/ExtensionActions.php` | Registro, vista previa, confirmación, token e idempotencia. Va en Application, no en Http (ARQUITECTURA §3: Http solo valida y serializa). |
| `plugins/bsc-chat/src/Ports/ExtensionAction.php`, `ExtensionLedger.php` | Contratos que implementarán los adaptadores y el almacén. |
| `plugins/bsc-chat/routes/extensions.php` | Descriptor F09 sin `handler` (se conecta con `bind()`, como ADM14). |
| `plugins/bsc-chat/screens/extensions.php` | Descriptor de pantalla: sección `automatizaciones`, `bsc_chat_read`, orden 50. |
| `sass/plugins/bsc-chat/assets/css/extensions.scss`, `plugins/bsc-chat/assets/css/extensions.css` y `.css.map` | `sass … --style=expanded --source-map`. |
| `plugins/bsc-chat/tests/integration/OPS06.php` | 19 escenarios PHP (corren en orden y en inverso). |
| `docs/chat-bsc/evidencia/OPS06-capturas/` | 10 PNG sintéticos. |

No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, `openapi.yaml`, el tablero, `backlog.json` ni `estado.json`. Los textos de la pantalla están en `extensions.js` (como ADM14), no en `generated/copy.php`.

## Comandos y resultados

PHP 8.2.27 de Local en `BSC_PHP`.

- **Rojo primero:** `bash tools/chat-test.sh OPS06` sin implementación → `Class "BSC\Chat\Application\Extensions\ExtensionActions" not found` en los 19 escenarios (orden e inverso). Después de implementar → `OPS06: 19 escenarios ok en los dos órdenes`.
- `BSC_PHP=<php> npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops06.spec.js --workers=1 --retries=0` (mobile 390, tablet 768, desktop 1440) → **78 passed, 3 skipped** (pasada final, sin `BSC_OPS06_SHOTS`: las capturas se omiten). Con `BSC_OPS06_SHOTS`, en desktop: 79 passed, 2 skipped (capturas en mobile y tablet).
- `bash tools/chat-test.sh` (suite completa, con OPS06, ADM13 y SALE04 de los trabajos paralelos presentes) → **Pasaron 100 de 100.**
- PHPCS (`tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist`) sobre los 8 PHP propios → limpio (tras `phpcbf` de alineación y reducir parámetros sin uso del controlador).
- PHPStan (`phpstan.phar analyse -c phpstan.neon`) sobre `Application/Extensions`, `ExtensionsController`, y los dos puertos → `No errors`.
- `bash tools/chat-test.sh --php -l` sobre cada PHP propio → sin errores.
- `npm run lint:js`, `lint:inline-styles`, `lint:scss`, `lint:scss-quality`, `lint:encoding`, `stylelint extensions.scss` → OK. `node --check extensions.js` → OK.
- LF: `grep -c $'\r'` = 0 en todos los archivos propios.
- Fallos previos y ajenos, no causados por este cambio: `lint:local-urls` (`.Codex/tmp/checkout-ui-auth.php` menciona `bsc.local`) y `lint:css-build` (`plugins/talleres/*.css` sin entrada Sass, ya anotado en ADM06).

## Criterios de aceptación

| Criterio | Demostrado por |
|---|---|
| Acción habilitada: vista previa, permiso, confirmación y resultado verificable. | PHP «caso normal» (filas, efecto, capacidad, `confirm_required`, previsualizar no escribe, `verified:true`). UI «éxito»: aparece «Vista previa», «Permiso que se usa», solo entonces «Confirmar y aplicar», y «Hecho y verificado» con la referencia. «Sin verificar» cuando la relectura falla. |
| Sin adaptador: atención manual. | PHP «sin adaptador» (modo manual, sin token ni vista previa, confirmar → 409, nada reservado) y «sin libro». UI: tarjeta con «Atención manual», sin formulario ni botones; vista previa de una acción que perdió el adaptador. |
| Mapa de operaciones adicionales separado del v0.1. | `extensiones.openapi.yaml`; el spec comprueba que contiene las tres `operationId` y que `openapi.yaml` no contiene `Extensions_`. |
| Ni URL ni ID de la IA seleccionan clases. | PHP «clave desconocida o con forma de clase» (7 formas, preview y confirm → `not_found`, ningún efecto), «adaptador fuera de la lista cerrada» y descriptor sin `handler` ni marcador de clase, con `{action}` limitado a `[a-z_]{1,24}`. |
| Actor sin capacidad no entra por ruta directa. | PHP «actor sin capacidad» (preview y confirm → `forbidden`, con la capacidad de *otra* acción también; nada reservado) y UI «el servidor niega una acción sin la capacidad» (llamada directa al controlador real). |
| Sin ejecutor genérico. | Superficie pública del registro: `catalog`, `preview`, `confirm`. Tres rutas fijas. No existe «run» ni resolución por nombre de clase. |
| Idempotentes con clave y versión; confirmación ligada a la vista previa. | PHP: repetición idempotente, misma clave con otro contenido, versión distinta, token de otra persona/acción/datos/alterado/vacío/caducado, clave no UUID. UI: doble clic → un POST; reintento tras 503 con la misma clave y cuerpo → un efecto; respuesta perdida en red → reintento recupera el resultado (`replayed`). |
| Apagar la función: tienda igual y conciliable; reversión sin borrar. | PHP «función apagada» y «secreto corto». UI «función apagada»: «La tienda sigue funcionando igual», sin acciones, «Últimas acciones» sigue visible. Ninguna fila se borra (el libro conserva todo). |
| Carga, vacío, error recuperable, éxito y permiso retirado. | UI: carga con espera; vacío (sin capacidades) y recientes vacíos; 503 al cargar, al actualizar y al confirmar con «Reintentar»; 400/404/409; éxito; 401, 403 al cargar y 403 a mitad de uso (justo al confirmar: nada se aplicó y la pantalla se vacía). |
| Capturas de escritorio y móvil sin datos reales. | `OPS06-capturas/`: lista, vista previa, éxito, función apagada y permiso retirado, a 390 y 1366 px. Referencias de ensayo (`TALLER-DEMO-01`). |

Además: 320, 390, 768 y 1366 px sin desbordamiento y con objetivos de 44 px; teclado de punta a punta (Enter en el formulario lleva el foco a «Confirmar»); datos del servidor como texto (un `<img onerror>` en la referencia no se interpreta); sin estilos en línea, sin enlaces externos y sin el secreto ni el token en almacenamiento; el descriptor y la pantalla pasan `Routes::discover` y `Screens::discover`.

## Capturas

`docs/chat-bsc/evidencia/OPS06-capturas/`: `OPS06-lista-{390,1366}.png`, `OPS06-vista-previa-…`, `OPS06-exito-…`, `OPS06-apagada-…`, `OPS06-permiso-retirado-…`. Revisadas a ojo. El texto «Registra el cambio solicitado para workshop» es del adaptador de ensayo.

## Conexión que debe hacer el coordinador (OPS06)

Ninguna acción queda habilitada hasta que existan un adaptador y un libro. Con lo mínimo de abajo, las cinco quedan en «Atención manual» y la tienda no cambia.

1. **Pantalla.** Se descubre sola (`screens/extensions.php`). Nada que editar en `Menu.php` ni `Assets.php`. El CSS ya está compilado. Conectar ruta y pantalla en el mismo commit (ver riesgo).
2. **Ruta.** En `Module::extend()` (`src/Module.php`, el arreglo `$groups` que empieza en la línea 1398; `'team_unavailable'` está en la 1413), añadir un grupo contenido, junto a `'team_unavailable'`:
   ```php
   'extensions_unavailable' => static function () use ( $routes, $actor ): void {
       ( new ExtensionsController( self::extension_actions(), $actor, self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
   },
   ```
   más `use BSC\Chat\Http\ExtensionsController;` y `use BSC\Chat\Application\Extensions\ExtensionActions;`.
3. **Fábrica.** Un `private static function extension_actions(): ExtensionActions` con `self::once( 'extension_actions', … )`:
   ```php
   new ExtensionActions(
       array(),                                   // adaptadores: se añaden uno a uno cuando existan
       null,                                      // libro durable; hasta que exista, todo queda en atención manual
       static function (): string {
           $key = (string) Secrets::get( 'encryption' );
           // Sin clave de cifrado utilizable no hay secreto de firma: '' deja la función apagada.
           return strlen( $key ) < 32 ? '' : hash_hmac( 'sha256', 'bsc-chat-extensions', $key );
       },
       self::clock(),
       static fn(): bool => self::flag( 'BSC_CHAT_EXTENSIONS', $missing )   // apagada por defecto
   )
   ```
   El secreto se deriva de la clave de cifrado existente; no hay secreto nuevo. Si `Secrets::get('encryption')` es nulo o mide menos de 32 bytes, la clave es `''` y `ExtensionActions` trata la función como apagada (ya probado: «secreto corto»).
4. **Para habilitar una acción** hacen falta, en este orden: (a) `Infrastructure/Db/ExtensionLedger` que implemente el puerto **con una conexión propia en autocommit, fuera de `UnitOfWork` y del recibo de `RequestGuard`** (ver «Libro y transacción»), con una tabla `{prefix}bsc_chat_extension_ledger` (`hash CHAR(64)` único, `token_hash CHAR(64)` único, `digest CHAR(64)`, `action VARCHAR(24)`, `result` JSON nulo, `created_at`) y una migración `NNN_extension_ledger.php` (no se creó: `claim()` debe ser un único `INSERT` con esas dos claves únicas, y eso es propiedad de quien integre el esquema); (b) un adaptador por acción que implemente `Ports\ExtensionAction` sobre el servicio existente (`Workshops`/`QuoteSeats` para talleres, `SaveRoutine` para rutinas, `LoyaltyReader`/`GetBalance` para saldos, `Reconcile`/`OperationsStore` para alertas, `OrderStore` para entregas), cuyo `apply` sea idempotente por `$key`, incremente la versión del recurso, no haga transporte externo (lo que deba salir se encola en la cola duradera) y cuya `version` salga de la fuente (no del navegador); (c) pasarlos en el primer argumento.
5. **Contrato.** Añadir `extensiones.openapi.yaml` al índice de contratos si se desea; no se mezcla con `openapi.yaml`.

## Plan para conectar rutas sin handler (solo documentación; nada implementado)

Hallazgo común: `Routes::register()` solo registra lo que tiene `bind()` o `handler`; `Module::rest()` (447–513) construye `Routes`, enlaza los controladores iniciales y llama a `self::extend( $routes )` (509; `extend()` empieza en 1396). Cada grupo de `extend()` va dentro de `try/catch` con `self::contain( $code )`, de modo que una dependencia ausente no tumba el resto. Las pantallas aparecen en el menú aunque su ruta no esté conectada (`Screens::KEYS` no admite ocultarlas), por eso ruta y pantalla se conectan en el mismo commit.

### ADM14 · `channel-setup` (`ChannelSetup_checklist`, GET `/channel-setup`, `bsc_chat_configure`)

Falta un controlador (patrón `ControlController`) y las líneas de `Module`:

- `use BSC\Chat\Application\Operations\ChannelChecklist;` y el controlador nuevo (p. ej. `ChannelSetupController`, ver «Pendiente de implementar»).
- En `extend()`, grupo nuevo:
  ```php
  'channel_setup_unavailable' => static function () use ( $routes ): void {
      ( new ChannelSetupController( self::channel_checklist(), self::ACCOUNT, self::TEAM, self::CHANNELS, static fn(): bool => self::web_on() ) )->bind( $routes );
  },
  ```
- `self::channel_checklist()` con `once`: `new ChannelChecklist( $read, $name, $facts )`:
  - `$read` = `static fn( string $id ): ?string => Secrets::get( $id )` para `meta_token`, `meta_app`, `meta_verify`, `encryption`, y `getenv` de `BSC_CHAT_WHATSAPP_ACCOUNT`, `BSC_CHAT_INSTAGRAM_ACCOUNT`, `BSC_CHAT_WEB_ENABLED` para `whatsapp_account`, `instagram_account`, `web_enabled`.
  - `$name` = `Secrets::setting_name( $id )`, o el nombre de esas tres variables.
  - `$facts` = `static fn( string $channel ): array` con `webhook_verified_at`, `templates {approved, expected}`, `last_inbound_at`, `last_outbound_at` (UTC `…Z`) y, para web, `pause_covers` = `false` fijo hasta que OPS07 admita web. **Hoy ningún módulo guarda estos hechos**: `WebhookController::verify()` no registra el reto superado (guardar su hora por canal en una opción), las plantillas salen de `ChannelPolicy` (META05) y los últimos mensajes de `EventStore`/`MessageDeliveryStore`. Sin ellos, los pasos salen «Sin comprobar» (falla hacia lo seguro).
- Quien active un canal debe llamar `ChannelChecklist::assert_ready()`; hoy `Module::web_on()` (2469) lee `BSC_CHAT_WEB_ENABLED` y se salta la lista.
- No hay cambios en `Menu`/`Assets`; contrato en `contratos/ADM14.yaml`.

### ADM06 · playground (`Playground_state`, `Playground_turn`, `Playground_save`, `bsc_chat_configure`)

- Controlador nuevo `PlaygroundController` y grupo en `extend()`:
  ```php
  'playground_unavailable' => static function () use ( $routes, $actor ): void {
      ( new PlaygroundController( /* ver abajo */ ) )->bind( $routes );
  },
  ```
- Dependencias que hay que construir (todas fuera de `Module` hoy):
  - `Playground_state`: `Module::configuration()['simulate']` (266), versiones de personalidad (`self::config()`) y guías (`PlaybookStore`), y el total del corpus.
  - `Playground_turn`: **409 si `simulate` está apagado**; `ContextBuilder`/`ContextMinimizer`, `EscapeHatch`, `LocalRules::classify`, `AutonomyPolicy::level` (solo lectura, sin `track`/`decide`/`sampled`), un `ReplyWriter` simulado determinista (no existe en `src/`; los de prueba viven en `tests/`), `ExplainTurn` envolviendo ese redactor y `ComposeReply` con herramientas de solo lectura. Guardar la respuesta por `Idempotency-Key` unos minutos para no volver a llamar al modelo en un reintento.
  - `Playground_save`: `ExplainTurn::to_case()` con el minimizador y un almacén de casos de corpus (**falta el puerto y la tabla**: hoy el corpus es `tests/fixtures/corpus/casos.json` empaquetado) con `id` único para responder `created:false`.
- Dependencia externa: ADM05 aún no guarda `personality` en el servidor.

### SALE07 · `SalesController` y `LinkController` (`Sales_search/quote/replace/cancel/orders` y `Sales_link/share`)

Ninguna de las dos clases se instancia en `Module`; las operaciones existen en `Routes::OPERATIONS`, así que hoy responden 404 porque nadie las enlaza. En `Module::rest()`, junto a `InboxController`/`NotesController` (494–495), donde ya existen `$scope`, `$actor`, `$chat` y `$work`:

- `SalesController( SalesQueries, QuoteCart, CancelCart, $scope, $cursor )`:
  - `Infrastructure\Db\CartStore( wpdb $db, UnitOfWork $work, AuditPort $audit, Closure $describe )`; el constructor exige `$work->uses_connection( $db )` y un prefijo de tabla válido, así que debe recibir `self::db()` y `self::work()` (la misma conexión) y el almacén de auditoría `self::audit()` (870).
  - `SalesQueries( CartStore, $search, $orders )` — `$search` sobre `BscCatalog` (`new BscCatalog()` ya se usa en la línea 1781) y `$orders` sobre `WooOrders`/`OrderStore` (SALE04, en curso).
  - `QuoteCart( new BscCatalog(), CartStore, $can_fulfill, $new_id )` con `$new_id` = `wp_generate_uuid4`.
  - `CancelCart( CartStore )`.
  - `$scope` = el mismo `static fn( int $user, array $params ): array => self::thread_scope( $params )` (1325) que ya usa `InboxController`.
  - `$cursor`, cierre `( int $actor, string $scope, string|int $value, bool $encode ): string|int` ligado a `self::cursor_key()` (863). `SalesController` lo llama con `false` para decodificar (devuelve el desplazamiento entero) y con `true` para codificar el siguiente:
    ```php
    static function ( int $actor, string $scope, string|int $value, bool $encode ): string|int {
        $mac = static fn( int $offset ): string => substr( hash_hmac( 'sha256', $actor . '|' . $scope . '|' . $offset, self::cursor_key() ), 0, 32 );
        if ( $encode ) {
            return (int) $value . '.' . $mac( (int) $value );
        }
        if ( '' === $value ) {
            return 0;
        }
        if ( 1 !== preg_match( '/^([0-9]{1,4})\.([0-9a-f]{32})$/D', (string) $value, $found ) || ! hash_equals( $mac( (int) $found[1] ), $found[2] ) ) {
            throw new OperationRejected( 'invalid_request' );
        }
        return (int) $found[1];
    }
    ```
    Va ligado a persona y a la búsqueda (`$scope`), y `SalesQueries` ya rechaza desplazamientos mayores de 1000.
- `LinkController( PrepareLink, ShareLink, $scope, $actor, $display_host )`:
  - `Infrastructure\Db\CheckoutStore( wpdb $db, UnitOfWork $work, ConversationStore $threads, CartPort $carts, Encryption $crypto )` = `new CheckoutStore( self::db(), self::work(), self::chat(), $cart_store, self::crypto() )` (mismo `CartStore` de arriba; también exige `uses_connection`).
  - `PrepareLink( CheckoutStore, $work, new LinkRules(…), self::clock(), uuid )` y `ShareLink( CheckoutStore, $work, $chat, LinkRules, clock )`.
  - `$actor` es `Closure(int,string):Actor` (usuario e hilo): `static fn( int $user, string $thread ): Actor => self::actor( $user )` más la comprobación de pertenencia al hilo.
  - `$display_host` = host público de checkout (`wp_parse_url( home_url(), PHP_URL_HOST )`); el constructor lo valida.
- Cada `->bind( $routes )` dentro de `rest()` o, mejor, como grupos de `extend()` (`'sales_unavailable'`, `'links_unavailable'`) para que un fallo quede contenido.
- **Antes de conectar** (hallazgo de SALE07): `Sales_replace` no comprueba dueña del hilo ni estado `human` (`QuoteCart::handle` no recibe actor). Añadir esa comprobación al conectar.
- **Pendiente de implementar** (cualquiera de las tres): el controlador no existe todavía para ADM14 y ADM06; la lista de dependencias de arriba es la que hay que construir.

## Riesgo

- **Bajo mientras no se conecte:** archivos nuevos e inertes. Conectado con la fábrica de arriba (sin adaptadores ni libro), todo queda en «Atención manual» y no escribe.
- **Pantalla sin ruta:** `screens/extensions.php` se descubre sola y aparecería en «Automatizaciones» antes de conectar la ruta; mostraría «No se pudieron leer las acciones» con reintento (mismo caso que ADM14 y ADM06). Mitigación: integrar ruta y pantalla en el mismo commit, o no integrar el descriptor de pantalla hasta entonces.
- **Libro (`ExtensionLedger`) sin implementación real:** `claim()` debe ser atómico (claves únicas sobre la solicitud y sobre el token) y **debe usar una conexión propia, fuera de la transacción del recibo** (ver «Ronda 2»). El doble en memoria de las pruebas cubre las reglas y el contrato de transacción, no la carrera entre dos conexiones: **no se probó con dos conexiones reales ni contra MySQL** (no existe la tabla). El revisor debe comprobarlo antes de habilitar cualquier acción.
- **Adaptadores:** «un solo efecto» depende de que `apply()` sea idempotente por clave, incremente la versión del recurso y no haga transporte externo. El registro y el libro lo refuerzan (token de un solo uso, versión en el digest) pero no lo garantizan por sí solos.
- **Fallo incierto:** un `apply()` que lanza algo distinto de `OperationRejected` deja la reserva y el token gastados, sin resultado; la misma clave, o otra con el mismo token, da 409 hasta conciliarla a mano. Es deliberado (no repetir a ciegas), y solo funciona si el libro sobrevive al ROLLBACK del recibo (conexión propia). Hace falta un procedimiento de conciliación del libro cuando exista.

## Reversión

Sin migraciones ni datos. Para retirar: quitar el grupo `'extensions_unavailable'` y la fábrica de `Module` (si se conectaron), y borrar los archivos de las dos tablas de arriba y `OPS06-capturas/`. Apagar la función (`BSC_CHAT_EXTENSIONS` apagada, o sin secreto) deja la tienda igual, oculta las acciones y conserva el libro legible. Nunca se borran filas del libro: es el registro para conciliar.

## Pruebas sin ejecutar

- Prueba contra MySQL con dos conexiones reales de `ExtensionLedger::claim()` (no existe la implementación ni la tabla).
- Prueba del recibo HTTP real (`RequestGuard::command`) con estas rutas: las pruebas de UI replican la repetición por `Idempotency-Key` en el servidor sintético, y las de PHP llaman al controlador directamente; no se levantó WordPress ni `Routes::register()`.
- Adaptadores reales (no existen) y su verificación contra la tienda.
- `lint:css-build` global y `lint:local-urls`: fallos previos y ajenos (ver arriba).
- WebKit (no está en el alcance de la ficha).

## Ronda 2 (CORREGIR)

Pruebas escritas primero en `OPS06.php` (script de ataque del revisor y casos nuevos). Rojo: con el puerto nuevo y sin el código, `Fatal error: Declaration of Ops06Ledger::claim(…) must be compatible with ExtensionLedger::claim(…)`; ya con el código, otros 3 casos fallaban hasta corregir la prueba (vista previa idéntica en el mismo segundo, lo que llevó a añadir un nonce al token). Después del cambio: `OPS06: 27 escenarios ok en los dos órdenes`.

1. **Libro y transacción (media-alta).** `Ports/ExtensionLedger` documenta que el libro usa **conexión propia en autocommit, fuera de `UnitOfWork` y del recibo de `RequestGuard`**: `claim`, `settle` y `release` se confirman al instante. Motivo: cada POST corre en `RequestGuard::command`/`UnitOfWork::run`; un resultado incierto sale como `OperationRejected`, que hace ROLLBACK, y un libro en la misma conexión perdería justo la reserva que impide repetir a ciegas. `Ports/ExtensionAction::apply` documenta el contrato: idempotente por `$key`, incrementa la versión del recurso y **sin transporte externo** (restricción de `RequestGuard`; el envío va a la cola duradera). Se corrigieron este documento, la descripción del OpenAPI (ya no promete idempotencia que dependa del adaptador) y el 503 de `extensions.js` («Puedes reintentar con la misma solicitud. Si responde que ya se usó, revisa «Últimas acciones» y la tienda antes de repetir»). Prueba: un libro propio y un libro compartido (`Ops06SharedLedger`, que revierte sus filas con la transacción externa simulada). Con el propio, la reserva sobrevive y el reintento da `conflict` sin segundo efecto; con el compartido se pierde, que es lo que el contrato prohíbe. **No** se probó contra MySQL.
2. **Token de un solo uso (media).** `claim( $hash, $digest, $token_hash )` guarda el SHA-256 del token y `token_used()` lo consulta; el libro lo hace único. Un segundo confirm con otra clave y el mismo token da `preview_used` en el registro y **409** por HTTP (el controlador lo traduce a `Errors('conflict')`, porque `Errors` no conoce ese motivo y daría 503). Probado con un adaptador que sube la versión y con uno que no (`stale`): un solo efecto en ambos. También tras un fallo incierto (el token sigue gastado) y, al revés, un rechazo conocido libera clave y token. Además cada vista previa lleva un nonce aleatorio (`vencimiento.nonce.firma`, 70 caracteres): antes, dos vistas previas del mismo contenido en el mismo segundo producían el mismo token. El puerto exige que `apply` incremente la versión; probado que una vista previa anterior al cambio da 409.
3. **Forma canónica (baja).** Campos presentes con su largo (`option=1:-;`): ausente, vacío, `"-"` y `0` son formas distintas. Probado que el token de una vista previa sin `option` no vale con `option: "-"` y que `quantity: 0` no se confunde con ausente.
4. **Versión en el digest (baja).** El digest del libro es `acción|versión|forma canónica`. La misma clave con otra versión da 409 (probado). Consecuencia: reenviar una confirmación exige el mismo cuerpo, como hace la pantalla.
5. **OpenAPI (baja-media).** `ConfirmInput` es ahora un esquema plano con `additionalProperties:false` (sin `allOf`). Validación: no hay validador OpenAPI en el repositorio; se comprobó con `js-yaml` que parsea, que declara 3.1.0 y que todos los `$ref` resuelven. **No** se validó contra un validador OpenAPI 3.1 real.
6. **Fábrica (baja).** Ver el paso 3 de la conexión: clave nula o menor de 32 bytes → `''` → función apagada.
7. **Plan de conexión (baja).** Números de línea comprobados contra `Module.php` actual (`rest()` 447, `extend()` 1396, `$groups` 1398, `team_unavailable` 1413, `cursor_key()` 863, `thread_scope()` 1325, `web_on()` 2469, `BscCatalog` 1781, `InboxController`/`NotesController` 494–495). Constructores completos de `CartStore( wpdb, UnitOfWork, AuditPort, Closure $describe )` y `CheckoutStore( wpdb, UnitOfWork, ConversationStore, CartPort, Encryption )`, con su exigencia de `uses_connection`, y el cierre del cursor escrito. El cierre del cursor es una propuesta sin ejecutar.
8. **`setAttribute('role','alert')` (baja).** Aplicado en `extensions.js`.

Ataques del revisor que ya quedaron cubiertos: claves raras (`__proto__`, `0`, `WORKSHOP`, NUL, homóglifo cirílico, `constructor`, `KEYS`) → `not_found`; cantidad `1.0`, `'1'`, `true`, `-1`, `1001` → `invalid_request`; versión −1 → `conflict`; UUID en mayúsculas → `invalid_request`; token de `balance` en `delivery_case` → `conflict`; vigente justo en t+600 y caducado después.

Verificación de la ronda: `bash tools/chat-test.sh OPS06 F09 F03 OPS03` → 4 de 4; suite completa → **101 de 101** (una corrida anterior solapada con mis otras ejecuciones falló ADM13 `invalid_vault`; ADM13 pasa aislada y en la suite completa repetida); Playwright → **81 passed, 3 skipped** (el spec ganó un caso de vista previa gastada; las capturas siguen omitidas sin `BSC_OPS06_SHOTS`). PHPCS limpio, PHPStan sin errores, `lint:js`, `lint:inline-styles`, `lint:encoding`, `lint:scss-quality` OK, LF.

## Integración del coordinador

**Revisión especializada**
- **Ronda 1: CORREGIR.** Hallazgos:
  - el libro se perdía con el ROLLBACK;
  - el token de vista previa servía para más de una confirmación;
  - la forma canónica era ambigua;
  - el digest no incluía la versión;
  - el `allOf` del OpenAPI no se podía cumplir;
  - la fábrica tenía una clave derivable;
  - el plan de conexión estaba incompleto.
- **Ronda 2:** se aplicaron los ocho puntos tal como se pidieron. No queda ningún hallazgo medio ni alto, así que el coordinador cierra sin otra ronda y lo registra aquí.

**Prerrequisito para habilitar cualquier acción**
- Implementar el libro con conexión propia, una tabla con clave única y una prueba de `claim()` con dos conexiones MySQL.
- Escribir adaptadores idempotentes, que suban la versión y no hagan transporte externo.
- Añadir `preview_used` a `Errors`.
- Conectar la ruta y la pantalla en el mismo commit.
