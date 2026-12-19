# ADM14 · Activación guiada de canales

Ejecutor: sonnet-ADM14. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca como aprobado.

## Qué se construyó

Pantalla «Activación de canales» (sección Ajustes, `bsc_chat_configure`) con una lista de pasos por canal (WhatsApp, Instagram, chat web): configuración presente, webhook verificado, plantillas aprobadas, mensaje de prueba recibido y enviado. En web se suma el prerrequisito «la pausa del Centro de control cubre el canal web», siempre pendiente hoy (`HealthQueries::validate` y `PauseChannel` solo admiten WhatsApp e Instagram). Cada canal indica el siguiente paso y si se puede activar.

- **Estados:** `done` (hay evidencia local), `pending` (la fuente respondió y aún no hay registro), `unchecked` («Sin comprobar»: el dato no existe, la lectura falló o el valor no es confiable) y `not_applicable`.
- **Secretos:** `ChannelChecklist` recibe un lector y devuelve solo nombre público y estado (`valid` = forma correcta, `malformed`, `missing`, `off`). Ningún valor sale. La pantalla dice «validez ante Meta sin comprobar».
- **Sin efectos:** solo `GET channel-setup`. Sin botones de acción, formularios ni enlaces externos.
- **Activación:** `can_activate` solo si todos los pasos aplicables están en `done`. `assert_ready()` lanza `conflict` si no; está listo para el comando de activación que lo use. Esta ficha no crea ese comando.
- Con la configuración incompleta, los pasos de evidencia quedan «Pendiente · Primero completa la configuración».

## Archivos (todos nuevos; ninguno existente se modificó)

| Archivo | Papel |
|---|---|
| `plugins/bsc-chat/src/Application/Operations/ChannelChecklist.php` | Lógica; capa Application, sin Infrastructure ni WordPress. |
| `plugins/bsc-chat/routes/channel-setup.php` | Descriptor F09 `ChannelSetup_checklist`, GET `/channel-setup`, sin `handler`. |
| `plugins/bsc-chat/screens/channels.php` | Descriptor de pantalla: sección `ajustes`, orden 10. |
| `plugins/bsc-chat/views/channels.php` | Estructura y rótulos fijos. |
| `plugins/bsc-chat/assets/js/channels.js` | UI con `textContent`. |
| `sass/plugins/bsc-chat/assets/css/channels.scss`, `plugins/bsc-chat/assets/css/channels.css` y `.css.map` | `npx --no-install sass … --style=expanded --source-map`. |
| `docs/chat-bsc/contratos/ADM14.yaml` | OpenAPI 3.1 de la ruta. |
| `tests/e2e/smoke/bsc-chat-adm14.spec.js` | 25 casos: 18 de pantalla y 7 de PHP/descriptores. |
| `docs/chat-bsc/evidencia/ADM14-capturas/` | 6 PNG sintéticos: vacío, parcial y completo a 390 y 1366 px. |

No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, `openapi.yaml`, el tablero, `backlog.json` ni `estado.json`.

## Comandos y resultados

PHP 8.2.27 de Local en `BSC_PHP`.

- **Rojo primero:** con el spec y sin implementación, `playwright test … --project=desktop` → 25 failed.
- `BSC_PHP=<php> npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm14.spec.js --workers=1 --retries=0` (mobile 390, tablet 768, desktop 1440; 25 casos cada uno) → **75 passed**. Repetido tras PHPCS → 75 passed.
- `bash tools/chat-test.sh` → **93 de 94; falla ADM19** («Class FixedClock not found»), trabajo en curso de otro ejecutor. `F09` y `OPS03` pasan (2 de 2) con los descriptores nuevos presentes.
- `lint:js`, `lint:inline-styles`, `lint:scss`, `lint:encoding` y `stylelint channels.scss` → OK.
- `bash tools/chat-test.sh --php -l` sobre los 4 PHP → sin errores.
- PHPCS (`tools/php-vendor/bin/phpcs`, `phpcs.xml.dist`) sobre los 4 PHP → limpio (phpcbf aplicado; un `phpcs:ignore` justificado en `base64_decode`, que solo mide el largo de la clave).
- LF: ningún archivo propio contiene CR.

## Criterios de aceptación

| Criterio | Demostrado por |
|---|---|
| Reto superado → paso cumplido; clave ausente → nombra el ajuste. | PHP (spec): `webhook` `done` con su fecha; sin `meta_app` el paso `config` lista `BSC_CHAT_META_APP_SECRET` como `missing`. UI: «Falta» por nombre. |
| Un canal no se activa con pasos pendientes. | PHP: `assert_ready` → `conflict` con pasos pendientes, sin comprobar o fuente caída; `can_activate` falso; la UI dice «No se puede activar: N pasos pendientes». |
| Carga, vacío, error recuperable, éxito, permiso retirado. | Casos de carga, lista vacía, 503 con reintento, 503 al actualizar (conserva la lista), 401/403 al cargar y a mitad de uso. |
| Teclado y foco. | Foco visible de 2 px, Enter/Espacio en Actualizar conservan el foco, listas y regiones con nombre. |
| Secreto sin mostrarse. | El valor no aparece en el DOM, atributos, almacenamiento, URLs, cuerpos de petición ni respuestas (se usa la clase PHP real como servidor). Un valor malformado tampoco. |
| Capturas escritorio y móvil sin datos reales. | `ADM14-capturas/`. |

Además: 320, 390, 768 y 1366 px sin desbordamiento y objetivos de 44 px; contraste 4,5:1; estado siempre con texto; datos del servidor como texto (HTML inyectado); sin estilos en línea.

## Plan de conexión (lo hace quien dueño de los archivos compartidos)

1. **Controlador y ruta:** `Routes::bind( 'ChannelSetup_checklist', … )` con un controlador (patrón `ControlController`) que construya `ChannelChecklist` y devuelva `summarize( ACCOUNT, TEAM, ['whatsapp','instagram'] + ['web'] si web_on )`. `Module` debe además cargar `routes/channel-setup.php` y `screens/channels.php` como hace con los demás.
2. **Lector de ajustes:** `read` = `Secrets::get($id)` para `meta_token`, `meta_app`, `meta_verify`, `encryption`; `getenv` de `BSC_CHAT_WHATSAPP_ACCOUNT`, `BSC_CHAT_INSTAGRAM_ACCOUNT` y `BSC_CHAT_WEB_ENABLED` para `whatsapp_account`, `instagram_account`, `web_enabled`. `name` = `Secrets::setting_name($id)` o el nombre de esas tres variables.
3. **Hechos locales (`facts`)** — hoy **ningún módulo los guarda todos**, así que sin esto los pasos salen «Sin comprobar»:
   - `webhook_verified_at`: `WebhookController::verify()` no registra nada al superar el reto (META01). Hace falta que guarde la hora del último reto superado por canal (opción o tabla).
   - `templates`: `approved` y `expected` salen de las plantillas aprobadas de la política (`ChannelPolicy`, META05); `expected` = plantillas que el módulo usa.
   - `last_inbound_at` / `last_outbound_at`: último evento recibido y último mensaje enviado por canal (`EventStore` / `MessageDeliveryStore`), en UTC `…Z`.
   - `pause_covers` (web): hoy debe ser `false`. Pasará a `true` cuando `HealthQueries`/`PauseChannel`/`OperationsStore` admitan `web`.
4. **Activación:** el comando que active un canal debe llamar a `ChannelChecklist::assert_ready()` antes de actuar.
5. `openapi.yaml`: agregar la ruta desde `contratos/ADM14.yaml`. Textos de la pantalla: están en `channels.js`; si se quieren en `generated/copy.php`, es trabajo posterior.

## Riesgo y reversión

Riesgo bajo: archivos nuevos e inertes hasta que el módulo los conecte; solo lectura. Riesgo funcional: mientras no existan los hechos del punto 3, la pantalla no marca ningún paso de evidencia como cumplido (falla hacia «Sin comprobar»). Reversión: borrar los archivos de la tabla.

## Sin ejecutar

- Prueba contra el controlador real y MySQL (no existe la conexión).
- PHPStan (no se ejecutó sobre `ChannelChecklist.php`).
- Validez real de credenciales contra Meta (prueba externa, fuera de alcance).
- `lint:css-build` global: previo y ajeno según ADM06 (talleres); no se repitió.

## Ronda 2 (tras CORREGIR)

Rojo primero: 4 casos nuevos en el spec fallaban (fechas, lector que lanza, bandera, contrato). Después de corregir: `playwright test … bsc-chat-adm14.spec.js --workers=1 --retries=0` → **87 passed** (29 casos × 3 proyectos). Lints js, inline-styles, scss y encoding OK; PHPCS (php de Local) y `--php -l` limpios; sin CR.

1. **Fechas (media).** `real_past()`: `createFromFormat('!Y-m-d\TH:i:s\Z')` en UTC, ida y vuelta idéntica (rechaza `2026-13-45T99:99:99Z`, `2026-02-30`, `T24:00:00`) y no posterior a ahora + 5 min (`2999-01-01T00:00:00Z`). Si falla: `unchecked` / `invalid_data`, nunca `done`. Reloj inyectable opcional (4.º parámetro `?Closure $now`).
2. **Lector que lanza (media).** `read` y `name` van en `try`: el ajuste queda `unchecked`, el paso `config` queda `pending` con detalle `unchecked_settings` («No se pudo comprobar: NOMBRE») y `summarize()` sigue; `assert_ready` → `conflict`. Enum del contrato ampliado.
3. **Integración (aceptada como dependencia).** Ver «Para el coordinador».
4. **`pause_covers` (baja).** Documentado en el contrato y abajo: la conexión lo fija en `false` para web hasta que OPS07 (`HealthQueries`, `PauseChannel`, `OperationsStore`) admita web.
5. **Bandera (baja).** `BSC_CHAT_WEB_ENABLED` válido se muestra «Presente · encendida», sin «validez ante Meta».
6. **Base64 (baja).** Largo por aritmética (`len/4*3 − relleno ≥ 32`) tras comprobar alfabeto y múltiplo de 4; sin decodificar. Se quitó el `phpcs:ignore`.
7. **Contrato (baja).** `not_configured` = todos los ajustes del canal en `missing` y ningún paso cumplido; `malformed`, `off` o `unchecked` ya cuentan como empezado.

### Para el coordinador
- **Controlador y `bind()`:** falta un controlador (patrón `ControlController`) y `Routes::bind('ChannelSetup_checklist', …)` que construya `ChannelChecklist` con los lectores del plan de conexión.
- **Quién llama a `assert_ready()`:** ningún código lo llama aún; debe llamarlo el comando que active un canal.
- **`BSC_CHAT_WEB_ENABLED`:** hoy `Module::web_on()` lee la bandera directamente y se salta la lista; activar web con la bandera no pasa por `assert_ready()`.
- **Menú sin ruta:** `screens/channels.php` aparece en la navegación aunque la ruta no tenga `handler`/`bind`; la pantalla mostraría «No se pudo leer» (503/404) hasta conectarla. El mecanismo de `screens/` no admite ocultar una pantalla por falta de handler: `Screens::KEYS` solo acepta `slug, title, label, section, capability, view, assets, order`. No se pudo ocultar; conviene conectar la ruta antes de integrar la pantalla, o integrar ambas en el mismo commit.
- **`pause_covers`:** fijo en `false` para web en la conexión hasta que OPS07 admita web.

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. Se aceptaban fechas imposibles o futuras como evidencia, un lector que lanzaba un error no se capturaba, la bandera web mostraba «validez ante Meta» y el base64 se decodificaba.
- Ronda 2: se aplicaron los siete puntos. No quedó abierto ningún hallazgo medio ni alto, así que el coordinador cerró sin otra ronda y lo registra aquí.

**Decisión del coordinador**
- La pantalla se descubre sola y aparece en el menú sin su ruta conectada, igual que ADM06. En ese estado muestra «No se pudo leer…», no hace nada más y el módulo sigue apagado por defecto.
- La conexión de ADM14 y ADM06 queda para OPS06, que trata las pantallas adicionales con contrato explícito. En esa ficha se conectan la ruta y la pantalla en el mismo commit.

**Pendiente**
- Guardar cuándo se superó el reto del webhook.
- Registrar plantillas aprobadas y esperadas.
- Guardar el último mensaje de prueba de cada canal.
- Decidir quién llama a `assert_ready()`.
- Hoy `BSC_CHAT_WEB_ENABLED` se salta la lista.
- `pause_covers=false` para web hasta que OPS07 lo admita.
