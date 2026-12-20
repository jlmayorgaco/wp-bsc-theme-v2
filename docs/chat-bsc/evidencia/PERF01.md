# PERF01 y PERF02 · Pantalla de la app más ligera y sondeos baratos

Fecha: 2026-12-20. Rama MVP2. Medido con Playwright (Chromium, 1440×900) contra https://bsc.local con la sesión de administradora.

## Resultado

| Medida (Inicio, carga en frío, 3 repeticiones) | Antes | Después |
|---|---|---|
| Scripts | 64 | 21 |
| KB transferidos (toda la carga) | 1.484 | 426 |
| Tiempo de script (CDP `ScriptDuration`) | 332–346 ms | 50–54 ms |
| Montón de JS | 20,8–25,8 MB | 5,1 MB |
| Hasta que monta la app (`h1` visible) | 1,5–1,6 s (una vez 4,0 s, en frío) | 0,9–1,5 s |

| Sondeo (ventana con la pestaña visible) | Antes | Después |
|---|---|---|
| Conversaciones: llamadas por minuto | 42 | 11,3 (en 90 s, con la escalera subiendo; en reposo ~8) |
| Conversaciones: bytes por minuto | 418.170 (418 KB) | 402 |
| Conversaciones: respuestas 304 | 0 % | 94 % |
| Inicio: llamadas por minuto | 18 | 6,7 |
| Inicio: bytes por minuto | 10.853 | 804 |
| Inicio: respuestas 304 | 0 % | 80 % |

Notas de la medición:
- Antes: ventana de 40 s; después: ventana de 90 s. El «después» incluye la subida de la escalera (2, 4, 8, 15 s), así que en reposo largo baja más: 4 llamadas por minuto por tema.
- `threads` pesa ~17 KB por respuesta (el diagnóstico decía 4,7 KB), de ahí los 418 KB por minuto de antes.
- La barra de administración y el menú lateral siguen presentes después del recorte, sin errores de consola ni `pageerror` en las 3 cargas.
- Para medir el «antes» del sondeo hubo que volver a poner temporalmente el `Routes.php` original, porque el sitio sirve el código del tema en vivo.
- Medidor: `scratchpad/perf01.cjs` (fuera del repositorio). Crudos: `perf_before.json`, `perf_after.json` en la misma carpeta.

## PERF01 · Archivos

### `plugins/bsc-chat/src/Admin/Assets.php`
- `enqueue_app()` registra `trim_app()` en `admin_enqueue_scripts` con prioridad máxima (protegido con `function_exists( 'add_action' )`, porque el arnés de APP01 no lo define).
- `APP_UNUSED`: `wp-commands`, `wp-core-commands`, `wp-abilities`, `wc-admin-command-palette`, `wc-admin-command-palette-analytics`, `wc-entities`. Son los únicos de la cola que arrastraban el editor de bloques, `core-data`, `components`, `rich-text`, etc.
- `trim_app()` desencola todos, y desregistra los que ningún script que se conserva necesita (si no, WordPress dejaría fuera en silencio al dependiente). Solo actúa si `App::is_screen()`.
- Se conserva `woo-tracks`, `wp-auth-check`, `heartbeat`, la barra de administración y las dependencias de la app (`wp-element`, `wp-api-fetch` y sus hijas).
- El botón «Ctrl+K» de la barra de administración solo se dibuja si `wp-core-commands` está encolado (`admin-bar.php:968`), así que desaparece sin dejar un botón muerto.
- Las notificaciones de WooCommerce son PHP (`admin_notices`) y no pasan por estos scripts.

## PERF02 · Decisiones y archivos

### ETag y 304: `plugins/bsc-chat/src/Http/Routes.php`
- En `dispatch()`, para toda lectura `GET` privada con estado 200: cabecera `ETag` y, si `If-None-Match` coincide, respuesta 304 con cuerpo vacío. Un solo punto para las rutas privadas de `bsc-chat/v1`; las públicas (chat web) quedan fuera.
- Huella: `md5(persona : JSON del cuerpo ya proyectado)`. Acepta lista, `*` y el prefijo débil `W/` (nginx convierte la etiqueta en débil; se vio `W/"…"` en producción local).
- `steady()`: `control` cambiaba en cada lectura por `checked_at` y por las edades en segundos. Para la huella se corta `checked_at` al minuto y `oldest_seconds` / `queue_lag_seconds` se agrupan de 60 en 60. El cuerpo no se toca. Costo: una edad de espera mostrada puede ir hasta un minuto por detrás del servidor.
- Se usa `json_encode` nativo y no `wp_json_encode`, porque el doble de F09 no la define.
- El cliente ya enviaba `If-None-Match` (`api.js`, `conditional`) y trata el 304 sin error (`send` devuelve la respuesta cruda); no hizo falta tocar `api.js`.

### Un solo pulso: decisión
Se eligió **coordinar en el cliente**, sin ruta nueva `GET /pulse`.
- Los dos temas (`control`, `inbox`) pasan a la misma cadencia base (2 s) y a la misma escalera; salen juntos.
- Con 304 una lectura sin cambios cuesta cabeceras y ya no cuerpo ni render.
- Una ruta nueva exigiría componer dos ámbitos y permisos distintos (`control` es de toda la app; `threads` solo de Conversaciones), una fila en la matriz de QA07, el descriptor y los conteos de ADM19, OPS03, F09. Es más superficie de autorización para ahorrar una petición (~230 ms de base de WordPress) por pulso.
- No resuelto: en Conversaciones siguen siendo dos peticiones por pulso. Si se quiere una sola, es la ruta `GET /pulse` descrita arriba.

### Sondeo adaptativo: `plugins/bsc-chat/app/src/live.js`
- Cada tema lleva `idle`: cada lectura 304 lo sube; la espera es `min(base · 2^idle, 15 s)` → 2, 4, 8, 15, 15…
- Vuelve a 2 s con datos nuevos, `refresh()`, al volver la visibilidad, con `focus`, `pointerdown` o `keydown`. Una pestaña que no lidera avisa a la líder por BroadcastChannel (`wake`).
- La pausa con `document.hidden` ya existía (`onVisibility` detiene todo y suelta el liderazgo); se conservó.
- `control` pasa de 3 s a 2 s de base.

### `tests/e2e/smoke/bsc-chat-app01.spec.js`
- Título «cada 3 s» → «cada 2 s».
- Prueba nueva: sin cambios la espera sube 2, 4, 8, 15, 15 s; una tecla devuelve 2 s; un cambio de ETag reinicia la escalera. (Con reloj simulado; no usar un clic en (5, 5): cae en el logo de la barra y navega.)

## Comandos

```
bash tools/chat-test.sh                                      # 158 de 158
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat/src/Http/Routes.php plugins/bsc-chat/src/Admin/Assets.php
bash tools/chat-test.sh --php -l <archivo>                   # sin errores
npm run build:app && npm run lint:app-build                  # sincronizado
npm run check                                                # todos los pasos pasaron
NODE_PATH=$PWD/node_modules BSC_PHP=<php.exe> npx playwright test tests/e2e/smoke/bsc-chat-app0 --project=desktop --workers=2 --retries=0   # 124 de 124
NODE_PATH=$PWD/node_modules node perf01.cjs <cookie.txt> <etiqueta> <segundos> <salida.json>
```

PHPCS: un error, ya existente (`Routes.php:171`, comentario de `$decisions` sin descripción corta). Ninguno nuevo.

## Incidencias de integración durante el trabajo
- APP01 falló con `Call to undefined function add_action()`: arreglado con `function_exists`.
- F09 falló por `wp_json_encode` no definido en el doble: arreglado con `json_encode`.

## No resuelto

- **`BSC_MVP_LIVE=1 tests/e2e/smoke/bsc-chat-mvp.spec.js` falla** en la línea 171: no encuentra el botón «Devolver al bot». No lo causa este trabajo: se repite con el techo del sondeo en 2 s y el botón sigue en `Composer.jsx` con el mismo nombre, pero el `Composer.jsx` sin confirmar (UX, con `Disclosure`/`Icon` de `InboxControls.jsx`) cambió el editor. Es de quien integre UX01/UX02. Las capturas de MVP01 se restauraron con `git checkout`.
- Latencia de mensajes nuevos: tras ~30 s sin cambios, una novedad puede tardar hasta 15 s en verse si la persona no toca nada. Es lo pedido; si es mucho para la bandeja, bajar `MAX_IDLE` en `live.js` (8 s duplicaría las llamadas en reposo).
- Jetpack Stats (`stats.wp.com/w.js`) y Gravatar siguen cargando en el administrador (externos, fuera del alcance).
- Una sola petición `pulse`, ver arriba.
- Otras rutas GET sondeadas: la app solo sondea `control` e `inbox` por `live`; las demás secciones leen al abrir. Todas las GET privadas ya emiten ETag, pero no se midió su tasa de 304 una por una.
- `app.js` se recompiló con el estado actual de `app/src` (incluye el trabajo de UX sin confirmar); el coordinador debe recompilar al integrar.

## Reversión

1. `Assets.php`: quitar la línea `add_action(… 'trim_app' …)` en `enqueue_app()` (con eso `APP_UNUSED` y `trim_app()` quedan inertes) o borrar los dos métodos y la constante.
2. `Routes.php`: en `dispatch()`, volver al `return new WP_REST_Response( $result['data'], $result['status'], array( 'Cache-Control' => 'no-store' ) );` y borrar `etag()`, `steady()` y `matches()`.
3. `live.js`: restaurar `control.interval: 3000`, quitar `MAX_IDLE`, `idle`, `wake()` y `onActivity`; `npm run build:app`.
4. `bsc-chat-app01.spec.js`: quitar la prueba «sin cambios espacia…» y el título «2 s».
