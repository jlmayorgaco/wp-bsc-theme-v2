# Accesibilidad de tienda y panel

## Auditoría local sin axe-core

El repositorio no incluye axe-core. `tests/e2e/helpers/a11y-audit.cjs` revisa en el navegador lo que se puede medir sin red: nombres accesibles de enlaces y botones, etiquetas de campos, contraste de texto sobre fondo liso (4,5:1, o 3:1 en texto grande), ids repetidos, controles por debajo de 24 px (WCAG 2.5.8), desplazamiento horizontal y, al recorrer con Tab, foco sin indicador visible o caído en contenido oculto, transparente, inerte o fuera de pantalla.

### Tienda

`tests/e2e/regression/storefront-a11y-audit.spec.js` audita inicio, categoría, búsqueda, checkout, acceso, registro, contacto y guía de piel. También comprueba 44 px en los controles táctiles corregidos y que el menú de categorías de escritorio se abra con Enter, lleve el foco dentro, se cierre con Escape y no quede abierto al recorrer la cabecera.

- Sin variables recorre `bsc.local`, que sirve el árbol principal.
- Para auditar otro árbol (un worktree), primero se renderiza cada página con `tests/storefront-a11y-snapshot.php` cargando ese árbol como tema en el proceso y después se ejecuta con `BSC_A11Y_SNAPSHOTS=<carpeta>`. Las capturas se sirven sin red: CSS, JS e imágenes salen del disco y cualquier otro origen se bloquea.

```bash
BSC_LOCAL_INTEGRATION=1 php tests/storefront-a11y-snapshot.php inicio / <carpeta>
BSC_LOCAL_INTEGRATION=1 php tests/storefront-a11y-snapshot.php checkout /checkout/ <carpeta> cart
BSC_LOCAL_INTEGRATION=1 php tests/storefront-a11y-snapshot.php guia "/faq/?bsc_piel=grasa" <carpeta> guide
BSC_A11Y_SNAPSHOTS=<carpeta> npx --no-install playwright test tests/e2e/regression/storefront-a11y-audit.spec.js --workers=3 --retries=0
```

El render usa una visitante sin sesión ni consentimiento de medición. Correo, HTTP y cron quedan bloqueados, el carrito vive solo en memoria y las redirecciones se informan sin seguirse. La bolsa redirige al checkout y la cuenta sin sesión al acceso.

`reducedMotion` de `playwright.config.js` no llega a la página. La prueba emula el movimiento reducido con `page.emulateMedia`: sin esa emulación, el desplazamiento suave de los carruseles deja el foco fuera de pantalla durante unos 300 ms.

### Panel y widget

Ejecutar `tests/e2e/smoke/bsc-chat-acc01.spec.js` con Playwright, PHP 8.2 en `BSC_PHP` y el directorio de configuración PHP local en `PHPRC`. El ensayo usa el widget renderizado por PHP y el panel con el servidor sintético de SIM04. La fecha de la tienda queda fijada al 15 de enero de 2026 a las 15:00 UTC. Los datos y la ejecución de práctica son ficticios. Las pruebas de tienda de este archivo deben ejecutarse sin `PHPRC` si ese php.ini carga extensiones que fallan: PHP imprime el aviso en la página y el ancho de 320 px desborda por ese texto.

```powershell
npx --no-install playwright test tests/e2e/smoke/bsc-chat-acc01.spec.js --workers=1 --retries=0 --output=.git/bsc-chat-local/play-acc01 --reporter=list
```

Se recorren 1366 × 768, 390 × 844 y 320 × 640. En la tienda se abre el chat con Tab y Enter, se envía texto y se cierra con Escape. Se verifica el retorno al botón de apertura, el registro de mensajes y la ausencia de solicitudes externas. El error de marcado mantiene el foco en el mensaje y asocia su explicación al campo.

En el panel se recorren los pasos guiados de compra mediante Tab y Enter. El recorrido conversacional de Chat web consulta productos, compra como invitada, cotiza, confirma, aporta dirección ficticia, solicita pago y recibe aprobación sintética desde Supervisión. Después solicita una asesora y esta toma la conversación. La auditoría del panel pasa por conversaciones, inicio, campañas, seguimiento, conocimiento, privacidad e informes a 1366 y 390 px. Se comprueba que no haya escrituras en la tienda ni solicitudes externas.

## Límites

La auditoría no sustituye a axe-core ni a una revisión manual. El contraste solo se mide sobre fondos lisos. El tamaño de 44 px solo se exige en los controles corregidos, porque el resto cumple 24 px (AA). Las regiones vivas se pueden inspeccionar con automatización, pero la cantidad y el momento de los anuncios requieren un lector de pantalla real. Quedan pendientes NVDA o VoiceOver, zoom real al 200 %, orientación física, la cuenta con sesión y el botón Pagar del checkout, que llega por AJAX. El ancho de 320 px aporta una comprobación parcial de reflujo. La carcasa de WordPress del panel es una fixture local.

Consultar [evidencia ACC01](../evidencia/aceptacion/ACC01.md) antes de aceptar la ficha.
