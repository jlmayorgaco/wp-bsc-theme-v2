# BLD01 · Que `npm run lint` pase

Rama MVP2. Sin commits: todo queda en el árbol de trabajo.

## Resultado

- `npm run check` pasó completo (4 de 4 pasos, 77 s) antes de que otro ejecutor empezara a editar `sass/plugins/bsc-chat/assets/css/app.scss`.
- **Estado actual:** `npm run lint:css-build` falla solo por `plugins/bsc-chat/assets/css/app.css`, porque `app.scss` tiene cambios a medio hacer que no son de esta ficha. No lo recompilé. Cuando ese ejecutor termine, `npm run compile:css` lo deja en verde.
- Los 6 errores originales de `lint:css-build` están resueltos: ahora pasa con 40 entradas Sass (eran 37 + 4 sin entrada, y 2 desfasadas).

## 1. Retoques manuales llevados a su SCSS

Comparé la salida de `sass sass/admin/bsc-X.scss` con el CSS versionado.

| Archivo | Diferencia encontrada | Cambio en el SCSS |
|---|---|---|
| `sass/admin/bsc-products.scss` | `.bsc-admin-products__table { min-width }` era 1230px en el CSS y 1120px en el SCSS; faltaba la regla `.bsc-admin-products__col-offer { width: 106px }` | `min-width: 1230px` y la regla nueva antes de `__col-discount` |
| `sass/admin/bsc-showroom.scss` | Tres reglas `.bsc-showroom__deposit-line` (contenedor, `label/select`, `input`) pegadas **después** del comentario `sourceMappingURL` | Las tres reglas al final del SCSS |

Bytes tras recompilar:

- `admin/bsc-products.css`: **idéntico byte a byte**. Solo cambia `bsc-products.css.map` (el mapa registra una regla más).
- `admin/bsc-showroom.css`: mismo contenido y mismo orden de reglas. La única diferencia es que el comentario `/*# sourceMappingURL */` pasa de estar en medio a estar al final, que es donde lo pone Sass (+2 −2 líneas). Cambia también el `.map`.

## 2. CSS sin entrada Sass: decisión

Los cuatro son CSS escritos a mano, propios del proyecto (no de terceros ni generados), así que **creé su `.scss`** en vez de registrar excepciones. Una excepción dejaría la fuente de verdad en el CSS y el problema se repetiría. Cada `.scss` es el CSS original copiado tal cual (CSS válido es SCSS válido), sin refactorizar.

| CSS | SCSS nuevo | Por qué no es excepción |
|---|---|---|
| `plugins/bsc-chat-demo/admin.css` | `sass/plugins/bsc-chat-demo/admin.scss` | Propio, demo local |
| `plugins/bsc-chat/assets/css/customer.css` | `sass/plugins/bsc-chat/assets/css/customer.scss` | Propio; está junto a los otros CSS del plugin que ya tienen `.scss` |
| `plugins/talleres/admin.css` | `sass/plugins/talleres/admin.scss` | Propio |
| `plugins/talleres/talleres.css` | `sass/plugins/talleres/talleres.scss` | Propio |

Estos cuatro **sí cambian de bytes** (formato expandido de Sass, 441/514/946/61 líneas), más un `.css.map` nuevo por archivo. Es equivalente: comparé regla por regla, sin comentarios ni espacios, el original con el compilado. Las únicas diferencias son de escritura:

- `-.025em` → `-0.025em` y `1 / -1` → `1/-1`.
- Comillas de atributo quitadas: `[type="text"]` → `[type=text]`.
- `min(1160px, calc(100% - 64px))` → `min(1160px, 100% - 64px)` (dentro de `min()` el `calc` es opcional).
- `@charset "UTF-8";` al inicio en `talleres/admin.css` y `customer.css` (tienen caracteres no ASCII en comentarios).

Estos plugins no se cargan en las pantallas que capturé; no hice captura de su vista. Riesgo bajo, pero conviene un vistazo a la página de talleres y a `/bsc-compra/` (revisión de enlace de compra).

## 3. `npm run check`

- `package.json`: scripts `check` (`node tools/run-check.js`) y `build:chat-copy` (`node tools/build-bsc-chat-copy.cjs`, el generador sin `--check`).
- `tools/run-check.js`: ejecuta en orden `compile:css`, `build:app`, `build:chat-copy` y `lint`; imprime `[check n/4]` antes de cada paso y, si uno falla, `npm run check FALLÓ en el paso n/4: npm run <script>` y se detiene. `lint` ya encadena todos los `lint:*` de npm. Quedan fuera `lint:wpcs`, `lint:phpstan` y `lint:quality`, que son de Composer.
- Documentado en `docs/chat-bsc/PROBAR-LOCAL.md`, sección «Para desarrolladores: `npm run check`».

### Un cuarto fallo que no estaba en el diagnóstico

Al ejecutar `check` apareció un fallo de `lint:local-urls` (15 hallazgos de `bsc.local`) en `docs/chat-bsc/evidencia/*.log.txt`, `tools/bsc-chat-local-demo.php` y `.Codex/tmp/`. Ese lint solo debe proteger lo que viaja a producción, y `tools/bundle-theme.js` ya excluye esas carpetas del zip. Arreglo: `tools/check-local-urls.js` ignora `docs`, `tools`, `.Codex` y `.claude` **solo en la raíz del tema** (`plugins/**` se sigue escaneando).

## 4. Velocidad y advertencias de Sass

- `compile:css`: 1,7 s para 40 entradas. Sin advertencias de deprecación (ni `@import` ni funciones globales): no hay nada que corregir.
- `npm run check` completo: 77 s, casi todo `lint:php` (`php -l` archivo por archivo). No lo toqué.
- Ruido propio del `check`: Node avisaba `DEP0190` por pasar argumentos con `shell: true`; lo corregí pasando el comando como cadena.

## 5. Capturas antes y después (bsc.local, administradora)

Carpeta `docs/chat-bsc/evidencia/BLD01-capturas/`: `before-*` y `after-*` de `bsc-products` y `bsc-showroom` a 1440 y 390 px, página completa. Comparación píxel a píxel con `sharp`:

| Captura | Tamaño | Bytes distintos |
|---|---|---|
| bsc-products-1440 | 1440×2991 | 0 |
| bsc-products-390 | 390×14793 | 0 |
| bsc-showroom-1440 | 1440×1460 | 0 |
| bsc-showroom-390 | 390×1811 | 0 |

Sin cambio visual. Límite: la línea `.bsc-showroom__deposit-line` y la columna `col-offer` solo se ven con datos que lo activen; las capturas prueban que las reglas siguen cargadas y que nada se desplazó, pero la regla de depósito no estaba visible en esa pantalla.

## Comandos

```
npm run lint:css-build                      # antes: 6 errores
npx sass sass/admin/bsc-products.scss <tmp>.css --no-source-map --style=expanded   # diff contra el CSS versionado
npx sass sass/<ruta>.scss <ruta>.css --source-map --style=expanded                # las 6 entradas tocadas
npm run check                               # verde, 4/4
NODE_PATH=<tema>/node_modules node shots.cjs cookie.txt <carpeta>                  # capturas (scripts en el scratchpad)
```

## Lo que no se resolvió

- `app.css` queda pendiente del otro ejecutor (ver arriba).
- `plugins/bsc-chat/assets/css/tokens.css.map` aparece modificado tras `compile:css`: solo pierde el salto de línea final. Es deriva anterior a esta ficha; la dejé tal cual.
- `docs/chat-bsc/plan/ROADMAP-PRODUCCION.md` aparece modificado: no es mío.
- Las vistas de talleres, demo del chat y revisión de enlace no se capturaron (ver sección 2).
