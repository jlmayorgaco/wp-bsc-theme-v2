# ADM20 · Claves de proveedores desde wp-admin

Ejecutor: sonnet-ADM20. Rama `MVP2`, sin comandos Git que cambien estado ni red. MySQL desechable y WordPress simulado. No se tocó `wp-config.php` ni ningún `.env` real.

## Resumen

- Chat BSC → Ajustes → **Proveedores**: guardar, reemplazar y borrar las claves de DeepSeek, OpenAI, Anthropic, Gemini, transcripción de voz y los tres ajustes de Meta, más la clave de cifrado (solo lectura, con «Generar» una vez y con confirmación).
- Las claves viven en un archivo de entorno fuera de la raíz web. `Secrets::get()` lee, en este orden: variable de entorno del proceso → constante de PHP con el mismo nombre → archivo. Las dos primeras se muestran como «definida en el servidor (solo lectura)».
- Ninguna respuesta, auditoría, recibo ni registro contiene un valor. La API devuelve `configured`, `last4`, `source` (`env|constant|file|none`), `updated_at` y `writable`.
- Rutas: 57 → **61** (`Providers_status`, `Providers_save`, `Providers_delete`, `Providers_generate`).

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Security/Secrets.php` (modificado) | Lista cerrada con `openai`, `anthropic`, `gemini`. `get()` resuelve env → constante → archivo, leído una vez por petición. Nuevos: `status()`, `location()`, `store()`, `identifiers()`, `reset()`. Variable en blanco no cuenta. |
| `src/Infrastructure/Security/EnvFile.php` (nuevo) | Ubicación validada, lectura estricta y escritura atómica (ver «Decisiones»). |
| `src/Application/Operations/ProviderKeys.php` (nuevo) | Estado, guardar, borrar, generar. Recibe cuatro cierres; no conoce el archivo ni la base. |
| `src/Http/ProviderKeysController.php` (nuevo) | Cuatro `bind()`. El ámbito exige `manage_options`; la capacidad `bsc_chat_configure` la exige el registro de rutas. |
| `routes/providers.php`, `screens/providers.php`, `views/providers.php` (nuevos) | Descriptores y vista. Sin `manage_options` la vista no monta nada ni emite nonce ni dirección de la API. |
| `assets/js/providers.js`, `sass/.../providers.scss`, `assets/css/providers.css(.map)` (nuevos) | Pantalla: `textContent`, campo `type=password` `autocomplete=new-password` (ronda 2; antes `off`) que se vacía siempre, confirmación en línea para borrar y generar. |
| `src/Module.php` (+52) | Importaciones; grupo `providers_unavailable` en `extend()`; `rest_bootstrap()`; `providers_controller()` y `provider_keys()`. |
| `tests/integration/OPS03.php` (+8 −4) | 57 → 61 rutas (dos aserciones). La aserción «sin clave no hay rutas» ahora admite solo las 4 de proveedores. Se reinicia `$GLOBALS['routes']` antes de la comprobación «sin esquema». |
| `tests/integration/ADM20.php`, `tests/e2e/smoke/bsc-chat-adm20.spec.js`, `docs/chat-bsc/contratos/ADM20.yaml` (nuevos) | Pruebas y contrato. |

No se tocaron `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, `openapi.yaml`, tablero, `backlog.json` ni `estado.json`.

## Decisiones

- **Formato.** `NOMBRE=valor`, una línea por clave, más `# @updated NOMBRE AAAA-MM-DDTHH:MM:SSZ` para la fecha. Valor: ASCII imprimible de 8 a 512 caracteres, sin espacios, comillas dobles ni simples, acento grave ni barra invertida; solo el primer `=` separa (el relleno base64 es válido). Se ignoran al leer comentarios, nombres fuera de la lista, minúsculas, espacios alrededor del `=` y valores mal formados. Al escribir se reescribe el archivo completo en forma canónica: **las líneas ajenas se pierden**.
- **Ruta.** `BSC_CHAT_ENV_FILE` (variable o constante) o `dirname(ABSPATH)/bsc-chat.env`. Se rechaza relativa, con nombre raro, dentro de `ABSPATH` o `WP_CONTENT_DIR` (`realpath` de la carpeta y del archivo, `..` colapsado, comparación por segmentos: `/wp-evil` no está dentro de `/wp`) o si el archivo es un enlace.
- **Escritura.** `flock` sobre `<archivo>.lock` (espera hasta 10 s), temporal 0600 en la misma carpeta, `fsync`, `rename` (con reintentos por Windows). El cerrojo persiste (archivo vacío). La auditoría se anota con el cerrojo tomado y antes del cambio: si falla, no se escribe.
- **Idempotencia.** Mismo valor → sin escritura ni auditoría. La clave de idempotencia la maneja `RequestGuard`: repetir devuelve lo guardado sin volver a escribir; otro cuerpo con la misma clave da 409.
- **`last4`.** Solo con claves de 12 caracteres o más, y nunca para la clave de cifrado.
- **Clave de cifrado.** Sin ella `Module::rest()` no podía registrar ninguna ruta, así que no habría cómo generarla. `rest_bootstrap()` registra **solo** las cuatro rutas de proveedores con una clave de cifrado efímera de la petición para sus recibos, y solo si la clave falta. Generar usa `create_only` bajo el cerrojo: dos solicitudes simultáneas generan una.
- **Sin adaptador.** `openai`, `anthropic` y `gemini` muestran «Guardada; este proveedor aún no tiene conexión en el chat».

## Comandos y resultados

```
Primera ejecución, antes de implementar:
$ bash tools/chat-test.sh ADM20
ADM20 FALLÓ: Call to undefined method ...\Secrets::reset()          (rojo por conducta faltante)

$ bash tools/chat-test.sh ADM20 OPS03 F09 F03
Pasaron 4 de 4.

$ bash tools/chat-test.sh                 (suite completa)
Pasaron 104 de 105.   Fallaron: ADM19   (ver «Pendiente para el coordinador»)

$ npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm20.spec.js --workers=1 --retries=0
57 passed, 3 skipped  (las 3: la prueba de capturas, solo con BSC_ADM20_SHOTS y en escritorio)
  con BSC_ADM20_SHOTS: 58 passed, 2 skipped

$ npm run lint:js / lint:inline-styles / lint:scss / lint:scss-quality / lint:stylelint / lint:encoding    OK
$ npm run lint:css-build    falla por customer.css y plugins/talleres/*.css (ya fallaba, no son de esta ficha); providers.css está sincronizado
$ bash tools/chat-test.sh --php -l <cada PHP tocado>    sin errores
$ phpcs (phpcs.xml.dist): Secrets, ProviderKeys, ProviderKeysController, providers.php (ruta, pantalla y vista), ADM20.php sin errores; EnvFile 0 errores y 20 advertencias de funciones de archivo (esperables: es el adaptador del archivo); Module 36 errores y 57 advertencias, igual que antes.
$ git diff --check    sin salida;    LF en todos los archivos nuevos
```

`BSC_PHP` debe apuntar al PHP 8.2 de Local para Playwright (`php` no está en el PATH de este equipo).

## Criterios de aceptación

| Criterio | Demostración |
|---|---|
| Guardada desde la pantalla: en el archivo con 0600, fuera de la raíz, `Secrets::get()` la lee en la petición siguiente, no vuelve al navegador, la variable del servidor gana y es solo lectura | `ADM20` escenarios `guardar_y_leer`, `parseo_una_vez`, `prioridad`; Playwright «guardar» y «solo lectura» |
| Sin permiso, sin nonce, ruta dentro de la raíz o nombre fuera de la lista: no se escribe nada | `sin_permiso` (cuatro usuarios, nonce falso y ausente, sin y con clave de idempotencia inválida, permiso retirado a mitad), `ruta_dentro_de_la_raiz` (ABSPATH, wp-content, `..`, relativa, nombre inválido, junction/enlace), `nombres_fuera_de_la_lista`, `valores_no_validos` |
| Dos guardados simultáneos no corrompen | `concurrencia`: dos procesos `proc_open` hacen 24 guardados cada uno con la pila completa (transacción, auditoría, archivo) sobre claves propias y una compartida; ninguna actualización se perdió, 49 auditorías, ninguna línea corrupta, sin temporales; la generación de la clave de cifrado entre los dos dio una creada y un conflicto |
| Auditado sin el valor | `sin_valor_en_ninguna_parte`: al final se busca cada clave de ensayo en todas las respuestas, el registro de errores y todas las tablas del prefijo (incluidos los recibos de comandos) |
| Carga, vacío, error recuperable, éxito, permiso retirado; capturas | Playwright; capturas en `docs/chat-bsc/evidencia/ADM20-capturas/` (escritorio 1366 y móvil 390: vacío, configurado, sin escritura, éxito, confirmar borrado, error, generar; 1366: cargando, permiso retirado, sin permiso) |

Mutaciones probadas y restauradas: quitar el `flock` hace fallar `concurrencia` (generación doble); comparar la raíz sin segmento completo hace fallar `ruta_dentro_de_la_raiz` (wp-evil).

## Pruebas sin ejecutar

- **WordPress y wp-admin reales**: `rest_url`, `wp_create_nonce`, el menú y el registro de pantallas se probaron con dobles. Falta una pasada manual en Local (ver abajo).
- **Linux/macOS**: los permisos 0600 y el archivo de solo lectura de «superusuario» solo se comprobaron donde corresponde; aquí (Windows) el chequeo de 0600 se omite por diseño. La carrera del renombrado con un lector abierto se cubrió en Windows.
- **Junction/enlace simbólico**: ejecutado con una unión de directorios (`mklink /J`); si el sistema no permite crearla, la prueba lo dice al terminar y lo omite.
- **Conexión real con proveedores**: ninguna; no hay llamadas de red.

## Riesgo

- **Medio, secretos.** El archivo contiene claves reales en producción: permisos 0600 (en Windows, los de la carpeta) y fuera de copias públicas. El recibo de idempotencia de `RequestGuard` guarda una huella con clave del cuerpo (`HMAC`, no el valor) en `events`; `Routes.php` no es mío y no se puede excluir el valor de ese cálculo.
- **Bajo.** El commit de la transacción puede fallar después del `rename`: el archivo cambió y la auditoría no. Repetir con la misma clave es seguro (mismo valor = sin cambio).
- **Bajo.** En el modo sin clave de cifrado (`rest_bootstrap`) los recibos usan una clave efímera: repetir una petición con la misma `Idempotency-Key` en otra petición **se vuelve a ejecutar** (no devuelve lo guardado). Es inocuo: guardar el mismo valor no cambia el archivo ni audita, y la pantalla usa una clave nueva por acción. Esos recibos quedan en `events` (`kind=http_command`, cifrados con la clave efímera, ilegibles después); no cuentan como «datos cifrados» para bloquear la generación.
- **Bajo.** Reescribir el archivo borra líneas ajenas (documentado en la cabecera de `EnvFile`).
- Para usar la pantalla el módulo tiene que estar encendido por sus banderas (`BSC_CHAT_ENABLED=1` en el servidor): con el módulo apagado no hay menú ni rutas.

## Reversión

Revertir `Secrets.php`, `Module.php` y `OPS03.php`; borrar `EnvFile.php`, `ProviderKeys.php`, `ProviderKeysController.php`, `routes/providers.php`, `screens/providers.php`, `views/providers.php`, `providers.js`, `providers.scss`, `providers.css(.map)`, `ADM20.php`, el spec y el contrato. Las claves ya guardadas siguen en el archivo; sin esta ficha `Secrets` vuelve a leer solo variables de entorno, así que habría que moverlas a variables. No hay migración ni datos nuevos en la base (solo filas de auditoría `provider_key`).

## Pendiente para el coordinador

1. **`tests/integration/ADM19.php` línea 448** exige exactamente 57 rutas y falla con 61. No es archivo de esta ficha: cambiar `57` por `61` y el texto («…más 4 de proveedores, ADM20»).
2. **Registrar la dependencia**: `ChannelSetup_checklist` (ADM14) sigue sin conectarse en `Module`; no es de esta ficha.

## Para la persona que administra el sitio

- **Dónde queda el archivo.** Por omisión, `bsc-chat.env` **una carpeta por encima de la de WordPress**: en Local, `C:\Users\<usuario>\Local Sites\bsc\app\bsc-chat.env` (junto a `public\`). En producción, la carpeta padre de la raíz web (por ejemplo `/home/usuario/bsc-chat.env` si WordPress está en `/home/usuario/public_html`). Para otra ubicación, define `BSC_CHAT_ENV_FILE` (variable del servidor o `define()` en `wp-config.php`) con una ruta absoluta; si queda dentro de la carpeta de WordPress o de `wp-content`, no se usa y la pantalla lo dice.
- **Cada entorno, el suyo.** Local con claves desechables y producción con las reales. No copies el archivo de uno a otro ni lo subas al repositorio.
- **Permisos.** En Linux, `chmod 600 bsc-chat.env` y que lo posea el usuario del servidor web; la carpeta debe permitirle escribir (el archivo se reemplaza por renombrado y junto a él aparece `bsc-chat.env.lock`, vacío, que se conserva).
- **Copias de seguridad.** No subas `bsc-chat.env` ni `bsc-chat.env.lock` a un repositorio ni a un ZIP público. UpdraftPlus **no** copia el archivo por omisión: está fuera de `wp-content`. No agregues la carpeta madre en «Más archivos», porque arrastra todo lo que haya junto a WordPress; guarda las claves de los proveedores en tu gestor de contraseñas y, si hace falta, vuelve a pegarlas en la pantalla. Una copia que sí lo incluya (de todo el servidor) debe guardarse con acceso restringido. La clave de cifrado va **aparte**, en un gestor de contraseñas: sin ella, restaurar en otro servidor deja ilegibles los datos cifrados del chat. Si una copia con claves reales salió a un lugar compartido, rota las claves en cada proveedor.
- **Si el archivo no se puede escribir**, la pantalla muestra la línea `BSC_CHAT_DEEPSEEK_KEY=` (por proveedor) y la ruta: agrégala a mano. Una variable de entorno o una constante de `wp-config.php` con el mismo nombre tiene prioridad sobre el archivo.
- **Primera vez en producción.** Si falta la clave de cifrado (`BSC_CHAT_ENCRYPTION_KEY`), entra a Proveedores y usa «Generar clave». No la cambies después: dejaría ilegibles los datos ya cifrados. Guardar una clave no enciende ningún proveedor; siguen apagados hasta su configuración y su prueba real (IA10, IA11, IA24, QA02).

## Ronda 2 (revisión especializada: CORREGIR)

Prueba en rojo primero (`ADM20` falló en «al generar queda el testigo») y luego verde. Casos nuevos en `tests/integration/ADM20.php`: `archivo_ilegible` (sonda `big`), `testigo_de_la_clave`, `raiz_publica` (sondas `subdir` y `paths`), `multisitio`, más la caché por fecha en `parseo_una_vez`. Mutaciones comprobadas: sin `! $lost` en `can_generate` falla `clave perdida`.

| # | Hallazgo | Cambio |
|---|---|---|
| 1 alta | Archivo ilegible o de más de 64 KiB se leía como vacío y el siguiente guardado lo reescribía sin la clave de cifrado | `EnvFile::read()` devuelve `[]` solo si no existe; si existe y no se lee (permisos, carpeta en su lugar, enlace, >64 KiB) lanza `env_file_unavailable`, con `clearstatcache()` antes de `filesize`. `update()` propaga el fallo antes de escribir (el archivo de 70 KB queda byte a byte igual). `Secrets` lo trata como «no disponible» (`location().reason = unreadable`, `writable=false`); guardar, borrar y generar responden 503 y `can_generate=false`, también en el modo sin clave. Pantalla: «El archivo de claves no se puede leer; revísalo en el servidor». |
| 2 alta | La clave de cifrado se podía regenerar y dejar ilegibles los datos | Opción `bsc_chat_key_witness` = HMAC-SHA256(clave, `bsc-chat/key-witness/v1`); nunca la clave. Se escribe al generar (después de escribir el archivo) y en la primera lectura válida (`Module::crypto()`). Con testigo, o con filas en columnas `*_cipher` de las tablas `bsc_chat_*` (se excluyen los recibos `http_command`), sin clave → `lost`: no se ofrece generar y `POST generate` responde 409. Con clave que no coincide con el testigo → `mismatch`: **`Module::crypto()` lanza y el módulo no arranca con ella** (solo quedan las rutas de proveedores, como en el modo sin clave); no se ofrece generar. Mensajes de la pantalla literales a la petición. |
| 3 media | Raíz pública | `EnvFile::locate()` rechaza también rutas dentro de `realpath($_SERVER['DOCUMENT_ROOT'])` cuando existe. Si la ruta por omisión (`dirname(ABSPATH)`) cae dentro, el motivo es `default_inside_web_root` y la pantalla pide definir `BSC_CHAT_ENV_FILE`. Probado: `..`, mayúsculas, punto y espacio finales, relativas, UNC y `\\?\`, carpeta inexistente: ninguna escribible. |
| 4 baja | Modo sin clave | Evidencia corregida arriba: repetir se ejecuta de nuevo. No se borran los recibos (hacerlo exigiría tocar `RequestGuard`/`Routes`); quedan ilegibles y excluidos del conteo. |
| 5 baja | Proceso largo | `Secrets` invalida su caché por fecha y tamaño del archivo (`EnvFile::signature()`); además `store()` ya reinicia. |
| 6 baja | Autocompletar | `autocomplete="new-password"` en `providers.js` y en la aserción de Playwright. |
| 7 doc | Copias | Texto de ayuda en la pantalla (`<details>`) y en esta evidencia: UpdraftPlus no copia el archivo por omisión; no agregar la carpeta madre; guardar la clave de cifrado aparte en un gestor de contraseñas (sin ella, restaurar en otro servidor pierde los datos cifrados). Se quitó la contradicción «excluir de toda copia» / «guardar cifrado». |
| 8 | Multisitio | Con `is_multisite()` se exige `is_super_admin()` en el controlador (403 en las cuatro rutas, sin escribir ni auditar) y en la vista. |

Archivos tocados en esta ronda: `Secrets.php`, `EnvFile.php`, `ProviderKeys.php`, `ProviderKeysController.php`, `Module.php` (`crypto()`, `rest_bootstrap()`, `provider_keys()`, `key_install()`, `has_encrypted_rows()`), `views/providers.php`, `assets/js/providers.js`, `providers.scss` y `providers.css(.map)`, `contratos/ADM20.yaml` (`lost`, `mismatch`, nuevos `reason`), `ADM20.php` y `bsc-chat-adm20.spec.js` (+4 pruebas de pantalla).

Resultados: `bash tools/chat-test.sh ADM20 ADM19 OPS03 F09 F03` → 5 de 5; suite completa → 105 de 105; Playwright ADM20 → 70 pasadas, 2 omitidas (con capturas); `php -l` OK; lint js/inline-styles/scss/stylelint OK; `git diff --check` limpio; PHPCS: `Module.php` en su base (36 errores / 57 avisos), `Secrets.php` 0 errores, `EnvFile.php` 0 errores (avisos de funciones de archivo esperados).

Pendiente: (a) el testigo solo existe desde la primera lectura válida tras actualizar: una instalación que ya tenía datos y se queda sin clave **antes** de ese primer arranque se protege solo por el conteo de filas cifradas; (b) los recibos `http_command` del modo sin clave no se purgan; (c) *(resuelto en la ronda 3: Pedidos BSC y la ficha de la clienta usan `Module::encryption()`.)*

## Ronda 3

Pruebas primero en `ADM10.php`/`ADM09.php` (paridad y testigo) y `ADM20.php` (`columnas_cifradas`); luego el código.

| # | Cambio |
|---|---|
| 1 media | `Module::encryption(): ?Encryption` (público) devuelve el mismo cifrado de `crypto()`, validado contra el testigo; nulo si falta, no es válida o no coincide. `OrderLink::wordpress()` y `CustomerTab::wordpress()` lo usan; se quitó `OrderLink::derive()`, la derivación duplicada de `CustomerTab` y las importaciones de `Secrets`/`Encryption` que sobraban. Las pruebas de paridad ya no usan reflexión sobre `crypto`: comprueban que ambos usan `Module::encryption()`, que cifra igual, y que con un testigo de A y la clave B `wordpress()` devuelve nulo (Pedidos BSC sin chat ni envío; Clientes sin pestaña, sin escrituras). La reflexión sobre `Module::member` se mantiene: sigue haciendo falta. |
| 2 baja | `has_encrypted_rows()` usa la lista explícita `Module::ENCRYPTED_COLUMNS`: `identities.profile_cipher`, `events.payload_cipher` (sin `http_command`), `messages.body_cipher`, `links.secret_cipher`, `consents.evidence_cipher`, `prefs.profile_cipher`, `restock.payload`, `web_outbox.body_cipher`, `skin_profile.profile_cipher`. La prueba `columnas_cifradas` compara la lista con las migraciones: una columna cifrada nueva sin añadir falla. |
| 3 baja | Recuperación, también en la ayuda de la pantalla: testigo corrupto con la clave correcta → `wp option delete bsc_chat_key_witness`. Base de producción copiada a Local → el testigo llega con ella: usa la clave de producción o borra la opción. Testigo borrado → se vuelve a atar a la clave presente en el siguiente arranque (borrarlo solo con la clave correcta puesta). |
| 4 baja | **Divergencia documentada, no aplicada literalmente.** Sin `DOCUMENT_ROOT` (CLI, cron) la raíz pública no se puede determinar. Usar `dirname(ABSPATH)` como raíz en CLI rechazaría siempre la ruta por omisión (`dirname(ABSPATH)/bsc-chat.env`), que en web es válida, y cron y web verían ubicaciones distintas. Se mantiene ABSPATH y `WP_CONTENT_DIR`. Consecuencia: en una instalación con WordPress en subcarpeta y raíz pública en la carpeta madre, solo la web detecta que la ruta por omisión es pública; la solución es definir `BSC_CHAT_ENV_FILE` fuera de la raíz, que vale igual en los dos contextos. |
| 5 | Viñeta de copias: ahora menciona la clave de cifrado (guardada aparte). |

Archivos: `Module.php`, `src/Admin/OrderLink.php`, `src/Admin/CustomerTab.php`, `views/providers.php`, `ADM09.php`, `ADM10.php`, `ADM20.php`, esta evidencia.

## Integración del coordinador

**Revisión especializada en tres rondas**
- **Ronda 1:** CORREGIR. Dos hallazgos altos:
  - un archivo ilegible se reescribía y borraba todas las claves, incluida la de cifrado;
  - «Generar» podía sustituir una clave perdida y dejar ilegibles los datos.
  - Además: la raíz pública real, el autocompletado y la documentación.
- **Ronda 2:** CORREGIR. `OrderLink` y `CustomerTab` no pasaban por el testigo.
- **Ronda 3:** corregido tal como se pidió. No queda ningún hallazgo medio ni alto, así que el coordinador cierra sin otra ronda y lo registra aquí.

**Decisión del coordinador**
- En CLI no se tiene en cuenta `dirname(ABSPATH)` como raíz pública. Se acepta la divergencia documentada: con WordPress en una subcarpeta hay que definir `BSC_CHAT_ENV_FILE` fuera de la raíz.

**Ficha ampliada** con `OrderLink`, `CustomerTab` y las pruebas ADM09, ADM10 y ADM19, con autorización del coordinador.
- `Module::encryption()` sustituye la reflexión sobre `crypto`.

**Pendiente**
- Purgar los recibos `http_command` del modo sin clave.
- El testigo existe solo desde la primera lectura válida.
