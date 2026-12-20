# PERF01 · Dependencias de WordPress por pantalla

Base: `adbe28f` (MVP2). Alias `luna-perf01`. Verifica el recorte de 922ed33. No se cambió código de producción: `Admin/Assets.php` ya hacía lo pedido y quedó sin tocar.

## Resultado inicial
- `Assets::trim_app()` retira `wp-commands`, `wp-core-commands`, `wp-abilities`, `wc-admin-command-palette(-analytics)` y `wc-entities` solo en la pantalla de la aplicación. Desregistra solo lo que ningún script conservado necesita.
- No había prueba propia del recorte (ADM21 no lo cubre).

## Qué se añadió
`plugins/bsc-chat/tests/integration/PERF01.php`: arranca el módulo real (`Module::boot`, `Menu::add_menu`, `Assets::register`) con un registro de scripts que resuelve dependencias como WordPress y ejecuta `admin_enqueue_scripts` por prioridad, incluido el gancho `PHP_INT_MAX` añadido durante la carga. Escenarios, en orden directo, inverso y directo:
1. App: carga `bsc-chat-spa`, conserva `admin-bar`, `hoverintent-js`, `common`, `jquery`; no carga la paleta ni lo que arrastraba (`wp-commands`, `wp-components`, `wp-core-data`, `wp-data`).
2. Toda dependencia declarada en `app.asset.php` (y sus indirectas) llega a cargarse.
3. Un script ajeno que depende de `wp-commands` lo conserva registrado; `wp-core-commands` sí se retira.
4. Otra pantalla (`dashboard`): cero recursos del chat y nada retirado.
5. Sin permiso o módulo apagado: no se carga ni se recorta nada; no se registra ningún gancho.
6. Recortar dos veces da el mismo resultado (idempotente, sin duplicar cola).
7. `app.asset.php` coincide con los `window.wp.*` del paquete: `wp-api-fetch`, `wp-element`. Si hay WordPress junto al tema, ninguno de esos paquetes pide `react-jsx-runtime`.

## `react-jsx-runtime`
Hallazgo contrario a la sospecha: **no se declara.** El paquete se compila con transformación clásica (`createElement`, `tools/build-bsc-chat-app.cjs`); `app.js` no contiene `jsx-runtime`. En WordPress 7.1.2 local (`script-loader-packages.php`) `wp-element` depende de `react`, `react-dom`, `wp-escape-html` y `wp-api-fetch` de `wp-i18n`, `wp-private-apis`, `wp-url`; ninguno pide el runtime. Además `bsc-chat-app01.spec.js` pasa 16/16 con CORE_SCRIPTS sin `react-jsx-runtime`. El fallo de MSG01 que atribuyó SEC03 al runtime no se reprodujo con APP01; SEC03 menciona también la ruta `BSC_WP_ROOT` con `/` (`startsWith`), causa más probable. Declararlo en `app.asset.php` sería falso y lo regenera el compilador. Se queda donde está: lo cargan los dobles e2e que no resuelven dependencias.

## Comandos y resultados
- `php -n -l PERF01.php`: sin errores.
- `bash tools/chat-test.sh PERF01 ADM21`: pasaron 2 de 2. La primera versión del doble fallaba (no ejecutaba el gancho añadido durante la carga): confirma que la prueba detecta un recorte que no corre.
- `playwright test bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`: 16 pasaron (menú WP, teclado, Atrás/Adelante, recarga). Su escenario de capturas no dejó cambios en el repositorio.
- `tablero.cjs check`: validación correcta. `git diff --check`: sin errores de espacios (solo avisos LF/CRLF ajenos).

## Medidas reales en bsc.local (revisión 1)
Script de solo lectura (`medir.php`, en el scratchpad, no en el repositorio): carga `wp-load.php`, comprueba `wp_get_environment_type() === 'local'`, usa un administrador con `wp_set_current_user`, ejecuta `admin_menu`, fija `$hook_suffix` y la pantalla, lanza `admin_enqueue_scripts`, resuelve la cola con dependencias (`all_deps`) y suma los bytes en disco de cada `src` local. WordPress 7.1.2. «Sin recorte» quita el gancho `trim_app` por `remove_action`, sin editar `Assets.php`. `common`, `admin-bar` se encolan igual en las tres porque `admin-header.php` no se ejecuta aquí.

| Pantalla | Scripts: peticiones · KB | Estilos: peticiones · KB | Recursos del chat |
|---|---|---|---|
| Chat BSC, con recorte | 22 · 712 | 11 · 311 | 1 script, 2 hojas |
| Chat BSC, sin recorte | 65 · 4.038 | 11 · 311 | 1 script, 2 hojas |
| Entradas (`edit-post`) | 64 · 3.653 | 9 · 205 | 0 |
| Pedidos (`wc-orders`) | 93 · 5.551 | 19 · 843 | 0 |

- El recorte quita 43 peticiones y 3.326 KB de scripts (−82 %). Entradas y Pedidos conservan su carga completa y no traen ningún recurso del chat.
- Cada pantalla se midió en un proceso nuevo. Un script sin archivo local (`woo-tracks`, remoto) cuenta como petición y no suma bytes.
- Los estilos no se recortan (`wp-components`, 109 KB, sigue en la app): fuera de alcance de `APP_UNUSED`, queda como mejora posible para PERF02.
- Frío y caliente: en local la caché HTTP no aplica (sin cabeceras de caché ni CDN ni navegador). Lo medido es el peso transferible sin comprimir; en caliente un navegador reutilizaría lo cacheable y solo repetiría las peticiones condicionales.
- Consola sin errores: la cubre `bsc-chat-app01.spec.js` (16 pasan).

## Con y sin optimización (menú WP, editor ajeno, teclado, historial)
El stub de app01 no ejecuta PHP: su lista de scripts es fija (`CORE_SCRIPTS`, 9 archivos), igual al estado ya recortado, así que no puede servir una variante con `APP_UNUSED` vacío sin reimplementar la carga de la paleta. No añadí un spec. La comparación se sustituye por la tabla anterior: con y sin recorte la cola difiere solo en scripts de la paleta y de editor de bloques (`wp-commands`, `wp-core-commands`, `wp-block-editor`, `wp-components`…), que la aplicación no usa (declara `wp-api-fetch` y `wp-element`). El menú, el teclado y el historial dependen de la aplicación y de la barra de WP, que son idénticos en ambos casos; app01 los verifica con el recorte (16/16). No verificado en navegador sin recorte; «editor ajeno» solo a nivel de cola de scripts (otra pantalla intacta).

## Mutación de la prueba
Se probó con una mutación temporal en `Assets.php` (restaurada después, sin diff): `APP_UNUSED` incluye `wp-url` y se desregistra sin comprobar dependencias. `perf01_loaded` ahora exige `registered[$handle]` y la prueba falla con «Dependencia sin registrar: wp-url». Con solo añadir `wp-url` a `APP_UNUSED` pasa, porque el recorte lo conserva al ser necesario para `wp-api-fetch`. Nuevo escenario: desregistrar `wp-url` a mano hace fallar la comprobación.

## Límites sin verificar
- Medido por disco, no por red real de navegador: sin compresión, sin cabeceras, sin tiempos.
- Sin comparación e2e con `APP_UNUSED` vacío (arriba).
- No probado con otro administrador ni con plugins de terceros distintos de los instalados en la copia local.

## Reversión
Nada que revertir en producción. Para volver a la carga completa, vaciar `Assets::APP_UNUSED`; borrar `PERF01.php` retira la prueba. No hay datos ni claves de deduplicación implicadas.
