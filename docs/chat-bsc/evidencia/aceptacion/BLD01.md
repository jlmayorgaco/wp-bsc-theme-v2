# BLD01 · Compilación reproducible de la interfaz

Base `57deea9` (MVP2), ejecutor haiku-bld01. Datos sintéticos; sin red, sin credenciales.

## Cambios
- `tools/check-chat-assets.cjs` (nuevo): un comando, solo lectura, compara app (esbuild), CSS (sass) y catálogo de textos con sus fuentes y comprueba el estado de Git. Salida `ok` / `FALLA` / `aviso` por archivo, primera diferencia con línea y columna, y `RESULTADO` final. Código de salida 0 correcto, 1 fallo, 2 no ejecutable (falta `esbuild`/`sass`).
  - app: dos compilaciones seguidas deben dar los mismos bytes; `app.js`, `app.js.map` y `app.asset.php` frente al recompilado; la versión de `app.asset.php` frente al hash del `app.js` que hay en disco; fuentes del mapa existentes; sin rutas absolutas; avisa de fuentes de `app/src` que el bundle no importa.
  - css: cada entrada de `sass/plugins/bsc-chat/assets/css` (con `_workspace.scss`) frente a su `.css`; `.css.map` con las mismas fuentes (parciales incluidos) y mismos `mappings`; CSS sin fuente Sass.
  - copy: `generated/copy.php` frente a `compile()` de `build-bsc-chat-copy.cjs`.
  - git: fuentes o compilados sin seguimiento fallan (una copia limpia los perdería); `--allow-untracked` lo deja en aviso. Cambios sin confirmar: aviso.
  - `--root <tema>` permite comprobar otro árbol; no depende de la ruta del script ni del directorio actual.
- `tools/build-bsc-chat-app.cjs`: `build(root)` acepta raíz; falla si la salida contiene rutas absolutas (`findAbsolutePath`); documenta el requisito de `NODE_PATH`. Exporta además `entry` y `findAbsolutePath`. Sin cambios de comportamiento ni de salida (`check-app-build-sync.js` sigue usando `build()`).

## Resultado inicial (antes)
Worktree `--detach` en `57deea9`, sin `node_modules`, `NODE_PATH="C:/…/wp-bsc-theme-v2/node_modules"`:
- `node tools/build-bsc-chat-app.cjs` y `sass sass/plugins/bsc-chat/assets/css:plugins/bsc-chat/assets/css --source-map --style=expanded` y `build-bsc-chat-copy.cjs` → `git status` limpio: el compilado versionado ya era idéntico byte a byte. No había diferencias por rutas, orden ni fechas (los mapas usan rutas relativas, `sourcesContent: false`, versión por hash del contenido). No hizo falta corregir el determinismo; sí faltaba la verificación unificada.

## Criterios
| Criterio | Esperado | Observado |
|---|---|---|
| Copia limpia reproduce los versionados | cero diferencias | Dos worktrees: borrado de `assets/app` y `assets/css`, recompilación y `git status` sin diferencias. sha256 estable en pasadas repetidas: `app.js` 4cd3723a…, `app.js.map` 453e158a…, `app.asset.php` 9b0e9e09… |
| Dos compilaciones iguales | mismos bytes | El checker lo verifica en cada ejecución (OK) |
| InboxControls.jsx y `_workspace.scss` | importados, en mapas, versión y dependencias | Están en `git ls-files`; `InboxControls.jsx` aparece en las 39 fuentes del mapa; `_workspace.scss` en las 2 fuentes de `app.css.map`; dependencias `wp-api-fetch`, `wp-element` |
| Fuente alterada con bundle viejo | falla | Cambio de clase en `InboxControls.jsx`: FALLA en js, mapa y versión de `.asset.php` (exit 1). Alterar `_workspace.scss`: FALLA en `app.css` y `app.css.map` |
| `app.js` alterado a mano | falla | FALLA contenido y versión declarada ≠ hash |
| Archivo nuevo sin seguimiento | falla | `Nuevo.jsx` importado por `index.jsx` con bundle viejo: FALLA (js, mapa, versión y git). Huérfano sin importar: FALLA por git (aviso en app); con `--allow-untracked` solo aviso |
| Árbol principal | refleja los compilados | Con fuentes locales de otros ejecutores y bundle anterior: FALLA en app (3 archivos). Tras recompilar el coordinador: OK con aviso de cambios sin confirmar |
| Sin `NODE_PATH` | error claro | exit 2 con mensaje y pista de `NODE_PATH` |
| Desde otro directorio con `--root` | igual | OK |
| `npm run check` | todos los pasos | «todos los pasos pasaron» (con el bundle ya recompilado) |
| `tablero.cjs check` / `git diff --check` | sin errores | Validación correcta / sin hallazgos (solo avisos LF→CRLF ajenos) |
| `bash tools/chat-test.sh APP01` | pasa | 1 de 1 |
| `bsc-chat-app01.spec.js` | pasa | 16 fallan (ver límites) |

Un cambio solo de comentario en una fuente no cambia el minificado y no se detecta: es correcto, el bundle no cambia.

## Interrupción y repetición
El checker no escribe nada; se repitió varias veces sin efectos. Los compiladores escriben con `writeFileSync`; una interrupción durante `build:app` podría dejar `app.js` sin `app.js.map`: el checker lo detecta (FALLA) y se arregla repitiendo la compilación.

## Límites sin verificar
- APP02–06 e2e no ejecutados. Playwright `bsc-chat-app01.spec.js` (desktop) en el árbol principal: 16 de 16 fallan con `#bsc-chat-app h1` no visible (con `php` en PATH y `--output` propio; sin PHP en PATH falla antes con `spawnSync php ENOENT`). El árbol principal tiene fuentes y bundle de otros ejecutores en curso; no se aisló si el fallo es ajeno. Sin diferencia atribuible a esta ficha: no cambió la salida del compilador. Pendiente repetirlo sobre un worktree con el paquete final.
- Se normaliza CRLF→LF al comparar (`.gitattributes` fuerza LF en estos tipos).
- No está cableado en `package.json` ni en `run-check.js` (fuera de las rutas propias); coordinar `check:chat-assets`.
- Una pasada accidental de `build-bsc-chat-app.cjs` en el árbol principal reescribió los tres archivos de `assets/app`; se restauraron desde `HEAD` (`git show`) de inmediato.

## Reversión
Borrar `tools/check-chat-assets.cjs` y revertir `tools/build-bsc-chat-app.cjs` a `57deea9`; la salida del compilador no cambia, no hay datos ni claves de deduplicación afectados.
