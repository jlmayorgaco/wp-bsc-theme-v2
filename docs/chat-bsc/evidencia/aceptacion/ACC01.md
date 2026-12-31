# ACC01 · Evidencia de accesibilidad

## Ronda 2 · auditoría de tienda y panel (rama `ticket/ACC01-accesibilidad`)

Base `origin/MVP2` en `f289cc1`. PHP 8.2.27, Playwright 1.59.1, Chromium. No hay axe-core en el repositorio y no se instaló: se escribió una auditoría propia en `tests/e2e/helpers/a11y-audit.cjs` (nombres accesibles, etiquetas, contraste de texto sobre fondo liso, ids repetidos, zonas táctiles, reflujo y foco visible u oculto al recorrer con Tab).

Páginas de la tienda: inicio, categoría (piel grasa), búsqueda, checkout con un producto en la bolsa, acceso, registro, contacto y guía de piel. La bolsa redirige al checkout y la cuenta sin sesión redirige al acceso, así que esas dos rutas quedan cubiertas por checkout y acceso. Las páginas se renderizaron con `tests/storefront-a11y-snapshot.php` desde el worktree como invitada, sin consentimiento de medición y con correo, HTTP y cron bloqueados. El carrito vivió solo en memoria y no se guardó sesión. Las capturas se auditaron sin red: CSS, JS e imágenes salieron del disco y cualquier otro origen quedó bloqueado. Panel: conversaciones, inicio, campañas, seguimiento, conocimiento, privacidad e informes con el servidor sintético de SIM04.

Tamaños: 1366 × 768, 390 × 844 y 320 × 640 (reflujo); en Playwright, además, los proyectos mobile, tablet y desktop.

### Hallazgos

| Página | Problema | Severidad | Estado |
|---|---|---|---|
| Todas (escritorio) | Los paneles cerrados del menú de categorías solo eran transparentes: Tab recorría unos 60 enlaces invisibles. Además se abrían al recibir foco y quedaban abiertos tapando la página (2.4.3, 2.4.11) | Alta | Corregido: `visibility: hidden` al cerrar; se abre con Enter o Espacio, lleva el foco al primer enlace, Escape vuelve al botón y se cierra al salir |
| Todas | `id="BSC_Header_Nav"` repetido y tres `<nav>` sin nombre (1.3.1, 4.1.2) | Media | Corregido: `BSC_Header_Nav_Content` y etiquetas «Categorías», «Subcategorías» y «Secciones de la tienda» |
| Inicio | Cinco SVG con `id="Capa_1"` sin `aria-hidden` | Baja | Corregido |
| Inicio | Los botones de las diapositivas del hero que estaban fuera de pantalla recibían foco (2.4.11) | Media | Corregido: diapositivas no activas con `inert` |
| Inicio (móvil) | La franja informativa rotaba cada 3,8 s sin pausa y sin respetar el movimiento reducido (2.2.2) | Media | Parcial: no rota con movimiento reducido y se pausa con foco o puntero. Falta un botón visible de pausa (decisión de diseño) |
| Búsqueda y textos secundarios | `--color--muted` #888 sobre blanco daba 3,54:1 (1.4.3) | Media | Corregido: #6f6f6f, 5,0:1 |
| Inicio | Subtítulos #777, 4,48:1 | Baja | Corregido: #6f6f6f |
| Todas (móvil) | Iconos de cabecera de 42 px de ancho | Baja | Corregido: 44 px |
| Todas | Cerrar el aviso de cookies: 32 px | Baja | Corregido: 44 px |
| Acceso y registro | Enlace «¿Olvidaste…?» de 16 px de alto (<24, 2.5.8), mostrar contraseña de 24 px y campos de 32 px | Media | Corregido: 24 px, 44 px y 44 px en táctil |
| Contacto | Resumen «Consultar el estado» de 18 px de alto (<24) y botones de 38-42 px | Media | Corregido: 44 px |
| Checkout (escritorio) | Botones de cantidad y quitar de 18 px de alto (<24) | Media | Corregido: 24 px con ratón y 44 px en táctil, como antes |
| Checkout e inicio | Cupón y boletín de 42 px | Baja | Corregido: 44 px en táctil |
| Panel · Inicio | Resúmenes «Salud de …» de 22 px de alto (<24) | Media | Corregido: 44 px |
| Panel · banda demo | «Salir de la demostración» de 32 px | Baja | Corregido: 44 px |
| Panel · Campañas | Acciones de solo icono de 40 px | Baja | Corregido: 44 px |
| Todas | El aviso de cookies queda a media pantalla y tapa controles enfocados hasta que se responde. Escape solo funciona con el foco dentro (2.4.11) | Media | Pendiente: requiere decisión de diseño (moverlo al pie, enfocarlo al abrir o cerrar con Escape desde la página) y toca `js/analytics.js`, compartido con la medición |
| Móvil | Enlaces del pie (28 px), paginación (34 px), botón del hero (33 px), logo (37 px), «Atajos de teclado» (28 px) y marca del panel (41 px) | Baja | Pendiente: cumplen 24 px (AA) y no 44 px (AAA). Agrandarlos cambia el diseño |
| Checkout | El botón Pagar y los errores del servidor llegan por AJAX y no aparecen en la captura | — | Sin verificación nueva. La validación del cliente ya asocia cada error a su campo (`aria-invalid`, `aria-describedby` y `role="alert"`) y la cubren las pruebas de checkout |
| Pruebas | `reducedMotion` de `playwright.config.js` no llega a la página (`matchMedia` da false) | Baja (infraestructura) | Documentado: la prueba nueva lo emula con `page.emulateMedia` |

### Verificación

```bash
# Una captura por página con el tema activo (para un worktree, cargarlo como tema solo en ese proceso)
BSC_LOCAL_INTEGRATION=1 php tests/storefront-a11y-snapshot.php checkout /checkout/ <carpeta> cart
# Auditoría sin red de las capturas (sin BSC_A11Y_SNAPSHOTS recorre bsc.local)
BSC_A11Y_SNAPSHOTS=<carpeta> npx --no-install playwright test tests/e2e/regression/storefront-a11y-audit.spec.js --workers=3 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-acc01.spec.js --workers=1 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0
php tests/storefront-touch-targets.php
BSC_LOCAL_INTEGRATION=1 php tests/storefront-accessibility-integration.php   # con el worktree como tema
node docs/chat-bsc/plan/tablero.cjs check && git diff --check
```

Resultados observados:

- `storefront-a11y-audit.spec.js` sobre capturas de esta rama: 51 aprobadas y 3 omitidas (las pruebas solo de teléfono o solo de escritorio en el otro proyecto). Sobre capturas de la base `f289cc1`: 51 fallan y 3 se omiten. La prueba detecta los defectos corregidos.
- `bsc-chat-acc01.spec.js`: 30/30 (24 anteriores y 6 nuevas de auditoría del panel). Las de tienda se ejecutan sin `PHPRC`: con el php.ini de Local, PHP escribe un aviso de imagick en la página y el ancho de 320 px desborda por ese texto.
- `bsc-chat-web02.spec.js` (desktop): 47/47.
- `storefront-touch-targets.php`: 44 PASS. `storefront-accessibility-integration.php`: 13 PASS (ids únicos y `nav` con nombre distinto).
- Tablero válido y `git diff --check` limpio. Cero solicitudes a orígenes externos en todas las ejecuciones.

### Límites y reversión

No se usó lector de pantalla real (NVDA o VoiceOver), zoom real del navegador al 200 % ni dispositivos físicos. El reflujo a 320 px sustituye al zoom. No se auditó la cuenta con sesión iniciada porque haría falta una usuaria de prueba. El contraste solo se mide sobre fondos lisos (sin imágenes ni degradados). Las referencias visuales aprobadas (`tests/e2e/visual`) cambiarán en la cabecera móvil (+2 px por icono), los campos de acceso y los textos grises: hay que regenerarlas con aprobación tras integrar.

Reversión: cada corrección es independiente. Se puede revertir el commit completo o solo el archivo Sass o JS afectado y regenerar el CSS con `sass sass:./ --source-map --style=expanded`. No toca datos, permisos ni ajustes.

## Ronda 1

Base Git `2e98cb7` con cambios locales compartidos en MVP2. PHP 8.2.29, Playwright 1.59.1, Chromium.

WEB02 pasó 47/47 antes y después de la corrección. El campo del chat no exponía `aria-invalid` ni una descripción asociada cuando se rechazaba marcado. Se corrigió el JS servido directamente por Widget.php para asociar el aviso y retirar la asociación al editar. La prueba de regresión verifica el aviso, foco, descripción y limpieza.

ACC01 pasó 24/24 en los proyectos mobile, tablet y desktop. Los tamaños explícitos fueron 1366 × 768, 390 × 844 y 320 × 640. La tienda se montó con PHP y funciones WordPress/WooCommerce simuladas. El panel utilizó la carcasa de WordPress local y el proceso PHP sintético de SIM04. La práctica web aceptó preguntas, compra como invitada, cotización, confirmación, dirección ficticia y pago aprobado por Supervisión. Después se solicitó atención humana y la asesora tomó el hilo. El ensayo verificó que no hubo solicitudes externas ni escrituras en la tienda.

No se comprobó un lector de pantalla real, zoom de navegador al 200 %, orientación física ni una instalación WordPress en ejecución. Los anuncios únicos requieren validación con lector real. Requiere revisión independiente antes del cierre.
