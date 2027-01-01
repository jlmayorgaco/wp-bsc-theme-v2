# BSC · Roadmap y manual de operación

El [roadmap general de GitHub #219](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/219) reúne las entregas y el trabajo pendiente. **GitHub Issues es la referencia para decidir qué está abierto, qué lo bloquea y qué se aceptó.** Este manual conserva especificaciones, pruebas y antecedentes de cada versión.

| Frente | Seguimiento |
| --- | --- |
| Comercio y operaciones | [#78 · 84 fichas y 16 épicas](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/78) |
| Chat BSC | [#220 · Ejecución por hito](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/220) · [#286 · Aceptaciones anteriores](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/286) |
| Tienda, QA y producción | [#301 · BSC-RM y controles de producción](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/301) |
| Propuestas | [#318 · Decisiones de producto y arquitectura](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/318) |
| Histórico | [#302 · Fichas originales, solicitudes y entregas](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/302) |

## Cómo registrar y cerrar trabajo

1. Buscar por código y alcance en [Issues](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues?q=is%3Aissue), incluidos los cerrados. Conservar los identificadores originales. Por ejemplo, `BI05` de Chat y `BI-05` del plan comercial son distintos.
2. Crear cada requisito nuevo en GitHub, enlazar su issue padre y registrar hito, criterios de aceptación y bloqueos. Para Chat, conservar el código en el título con el formato `[Chat BSC · ID] Título` y seguir el [registro de revisión](docs/chat-bsc/plan/AGENTES.md). Para comercio, mantener [el mapa de fichas](tools/bsc-plan-issues.json).
3. Adjuntar evidencia saneada con el entorno, la revisión y el resultado. Diferenciar implementación, ensayo y publicación. Cerrar solo el alcance aceptado. Si queda trabajo distinto, enlazar su issue.
4. Ejecutar `node tools/bsc-roadmap.cjs` con GitHub CLI autenticada para comparar la copia actual con GitHub. El comando es de solo lectura. Verifica la jerarquía, fichas, dependencias y cierres. La barra de #78 conserva su denominador comercial.

- No crear nuevos `.md` sueltos para tickets, changelog, release notes, checklists o runbooks.
- La antigua cola `.Codex/tickets/` está [archivada en #304](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/304). Conservar los contratos y la evidencia técnica en sus rutas versionadas.
- Los artefactos generados, videos, reportes, `node_modules`, capturas y resultados de Playwright no deben subirse salvo instruccion explicita.

## Identidad del proyecto

Bubble Skin Care es una tienda ecommerce WordPress + WooCommerce implementada principalmente en este custom theme.

Prioridades de negocio:

1. Lanzar sin regresiones.
2. Preservar checkout, carrito, cuenta, admin, navegacion y SEO.
3. Resolver primero issues visibles reportados por cliente.
4. Mantener cambios pequenos, trazables y reversibles.
5. Mejorar mobile UX, performance y flujos operativos admin.

Stack:

- WordPress 6+
- WooCommerce 7+
- PHP 8+
- Sass
- Playwright
- Swiper 11 local
- Font Awesome local
- Modulos internos bajo `plugins/`

Comandos principales:

```bash
npm run lint
npm run lint:local-urls
npm run lint:inline-styles
npm run lint:php
npm run lint:js
npm run lint:scss
npm run lint:stylelint
npm run optimize:images
npm run audit:deps
npm run audit:php-requests
npm run audit:php-output
npm run audit:woocommerce-templates -- --strict
npm run test:domain
npm run test:e2e:smoke
npm run test:e2e:webkit
npm run test:e2e:visual
npm run compile:css
composer run lint:phpstan
composer run lint:wpcs
```

Regla CSS/Sass:

- La fuente editable de estilos vive en `sass/`.
- Los archivos `.css` versionados son salida compilada para WordPress/WooCommerce.
- No editar `admin/*.css`, `woocommerce-coming-soon.css`, `plugins/bubble-points/admin/*.css`, `style.css`, `woocommerce.css` o `admin-order-label-print.css` manualmente; editar su entrypoint SCSS y correr `npm run compile:css`.
- Los tokens base deben ser puros y no emitir CSS por accidente. Las variables/clases globales del tema salen desde `sass/tokens/_css-vars.scss`; los tokens semanticos reutilizables viven en `sass/tokens/_public.scss`.
- Los estilos inline estaticos no-email estan bloqueados por `npm run lint:inline-styles`; emails y estilos realmente dinamicos quedan permitidos.
- URLs locales (`bsc.local`, `localhost`, `127.0.0.1`) estan bloqueadas en codigo productivo por `npm run lint:local-urls`; solo se permiten en tests, Playwright y documentacion.

## Estado actual de release

El trabajo habitual se integra en `MVP2`. La publicación en `main` sigue el [flujo de revisión](DEPLOYMENT.md). Los cortes siguientes describen su fecha de ejecución.

Gate prod-readiness cliente documentado el 2026-06-13:

- Admin productos: validado flujo para editar precio regular desde `bsc-products`, guardar stock/precio en linea, activar seleccion por checklist y aplicar descuento porcentual por lote; porcentaje `0` remueve el precio de oferta.
- Admin producto: validado contrato de estados operativo para publicar, dejar en borrador, ocultar, archivar o enviar a papelera desde `bsc-product-edit`.
- Checkout/cart: checkout queda como destino unico; `/cart/` redirige a checkout y remover el ultimo producto desde checkout vuelve al estado vacio de checkout sin enviar al carrito.
- Catalogo/search: las consultas publicas excluyen productos ocultos/archivados, la categoria Skin Care conserva fallback para productos WooCommerce `instock` sin metadatos duales BSC, y la busqueda del header no renderiza sugerencias de marca como `TOCOBO / Marca`.
- QA ejecutado: `php -l` sobre PHP tocados, `node --check` sobre JS tocados, Playwright desktop/mobile para busqueda, checkout edge cases y tarjetas de categoria, mas smoke desktop de admin productos.
- Pendiente productivo fuera del tema: SMTP/Zoho requiere revisar credenciales o password de app en WordPress/Zoho; backups 2 veces al dia a Drive/Upload requieren configurar plugin/hosting y permisos de Drive; Wompi requiere activar plugin/keys test y reales y ejecutar pruebas con tarjeta/PSE desde WordPress y dashboard Wompi.

Gate de cierre P1 documentado el 2026-05-22:

- `npm run lint`: verde.
- `npm run test:e2e:smoke`: verde, 93 passed / 27 skipped.
- `npx playwright test tests/e2e/visual/email-previews.spec.js --workers=1 --reporter=list`: verde, 30 passed.
- Header/mobile nav visual subset: verde en los viewports aplicables.
- `npm run test:e2e:visual`: no verde por snapshots publicos ya desactualizados en home, categoria, producto, checkout, contacto y Bubble Creators. Este refresh de baselines queda fuera del cierre P1 porque requiere revision visual aprobada.
- Account visual page conserva diffs minimos de baseline en pagina de pedidos de cuenta; smoke de `edit-account` si pasa y el ajuste Safari/iPhone de selects esta cubierto por CSS.

Gate de cierre P3 documentado el 2026-05-23:

- `npm run lint`: verde.
- `npx playwright test tests/e2e/smoke/admin-creators.spec.js tests/e2e/smoke/admin-newsletter.spec.js tests/e2e/smoke/public-forms.spec.js --workers=1 --reporter=list`: verde, 11 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-dashboard.spec.js --workers=1 --reporter=list`: verde, 1 passed / 2 skipped.
- `npx playwright test tests/e2e/smoke/console-errors.spec.js tests/e2e/smoke/site-smoke.spec.js --workers=1 --reporter=list`: verde, 62 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-emails.spec.js tests/e2e/smoke/admin-orders.spec.js --workers=1 --reporter=list`: verde, 8 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-monitoring.spec.js tests/e2e/smoke/admin-dashboard.spec.js --workers=1 --reporter=list`: verde, 2 passed / 4 skipped.
- Commits de cierre P3 en `MVP2`: `8d6975f`, `f5b3bbf`, `8bea7b8`, `e3cc450`, `7c91c6e`.
- Alcance cerrado: CRM admin para Creators/Newsletter, Dashboard operativo, recomendaciones, emails de pedido/followup y monitoreo post-launch.

Gate release candidate documentado el 2026-05-23:

- `npm run lint`: verde.
- `npm run test:e2e:smoke -- --reporter=list`: verde, 124 passed / 35 skipped.
- `npm run test:e2e:visual`: verde despues de refrescar baselines revisados.
- Resultado visual por suite: public pages 24 passed, header/mobile nav 5 passed / 4 skipped, account/post-purchase 15 passed, email previews 30 passed.

Gate conversion, SEO y medicion ecommerce documentado el 2026-05-23:

- `npm run lint`: verde.
- `npm run audit:woocommerce-templates -- --strict`: verde, 44 override(s), ok=42, outdated=0, missing=0, reviewed=2.
- `npm run test:domain`: verde.
- `npm run test:e2e:smoke:checkout -- --reporter=list`: verde, 53 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-dashboard.spec.js tests/e2e/smoke/admin-emails.spec.js tests/e2e/smoke/console-errors.spec.js --workers=1 --reporter=list`: verde, 20 passed / 4 skipped.
- `npx playwright test tests/e2e/visual/email-previews.spec.js --workers=1 --reporter=list`: verde, 30 passed despues de actualizar baselines de email.
- `npm run test:e2e:webkit`: verde, 4 passed.
- Smoke manual automatizado de busqueda `/?s=qa`: verde, renderiza `.bsc__search-page` sin errores de consola.
- Feed Merchant Center `?feed=bsc-google-merchant`: verde, status 200, 312 items.
- Baselines visuales refrescados para paginas publicas y cuenta; los cambios corresponden al estado actual de UI despues de P0-P3.
- Home visual estabilizado antes de screenshot: el test detiene Swiper y fuerza el slide esperado por viewport para evitar diffs por autoplay.
- Sin blocker tecnico detectado en lint, smoke o visual. Pendiente de GO: revision manual Safari/iPhone y validacion de configuracion productiva.

Gate post-MVP2 tickets 4-10 documentado el 2026-05-23:

- `npm run lint`: verde.
- `npm run test:domain`: verde para contratos de `BSC_Stock` y Bubble Points.
- `npm run audit:deps`: verde, `npm audit --omit=dev` sin vulnerabilidades y 6/6 assets vendor requeridos presentes.
- `npm run audit:woocommerce-templates`: baseline generado, 44 overrides, 32 ok, 5 outdated y 7 missing/version review.
- `npm run audit:php-output`: baseline generado, 35 lineas para revision manual futura.
- `npm run audit:php-requests`: baseline generado, 382 referencias y 22 para revision manual futura.
- `npm run test:e2e:seed`: verde, fixture estable con producto/categoria/cupones QA.
- `npm run test:e2e:smoke:checkout -- --reporter=list`: verde, 53 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-reports.spec.js --workers=1 --reporter=list`: verde, 6 passed.
- Alcance cerrado: BSC-RM-041, BSC-RM-043, BSC-RM-025 auditoria baseline, BSC-RM-048, BSC-RM-049, BSC-RM-045 guard tests, BSC-RM-050 y BSC-RM-051 baseline + fixes de alto riesgo.

Gate post-MVP2 cross-browser/admin/privacy documentado el 2026-05-23:

- `npm run test:e2e:webkit`: verde, 4 passed en `webkit-iphone` y `webkit-desktop`.
- `npx playwright test tests/e2e/smoke/admin-roles.spec.js --workers=1 --reporter=list`: verde, 3 passed / 6 skipped.
- `npm run audit:woocommerce-templates -- --strict`: verde, 44 overrides, 42 ok, 0 outdated, 0 missing y 2 custom-reviewed.
- Alcance cerrado: BSC-RM-003, BSC-RM-023, BSC-RM-025 cierre strict y BSC-RM-047.

Gate pre-GO deploy/url documentado el 2026-05-23:

- `npm run lint:local-urls`: verde; no hay `bsc.local`, `localhost` ni `127.0.0.1` en archivos productivos.
- Se cambio el fixture de preview email a `preview.customer@example.invalid`.
- Se agrego `lint:local-urls` dentro de `npm run lint`.
- Se documento checklist productivo de URLs, correos, cache, rollback y search-replace dry-run.
- Alcance cerrado: BSC-RM-024 y BSC-RM-054.

Gate performance/quality hardening documentado el 2026-05-24:

- `npm run optimize:images`: verde; genera variantes AVIF/WebP responsive para imagenes visibles de home, shop/categorias, login y registro.
- `npm run lint`: verde; incluye encoding, URLs locales, inline styles no-email, JS, SCSS, Stylelint, CSS build sync y PHP syntax.
- `composer validate --strict`: verde. Nota local: el `php.ini` de Local emite warning por `php_imagick.dll` apuntando a una build anterior, pero el comando sale OK.
- `composer run lint:phpstan` / `phpstan analyse --configuration=phpstan.neon`: verde con baseline inicial de 472 errores historicos.
- `composer run lint:wpcs`: ejecutable, pero no verde todavia; tras el pase PHPCBF amplio reporta 2.340 errores y 153 warnings en 208 archivos. El subset de riesgo seguridad/DB (`ValidatedSanitizedInput`, `NonceVerification`, `EscapeOutput`, `DirectDatabaseQuery`, `PreparedSQL`) queda verde en 238 archivos.
- `npm run audit:woocommerce-templates -- --strict`: verde, 44 overrides, 42 ok, 0 outdated, 0 missing y 2 custom-reviewed.
- `npm run audit:deps`: verde; `npm audit --omit=dev` sin vulnerabilidades, assets vendor 6/6, referencias externas inventariadas: 41.
- `npm run audit:php-requests -- --strict`: verde; 425 referencias a superglobals, 4 casos revisados y 0 no revisados.
- `npm run audit:php-output -- --strict`: verde; 32 lineas revisadas y 0 no revisadas.
- `npm run test:domain`: verde.
- `npm run test:e2e:visual`: verde completo; public pages 24 passed, header/mobile nav 5 passed / 4 skipped, account/post-purchase 15 passed, email previews 30 passed.
- `npx playwright test tests/e2e/smoke/site-smoke.spec.js --workers=1 --reporter=list`: verde, 44 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-importer.spec.js --workers=1 --reporter=list`: verde, 1 passed / 2 skipped.
- Se removieron `admin.zip` y `admin2.zip` del repo y se excluyeron del bundle/git ignore.
- Se agrego helper responsive de imagenes del theme, uso de `picture` con AVIF/WebP y fallback, y `wp_get_attachment_image` para slides de WP Media.
- Se corrigio el fallback de sliders de home para que pestanas como `piel_seca` no queden vacias si no hay productos configurados/categorizados.
- Se actualizo la compatibilidad de `myaccount/form-edit-account.php` y `myaccount/view-order.php` contra WooCommerce actual, preservando hooks sin duplicar la tabla default de order details.
- Se agrego el importador BSC embebido en el theme para reemplazar la URL legacy `admin.php?page=bsc-plugin` sin depender del plugin anterior.
- SEO tecnico ampliado: meta title/description/canonical/OG/Twitter centralizados, reglas noindex para cuenta/carrito/checkout/busqueda/filtros, campos SEO en productos/paginas/categorias, copy inferior y FAQs de categorias, Organization/WebSite/SearchAction/FAQ schema, robots.txt/sitemap hardening y feed Merchant Center leyendo GTIN/MPN/meta SEO.
- Pendiente fuera de este gate: Lighthouse/WebPageTest contra storefront productivo real, CDN/cache/object cache, limpieza WPCS completa y migrar metricas/carritos de options a tablas si el trafico crece.

Gate growth MVP documentado el 2026-05-25:

- `npm run lint`: verde; incluye encoding, URLs locales, inline styles no-email, JS, SCSS, Stylelint, CSS build sync y PHP syntax.
- `phpstan analyse --configuration=phpstan.neon --memory-limit=1536M`: verde usando el runtime PHP local.
- WPCS subset de riesgo seguridad/DB (`ValidatedSanitizedInput`, `NonceVerification`, `EscapeOutput`, `DirectDatabaseQuery`, `PreparedSQL`): verde en 249 archivos.
- Playwright local `http://bsc.local/skin-quiz/`: status 200, formulario visible, 3 rutinas renderizadas, AJAX de recomendacion devuelve `Rutina lista.` sin errores de consola propios.
- Playwright local de busqueda: `bsc_search_products` para `manchas` devuelve 8 productos y 4 sugerencias enriquecidas, incluyendo necesidad, rutinas/categorias/marcas cuando aplican.
- Se agrego modulo interno `plugins/bsc-growth` con clases OOP para bundles/rutinas, Skin Quiz, CRM, conversion, search enrichment y recompra en cuenta.
- Se agrego CPT `bsc_routine_bundle` administrable desde BSC para rutinas/carritos prearmados con productos por IDs, necesidades, tipo de piel, etiqueta y texto de beneficio.
- Se agrego ruta discreta `/skin-quiz/` enlazada desde footer bajo Programas, con Sass basado en tokens/mixins y JS progresivo para recomendar/agregar rutinas.
- Se agregaron paginas admin BSC `Clientes CRM` y `Conversion` para ver perfil de cliente, pedidos, puntos, carritos abandonados, notas internas, recompra y embudo producto -> carrito -> checkout -> compra.
- Se conecto la busqueda existente con sugerencias de necesidades, rutinas, categorias y marcas, preservando cache/transients y registro de busquedas sin resultados.
- Se agrego bloque de recompra en cuenta usando compras previas y `_bsc_repurchase_days`, sin duplicar el motor de emails de follow-up existente.

Gate Skin Quiz AI documentado el 2026-05-25:

- `npm run compile:css`: verde.
- `npm run lint`: verde.
- `phpstan analyse --configuration=phpstan.neon --memory-limit=1536M`: verde.
- WPCS subset de riesgo seguridad/DB (`ValidatedSanitizedInput`, `NonceVerification`, `EscapeOutput`, `DirectDatabaseQuery`, `PreparedSQL`): verde en 250 archivos.
- Playwright local `https://bsc.local/skin-quiz/`: Skin Quiz 1 devuelve `Rutina lista.`, renderiza 3 rutinas y conserva tabs `Skin Quiz 1` / `Skin Quiz 2 AI` sin errores de consola propios.
- Playwright local `https://bsc.local/skin-quiz/?mode=ai`: Skin Quiz 2 AI acepta foto, consentimiento, 3 preguntas, fallback sin API key, slider antes/despues con preview local, 3 rutinas y 3 botones de agregar productos.
- Se separo `/skin-quiz/` en dos modos: quiz normal guiado y quiz AI Enhanced.
- El modo AI valida JPG/PNG/WebP hasta 4MB, requiere consentimiento explícito y conserva la selfie como dato sensible por un máximo configurable de 90 días fuera del document root; solo se sirve mediante endpoint autorizado y se elimina por cleanup.
- Se agrego servicio OOP `BSC_Growth_AI_Service` con prompts acotados a skincare cosmetico, sin diagnostico medico, sin identidad facial, sin promesas de cura y con fallback seguro al motor normal.
- Se agrego configuracion en BSC Config para `BSC_GEMINI_API_KEY`/`GEMINI_API_KEY`/option admin, modelo de analisis, modelo de imagen y toggle de simulacion visual.
- El catalogo enviado a AI queda limitado a productos reales publicados, con IDs, nombre, precio, categorias y tags; la respuesta se normaliza para crear rutinas dinamicas con `product_ids` reales.
- Se agrego endpoint para agregar listas dinamicas de productos al carrito en un click, reutilizando el flujo de carrito de bundles.
- La UI del slider antes/despues vive en Sass bajo `sass/pages/_page-skin-quiz.scss`, usando tokens/mixins y salida compilada en `style.css`.

Scope ya cerrado en MVP2:

- Hardening de ordenes, cuenta y rutas autenticadas.
- Integridad de Bubble Points, limpieza admin y cobertura visual.
- Separacion de vistas checkout, smoke de cart/coupon y thank-you.
- Modularizacion de header, responsive cleanup y normalizacion de rutas.
- Extraccion de assets inline hacia pipeline CSS/JS.
- Cobertura Playwright de storefront, auth, admin, previews de email y smoke de release.
- Reemplazo de links publicos hardcoded con helpers compartidos donde ya fue abordado.
- Cart quantity hardening con `cart_item_key`, bloqueo de clicks duplicados y reconciliacion desde respuestas WooCommerce.
- Packing view con deduccion por linea desde bodega o showroom.
- Limpieza de mojibake en copy admin/operador tocado en el release pass.
- P1 release-slice: rate limit centralizado para AJAX publico critico, acciones admin mutables por POST+nonce, validacion de cupones, workflow admin de Bubble Creators, previews de email admin-only/noindex, invalidacion de cache de busqueda, redencion Bubble Points con guardrails, accesibilidad de mega menu/search, fix de selects en cuenta para Safari/iPhone, imagenes de cards con sizes/decoding y helper Playwright compatible con lazy images.
- Post-MVP2 tickets 4-10: reportes de stock con paginacion/busqueda/sort server-side; CSS source of truth con `lint:css-build`; auditoria Woo templates; tests edge checkout; seed QA estable; guard tests de stock/Bubble Points; auditoria de dependencias/assets; baseline de escaping/requests.
- Post-MVP2 CSS/Sass hardening: tokens publicos separados de CSS emitido, migracion inicial de checkout/header/cuenta/shop/contacto/creators/tabs a tokens semanticos, Stylelint SCSS, guard de inline styles estaticos y `.gitattributes` para finales de linea consistentes.
- Performance/quality hardening del 2026-05-24: imagenes visibles con AVIF/WebP responsive, Composer/WPCS/PHPStan configurados con metadata real BSC, baseline PHPStan inicial, artifacts ZIP de release eliminados/excluidos, Woo overrides estrictos actualizados y suite visual/smoke revalidada.
- Mantenimiento pre-GO del 2026-05-25: se mantiene storefront anonimo en mantenimiento mientras se termina QA; codigo reforzado con headers de seguridad, bloqueo REST users publico, author archives anonimos redirigidos, fallback de imagen social SEO, limpieza de Woo Blocks en paginas no checkout/cart, bundle sin artefactos internos y webhook de deploy que limpia archivos publicos internos y reescribe `robots.txt`.
- Importador BSC embebido: la ruta admin legacy `admin.php?page=bsc-plugin` queda servida por el theme bundle y cubierta por smoke desktop.
- Growth MVP del 2026-05-25: rutinas/bundles internos, Skin Quiz discreto, CRM cliente, dashboard de conversion, busqueda enriquecida y recompra en cuenta quedaron implementados en `plugins/bsc-growth` con Sass/token pipeline y gates verdes.
- Skin Quiz AI del 2026-05-25: dos versiones de quiz, Gemini configurable, almacenamiento privado de foto fuera de webroot, slider antes/después, rutina dinámica y carrito de productos en un click quedaron implementados con fallback sin API key.

Notas residuales:

- WP admin local sigue siendo mas lento y fragil que storefront.
- Safari/iPhone/WebKit ya tiene gate automatizado; antes de GO sigue recomendada una revision manual en iPhone real si la cliente puede validar.
- Visual baselines deben revisarse antes de marcar release verde.
- Performance productiva real sigue bloqueada por mantenimiento anonimo en `https://bubblesskincare.com/`; se requiere mantenerlo asi por decision del cliente hasta terminar QA y luego repetir Lighthouse/WebPageTest con storefront publico o staging autenticable.
- WPCS ya existe como gate ejecutable, pero todavia no es verde por deuda historica; se redujo a 2.340 errores y 153 warnings en 208 archivos. El subset de riesgo seguridad/DB esta verde y lo restante debe cerrarse por docblocks, text domain, naming legacy y convenciones WPCS.
- Los audits de request/output ya estan elevados a `--strict`; cualquier hallazgo nuevo no revisado falla.
- P1 amplio que queda como seguimiento no bloqueante: refresh de snapshots publicos, migraciones de datos no urgentes, paginacion server-side de reportes grandes y rate limiting atomico si se instala object cache/CDN.
- `cicd/deploy.php` queda incluido en mantenimiento pre-GO para limpiar artefactos internos y escribir robots raiz durante deploy.

## Mapa del sistema

Runtime:

```text
WordPress bootstrap
  -> functions.php
    -> inc/setup/*
    -> inc/scripts/enqueue-scripts.php
    -> inc/woocommerce.php
    -> inc/ajax/*.php
    -> includes/class-bsc-roles.php
    -> includes/class-bsc-permissions.php
    -> includes/class-bsc-stock.php
    -> emails/bsc-emails.php
  -> selected template
  -> components/header.php
  -> page/template/component content
  -> components/footer.php
```

AJAX:

```text
admin-ajax.php
  -> check_ajax_referer()
  -> capability check when needed
  -> sanitize input
  -> WooCommerce/theme operation
  -> wp_send_json_success() or wp_send_json_error()
```

Areas principales:

- Storefront: `front-page.php`, `components/header.php`, `components/products/*`, `woocommerce/archive-product.php`, `woocommerce/single-product.php`, `page-cart.php`.
- Checkout: `page-checkout.php`, `components/checkout/*`, `inc/ajax/cart-actions.php`, `inc/ajax/checkout-actions.php`, `js/cart.js`, `js/checkout.js`.
- Admin: `admin/bsc-admin-menu.php`, `admin/bsc-orders-page.php`, `admin/bsc-products-page.php`, `admin/bsc-reports-page.php`, `admin/bsc-showroom-page.php`, `includes/class-bsc-permissions.php`.
- Stock dual: `includes/class-bsc-stock.php`, `_stock_bodega`, `_stock_tienda`, logs de movimiento y deducciones por pedido/showroom.
- Emails: `emails/bsc-emails.php`, `emails/bsc-email-helpers.php`, `emails/bsc-order-*.php`, `emails/bsc-followup-*.php`.
- Catalogo interno: `plugins/bsc-catalog/*` absorbio contratos utiles del plugin legacy; el folder legacy `wp-bsc-plugin-v1` no debe ser runtime activo.
- Bubble Points: `plugins/bubble-points/*`, ledger en `bsc_points_ledger`, meta balance `bsc_bubble_points`.
- Tests: `tests/e2e/smoke`, `tests/e2e/visual`, helpers bajo `tests/e2e/helpers`.

Reglas de alto riesgo:

- Cart quantities deben apuntar a `cart_item_key` cuando exista.
- UI de carrito/checkout debe reconciliar desde servidor, no solo estado optimista.
- Cambios de destino en checkout deben evitar respuestas AJAX stale.
- Ajustes de stock deben pasar por helpers para preservar logs.
- Mutaciones de Bubble Points deben pasar por ledger.

## Go-live checklist

Pre-flight:

- Confirmar worktree limpio excepto archivos locales ignorados.
- Confirmar que el artefacto de deploy corresponde al branch/revision esperado.
- Confirmar backup de DB y theme restorable.
- Confirmar WooCommerce status sin fatales activos.
- Confirmar credenciales de pago y reglas de envio en produccion.
- Confirmar acceso admin a Pedidos, Productos, Informes, Showcase y Bubble Points.
- Confirmar `wp option get home` y `wp option get siteurl` con dominio productivo final.
- Ejecutar search-replace dry-run para detectar URLs locales en DB antes de deploy:

```bash
wp search-replace 'http://bsc.local' 'https://bubblesskincare.com' --all-tables --precise --dry-run --path=/var/www/html
wp search-replace 'https://bsc.local' 'https://bubblesskincare.com' --all-tables --precise --dry-run --path=/var/www/html
```

- Confirmar en `BSC > Configuracion`: email de contacto, email Bubble Creators, nombre/email remitente y retencion de formularios.
- Confirmar en `BSC > Emails`: followups activos/inactivos segun decision de negocio.
- Confirmar en `BSC > Accesos`: `bsc_operator`, `bsc_employee` y `shop_manager` con permisos esperados.
- Confirmar que previews de email no son indexables y solo abren para admin.

Gates requeridos antes de GO:

- `npm run lint`
- `npm run test:e2e:smoke`
- `npm run test:e2e:visual`
- Revision manual home mobile/tablet/desktop.
- Walk-through manual checkout con carrito preparado.
- Cart stress: taps rapidos +/-, decremento a cero, filas duplicadas/variantes y badge.
- Admin order popup: packing, stock source bodega, stock source showroom, labels/PDF.

GO solo si:

- Smoke verde.
- Visual verde y diffs revisados.
- Home, checkout, cuenta, Bubble Points y admin orders spot-checked.
- No hay drift visual no aprobado.
- Backup existe.

NO-GO si:

- Falla checkout smoke.
- Falla cuenta/order detail.
- Visual diff muestra drift no revisado.
- Admin order/product no carga.
- Pago/envio post-deploy roto.

Post-deploy smoke:

- Home carga y header renderiza.
- Categoria carga cards.
- PDP abre desde categoria.
- Add-to-cart actualiza quantity controls.
- Checkout renderiza con carrito preparado.
- Checkout +/- reconcilia cantidad, row total y badge.
- Contacto y Bubble Creators exponen shells AJAX.
- Login/register/account/view-order/thank-you cargan.
- BSC Pedidos, Productos, Informes, Showcase y Bubble Points cargan.
- Email previews cargan para welcome, reset, birthday, order lifecycle y followups.

Rollback:

1. Detener operaciones manuales en admin.
2. Revertir al theme artifact o snapshot previo.
3. Restaurar DB solo si hubo cambios destructivos de datos.
4. Limpiar caches.
5. Repetir smoke storefront y admin.

## Deploy y rollback operativo

Pre-requisitos:

- SSH a produccion.
- WP-CLI instalado.
- Repo git clonado en servidor.
- Backup reciente verificado.
- Revision objetivo anotada: commit hash de `MVP2` que se va a publicar.
- Dominio productivo definido y confirmado en WordPress (`home` y `siteurl`).
- Credenciales SMTP/pago/envio disponibles para validar sin exponerlas en git.

Pre-deploy local obligatorio:

```bash
npm run lint
npm run audit:woocommerce-templates -- --strict
npm run test:e2e:webkit
```

Pre-deploy servidor:

```bash
wp option get home --path=/var/www/html
wp option get siteurl --path=/var/www/html
wp search-replace 'http://bsc.local' 'https://bubblesskincare.com' --all-tables --precise --dry-run --path=/var/www/html
wp search-replace 'https://bsc.local' 'https://bubblesskincare.com' --all-tables --precise --dry-run --path=/var/www/html
```

Si el dry-run reporta cambios en tablas de contenido, coordinar ventana de mantenimiento y ejecutar search-replace real despues del backup.

Deploy:

```bash
wp maintenance-mode activate --path=/var/www/html
cd /var/www/html/wp-content/themes/wp-bsc-theme-v2
git fetch origin
git pull origin main
wp eval "if ( false === get_option( 'bsc_form_data_retention_days', false ) ) { update_option( 'bsc_form_data_retention_days', 730, false ); }" --path=/var/www/html
wp rewrite flush --path=/var/www/html
wp cache flush --path=/var/www/html
wp transient delete --all --path=/var/www/html
tail -20 /var/log/php_errors.log
wp maintenance-mode deactivate --path=/var/www/html
```

Post-deploy config:

- Revisar `BSC > Configuracion`: `bsc_contact_email`, `bsc_creator_email`, `bsc_email_from_name`, `bsc_email_from_address`.
- Revisar `BSC > Emails`: estado de welcome/reset/birthday/inactive/repurchase.
- Revisar `BSC > Accesos`: roles operativos y paginas permitidas.
- Revisar `BSC > Monitoreo`: owner, canal de escalacion y senales recientes.
- Guardar permalink settings o ejecutar `wp rewrite flush` si aparecen 404.

Smoke manual post-deploy:

- Home sin errores de consola.
- Agregar producto al carrito actualiza badge.
- Checkout visible y funcional.
- Admin BSC carga.
- Sin PHP warnings recientes.

Rollback codigo:

```bash
cd /var/www/html/wp-content/themes/wp-bsc-theme-v2
git log --oneline -5
git revert HEAD --no-edit
wp rewrite flush --path=/var/www/html
wp cache flush --path=/var/www/html
wp transient delete --all --path=/var/www/html
```

Rollback DB:

```bash
wp maintenance-mode activate --path=/var/www/html
gunzip -c /backups/bsc/db/db-DATE.sql.gz | mysql -h DB_HOST -u DB_USER -p DB_NAME
wp cache flush --path=/var/www/html
wp transient delete --all --path=/var/www/html
wp maintenance-mode deactivate --path=/var/www/html
```

## Backups, restore y DR

Capas de backup:

1. DB backup: `scripts/backup-db.sh`, salida `db-YYYY-MM-DD-HH-MM.sql.gz`, frecuencia diaria.
2. WordPress app backup: `scripts/backup-full.sh`, incluye `wp-config.php`, themes, plugins, uploads y languages.
3. VPS state backup: `scripts/backup-vps-state.sh`, incluye nginx/apache, letsencrypt, cron, systemd, ssh, mysql/php config, inventario.
4. Recovery bundle: `scripts/backup-recovery-bundle.sh`, artefacto preferido para drills y retencion off-site.

Schedule recomendado:

- DB: diario 02:00.
- VPS state: diario 02:20.
- WordPress app: diario 02:40.
- Recovery bundle: domingo 03:15.
- Health monitor: cada 15 minutos.

Retencion recomendada:

- DB: 30 dias.
- App backups: 30 dias.
- VPS state: 30 dias.
- Bundles: 60-90 dias.
- Archivo mensual off-site: 6-12 meses.

Restore DB:

```bash
wp maintenance-mode activate --path=/var/www/html
gunzip -c /backups/bsc/db/db-DATE.sql.gz | mysql -h DB_HOST -u DB_USER -p DB_NAME
wp cache flush --path=/var/www/html
wp transient delete --all --path=/var/www/html
wp maintenance-mode deactivate --path=/var/www/html
```

Restore WordPress files:

```bash
wp maintenance-mode activate --path=/var/www/html
tar -xzf /backups/bsc/full/full-DATE.tar.gz -C /var/www/html
chown -R www-data:www-data /var/www/html/wp-content
chmod -R 755 /var/www/html/wp-content
find /var/www/html/wp-content -type f -name "*.php" -exec chmod 644 {} \;
wp maintenance-mode deactivate --path=/var/www/html
```

Stage recovery bundle:

```bash
bash scripts/restore-bundle.sh /backups/bsc/bundles/recovery-bundle-DATE.tar.gz --restore-root /tmp/bsc-restore
```

Full restore from bundle:

```bash
wp maintenance-mode activate --path=/var/www/html
bash scripts/restore-bundle.sh /backups/bsc/bundles/recovery-bundle-DATE.tar.gz --restore-root /tmp/bsc-restore --apply-db --apply-wordpress --wp-root /var/www/html
chown -R www-data:www-data /var/www/html/wp-content
chmod -R 755 /var/www/html/wp-content
wp cache flush --path=/var/www/html
wp rewrite flush --path=/var/www/html
wp maintenance-mode deactivate --path=/var/www/html
```

DR inventory que debe mantenerse fuera de git:

- VPS provider, cuenta, billing y soporte.
- Registrar/DNS/CDN/WAF.
- IPs, roots, off-site backup destination.
- Credenciales y ubicaciones de llaves.
- SMTP, payment gateway, contactos de escalacion.
- Registro mensual de restore drill.

## Cache y media

Browser cache recomendado:

- Imagenes/fuentes: 1 ano.
- CSS/JS: 1 mes.
- Versionar assets con `BSC_THEME_VERSION`.

Nunca cachear:

```text
/carrito/
/cart/
/checkout/
/mi-cuenta/
/mi-cuenta/*
/wp-admin/
/?wc-ajax=*
/?add-to-cart=*
```

Object cache:

- Redis si hosting lo soporta.
- Si no, object cache por defecto de WordPress es aceptable para trafico moderado.

Transients BSC:

- `bsc_slider_*`: 1 hora, invalidado por `save_post_product`.
- `bsc_menu_categories`: 12 horas, invalidado por term edits/creates.
- `bsc_search_*`: 15 minutos.
- `bsc_report_*`: 1 hora.

Media:

- WebP depende de soporte `imagewebp()`.
- Regenerar imagenes existentes con `wp media regenerate --yes`.
- Sizes: `bsc-card` 400x400, `bsc-hero` 1440x600, `bsc-thumb` 120x120.
- Producto: minimo 800x800, ideal menos de 300 KB.
- Hero: minimo 1440x600, ideal menos de 400 KB.
- Menu/banners: WebP preferido, menos de 150 KB.
- Slide 0 hero: eager/fetchpriority high.
- Cards: lazy por defecto via `wp_get_attachment_image`.

## Monitoreo

Monitoreo externo:

- UptimeRobot o equivalente cada 5 minutos para `https://bubblesskincare.com`.
- Alertas por email del equipo.
- Panel interno: `BSC > Monitoreo` (`/wp-admin/admin.php?page=bsc-monitoring`) para checklist diario, owner, procedimiento, pedidos fallidos, emails, cron y rate limits.

Health check servidor:

- HTTP status distinto de 200.
- Disco mayor a 80%.
- SSL expira en menos de 30 dias.
- Backup DB ausente en ultimas 48 horas.

Cron sugerido:

```bash
0 2 * * * /var/www/html/wp-content/themes/wp-bsc-theme-v2/scripts/backup-db.sh
0 3 * * 0 /var/www/html/wp-content/themes/wp-bsc-theme-v2/scripts/backup-full.sh
*/15 * * * * /var/www/html/wp-content/themes/wp-bsc-theme-v2/scripts/monitor-health.sh
```

Logs importantes:

- `/var/log/bsc-backup.log`
- `/var/log/bsc-monitor.log`
- `/var/log/apache2/error.log` o nginx equivalente.
- `/var/log/php_errors.log`

## Playwright y QA baseline

Base URL por defecto: `http://bsc.local`

Overrides:

- `PLAYWRIGHT_BASE_URL`
- `PW_PUBLIC_MODE=storefront|coming-soon`
- `PW_ROUTE_HOME`
- `PW_ROUTE_CATEGORY`
- `PW_ROUTE_CHECKOUT`
- `PW_ROUTE_ACCOUNT`
- `PW_ROUTE_BUBBLE_POINTS`
- `PW_ROUTE_THANK_YOU`
- `PW_ROUTE_PRODUCT`

Viewports oficiales:

- Mobile: 390x844.
- Tablet: 768x1024.
- Desktop: 1440x900.

Comandos:

```bash
npm run test:e2e:smoke
npm run test:e2e:visual
npm run test:e2e:visual:auth
npm run test:e2e:visual:public-auth
npm run test:e2e:visual:emails
npm run test:e2e:visual:update
npm run test:e2e:report
```

Notas:

- Smoke y visual corren con `--workers=1` para evitar flake del stack local.
- Visual esta dividido en public, header, authenticated y email preview.
- Actualizar snapshots solo cuando el ambiente y el cambio visual fueron aprobados.

## Backlog operativo consolidado desde tickets historicos

### Seguimiento comercial en GitHub · 30 de diciembre de 2026

La [hoja de ruta #78](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/78) enlaza las 16 épicas y la correspondencia de las 84 fichas. En el proyecto privado están el [Kanban de ejecución](https://github.com/users/jlmayorgaco/projects/5/views/1) y el [avance por épica](https://github.com/users/jlmayorgaco/projects/5/views/2). Los cuatro primeros hitos conservan sus entregas originales.

GitHub Issues registra el estado operativo. Cada ficha conserva aquí el alcance, dependencias y evidencia versionada. En [el mapa de issues](tools/bsc-plan-issues.json) cada código apunta a uno o varios tickets. La barra cuenta una ficha una sola vez cuando se completan todos sus issues. Por ejemplo, WEB-03 reúne #91 y #92. El tablero también incluye entregas complementarias que no suman fichas comerciales. Las dependencias de Chat BSC conservan sus referencias originales.

Al añadir una ficha, enlazar su issue con la épica y el hito, registrar las dependencias, asignar las etiquetas `BSC` y `plan comercial`, incluir el marcador `<!-- bsc-plan CÓDIGO -->` con el código de la ficha y actualizar el mapa. Al cerrar, registrar evidencia revisada y marcar como completado. Un cierre descartado o duplicado no suma. Para comparar la barra sincronizada con la versión del repositorio se usan `node tools/bsc-plan.cjs barra` y `node tools/bsc-plan.cjs barra --local`. El flujo [Progreso comercial de BSC](.github/workflows/bsc-plan.yml) actualiza solo la barra de #78 al publicar cambios del plan y, una vez integrado en la rama predeterminada, al cerrar o reabrir fichas.

### Recuperación de la compra móvil · 29 de diciembre de 2026

[Hoja de ruta #78](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/78) · [Avance por hitos](https://github.com/jlmayorgaco/wp-bsc-theme-v2/milestones) · [Protocolo de despliegue](DEPLOYMENT.md)

El primer lote combina los siete tickets del hito 1 con BSC-08 y BSC-09. La tienda debe permitir crear un pedido y volver del pago, y el equipo debe poder distinguir una interrupción de un rechazo. El estado, la evidencia y los criterios de aceptación de cada entrega se mantienen en su ticket. Las cifras comerciales y los datos de clientes quedan fuera de los tickets públicos.

| Épica | Tickets | Resultado que se verifica |
| --- | --- | --- |
| [Compra móvil y despliegue #102](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/102) | BSC-01 a 07 | Desde el enlace de Instagram se puede terminar la compra o reanudar el mismo pedido. |
| [Embudo y pagos #103](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/103) | BSC-08 a 12 | El [cierre diario](docs/bsc-mcp.md) distingue cobros, actividad observada y transacciones sin evidencia suficiente. |
| [Recuperación #104](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/104) | BSC-13 y 14 | Antes de contactar se descartan bajas, duplicados y pedidos pagados o con estado incierto. |
| [Conversión y recompra #105](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/105) | BSC-15 a 21 | Cada prueba comercial tiene línea base, margen mínimo y criterios de revisión. |

| Hito | Ticket | Prioridad | Entrega |
| --- | --- | --- | --- |
| 1 | [BSC-01](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/79) | P0 | Restablecer el despliegue de main y verificar la tienda |
| 1 | [BSC-02](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/80) | P0 | Corregir validaciones del checkout móvil |
| 1 | [BSC-03](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/81) | P0 | Mantener visibles el total, los campos y el botón de pago en móvil |
| 1 | [BSC-04](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/82) | P0 | Abrir Wompi desde Instagram cuando falla la carga del módulo |
| 1 | [BSC-05](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/83) | P0 | Recuperar un pago fallido sobre el mismo pedido |
| 1 | [BSC-06](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/84) | P1 | Simplificar la selección de Bogotá y actualizar el envío |
| 1 | [BSC-07](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/85) | P0 | Certificar la compra desde Instagram en iOS y Android |
| 2 | [BSC-08](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/86) | P0 | Medir todo el embudo desde la visita hasta el pago |
| 2 | [BSC-09](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/87) | P0 | Registrar errores del checkout sin datos personales |
| 2 | [BSC-10](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/88) | P1 | Conciliar Wompi y WooCommerce desde BSC MCP |
| 2 | [BSC-11](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/89) | P1 | Detectar anomalías de compra y pago |
| 2 | [BSC-12](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/90) | P1 | Preparar un reporte diario de ventas y conversión |
| 3 | [BSC-13](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/91) | P1 | Recuperar carritos abandonados con consentimiento |
| 3 | [BSC-14](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/92) | P1 | Recuperar pedidos pendientes sin duplicar cobros |
| 4 | [BSC-15](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/93) | P1 | Optimizar las fichas de producto para conversión |
| 4 | [BSC-16](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/94) | P1 | Reducir campos y pasos del checkout |
| 4 | [BSC-17](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/95) | P2 | Diseñar combos y rutinas de cuidado de la piel |
| 4 | [BSC-18](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/96) | P2 | Recomendar productos complementarios |
| 4 | [BSC-19](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/97) | P2 | Evaluar el incentivo de envío gratuito |
| 4 | [BSC-20](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/98) | P1 | Crear páginas de entrada para campañas de Instagram |
| 4 | [BSC-21](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/99) | P2 | Facilitar la recompra de clientes anteriores |

#### Qué mide cada etapa

| Señal | Fuente y alcance |
| --- | --- |
| `page_view`, `view_item`, `add_to_cart`, `begin_checkout` | Recorrido del navegador con consentimiento. Las métricas internas y las sesiones de GA4 tienen distinta cobertura. |
| `form_validated` | La validación local terminó satisfactoriamente. WooCommerce aún puede bloquear el envío. |
| `checkout_accepted` | El navegador recibió una respuesta de éxito de WooCommerce. Contar pedidos creados a partir de WooCommerce, incluidos los casos donde el navegador perdió la respuesta. |
| `wompi_step` | Intento de abrir el módulo, espera del resultado, salida al checkout alojado, cierre, regreso o consulta de estado. Ninguna de estas señales acredita un débito. |
| `checkout_error` | El parámetro `checkout_stage` distingue validación, ciudades, recálculo, disponibilidad de medios, envío del pedido y errores de carga o apertura de Wompi. |
| Transacción iniciada y resultado | Se verifican con el proveedor en BSC-10. La ausencia de una referencia no basta para atribuir un abandono o un error técnico. |
| Venta confirmada | Estados de pago y conciliación del servidor. Contrastar `purchase` con pedidos pagados de origen web y separar devoluciones, reintentos y cobros por enlace. |

La medición del formulario evita duplicar pasos por recarga de la misma bolsa durante un intento. Los errores y estados del módulo se agrupan por etapa en ráfagas de 1,5 segundos. Son señales de diagnóstico y pueden repetirse por pedido. No se envían textos del proveedor ni campos personales en estos eventos.

#### Salida y seguimiento

1. Revisar diferencias en MVP2, ejecutar las pruebas móviles y verificar el despliegue de cada lote por PR a main. El restablecimiento del flujo quedó comprobado en el [PR #100](https://github.com/jlmayorgaco/wp-bsc-theme-v2/pull/100).
2. Validar Instagram en iOS y Android físicos. Documentar por separado lo simulado y lo comprobado en equipos reales.
3. Comparar semanas equivalentes en hora de Colombia. Registrar cobertura, conversión por etapa, ventas web pagadas, ticket medio y margen. Mantener separadas las sesiones con consentimiento y los pedidos del servidor.
4. Activar recuperación solo para contactos elegibles. Probar exclusiones y cancelaciones antes de cualquier envío. Evaluar las mejoras de conversión de forma independiente para poder atribuir los resultados.

#### Simulaciones de recuperación y conversión · MVP2 · 30 de diciembre de 2026

Los tickets BSC-13 a BSC-21 siguen abiertos. Las herramientas se ejecutan localmente, sin activar envíos, cambios de precios ni reglas del checkout. Guardar las entradas y salidas privadas fuera del repositorio y de la raíz pública.

- **Recuperación.** Ejecutar `php tools/recovery-simulate.php --example` para reproducir una baja y un pago entre dos cortes. Con datos anónimos usar `--initial antes.json --latest despues.json`. Cada archivo contiene listas `carts` y `orders` con identificadores ficticios estables. El resumen permite revisar exclusiones sin mostrar contactos. Sigue pendiente validar el consentimiento y el pago en origen antes de un envío.
- **Fichas y enlaces.** Ejecutar `node tools/bsc-conversion-analysis.cjs prioritize --funnel embudo.json --inventory inventario.json --urls enlaces.json`. Cada entrada paginada acepta una página o una lista ordenada completa. El mapa opcional contiene ID de producto y URL pública. Por defecto se priorizan fichas con stock, al menos 20 vistas y hasta 5 unidades añadidas por cada 100 vistas. Los conteos no identifican sesiones ni acreditan una causa del abandono.
- **Margen y recompra.** Ejecutar `node tools/bsc-conversion-analysis.cjs tests/fixtures/bsc-conversion-synthetic.json` para ensayar escenarios. Los costes de transporte se descuentan también cuando paga el cliente. Antes de tomar decisiones se necesitan costes y cohortes reales comparables.

El riesgo principal es actuar con cortes incompletos o costes supuestos. Para revertir el ensayo basta con dejar de ejecutar las herramientas y descartar sus resultados locales. No hay cambios de base de datos.

#### Segunda entrega de compra móvil · MVP2 · 30 de diciembre de 2026

- **BSC-07 y BSC-16.** Las [indicaciones de autocompletado](docs/checkout-campos.md) agrupan facturación y entrega sin reemplazar los valores existentes. Se probaron errores de recálculo, variantes, consentimiento y retorno simulado. Falta completar la [matriz de equipos físicos](tests/e2e/regression/checkout-mobile-physical-qa.md) y comprobar el pago en un entorno de ensayo.
- **BSC-08 y BSC-09.** La [conexión local a GA4](docs/medicion-shopping.md#conectar-el-perfil-local-de-windows-a-ga4) permite consultar segmentos y errores con autorización de lectura. Validar cobertura de la dimensión con eventos nuevos y conciliar las compras observadas.
- **BSC-13, BSC-14 y BSC-21.** La política de carrito vuelve a comprobar consentimiento, pedidos en espera y stock antes de la entrega al remitente. El historial de recompra descuenta unidades devueltas. La [inspección del pedido](docs/recovery-order-claim.md) queda aislada en ensayo y bloquea cualquier cotización incompleta. No se activan contactos ni se generan enlaces públicos.
- **BSC-15 y BSC-20.** Se ofrecen dos entradas de [Instagram](docs/medicion-shopping.md#comparación-de-fichas-desde-instagram), precios de variantes con stock y opciones antes de la descripción. La vista inicial de cookies en estas fichas deja libre el centro para la selección. Comparar tráfico equivalente antes de extender el diseño compacto.
- **BSC-17, BSC-18 y BSC-19.** La [vista previa por WP-CLI](docs/complementos-ensayo.md) requiere reglas aprobadas, existencias y una combinación exacta. Los ensayos de envío incluyen cambios de cantidad, zona y cupón en el límite. No se modificaron tarifas, descuentos ni recomendaciones públicas. Las pruebas comerciales requieren evidencia de compatibilidad, costes reales y aprobación.

El riesgo principal es presentar información de precio o stock desactualizada. Si se observa una discrepancia, retirar los enlaces compactos y revertir el lote del tema por PR. Mantener intactos los pedidos y el consentimiento. El cliente local de informes se revoca por separado en Google.

### Automatización y crecimiento de BSC

**Plan del 22 de diciembre de 2026 · MVP2.** Objetivo de dirección para un mes calendario completo en Colombia **COP 20.000.000 de ventas netas de todo el negocio**, incluidas entradas a talleres. El éxito sostenido requiere tres meses seguidos, contribución positiva tras adquisición y atención, caja para reponer y entregas dentro del plazo. Informar también utilidad operativa después de gastos fijos. El importe es una meta de trabajo, sin fecha garantizada.

[Auditoría y cuentas](#recuperación-de-ventas-web) · [Inventario](#inventario-de-capacidades) · [Mercado](#mercado-y-propuesta-de-valor) · [Embudo](#camino-a-la-meta) · [Infraestructura](#infraestructura-y-datos) · [WhatsApp](#historial-de-whatsapp) · [Tickets](#tickets-de-implementación) · [Operación](#control-de-salida)

**Arranque actualizado el 29 de diciembre de 2026.** Empezar por el pago móvil (WEB-04), la titularidad de GA4 (MED-01) y el recuento de compras (MED-06). En paralelo, abrir consentimiento, Meta, XML y catálogo. Mantener el trabajo de conciliación DW-01 y DW-02. El [plan de Chat BSC](docs/chat-bsc/plan/README.md) conserva sus contratos, sus tickets y la autoridad sobre sus estados.

| Fase | Ventana de planificación | Entrega que permite avanzar | Decide |
|---|---|---|---|
| 0. Recuperación web | Desde hoy, en paralelo con la fase 1 | Pago reproducible, eventos conciliados, activos bajo control de BSC y entregas reversibles | Comercio electrónico y caja |
| 1. Datos y control | Semanas 1–4 | Primer mes conciliado por línea, costos y huecos visibles, repetición sin duplicados, restauración probada | Datos y finanzas |
| 2. Analítica y causas | Semanas 2–6 | Comparaciones homogéneas, hipótesis clasificadas, embudo y margen con cobertura | Comercial |
| 3. Captación y compra | Auditoría desde día 1, pilotos semanas 3–8 | Sitio rastreable, oferta disponible, compra móvil y cobros de ensayo completos | Comercio electrónico |
| 4. Venta asistida | Desde semana 6, sujeta a los hitos del chat | Una conversación de prueba produce un único pedido, cobro y reserva. Traspaso y apagado verificados | Operaciones |
| 5. Preparación, despacho y atención | Desde semana 8 | Una guía por bulto, seguimiento hasta entrega y resolución manual de incidencias | Bodega |
| 6. Recompra y escala | Desde semana 10 y revisión mensual | Beneficio adicional comprobable, control de frecuencia y capacidad suficiente | Dirección |

Ventanas orientativas y solapables para un equipo con funciones de desarrollo, operación y comercial. Con una sola persona seguir dependencias y estimar por lote. Los plazos de proveedores, medición, revisión y disponibilidad de caja se suman al esfuerzo técnico. Hacer diagnóstico, catálogo y pilotos pequeños sin esperar a terminar todo el software.

**Esfuerzo de referencia al 29 de diciembre.** Las 56 fichas anteriores sumaban 93–163 días-persona. Las 16 altas de esta revisión suman 25–44. El alcance bruto de 72 fichas suma 118–207 días-persona, incluidos avances ya realizados. La fase 0 agrupa 12 fichas y 13–24 días-persona. Estas cifras no estiman el tiempo restante ni fijan una fecha de salida. Son estimaciones de trabajo, con tareas simultáneas y ensayos compartidos. Separar las esperas de proveedores. El presupuesto mensual de herramientas no paga este desarrollo. Para decidir sobre cada lote, valorar días por tarifa interna, licencias y operación. Dividir inversión inicial entre contribución mensual adicional más gastos evitados menos costo recurrente. Si el denominador es cero o negativo, rediseñar el lote. [Referencia sobre equilibrio](https://www.sba.gov/counseling/plan-your-business/break-even-point-calculator/).

**Agenda de la primera semana**

| Cuándo | Trabajo comercial y operativo | Evidencia para la reunión |
|---|---|---|
| Primeras 24 h | Reproducir WEB-04 en ensayo, identificar responsable de MED-01 y MED-05, contrastar MED-06, iniciar MED-02 | Resultado por navegador, matriz de accesos y diferencia entre pedidos creados, enviados y pagos confirmados |
| Siguientes 48 h | Probar GA4, bolsa y buscador. Preparar con OPS-05 la primera corrección aislada que pase QA | Eventos observados, casos de compra, versión candidata y procedimiento de reversión |
| Día 1 | Finanzas valida DW-01 con un pago por web, una transferencia y una entrada. Comercial inicia WA-01 con datos de prueba | Definiciones, huecos de registro, canales y permisos |
| Días 1–2 | Web reproduce CAP-01 en staging. Compras abre CAP-02, verifica las diez referencias más consultadas y detiene promoción de agotados bajo su control | XML de prueba, observaciones de Search Console, disponibilidad física y plazo de reposición |
| Días 2–4 | Después de DW-01 iniciar DW-02 y BI-02. Medir de forma prospectiva contactos, cotizaciones y pagos por día con conteos agregados | Primer lote sintético, muestra del embudo y definición de oportunidad |
| Días 5–7 | Revisar la primera evidencia sin esperar a cerrar todos los tickets. Elegir una fuga que corregir y una oferta que probar | Decisión, responsable, presupuesto límite, control, fecha y regla de cancelación |

#### Orden operativo para recuperar ventas

**Corte del 29 de diciembre de 2026.** 72 fichas comerciales abiertas (34 P0, 37 P1 y 1 P2). Hay 42 con avance documentado, incluidas observaciones de diagnóstico, y 30 sin avance anotado. 30 no tienen predecesores pendientes, entre ellas 15 P0. Las otras 42 tienen dependencias. El plan de Chat BSC se cuenta aparte. Volver a calcular con la herramienta de tickets cuando cambien estados.

**Primera decisión.** Ensayar WEB-01 y WEB-04 en paralelo con OPS-06. No publicar todo MVP2 como un solo cambio. Probar cada lote incluido, revertirlo en ensayo, pasar por la revisión de OPS-05 y verificar la versión servida. Revisar WEB-09 y CAP-11 antes de promocionar el catálogo. Iniciar hoy MED-01, MED-02, MED-05, MED-06, DW-01, CAP-01 y CAP-06. La facturación se contrasta con WooCommerce, la pasarela y los soportes de caja. La falta de acceso a Google no impide probar el checkout.

**Lectura del orden.** Cada ficha aparece una sola vez en la siguiente cola comercial. Se puede empezar en paralelo según los requisitos de cada ficha. Un ticket disponible en el grafo puede necesitar permisos, dispositivos, stock físico o un responsable de negocio. DW-01 condiciona 33 fichas directa o indirectamente. No hace falta esperar todas ellas para vender por web.

| Orden | Objetivo y decisión | Fichas en orden sugerido |
|---|---|---|
| 01 | **Asegurar la compra y la publicación.** Aislar los cambios y ensayar un pedido invitado desde Instagram, iPhone y Android. Probar tarifa, pago aprobado, rechazo, espera y reintento. Antes de liberar cada lote verificar que el total, la reserva y el cobro son únicos y que se puede volver atrás. | OPS-06 · WEB-01 · WEB-04 · WEB-08 · WEB-05 · OPS-07 · OPS-05 |
| 02 | **Recuperar la navegación y las ofertas.** Atacar en paralelo los listados incompletos, los filtros, el precio por variante y las invitaciones vencidas. Comprobar los enlaces desde la portada y permitir que una persona invitada llegue a un producto comprable. | WEB-09 · CAP-02 · CAP-11 · WEB-06 · CAP-12 · WEB-10 · WEB-12 · WEB-11 |
| 03 | **Contar cobros reales y medir el recorrido.** Empezar el mismo día con Finanzas, GA4 y Meta. Contrastar pagos en WooCommerce con la pasarela sin esperar el almacén. Vincular eventos consentidos y vigilar pérdidas o duplicados antes de atribuir ventas. | DW-01 · MED-06 · MED-01 · MED-02 · MED-05 · MED-03 · MED-04 · BI-02 · MED-07 |
| 04 | **Corregir SEO y revisar adquisición.** Abrir los accesos y corregir el XML desde el inicio. Validar páginas y ofertas antes de ampliar el tráfico. Separar datos de laboratorio, visitas reales y gastos por canal. | CAP-01 · CAP-06 · CAP-08 · CAP-13 · CAP-07 · WEB-07 · CAP-09 · CAP-10 · WA-01 |
| 05 | **Conciliar pagos, costos e inventario.** Preparar el almacén en paralelo tras aprobar DW-01. Ensayar Wompi desde el primer bloque. Exigir el extracto, manejo de devoluciones y prueba de restauración para el cierre contable. | DW-02 · DW-10 · DW-03 · WEB-02 · DW-04 · DW-05 · DW-06 · DW-07 · DW-08 · DW-09 · BI-01 · BI-04 · BI-05 · BI-03 |
| 06 | **Probar mejoras de conversión.** Probar dos rutas por intención con stock y margen. Comparar pagos, margen y devoluciones con la navegación habitual antes de ampliar el piloto. | WEB-15 · WEB-13 · WEB-14 · CAP-03 · RET-04 · CAP-04 · CAP-05 |
| 07 | **Automatizar con permiso y control.** Preparar correo y permisos desde el inicio. Activar primero la supervisión interna. Ensayar recuperación, reposición y recompra con contactos ficticios y una forma de pausar cada flujo. | OPS-04 · AUT-01 · AUT-02 · OPS-02 · WEB-03 · RET-01 · RET-02 |
| 08 | **Operar servicio, logística y escala.** Asegurar atención manual, conciliación e inventario antes de delegar en el bot. Ampliar canal o inversión solo con evidencia de margen adicional y capacidad. | OPS-01 · LOG-01 · LOG-02 · LOG-03 · LOG-04 · BOT-01 · BOT-02 · BOT-03 · BOT-04 · RET-03 · OPS-03 |

**Nuevas fichas.** OPS-06 · OPS-07 · WEB-09 · CAP-11 · CAP-12 · WEB-10 · WEB-12 · WEB-11 · MED-07 · CAP-13 · WEB-15 · WEB-13 · WEB-14 · RET-04 · AUT-01 · AUT-02. OPS-06 prepara la base y OPS-05 conserva la publicación. WEB-09 asume los filtros de categoría y WEB-06 conserva la búsqueda. CAP-11 verifica el precio por opción y CAP-07 comprueba la cuenta y los diagnósticos de Merchant Center. Las autorizaciones y la entrega de correo se verifican antes del contacto de WEB-03.

**Revisión pública a las 09:50 de Bogotá.** La [versión servida](https://bubblesskincare.com/deploy-version.txt) coincide con main en 8f944aa1. El [mapa](https://bubblesskincare.com/wp-sitemap.xml) devuelve 200 pero empieza con un salto de línea antes de la declaración XML. [Robots](https://bubblesskincare.com/robots.txt) no lo anuncia. Portada con 14 H1, Skin Care sin H1, [página 2 de tónicos](https://bubblesskincare.com/product-category/group-skin-care/sk-rutina/sk-rutina-s4-tonicos/page/2/) con canonical a la primera y [345 Relief Cream](https://bubblesskincare.com/product/crema-345-relief-dr-althea/) con restos editoriales. La API declara 634 productos. La cifra de reseñas y las 76 comparaciones de precio corresponden al muestreo anterior. El contraste móvil posterior reprodujo los casos de WEB-10, WEB-12 y CAP-12. Son observaciones del recorrido. Falta atribuir el cambio de ventas mediante BI-01 y BI-02.

**Para aumentar inversión.** Exigir compra de ensayo y conciliación, oferta con margen y existencias, campaña identificable y cobertura de medición conocida. Acordar el límite de gasto y el criterio para parar. Un pedido creado, un clic de WhatsApp y una respuesta HTTP del colector no acreditan ingresos.

#### Recuperación de ventas web

**Corte de producción del 29 de diciembre de 2026.** Versión publicada `8f944aa`. Se probaron Chromium y WebKit, móvil de 390 × 844 y escritorio de 1440 × 900, hasta el paso previo a crear una orden. Se consultaron Informes BSC, Conversión, estados y notas de WooCommerce, la cola de tareas, el catálogo y las solicitudes del navegador. Las pruebas pudieron añadir visitas, búsquedas y carritos. Mantener cifras privadas, datos individuales, identificadores de transacción y capturas de administración fuera del repositorio y del directorio público.

**Qué explica la prioridad.** En los días 1–28 de noviembre frente al 1–28 de diciembre bajaron tanto los pedidos web creados como la proporción enviada. Subió el ticket de los enviados. Los dos últimos intentos móviles revisados vencieron sin pagar. Hubo también un rechazo y una aprobación de Wompi en diciembre. No se ha probado que el despliegue, la pasarela, la pauta o el SEO hayan causado la caída. El histórico de Conversión suma también intentos fallidos. La comparación privada del 30 de noviembre al 29 de diciembre cuadra con los pedidos creados. Repetirla por estado y por fecha de cobro antes de atribuir ingresos.

| Activo o decisión | Evidencia del corte | Siguiente comprobación |
|---|---|---|
| Google Analytics | Acceso de lectura confirmado. El flujo de BSC coincide con la etiqueta publicada. El informe de diciembre contiene vistas sin eventos de comercio | MED-01 para control y respaldo. MED-03 y MED-04 para validar eventos, compras y devoluciones |
| Meta | Píxel `2354676272039459`. Con permiso se observaron `PageView`, `ViewContent`, `AddToCart` e `InitiateCheckout` con HTTP 200 | MED-05. Faltan acceso al Administrador de eventos, prueba de compra y deduplicación |
| Search Console | Informes de consultas y páginas disponibles a través de GA4 | CAP-06 para acceso directo, inspección de URL y cobertura. CAP-01 para mapas XML |
| Merchant Center | [Feed existente](https://bubblesskincare.com/?feed=bsc-google-merchant) válido como XML. Se desconoce la aprobación de ofertas | CAP-07 para revisar cuenta, identificadores, configuración y diagnósticos |
| Wompi y WooCommerce | El checkout calcula la tarifa, permite compra invitada y tiene Wompi seleccionado. La apertura del widget se probó con un doble local | WEB-04 para ensayar en dispositivos reales, WEB-02 para conciliar y WEB-03 para recuperación |
| Instalaciones y publicidad | El tema ya integra Google, el consentimiento, un feed y el flujo con Meta para WooCommerce | Conservar una única vía por evento. Evaluar GTM o Site Kit solo si resuelven una necesidad concreta. Google Ads y TikTok dependen del canal elegido. Clarity o Hotjar son opcionales y requieren revisar permiso y exclusión de datos privados antes de grabar |

**Cómo localizar GA4.** En [Analytics](https://analytics.google.com/analytics/web/) abrir Administrar → Flujos de datos → Web y comparar dominio e [ID de medición](https://support.google.com/analytics/answer/12270356?hl=es). Ese ID identifica el flujo. La cuenta de Google da acceso y la propiedad de Analytics contiene los datos. Si el equipo no lo ve, localizar al administrador anterior y [solicitar acceso](https://support.google.com/analytics/answer/9445366?hl=es). Solo si se confirma que el destino es ajeno o irrecuperable, preparar una propiedad de BSC en una cuenta administrada por la empresa, con flujo web y fecha de corte. Conservar la referencia al histórico.

**Orden de trabajo.** Abrir [la fase 0](#fase-0--recuperación-de-la-venta-web) y los tickets de [captación y compra](#fase-3--captación-y-compra-autónoma). Iniciar la revisión del checkout WEB-01 sin esperar a BI-02. Verificar los recorridos con y sin consentimiento antes de declarar resueltos los problemas de medición. La corrección del sitemap y de los textos puede avanzar aunque falte acceso a Google.

**Criterio de éxito.** Revisar semanalmente pedidos web creados, pagos aprobados, anulaciones, fallidos, reintentos vinculados, devoluciones y margen. Comparar por dispositivo y por origen, separando desconocidos y tamaño de muestra. Medir sesiones consentidas aparte. Como primera referencia comercial, recuperar el ritmo de noviembre y evaluar una venta web confirmada al día sin sacrificar margen. La meta global mensual conserva su definición en [Camino a la meta](#camino-a-la-meta).

#### Inventario de capacidades

Corte de lectura del árbol local, incluidos cambios sin confirmar. Presencia de código, publicación y funcionamiento en cuentas reales son comprobaciones diferentes. Para cada fila verificar versión desplegada, ajustes, responsable y última operación correcta antes de activar.

| Área | Evidencia y alcance observado | Trabajo pendiente |
|---|---|---|
| Datos comerciales | [BSC Business](plugins/bsc-business/index.php), [análisis](plugins/bsc-business/analysis.php), [cohortes](plugins/bsc-business/insights.php), [panel](admin/bsc-reports-page.php) y [CLI](plugins/bsc-business/cli.php). Corte diario, 84 días de detalle, 365 de historial, ventas, reembolsos, horas, asociaciones, previsión y exportación. Código local | Mantener cortes históricos auditables, costos por fecha, inversión publicitaria, existencias diarias y cierres por canal. DW-01 a DW-10 |
| Embudo y atribución | [Contadores](inc/analytics/metrics.php) con retención predeterminada de 120 días, [consentimiento](inc/analytics/consent.php), [GA4](inc/analytics/ga4-delivery.php) y [Meta](inc/analytics/meta-purchase.php) | Comprobar recepción, deduplicación y cobertura efectiva. Separar sesiones, eventos, origen y pedidos. BI-01 a BI-05 |
| Catálogo y descubrimiento | [Catálogo y filtros](plugins/bsc-catalog/classes/), [importador](plugins/bsc-importer/), [búsqueda](inc/ajax/search-actions.php), [SEO](inc/seo/meta.php), [datos estructurados](inc/seo/structured-data.php) y [Merchant](inc/merchant-center-feed.php) | XML, calidad editorial, agotados, concordancia precio/stock y enlaces de campaña. CAP-01 a CAP-05 |
| Conversión | [Carrito](inc/ajax/cart-actions.php), [compra invitada](inc/checkout-account.php), [checkout](inc/ajax/checkout-actions.php), [tarifas](inc/shipping-rates.php), [cupón](inc/ajax/coupons-actions.php) | Ensayar móvil, estimar flete antes de pedir datos, medir abandono y recuperar una compra sin duplicarla. WEB-01 a WEB-03 |
| Cobro y caja | [Conciliación Wompi](inc/payments/wompi-security.php), [regla de pago](inc/analytics/orders.php), [abonos](includes/class-bsc-showroom-deposits.php) y [recuperación](docs/sale-recovery.md) | Vincular extracto, transferencia y canal, revisar cobro incierto, reembolsos y devoluciones parciales. DW-03, DW-05, WEB-02 |
| Operación física | [Showroom](admin/bsc-showroom-page.php), [doble inventario](includes/class-bsc-stock.php), [reservas](includes/class-bsc-order-stock.php), [guía](admin/bsc-orders-page.php) y [etiquetas](admin/class-bsc-order-labels.php) | Validar disponibilidad real por ubicación, cierre de paquete y eventos del operador. LOG-01 a LOG-04 |
| Fidelización | [Growth](plugins/bsc-growth/classes/) incluye cuestionario, rutinas, CRM y recompra en cuenta. [Carrito abandonado](inc/abandoned-cart.php), [correos](emails/bsc-followup-emails.php), [puntos](plugins/bubble-points/), [Creators](admin/bsc-creators-page.php) | Evitar contactos repetidos entre sistemas, probar contribución adicional y bajas. RET-01 a RET-03 |
| Talleres | [Cupos y pagos](plugins/talleres/orders.php), [métricas](plugins/talleres/analytics.php), [página](page-talleres.php), reservas y espera | Integrar entrada, asistencia, costo del kit y compras posteriores sin duplicar ingresos. DW-04, CAP-04 y RET-02 |
| Chat y servicio | [Aplicación](plugins/bsc-chat/app/src/), [servicios](plugins/bsc-chat/src/Module.php), [revisión local](docs/chat-bsc/evidencia/aceptacion/REVISION-OPERATIVA.md), [gestor](docs/chat-bsc/operacion/gestor-compras.md). Web, WhatsApp, Instagram, IA, simulación, bandeja y cola | 262 cierres de 322 fichas en el corte. Quedan 36 locales y 24 externas. Ensayos con dobles y demo no acreditan operación real. BOT-01 a BOT-04 y LOG-03 |
| Continuidad | [Arranque desde el tema](functions.php), [permisos](includes/class-bsc-permissions.php), [monitorización](admin/bsc-monitoring-page.php), [despliegue](DEPLOYMENT.md) | Evitar que la analítica bloquee caja, confirmar cron y restauración, separar módulos del tema gradualmente. DW-02, DW-10 y OPS-01 |

Comprobación puntual del 22 de diciembre en PHP 8.2.29 con `php -n`. Pasaron `tests/business-analytics.php`, `tests/wompi-reconciliation.php`, `tests/wompi-http-security.php`, `tests/meta-wompi-purchase.php` y `tests/bubble-points-regressions.php`. También pasó `node docs/chat-bsc/plan/tablero.cjs check`. Son pruebas aisladas. La prueba de capacidad [QA04](docs/chat-bsc/evidencia/QA04.md) emplea caja y proveedor simulados. Repetir con la tienda y el alojamiento de ensayo antes de aumentar la carga.

#### Mercado y propuesta de valor

**Pregunta comercial.** ¿Dónde se interrumpe la compra de cosmética coreana en BSC y qué intervención suma margen a todo el negocio? Comparamos comercio colombiano, oferta pública por referencia y señales propias. Hay que distinguir pérdida de demanda, cambio de canal, pérdida de cobertura del registro y fricción de compra.

- El [DANE, EMC de octubre de 2026, pág. 7](https://www.dane.gov.co/files/operaciones/EMC/bol-EMC-oct2026.pdf#page=7) muestra un aumento real interanual del **7,9 %** en enero–octubre para aseo personal, cosméticos y perfumería en su universo minorista. La [ANDI, mayo de 2026](https://www.andi.com.co/Home/Noticia/18027-industria-cosmetica-y-de-aseo-domestico) reporta **8,6 %** de crecimiento en belleza y cuidado personal en 2025. Protección solar creció por encima del 12 %. Es un motivo para explorar esa necesidad con inventario disponible.
- La [CCCE, tercer trimestre de 2026, págs. 11 y 21](https://ccce.org.co/wp-content/uploads/2017/06/V4_Publico_Informe_Trimestral_CCCE_2026_nov.pdf#page=21) reporta **27,4 %** más compras en línea interanuales y un ticket corriente **10,86 % menor**, COP 177.816. Son categorías combinadas y metodologías distintas de la EMC. La expansión agregada puede coexistir con menos ventas de BSC. Las cifras no identifican demanda de K-beauty ni fijan una conversión razonable para esta tienda.
- Muestra comparable de la crema Dr. Althea 345 de 50 ml, antes de transporte. [BSC](https://bubblesskincare.com/product/crema-345-relief-dr-althea/) COP 129.900, [Korumico](https://korumico.com/productos/dr-althea-345-relief-cream) COP 129.000 y [Soleen](https://soleen.com.co/productos/dr-althea-345-relief-cream-50ml/) COP 119.000. [Minia](https://minia.co/products/dr-althea-pro-lab-345-relief-cream) mostraba COP 130.000 sin disponibilidad, excluida del rango comprable. Diferencias de COP 900 y 10.900 en la muestra. Verificar versión, promoción, inventario y costo al mismo destino para diez referencias antes de cambiar precios.
- [BSC envíos](https://bubblesskincare.com/shipping-returns/) anuncia COP 10.000 Bogotá/Cundinamarca, 18.000 resto y 38.000 San Andrés y Providencia. La crema en Bogotá costaría COP 139.900 sin cupón. La [portada](https://bubblesskincare.com/) anuncia gratuidad por encima de 300.000 y la política desde ese importe. La copia local de `inc/shipping-rates.php` ya contempla el límite inclusivo. Verificar versión y caché, y probar el precio final después de descuentos. Soleen publica envío gratis por encima de 250.000 con pago anticipado. Comparar el margen por visitante antes de subsidiar más flete.

**Señales observadas en la web pública el 22-12-2026, sin comprar ni ingresar a cuentas.**

1. El [índice XML](https://bubblesskincare.com/wp-sitemap.xml) y sus cuatro mapas de páginas, productos, diapositivas y categorías respondieron 200. El salto de línea inicial `0A 3C 3F 78 6D 6C` hace fallar el análisis XML estricto. Tras retirar ese carácter solo para diagnóstico se leen 634 URL de producto. Comprobar en [Search Console](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap?hl=es) el procesamiento, consultas y páginas de entrada. Falta medir el efecto sobre tráfico.
2. En el [feed público de Merchant](https://bubblesskincare.com/?feed=bsc-google-merchant) hubo **633 artículos, 374 disponibles y 259 agotados**. Son registros de feed, que pueden incluir variantes. El 40,9 % agotado no equivale al 40,9 % de demanda perdida. El [sérum A-Control NINELESS](https://bubblesskincare.com/product/a-control-10-azelaic-acid-serum-nineless/) figuraba agotado tanto en ficha como en feed. Cruzar con preguntas, búsquedas, plazo del proveedor y margen antes de comprar. Una instantánea de hoy no reconstruye diciembre.
3. Se observaron 23 descripciones del feed con `contentReference` u `oaicite`, 12 disponibles. Confirmado también en el texto de la crema 345. El [tónico de arroz](https://bubblesskincare.com/product/glow-replenishing-rice-milk-beauty-of-joseon/) consultado carecía de volumen visible en su descripción. Revisar la fuente y adaptar el importador para detener futuras publicaciones incompletas.
4. Los [talleres en Bogotá](https://bubblesskincare.com/talleres/) combinan experiencia, orientación y descuento en producto. La fecha consultada indicaba cupos agotados y ofrecía lista de espera. Someter la siguiente fecha a un mínimo rentable de reservas y separar la autorización de aviso de cupos del permiso comercial general.

**Propuesta a probar.** «Arma tu rutina coreana según tu presupuesto, aprende a usarla en Bogotá o desde casa y repón lo que te funciona». Ofrecer tres entradas desde móvil, cada una con disponibilidad real, precio entregado y compra sin hablar con una asesora. Ejemplos de precios de catálogo del corte, sujetos a existencias y aprobación de contenido.

- **Reponer un producto.** Buscar por foto autorizada o nombre, elegir formato, ver precio, fecha estimada y botón de compra. Probar el [protector Beauty of Joseon](https://bubblesskincare.com/product/relief-sun-rice-probiotics-beauty-of-joseon/) como ficha de entrada. Alternativa comparable y aviso optativo si falta.
- **Elegir con presupuesto.** Probar una rutina corta con dos opciones comparables, una económica y otra ampliada, artículos removibles y total por zona. Por ejemplo, [limpiador ABIB](https://bubblesskincare.com/product/acne-foam-cleanser-heartleaf-foam-abib/) de 78.900 y protector de 109.900 suman 188.800 antes de envío. Ensayar sin descuento inicial. Validar idoneidad y material educativo antes de publicar, sin diagnóstico clínico ni promesas terapéuticas.
- **Aprender y volver.** Taller con cupo confirmado, QR a selección personal, acceso posterior a la rutina y recordatorio de reposición solicitado. Coexistencia de showroom y compra en línea con el mismo stock. Medir ventas del día y recompra a 30/60/90 días frente a costo de la actividad.

**Método y límites.** Revisión asistida por IA con consultas sobre EMC octubre 2026, cierre sectorial ANDI, eCommerce CCCE 2026-III y la referencia exacta de 50 ml en Colombia. Se priorizaron informes originales y fichas directas con moneda y formato, excluyendo marketplaces sin vendedor comparable. Capturas comerciales y precios pueden cambiar. Repetir GET público de índice e hijos, validar bytes sin normalizar, contar nodos `channel/item` por `availability` y descripciones con los marcadores indicados. Sin acceso a Search Console, tráfico comparable, inversión, historial completo de chats ni extractos, no se puede afirmar una causa de la caída ni rentabilidad actual.

#### Camino a la meta

En paralelo con la recuperación web, reconstruir lo que se vende y lo que se pierde por WhatsApp. El equipo indica que era el canal dominante. La etiqueta [Web Admin de WooCommerce](https://woocommerce.com/document/order-attribution-tracking/) indica creación en administración. No determina cómo llegó la persona. Las cifras privadas y los registros individuales deben quedar fuera de Git y del directorio público.

**Definición.** Mes calendario de America/Bogota. COP facturados comercialmente en líneas de producto y entradas con pago acreditado, netos de descuentos y menos devoluciones en el mes de devolución. Excluir IVA, fletes cobrados, cargos financieros, órdenes internas, fallidas y anticipos pendientes de cierre. La entrada se cuenta al pagarse y se informa por separado la obligación de prestar el taller. Medir ingreso contable con finanzas aparte. Mostrar corte parcial al día y hora comparables. Devoluciones sin desglose permanecen en una cuenta de conciliación y el cierre es provisional hasta resolverlas. El KPI financiero del panel actual incluye flete, impuesto y cargos. Conservarlo como control y publicar una conciliación explicada entre ambos.

**Cómo probar que la caída existe.** Pedir 12–24 meses de pagos, transferencias y entradas por día, monto, canal y estado, junto con semanas disponibles de sesiones, chats, importe de pauta, horarios y stock. Comparar 28 días completos con 28 previos y mismo tramo interanual, por día hábil, festivos, eventos, cierre de tienda y cobertura de canal. Recalcular excluyendo los tres pedidos de mayor valor de cada ventana como sensibilidad. Conservar el total real. En cada explicación indicar tamaño de muestra, cobertura, cambio en pesos, contraejemplo y dato faltante. Un mes con cero de referencia o registro incompleto no prueba estabilidad ni pérdida de clientes.

| Hipótesis en orden de investigación | Prueba discriminante | Acción condicional |
|---|---|---|
| Cambió el registro manual | Cuadrar extracto, caja, cobros fuera de Woo y pagos asociados a chat por referencia verificable. Medir la fracción registrada cada mes | Si el banco es estable y Woo cae, corregir cobertura antes de presupuestar captación |
| Llegan menos oportunidades | Conversaciones nuevas por día de atención, impresiones/clics no de marca, visitas por campaña, inversión y consultas por sede | Si cae la entrada pero no el cierre, recuperar canal con contenido, enlaces por origen y campañas pequeñas |
| Se enfrían las conversaciones | Misma intención, horario y stock, tiempo p50/p90 a primera respuesta útil, sin respuesta, cotizadas y pagadas en 7 días | Medir efecto de respuesta asistida y enlace recuperable. Revisar una muestra sin venta, no solo casos resueltos |
| Faltan referencias deseadas | Días sin stock ponderados por demanda previa, consultas no atendidas, alternativas rechazadas, búsquedas vacías | Reponer según plazo, caja y demanda. Pausar pauta agotada. Comparar ventanas con disponibilidad equivalente |
| Se pierde la compra en móvil | Sesión válida → ficha → carrito → envío → inicio de pago → aprobación, por dispositivo/zona. Separar fallo técnico, rechazo y abandono | Reproducir la etapa concreta. Probar total entregado antes de capturar datos y recuperación tras fallo |
| Cambia la frecuencia o el ticket | Nuevos frente a conocidos, comprador repetido en cohortes maduras, mediana y cesta por categoría. Separar talleres, descuentos y compras extraordinarias | Probar reposición a tiempo o selección corta. Si hay pocos casos ampliar la ventana y registrar incertidumbre |
| Baja la rentabilidad aunque suben ventas | Contribución por referencia, zona, canal y taller frente a compra, comisiones, flete, pauta, devoluciones y descuentos | Ajustar mezcla, precio o logística. Frenar el gasto si el margen incremental es negativo |

**Escenario que cierra en COP 20 millones.** Todas las conversiones, precios y aforos siguientes son supuestos de planificación, no resultados históricos ni tarifas vigentes. Promedios ya netos de descuentos y devoluciones. Clasificar cada línea una vez. En una orden mixta solo las líneas de producto entran en los tres primeros renglones.

| Cierre primario de producto o entrada | Volumen de oportunidades supuesto por mes | Resultado | Neto unitario | Neto mensual |
|---|---|---:|---:|---:|
| Web autónoma, sin venta asistida | 2.500 sesiones elegibles × 2 % | 50 cestas | 180.000 | 9.000.000 |
| Venta asistida por conversación, aunque pague en web | 150 episodios calificados × 20 % | 30 cestas | 180.000 | 5.400.000 |
| Showroom y otros cierres presenciales | 40 oportunidades presenciales × 50 % | 20 cestas | 180.000 | 3.600.000 |
| Entradas de talleres, cualquier canal | 2 fechas × 10 plazas efectivamente pagadas | 20 plazas | 100.000 | 2.000.000 |
| **Total** | **100 cestas de producto y 20 entradas** | | | **20.000.000** |

Un pedido con dos entradas y crema es un pedido, una cesta y dos plazas. El cupón de un taller, la campaña, la recompra y la asistencia del bot son atributos, no sumandos. El canal de cierre de producto se registra al crear la cesta aprobada. Ante conflictos usar la prueba de cierre presencial, luego una cotización conversacional aceptada y finalmente checkout web directo. Sin evidencia, conservar «desconocido» y mostrarlo en el total. Los contactos de un canal se deduplican por oportunidad y no se suman como personas únicas entre canales.

- **Escalones para revisar, sin promesa de fecha.** Con la misma mezcla, 25 cestas y 5 entradas dan 5 millones, 50 y 10 dan 10 millones, 75 y 15 dan 15 millones, 100 y 20 dan 20 millones. Sustituir precio, cupo y tasa de cierre por resultados medidos. Con 2 millones en entradas y ticket de 150.000 se necesitan 120 cestas. Sin entradas, a 180.000 se necesitan 112. Si la web convierte al 1 % hacen falta 5.000 sesiones para sus 50 ventas. Si el chat cierra al 10 % hacen falta 300 oportunidades para sus 30.
- **Chequeo de caja.** Antes de ampliar, convertir la meta en unidades por referencia, inventario disponible por sede, costo de reposición, adelanto exigido, plazo de importación y capital recuperable por semana. Si la caja no alcanza, elegir las referencias con mayor contribución esperada por peso comprometido y limitar la exposición. No vender inventario futuro como disponible.
- **Precio de adquisición.** Contribución antes de adquisición = venta neta − mercancía puesta en bodega − empaque − comisión − flete asumido neto − costo variable de devolución y de atención. Talleres descuentan kit, local, facilitación y otros costos propios una vez. Descontar pauta y automatización una sola vez en el nivel adecuado. CAC máximo de primera compra = contribución antes de adquisición por cliente nuevo − aporte mínimo que dirección decide conservar. Ejemplo hipotético, cesta de 180.000, margen previo del 25 % y reserva de 20.000 dejan 25.000 como techo. Diez clientes nuevos adicionales admitirían 250.000 como máximo. Si el costo o la incrementalidad son desconocidos, no escalar.
- **Equilibrio del taller.** Mínimo de plazas = redondear hacia arriba costos fijos de la fecha divididos entre precio neto por plaza menos costo variable por asistente. Si el denominador es cero o negativo, cambiar la propuesta. No financiar el evento con compras posteriores hipotéticas.

**Primeras pruebas comerciales.** Iniciar con publicaciones orgánicas y enlaces medibles, sin pauta adicional hasta conciliar. Registrar audiencia, fechas, costo, variantes, métrica principal, control y criterio de parada antes de exponer. Los mínimos de tiempo orientan operación, no significación estadística.

| Prueba | Tratamiento frente a control | Decisión |
|---|---|---|
| Descubrimiento, semanas 1–2 | Dos páginas de intención con artículos disponibles, seis piezas cortas demostrativas y enlaces propios de Instagram, Creators y perfil local. Comparar con enlaces genéricos contemporáneos | Clic útil, sesión y contribución por visita. Distinguir demanda de marca y nueva. Retirar enlaces a agotados |
| Chat, semanas 2–4 | Alternar por asignación estable el cierre habitual y una selección editable con total por ciudad y pago recuperable. Atención humana en ambos | Margen por oportunidad a 7 días, tiempos y quejas. Descontar ventas desplazadas de otros canales |
| Cesta, semanas 3–6 | Comparar producto individual con opción de dos pasos, sin añadir automáticamente y manteniendo el mismo umbral de envío | Margen por visita y pedidos pagados. Cancelar si suben errores, devoluciones o flete por encima del aporte |
| Taller y reposición, siguiente cohorte | QR identificable en la sesión y recordatorio solicitado frente a atención ordinaria con las mismas condiciones comerciales | Margen por asistente y segunda compra a 30/60/90 días con cohortes maduras. Separar descuento, costo del evento y canibalización |
| Pauta, tras validar costo y stock | Un conjunto de anuncios de alta intención frente a reserva sin exposición, presupuesto limitado por CAC y caja, enlaces por campaña, sin pujas por agotados | Pausar al tope fijado o al primer problema de datos, compra o stock. Solo ampliar con aporte incremental positivo después de costos |

En la primera semana revisar diez oportunidades ganadas y diez perdidas o inconclusas, si existen. Para el diagnóstico cuantitativo seleccionar consecutivamente todas las elegibles del periodo, sin equilibrar artificialmente resultados. Evitar pruebas simultáneas sobre la misma audiencia. Con poco volumen, acumular semanas, mostrar numeradores y denominadores, incertidumbre y sesgos. Si la evidencia no permite distinguir mejora de azar, mantener el control y etiquetar «inconcluso».

#### Infraestructura y datos

**Decisión inicial.** Mantener WordPress, WooCommerce, PHP y MySQL. Extender el panel BSC. Aislar el almacén en una base MySQL lógica separada, con un proceso PHP CLI del servidor que escribe por lotes y un lector de agregados sin permiso de escritura. Usar la misma máquina si supera la prueba de capacidad. Si el hosting no permite una segunda base y cuentas independientes, evaluar MySQL externo con TLS. Las ventas siguen funcionando aunque falle el almacén. Un almacén histórico nunca decide disponibilidad, autorización, pago o despacho en tiempo real.

```text
Woo + showroom + talleres + eventos verificados de Wompi
       |  lector Woo por páginas y cola de cambios con relectura
       v
Preparación privada -> controles -> hechos y dimensiones -> cortes publicados
       ^                                  |                      |
Costos, pauta, logística, chat mínimo     |                      v
       |                                  |              Panel BSC y alertas
       +--- conciliación y correcciones --+
Operación en vivo -> reglas y permisos -> cola -> conector -> acuse o revisión
```

- **Hoy.** Inventariar versión de PHP/MySQL, cron de sistema, PHP-FPM, RAM, disco, permisos, correo, cola y respaldo. Probar primero en staging cerrado con datos sintéticos y claves de prueba. Iniciar con un proceso para analítica, lotes de 100 y uno de mensajería con prioridad independiente. Reutilizar la cola de chat y sus reintentos. No disparar procesamiento por cada visita ni bloquear un cobro esperando IA.
- **Costos.** Usar capacidad instalada si las pruebas pasan. Como referencia, [DigitalOcean Basic](https://www.digitalocean.com/pricing/droplets) publica USD 24/mes por 2 vCPU, 4 GiB y 80 GiB para aislar trabajos si hace falta. Con respaldo semanal porcentual del 20 % serían USD 28,80 antes de impuestos. Es una referencia de servidor, sin gestión, mensajería, mantenimiento ni garantía de suficiencia. Cotizar precio local y registrar IA, WhatsApp, correo, operador, monitoreo, desarrollo y horas de soporte por separado. Presupuesto mensual adicional propuesto de COP 100.000 para el piloto técnico, a validar antes de gastar. Si no cabe, reducir alcance. Pauta y flete se controlan aparte.
- **Crecimiento.** Separar el trabajador si el checkout p95 empeora más del 10 % con diez conversaciones, si el corte incumple dos veces el horario o si la cola se estanca. Medir bloqueo SQL antes de sumar Redis o máquinas. Evaluar un motor analítico administrado cuando la ventana de carga, el historial o varios consumidores lo requieran. Ninguna fase exige Next, Laravel, Rust, GPU, Kafka ni un modelo entrenado.
- **Continuidad.** Despliegues con indicadores independientes por función, copia externa cifrada, prueba mensual de restauración y registro de accesos. Objetivos iniciales a ensayar para datos analíticos, pérdida máxima 24 h y recuperación en 4 h mediante reconstrucción. Caja y pedidos exigen un plan operativo específico, conciliación con proveedor y continuidad manual. Retención por fuente y finalidad aprobada antes de importar. Sin datos de clientes en Git, sitios públicos, logs, capturas o informes abiertos.

**Contrato mínimo propuesto.** Usar adaptadores Woo compatibles con HPOS y evitar consultas encadenadas en páginas públicas. Tipos monetarios exactos en unidades menores con moneda y escala explícitas. Wompi aporta centavos, convertir una vez. Fecha de evento UTC, fecha de origen, llegada y día comercial de Bogotá. Identificadores estables internos bajo control de acceso y claves opacas distintas por finalidad en proyecciones. Registrar versión de cálculo y marca de frescura. Una reejecución no debe crear otra venta.

| Entidad | Granularidad y clave lógica | Origen y regla |
|---|---|---|
| `load_run`, `watermark`, `reject` | Una ejecución por fuente, intervalo y versión, con último par fecha de modificación e ID confirmado | Contar leídos, aceptados, excluidos, montos y motivo. Avanzar tras conciliación y publicar atómicamente |
| `dim_sku`, `dim_channel`, `dim_date` | Producto y variante por vigencia, canal clasificado y día comercial | Diferenciar método de pago, origen, asistencia y cierre. Soportar artículos retirados. Invitada sin identificación queda sin vínculo |
| `fact_money` | Un movimiento de caja por fuente, tipo e identificador de pago, abono o devolución | Pagar o devolver una vez. Movimiento parcial separado del cierre comercial. Enlace a la orden, sin sumar pedido en cada línea |
| `fact_line` | Un movimiento comercial por orden, línea y evento de reconocimiento o devolución | Tipo producto/entrada, cantidad, neto, descuento incluido, costo vigente y estado de asignación. Devolución manual sin línea queda por asignar |
| `fact_stock_day`, `cost_version` | Fecha, variante y ubicación para stock. Referencia, lote y vigencia para costo | Bodega, tienda, reservas y encargos por separado. Faltante histórico queda nulo. Versionar correcciones |
| `fact_workshop`, `fact_fulfillment` | Fecha de taller y plaza, o paquete y evento de entrega | Asistencia, kit y costos propios. Una guía puede tener muchos eventos. No volver a sumar la venta |
| `fact_session_event`, `fact_episode`, `fact_spend` | Evento deduplicado, oportunidad por episodio, gasto por plataforma/campaña/día/moneda | Adaptar [boceto BI](docs/chat-bsc/analitica.sql) y [contrato de chat](docs/chat-bsc/ANALITICA.md). La asignación de crédito no crea otro pago. Señales de texto se reducen a categorías autorizadas |
| `mart_daily`, `mart_funnel`, `mart_margin`, `mart_retention` | Corte agregado versionado por día y dimensión compatible | Mostrar cobertura, desconocidos, tamaño de cohorte y último corte válido. No cruzar hechos sin preagrupar a la misma clave |

**Cadencia inicial.** Eventos operativos con cola y conciliación inmediata cuando proceda. Cambios analíticos cada 15 minutos si el alojamiento lo soporta, solapamiento de 72 h, repaso de 90 días cada noche y reconstrucción mensual desde origen, incluyendo devoluciones tardías de ventas antiguas. Guardar stock al fin de día y distinguir el primer corte de cualquier reconstrucción. A las 03:15 ya está previsto el cálculo legado. Coordinar el nuevo corte o sustituir ese horario después de dos cierres equivalentes, sin ejecutar dos cargas pesadas a la vez. Límite propuesto de publicación 06:00 local. Ante error, conservar el último corte y avisar.

La [exportación histórica existente](docs/analisis-comercial.md) permite un diagnóstico inicial. `wp bsc-business mine` cambia claves por ejecución y omite el identificador estable de cada devolución. Usar una sola extracción para exploración autorizada, nunca concatenar extracciones como mecanismo incremental. [El lector](plugins/bsc-business/store.php) clasifica canal grueso. Ampliar el adaptador interno para hechos durables y conservar el aislamiento del archivo de salida.

#### Historial de WhatsApp

WhatsApp Web es un cliente vinculado. Revisar en el teléfono principal si figura WhatsApp Messenger o WhatsApp Business y si alguien administra un proveedor o CRM. Identificar antes quién responde, dispositivos, etiquetas y horario. Mantener activo el número actual. Elegir una vía según la evidencia.

1. **Aplicación.** [Android](https://faq.whatsapp.com/1180414079177245/?cms_platform=android&locale=es_LA), abrir el chat, menú, Más, Exportar chat. [iPhone](https://faq.whatsapp.com/1180414079177245/?cms_platform=iphone&locale=es_LA), nombre del contacto y Exportar chat. Seleccionar sin multimedia y guardar localmente. Exportación por chat, con cobertura a verificar por fechas. No intentar descifrar respaldos, extraer sesiones o automatizar WhatsApp Web.
2. **CRM o proveedor existente.** Solicitar su exportación autorizada de oportunidades y metadatos por fecha con definiciones de estado y cobertura. Preferir agregados. Confirmar que el histórico está allí antes de cambiar proveedor.
3. **Coexistencia.** [Meta documenta](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users/) sincronización opcional de hasta seis meses de conversaciones individuales de WhatsApp Business App al incorporar una cuenta elegible mediante un proveedor compatible. Requiere autorización, integración del historial y atender la ventana de 24 h tras incorporación. Grupos excluidos, posibles cambios en difusión y dispositivos. Verificar requisitos, continuidad y tarifas por separado. No conectar producción para resolver el diagnóstico histórico.

**Piloto privado.** Acordar autorización, finalidad y borrado con el responsable de datos. Solo conversaciones de venta individuales, un TXT UTF-8 por conversación sin duplicar intervalos, nunca grupos, comprobantes, audios, bases ni fotos. Descomprimir localmente si es necesario. Guardar fuera de `app/public`, Git y carpetas sincronizadas. Crear en esa carpeta privada `equipo.txt` con el nombre exacto de la tienda tal como aparece en las exportaciones, un alias propio por línea. Con Node instalado, desde la raíz del tema en PowerShell, sustituir la ruta por la carpeta privada. Para fechas mes/día usar `mdy`.

```powershell
node tools/bsc-wa-resumen.cjs "$HOME\BSC-privado\chats" dmy
```

El resultado en consola agrega por mes del teléfono, sin mensajes, nombres, teléfonos ni nombres de archivos. Compartir solo el resumen revisado. No publicar los TXT. Validar primero cinco archivos conocidos y confirmar que día y mes corresponden al formato seleccionado. El cálculo agrupa consultas separadas por más de 24 horas de silencio y mide el tiempo desde la primera entrada de cliente hasta la primera réplica registrada dentro de 24 horas. Cuenta también respuestas automáticas. Una exportación truncada puede ocultar una respuesta.

El resumen omite meses con menos de cinco archivos válidos. Un valor nulo de tiempo o tema indica menos de cinco archivos con esa señal. Descarta duplicados exactos normalizados y archivos sin dos interlocutores distinguibles, incluidos hilos sin ninguna respuesta de la tienda. **Esa exclusión sesga las demoras a la baja.** Contar por separado, con revisión local, los contactos que jamás se respondieron. No usar el resultado para estimar abandono total, clientes únicos o ventas. Los temas se detectan por palabras y pueden solaparse. Eliminar exportaciones repetidas o solapadas manualmente. Comparar periodos con la misma selección y horas cubiertas. Si cambia la cobertura, registrar incertidumbre.

Para la revisión local, clasificar oportunidad como consulta, cotización, enlace ofrecido, pago confirmado por fuente válida, perdida con motivo declarado o desconocida. Señalar por separado demora, stock, precio final, flete, confianza o fallo de pago. Conservar solo conteos por periodo en el informe. Una mención de pago no prueba una venta. Confirmarla dentro del sistema autorizado mediante una referencia comprobable. Ningún texto se usa para entrenar el bot.

#### Tickets de implementación

Cada ficha tiene un identificador estable, estado, prioridad, responsable funcional, esfuerzo orientativo en días-persona y dependencias mínimas. El guion indica que puede empezar. Los identificadores sin guion pertenecen al [tablero operativo del chat](docs/chat-bsc/plan/INDICE.md), que mantiene sus requisitos transitivos. Por ejemplo, `BI-01` corresponde al diagnóstico comercial y `BI01` al trabajo interno de chat. No duplicar implementaciones. Para entregables con datos reales aplicar DW-10 y permiso por finalidad. P0 protege ventas, datos o continuidad. P1 amplía valor comprobable. P2 decide escala. El esfuerzo no incluye los tickets referenciados ni esperas de terceros.

Desde la raíz del tema, `node tools/bsc-plan.cjs barra` muestra un segmento por ticket y solo suma cierres con evidencia, `node tools/bsc-plan.cjs check` valida el grafo, `node tools/bsc-plan.cjs next` muestra qué está desbloqueado, `node tools/bsc-plan.cjs DW-01` muestra el encargo y `node docs/chat-bsc/plan/tablero.cjs next --objetivo=FIN01` mantiene el trabajo del chat. Marcar `[x]` solo con evidencia saneada en una línea adicional `- Evidencia · …` bajo la ficha, autor de revisión y fecha. Las dependencias se leen del árbol actual. Un paso listo para desarrollo no autoriza un envío, cambio en vivo o gasto.

**Fase 1 al 22 de diciembre de 2026.** [Guía de instalación, pruebas y recuperación](docs/data-warehouse.md). Los diez tickets tienen avances locales en `MVP2`. Las pruebas en MySQL 8 con WooCommerce clásico y HPOS usan pedidos sintéticos. `node tools/bsc-plan.cjs progress` muestra las comprobaciones por ficha. Mantener las casillas abiertas hasta verificar los criterios de aceptación y las dependencias. Validar primero el soporte de transferencia de DW-01 y el servidor de DW-02. Antes de cargar pedidos reales en DW-08 aprobar los controles de DW-10. No hay cron ni esquema de producción activados por este cambio.

<!-- bsc-plan:start -->

##### Fase 0 · Recuperación de la venta web

###### WEB-04 · Detectar y resolver fallos al abrir Wompi en móvil

- [ ] P0 · Pagos y QA · 1–2 d · Depende de -
- En `inc/payments/wompi-compat.php` instrumentar carga, apertura, espera, error, cierre, retorno y confirmación. Mostrar progreso, error comprensible y reintento sobre el pedido válido. Probar el enlace desde Instagram, Safari en iPhone y Chrome en Android, con y sin permiso de Meta. Comprobar que la recarga de `bsc_meta_view` preserve el pago y el carrito.
- **Aceptación.** En ensayo reproducir script ausente, excepción, red lenta, cierre y retorno tardío. El botón siempre responde. Reintentar no duplica orden, reserva ni cobro. Adjuntar matriz por dispositivo y resultado del proveedor, sin claves ni datos personales. Documentar la alternativa de abrir en navegador externo. Separar pruebas simuladas de evidencia en el entorno de pruebas del proveedor. Registrar dispositivo físico, navegador integrado de Instagram, red, resultado WooCommerce y resultado Wompi. Un intento vencido por sí solo no prueba un fallo del widget.
- Avance · 2026-12-29 · Se comprobaron nueve transacciones en Wompi Sandbox para ocho pedidos sintéticos con WooCommerce HPOS. Nequi, PSE y tarjeta aprobaron y rechazaron. Se verificaron también error, reintento del mismo pedido, pago sin retorno y anulación de tarjeta. El reintento conservó un único descuento. Se corrigió y volvió a probar con el proveedor el primer retorno PSE ya rechazado. Pasaron 121 controles de conciliación y 11 del widget. Los avisos duplicados se firmaron localmente con lecturas de Sandbox. Falta la entrega del proveedor a una URL de ensayo y la matriz en teléfonos físicos e Instagram. Ver docs/ensayo-ventas-2026-12-29.md. Se repitieron en el candidato la entrada al checkout, la selección de Wompi, 121 controles de conciliación y 26 con WooCommerce interceptado. Sin nuevas transacciones. El registro de entregas del proveedor y las pruebas físicas quedan pendientes. El lote aislado de 18 archivos de pago superó 26 comprobaciones de WooCommerce en PHP 8.3. Se usó transporte simulado, sin agregar transacciones a la matriz histórica de Sandbox. Nueva regresión en ensayo. Una respuesta PENDING tardía de la misma transacción ya finalizada no vuelve a bloquear el reintento. La marca pendiente verificada protege la reserva ante el vencimiento automático por el período de conciliación. El cierre sin ID ofrece consulta de estado. Se validaron 150 comprobaciones de conciliación, 32 de integración con HPOS y 13 pruebas del widget con tráfico interceptado.
- Bloqueo · Acceso · Se necesita la URL HTTPS exclusiva de Sandbox y el registro de entregas del panel de Wompi. Faltan también las pruebas en teléfonos físicos.

###### MED-01 · Identificar y recuperar el flujo GA4 de BSC

- [ ] P0 · Dirección y analítica · 1 d · Depende de -
- Buscar `G-KL5BEXGM8Q` en las propiedades autorizadas y cotejar dominio, cuenta, propiedad, flujo, zona de Bogotá, moneda COP e histórico. Revisar BSC → Configuración y la precedencia de `BSC_GA4_MEASUREMENT_ID` sobre la opción de WordPress. Si falta acceso, seguir [la ruta de recuperación](#recuperación-de-ventas-web).
- **Aceptación.** Registro privado de responsables, acceso de administración de BSC comprobado, acceso de respaldo y permisos mínimos del equipo. Ver una visita consentida de prueba en Tiempo real. Si se requiere migrar, documentar motivo, destino, fecha, histórico y reversión. Confirmar que se envía a un único destino previsto.
- Avance · 2026-12-29 · Acceso de lectura verificado a la cuenta, la propiedad y el flujo Web BSC. Coinciden el dominio, la zona de Bogotá, la moneda COP y la etiqueta. Conservar el histórico y evitar una propiedad duplicada. 30 dic · En el servidor se verificó que la opción de medición coincide con el flujo identificado y no está reemplazada por una constante. 30 dic · Se comprobó el acceso al panel de Tiempo real. La sesión disponible no tiene permiso para gestionar usuarios de la cuenta. No se modificaron los permisos ni las preferencias de consentimiento.
- Bloqueo · Acceso · Confirmar responsable de administración y respaldo de la cuenta de BSC, y verificar una visita de prueba con consentimiento en Tiempo real.

###### MED-06 · Corregir compras e ingresos del panel de Conversión

- [x] P0 · WooCommerce y datos · 1–2 d · Depende de -
- Corregir el uso de `woocommerce_checkout_order_processed` como venta en la versión publicada. Revisar `inc/analytics/metrics.php`, `inc/analytics/orders.php` y `plugins/bsc-growth/classes/class-bsc-growth-conversion.php`. Separar creados, pagados, enviados y reembolsados. Mostrar qué fecha usa cada vista y si incluye transporte e impuestos. Recalcular el histórico verificable sin reenviar compras a terceros.
- **Aceptación.** Un pendiente que vence y un fallo generan cero ventas. Un aprobado con dos avisos cuenta una vez. Una devolución parcial descuenta su importe una vez. Repetir la conciliación privada de 7 y 30 días. Identificar pedidos sin evidencia. La ruta directa al checkout no divide por vistas de una página de carrito omitida. Distinguir la foto actual de carritos del periodo seleccionado.
- Evidencia · 2026-12-30 · Se validó el panel interno con pedidos creados, cobros por fecha de pago, reembolsos por fecha de devolución y carritos como foto actual. El corte por canal pasa 41 pruebas, incluidos pendiente, vencimiento, fallo y devolución parcial. Pasan la verificación repetida y la exclusión de Sandbox en WooCommerce. Con BSC MCP 1.2 se conciliaron, en UTC−05, los cortes privados de 7 y 30 días al 28 de diciembre. Los pagos web coinciden con las aprobaciones verificables. Todas las páginas respondieron. Se separaron pedidos sin ID y rechazos, sin reenviar eventos. El alcance se limita a transacciones vinculadas a pedidos. Los cobros sin referencia, pagos externos y la liquidación requieren el extracto en DW-01.

###### MED-02 · Ofrecer y respetar la elección de cookies en móvil

- [x] P0 · Frontend y privacidad · 1–2 d · Depende de -
- Ajustar `js/analytics.js`, `inc/analytics/consent.php` y el SCSS del aviso. Mostrar al entrar un aviso compacto con aceptar, rechazar y personalizar. Mantener Analytics y publicidad de Meta independientes y revocables desde el pie. Evitar superponer búsqueda, compra y pago.
- **Aceptación.** En 360, 390, 768 y 1440 px comprobar primera visita, rechazo, solo GA4, solo Meta, ambos y revocación. Probar caché fría y caliente, navegación atrás y dos pestañas. Ningún evento opcional sin su permiso, tampoco por servidor. Sin bucles, doble visita, pérdida de parámetros de campaña o cambios de cantidades.
- Avance · 2026-12-29 · El panel en MVP2 respeta las cuatro combinaciones de GA4 y Meta con caché fría y caliente. Se comprobó la navegación Atrás, dos pestañas, rechazo, autorización separada, revocación, permanencia de parámetros de campaña, interrupción de atribución y ausencia de compras de prueba en la analítica. Los casos de cantidad y retorno del checkout permanecen cubiertos por las regresiones de la bolsa. Las entregas a cuentas externas tienen tickets separados.
- Evidencia · 2026-12-29 · 80 casos de consent-commerce.spec.js y 8 recorridos de atribución nativa sobre WooCommerce a 360, 390, 768 y 1440 px en Chromium y WebKit. También pasaron 16 casos de atribución por servidor, 39 de la integración GA4 y las pruebas de Meta con transporte interceptado.

###### MED-05 · Comprobar Meta Pixel y compras de servidor

- [ ] P0 · Marketing y backend · 1–2 d · Depende de -
- Confirmar con el administrador del negocio el conjunto de datos `2354676272039459`, cuenta publicitaria, catálogo conectado y permisos de Meta para WooCommerce. Revisar eventos de prueba, diagnósticos, coincidencia de identificadores de catálogo y la tarea `bsc_meta_send_wompi_purchase`. Probar además búsqueda, pago y revocación.
- **Aceptación.** Con publicidad autorizada, comprobar una compra Wompi aprobada con el mismo `event_id` en Pixel y CAPI, una compra deduplicada en Meta, importe y COP correctos. Probar también aprobación sin regreso del navegador, fallo, caducidad y reintento. Sin compra en caso de rechazo de permiso o pago sin confirmar.
- Avance · 2026-12-29 · Cuatro eventos de navegador respondieron 200 en móvil. La cola consultada no devolvió elementos y Meta pidió iniciar sesión. En MVP2 la compra consentida se encola al verificarse. Para no compartir la clave del pedido con Pixel, se reserva su evento de navegador para la próxima página apta del mismo comprador durante 30 minutos. Sin otra visita queda solo el envío de servidor. tests/meta-wompi-purchase.php verifica el identificador compartido, la revocación, cambios de entorno y fallos del complemento con dobles locales. Pendientes recepción y deduplicación real en Meta. Meta excluye nuevas compras de pedidos con anulación verificada, incluso cuando la aprobación ya quedó guardada. Pasó la prueba de Purchase con transporte interceptado. Falta validar recepción y deduplicación en el Administrador de eventos.
- Bloqueo · Acceso · Falta el Administrador de eventos de Meta para comprobar recepción de Purchase y deduplicación con CAPI.

###### MED-03 · Transmitir eventos de comercio a GA4 desde el navegador

- [ ] P0 · Frontend y analítica · 1–2 d · Depende de MED-01, MED-02
- Revisar `js/analytics.js` e `inc/analytics/ga4.php`. Conservar un solo emisor para cada evento. Probar `view_item_list`, `select_item`, `view_item`, `add_to_cart`, `remove_from_cart`, `view_cart` si se muestra la bolsa, `begin_checkout`, `add_shipping_info` y `add_payment_info` incluso con un único método. No incluir datos de formulario, claves de pedido ni URL privadas.
- **Aceptación.** Verificar [DebugView](https://developers.google.com/analytics/devguides/collection/ga4/validate-ecommerce) y solicitudes de red con solo analítica y con ambos permisos. Comparar artículos realmente visibles, cantidades, precio, descuentos y moneda. Sin duplicados al recalcular envío. Repetir en página cacheada, entrada directa, búsqueda y checkout vacío. Acreditar por separado la continuidad de campaña y sesión con retorno de Wompi. Comprobar en el destino que una interacción real produce un único evento con la presentación elegida.
- Avance · 2026-12-29 · En producción faltaban eventos de comercio. MVP2 registra altas y bajas tras la respuesta de WooCommerce y distingue nuevas búsquedas en la misma ruta. Se observaron view_item_list, select_item, add_to_cart, remove_from_cart, begin_checkout, add_shipping_info y add_payment_info con colector simulado. En 360, 390 y 1440 px se calculó una tarifa real local y se simuló el aviso de éxito del formulario sin enviar pedido. Pasan 25 pruebas de checkout-analytics.spec.js, incluidos Wompi único, recálculo, bolsa vacía, rechazo y etiquetas caídas. Se comprobaron además parámetros de campaña y el clic a WhatsApp con datos ficticios y sin abrir enlaces externos. En Local, al ordenar Skin Care cambiaban 22 de 24 productos y GA4 seguía usando la lista anterior. Se corrigió la lista, el precio y la posición del clic al filtrar, también al aceptar o retirar el permiso. La categoría genérica dejó de desplazar categorías reales. Se verificaron 35 recorridos de catálogo con Chromium y WebKit. Pendientes DebugView y solicitudes del destino real. Prueba interceptada de nueve eventos en orden, incluidos selección, bolsa, checkout y compra. Se suprimen recargas y se distingue otro intento tras 30 minutos de inactividad del checkout. checkout_error excluye textos, campos y credenciales.
- Bloqueo · Validación · Falta verificar en DebugView la recepción de parámetros por la propiedad de ensayo y después comprobar la versión publicada.

###### MED-04 · Validar compras y devoluciones de GA4 por servidor

- [ ] P0 · Backend y operaciones · 1–2 d · Depende de MED-01, MED-02
- Seguir [DEPLOYMENT.md](DEPLOYMENT.md#pagos-y-reembolsos-de-ga4) para verificar o provisionar el secreto del flujo en el servidor, sin registrarlo en Git, cliente o logs. Revisar `inc/analytics/ga4-delivery.php`, cron, cola y alertas. Probar consentimiento conservado y revocado, atribución de sesión, retornos privados y pagos sin retorno.
- **Aceptación.** Pasar la [validación del protocolo](https://developers.google.com/analytics/devguides/collection/protocol/ga4/validating-events) y comprobar por separado recepción en la propiedad de ensayo. Una aprobación produce un solo `purchase` por `transaction_id`, con artículos, valor, transporte, impuestos y COP. Verificar `refund` parcial y total en casos separados. Un timeout no duplica ingresos ni devoluciones. Fallo de analítica no bloquea caja.
- Avance · 2026-12-29 · Pasan 39 casos en tests/ga4-commerce-integration.php con WooCommerce local y colector interceptado. Se excluyen pruebas de Wompi y ventas ajenas a la web. La devolución espera la aceptación de la venta inicial y se fecha por separado. Se probaron devolución parcial, total, tardía y anterior al envío de la compra, respuesta perdida, deduplicación y revocación. Dos tonos al mismo precio se registraban como la misma opción al iniciar el pago. La bolsa, el checkout y el cobro conservan la referencia seleccionada. Si WooCommerce omite esa referencia en el reembolso se obtiene de la línea original del pedido. Falta verificar el secreto, la propiedad y la recepción en Google. El módulo aún no está publicado. El informe separa respuestas 2xx de estados inciertos y ausencia de contexto. Validar la recepción por transacción en GA4 antes de conciliar.
- Bloqueo · Acceso · Falta verificar la configuración de Measurement Protocol en el servidor y la llegada de pagos y devoluciones a la propiedad.

###### CAP-06 · Recuperar Search Console y medir búsquedas orgánicas

- [x] P0 · SEO y administración del dominio · 1 d · Depende de -
- Localizar la propiedad existente del dominio o prefijo HTTPS y sus responsables. Si falta, [verificar la propiedad](https://support.google.com/webmasters/answer/9008080?hl=es) desde una cuenta de BSC. Registrar historial de sitemaps, indexación, inspección de URL, incidencias y rendimiento por dispositivo, página y consulta.
- **Aceptación.** Acceso de BSC probado. Exportación privada de 28 días completos frente a los 28 previos con clics, impresiones, CTR y posición. Separar marca y genéricas. Si faltan datos, registrar cobertura y fecha del siguiente corte. Inspeccionar portada, categoría, segunda página y producto disponible.
- Avance · 2026-12-29 · La vinculación con GA4 permite consultar páginas y búsquedas. Existe una exportación de consultas. El comparador de docs/busquedas-google.md permite examinar períodos de 28 días.
- Evidencia · 2026-12-30 · Acceso directo comprobado a la propiedad HTTPS. Se archivaron en privado dos períodos web consecutivos de 28 días completos al 28 de diciembre. Se compararon páginas, dispositivos, marca, términos ambiguos y otras consultas. Se registró la cobertura parcial de consultas, con nuevo corte al 25 de enero. Se inspeccionaron portada, Skin Care, Tónicos página 2 y la ficha comprable de 345 Relief Cream. Se contrastaron la cobertura, las incidencias y el historial de mapas. El perfil actual no es propietario verificado. Conservar fuera del repositorio el responsable y el acceso de respaldo. La lectura posterior al reenvío sigue en CAP-01.

###### OPS-05 · Publicar correcciones web por lotes reversibles

- [ ] P0 · Release y QA · 1–2 d · Depende de OPS-06
- Preparar primero el lote de pago y el del contador. Separar consentimiento, etiquetas y SEO según sus pruebas. Comparar el SHA publicado con el candidato y revisar todo lo incluido en el PR. Trabajar en MVP2, usar HEAD separado para ensayos y seguir [el flujo de revisión](DEPLOYMENT.md). Preservar cambios ajenos y evitar incluir funcionalidades sin validar.
- **Aceptación.** Por lote registrar alcance, pruebas de regresión, copia y reversión ensayada, revisión hacia main, PHP 8.3, verificación del despliegue y SHA servido. Comprobar con caché renovada el recorrido y los indicadores afectados. Si falta acceso a un proveedor, mantener abierta su validación. Cerrar al verificar los lotes efectivamente publicados.
- Avance · 2026-12-30 · Los PR 76, 77, 100, 101, 106 y 107 se fusionaron. El [verificador](https://github.com/jlmayorgaco/wp-bsc-theme-v2/actions/runs/52684367217) pasó. El marcador del sitio y main coinciden en 095db17 en este corte. Portada y tienda con caché pública, bolsa y checkout con respuestas privadas. La revisión anterior del desfase consta en [BSC-01](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/79). [Ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · OPS-06 entrega los dos archivos de ejecución del lote de catálogo y la prueba de reversión sobre el árbol publicado. 30 dic · [Segundo ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · El candidato d7c71fa añade dos plantillas. Se aplicaron, revirtieron y reaplicaron los cuatro archivos de ejecución de #218 sobre la base publicada. Pasaron los dos navegadores y se conservaron pedidos y configuración.
- Bloqueo · Publicación · Revisar el alcance del PR y comprobar el SHA y el recorrido público después de una publicación autorizada.

###### OPS-06 · Preparar una versión de ensayo compatible con producción

- [x] P0 · Ingeniería y alojamiento · 2–4 d · Depende de -
- Reconstruir en un HEAD separado el alcance de cada lote contra main. Revisar archivos ausentes, dependencias y cambios previos, versiones de WooCommerce y PHP, caché, cron y datos de prueba. Reproducir la configuración sin contactos, cobros reales ni datos personales. Entregar a OPS-05 el candidato y la lista exacta de cambios.
- **Aceptación.** Comparar SHA de origen y destino y separar cambios ajenos. Cada lote aplica y revierte en ensayo, pasa PHP 8.3 y permite entrar, filtrar, agregar y llegar al pago. Comprobar que restaura configuración y respeta pedidos nuevos. Una diferencia sin resolver excluye el lote afectado.
- Avance · 2026-12-30 · Se ensayó la reversión de los lotes aislados sobre WooCommerce 11.1.2 y PHP 8.3, conservando pedidos, intentos, opciones y un pedido posterior. La [intervención de alojamiento](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/79) documenta copia de archivos y base, realineación de árboles idénticos y corrección de permisos. El administrador público autenticado indica WooCommerce 11.3.2. El siguiente lote se revisa en HEAD separado.
- Evidencia · 2026-12-30 · [Ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · Base publicada 6af323d, base MVP2 e322f6e con el mismo árbol y candidato f03467a. Se compararon PHP web, caché y cron. Con WooCommerce 11.3.2 y PHP 8.3 se aplicó, revirtió y reaplicó el lote de catálogo. Chromium y WebKit pasaron el filtro, la bolsa y el checkout antes y después de revertir. Se conservaron configuración, pedidos, devoluciones y un pedido posterior con intento simulado. Revalidar si cambia el lote.

###### OPS-07 · Detectar caídas del recorrido de compra después de publicar

- [x] P0 · Operaciones y QA · 1–2 d · Depende de -
- Preparar una prueba móvil repetible de portada, catálogo, ficha disponible, bolsa y acceso a checkout. En producción usar lecturas de bajo volumen y controles de sesiones aisladas sin pedidos ni envíos publicitarios. Reservar los fallos inducidos y el pago simulado para ensayo. Reutilizar el monitoreo actual sin depender del almacén de datos.
- **Aceptación.** En ensayo, una página vacía con HTTP 200, un botón inactivo y un cálculo de envío fallido se distinguen de un agotado. Medir dos fallos consecutivos, un aviso interno por incidente y una recuperación. Documentar responsable, horario, procedimiento manual y criterio de reversión.
- Avance · 2026-12-29 · En el ensayo aislado se distinguieron agotado, portada vacía HTTP 200, botón inactivo, ausencia de pasarela y tarifa fallida. El monitor conservó el incidente al encontrar otro agotado y registró una alerta interna al segundo fallo y una recuperación. Procedimiento y horario propuesto en docs/ensayo-ventas-2026-12-29.md. La programación en el alojamiento se verifica en OPS-05.
- Evidencia · 2026-12-29 · Ocho recorridos con Chromium móvil y tres pruebas de transición y permisos superadas. Se comprobaron las dos entradas del registro privado sin enviar notificaciones externas.

###### MED-07 · Avisar cuando la medición pierde o duplica compras

- [ ] P1 · Analítica y operaciones · 1–2 d · Depende de MED-03, MED-04, MED-05, MED-06
- Conciliar por día y proveedor los pedidos con pago acreditado y permiso aplicable, los eventos enviados y los recibidos. Distinguir latencia, rechazo de cookies, devoluciones y compras sin retorno. Comparar agregados cuando la plataforma impida verificar una referencia individual.
- **Aceptación.** Definir tolerancia, ventana, muestra y responsable. Simular evento ausente, duplicado y retrasado. Distinguir falta de tráfico de pérdida de señal y registrar resolución. No sumar compras de GA4 y Meta ni reenviar cobros para corregir cifras.

##### Fase 0 bis · Conversión de la tienda publicada

Origen: revisión de bubblesskincare.com del 29 de diciembre de 2026 y decisiones de Dirección del mismo día. Reglas de negocio fijadas: Wompi es el único medio de pago y no se acepta contraentrega; el envío gratis se mantiene desde COP 300.000; la antigüedad que se comunica es «+8 años de experiencia». Primero se implementa y prueba en MVP2 local; VEN-12 lleva a producción lo que requiere servidor o base de datos. CAP-02 sigue cubriendo los 23 textos con `contentReference`.

###### VEN-01 · Mostrar el aviso de cookies en móvil sin tapar bolsa ni WhatsApp

- [x] P0 · Frontend y privacidad · 1 d · Depende de MED-02
- En producción el aviso solo aparece desde 768 px y GA4 no recibe visitas móviles. Partir del panel de MED-02 en `js/analytics.js` y su SCSS. Diseñar una franja compacta con el estilo de la tienda, encima de la barra inferior y sin cubrir el botón de bolsa, el de WhatsApp, el chat ni los botones de compra. No mostrarlo en pago, checkout ni pedido recibido.
- **Aceptación.** Capturas a 360, 390 y 430 px en portada, categoría y ficha con bolsa con productos y WhatsApp visibles: ninguna zona táctil queda tapada y el texto se lee completo. Aceptar, rechazar y personalizar funcionan con una mano. El aviso no vuelve tras elegir y se reabre desde «Preferencias de cookies» en el pie. Sin desplazamiento de diseño al aparecer.
- Evidencia · 2026-12-29 · Se conservaron las preferencias centradas y se retiró la salida prematura de estilos del plugin de categorías antes de las cabeceras. Nueve pruebas en Chromium táctil con un artículo en la bolsa, a 360, 390 y 430 px, en portada, categoría y ficha. Sin intersección con bolsa ni WhatsApp, sin recorte ni cambio de posición del contenido. Pasaron aceptar, rechazar, personalizar, recargar y reabrir desde el pie. Capturas en el informe privado del 29 de diciembre.

###### VEN-02 · Sacar los agotados de la vista pública

- [x] P0 · Catálogo y SEO · 1–2 d · Depende de WEB-10
- En producción 260 de 634 fichas están agotadas y aparecen en listados y en el mapa del sitio. Determinar la causa en producción (opción `woocommerce_hide_out_of_stock_items`, consultas del tema publicado y del plugin de filtros, búsqueda, portada, recomendaciones, mapa XML y feed). Retirar los agotados de listados, búsqueda, sugerencias, portada, mapa del sitio y feed. La URL directa de una ficha agotada no da 404: muestra «Agotado» con alternativas de WEB-15 y lleva `noindex, follow` mientras esté agotada.
- **Aceptación.** Con una referencia disponible, otra agotada y una variable con solo una variante agotada, comprobar listado, filtros, búsqueda, portada, mapa y feed. Al reponer stock la ficha vuelve sola a todos los listados y al índice. Registrar el conteo antes y después sin editar existencias.
- Avance · 2026-12-29 · Causa: el stock de bodega y tienda escribe `_stock_status` sin el término `outofstock`, así que la opción de WooCommerce no basta (339 diferencias en la copia local). `inc/catalog-stock-visibility.php` filtra por la meta en consultas principales, códigos cortos, relacionados y mapa del sitio, y pone `noindex, follow` en la ficha agotada. El mapa local pasó de 578 a 173 productos. La ficha agotada ofrece aviso o encargo por WhatsApp y la categoría con disponibles. El feed de Merchant Center conserva `out_of_stock`. Para agotados temporales se conserva out_of_stock en el XML de productos simples, conforme a la [recomendación de Google](https://support.google.com/merchants/answer/6324448?hl=es). Las presentaciones sin URL de compra válida se excluyen. Pendiente conciliar este criterio con la aceptación y probar en producción. 30 dic · La oferta temporal agotada comprobada estaba fuera del mapa y su ficha tenía noindex. El RSS conserva agotados temporales con estado explícito.
- Evidencia · 2026-12-30 · En [#135](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/135), dos productos desechables de Local permitieron verificar agotamiento y reposición. La oferta con presentaciones volvió con una sola opción, su enlace original y el precio esperado. Se comprobó su reaparición en el catálogo filtrado, carrusel de portada, búsqueda, recomendaciones y consulta del mapa. La referencia simple conservó su ID en el RSS y pasó de `out_of_stock` a `in_stock`. El cotejo de 519 ofertas del XML local incluye 40 presentaciones. No se editaron existencias reales.
- Decisión · 2026-12-30 · Retirar del feed de Shopping toda oferta agotada y volver a incluirla al reponer con el mismo identificador. Esta decisión sustituye el tratamiento provisional de los agotados temporales descrito arriba. Se mantienen los encargos que aún se pueden comprar.
- Evidencia · 2026-12-30 · MVP2 excluyó del XML local las 341 ofertas agotadas de las 519 originales. Quedaron 178, incluidas 40 presentaciones. Pasaron 64 comprobaciones de agotamiento, reposición y ofertas y 26 del catálogo. La vista de administración explica las omisiones y la clave de caché se renueva incluso cuando cambia directamente el estado de inventario. Se ensayó con productos de prueba, incluidas dos variaciones nativas y una matriz BSC.
- Evidencia · 2026-12-30 · Implementación de [#135](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/135) verificada en MVP2 en e0a75e0. Pasaron 159 controles de Shopping, catálogo, filtros, carrusel y búsqueda. El control de producción queda en VEN-12.

###### VEN-03 · Exigir un teléfono válido en el checkout

- [x] P0 · Checkout · 0–1 d · Depende de -
- Hacer obligatorio `billing_phone` en el formulario del tema y en la validación del servidor, sin depender solo de la opción de WooCommerce. Aceptar celular colombiano de 10 dígitos con o sin `+57` y normalizarlo. Teclado numérico y autocompletado `tel`. Mensaje de error en español junto al campo.
- **Aceptación.** Bloquea vacío, letras y longitud incorrecta tanto en el navegador como en una petición directa. Acepta `3001234567`, `300 123 4567` y `+57 300 123 4567` y guarda el mismo formato. No rompe pedidos previos sin teléfono ni el pago con Wompi.
- Evidencia · 2026-12-29 · El checkout valida el teléfono junto al campo y en servidor antes de guardar. Se rechazaron letras entre dígitos, vacíos, prefijos ajenos y longitud errónea. Se conservaron los fijos admitidos. Pasaron 32 comprobaciones de tests/checkout-fields-integration.php, cuatro perfiles de Chromium y WebKit en checkout-phone.spec.js y 26 casos de Wompi con HPOS aislado y API de Sandbox interceptada. Publicación en VEN-12.

###### VEN-04 · Corregir ciudades y textos en inglés del recorrido de compra

- [x] P0 · Checkout y contenidos · 1 d · Depende de -
- El plugin `wc-departamentos-y-ciudades-colombia` lista centros poblados como municipios; «CARTAGENA (C/MARCA)», código 25898006, aparece bajo Cundinamarca y confunde con Cartagena de Indias. Corregir desde el tema con un filtro, sin editar el plugin: nombre claro con su municipio o retirar los centros poblados que no se despachan, según decida logística. Recorrer en español carrito, checkout, Mi cuenta, correos y mensajes de WooCommerce y traducir lo que salga en inglés, empezando por «Select an option…».
- **Aceptación.** Listado de ciudades antes y después revisado por logística. Buscar «Cartagena» en cada departamento devuelve solo opciones inequívocas. Un barrido automatizado de las plantillas del recorrido no encuentra textos visibles en inglés. La tarifa de envío por zona no cambia.
- Avance · 2026-12-29 · Los centros poblados se muestran con su municipio, por ejemplo «CARTAGENA, ZIPACON (C/MARCA)», en la lista del servidor y en la del navegador. El valor guardado no cambia y los pedidos se resuelven por código. El aviso del plugin y la calculadora de envío ya dicen «Selecciona…». Pasaron las 11 pruebas de checkout-city-integration.php. Falta el barrido completo de textos en inglés y la revisión de logística.
- Evidencia · 2026-12-30 · Se confirmó la cobertura de toda Colombia y se preservaron las tarifas vigentes de Bogotá y Cundinamarca, resto del país y San Andrés y Providencia. Se conservaron los 1.273 destinos y códigos de 32 departamentos. Los 254 nombres aclarados incluyen su municipio. El barrido de 45 plantillas y 113 mensajes, las pruebas de integración de direcciones, campos, cuentas y tarifas y los recorridos en Chromium y WebKit pasaron en local. En ausencia del paquete de idioma, el tema traduce los mensajes de compra y respeta las traducciones instaladas. El primer intento móvil excedió el tiempo de navegación. La repetición en serie pasó sin ampliar el límite.

###### VEN-05 · Unificar los textos de confianza con «+8 años de experiencia»

- [x] P0 · Contenidos · 0–1 d · Depende de -
- Reemplazar «Más de 5 años» del checkout (`components/checkout/class-bsc-checkout-main-view.php`), la descripción SEO `bsc_seo_default_description` («+15 años») y cualquier otra mención en tema, páginas, correos, datos estructurados y chat. Revisar con Dirección la frase de la fundadora en `components/product-category.php` («Hace más de 15 años probé…»), que habla de su historia personal. Conservar el umbral de envío gratis en COP 300.000 en todos los textos.
- **Aceptación.** Búsqueda en código y en la base sin otra antigüedad que «+8 años», salvo la frase personal si Dirección la aprueba. Portada, ficha, checkout, FAQ y metadatos coinciden en antigüedad, envío y medios de pago.
- Avance · 2026-12-29 · El primer diagnóstico situó el cambio de la descripción SEO en VEN-12. La frase personal de la fundadora espera decisión de Dirección. 30 dic · La revisión de los archivos encontró la FAQ dañada y la banda de checkout con cinco años. Ambas plantillas se corrigieron y pasaron la prueba de renderizado. La antigüedad de la portada está en blogdescription, no en bsc_seo_default_description.
- Evidencia · 2026-12-30 · Dirección confirmó que solo la historia personal de la fundadora conserva los 15 años. FAQ, checkout y las dos fuentes de la descripción comercial usan «+8 años de experiencia» en MVP2. El filtro de presentación conserva el texto original en administración. Se comprobó el umbral de COP 300.000, se revisaron páginas, fichas y metadatos locales y se ensayó la descripción pública en WordPress local sin escribir opciones. El dato guardado en producción se corrige en VEN-12.

###### VEN-06 · Mostrar existencias y plazo de entrega en la ficha

- [x] P1 · Ficha y logística · 1–2 d · Depende de -
- Junto al botón de compra mostrar «Disponible» y, por debajo de un umbral configurable, «Quedan N». Mostrar el plazo estimado por zona («Llega en 1–2 días hábiles a Bogotá») y la hora de corte. Los rangos y el umbral se editan en BSC → Configuración y quedan ocultos mientras logística no los defina. Usar la existencia total de `BSC_Stock` y la misma tabla de zonas que el checkout.
- **Aceptación.** Producto con muchas unidades, con pocas y variable. Sin plazo configurado no se muestra ninguna promesa. El texto coincide con el checkout y con WEB-11. Sin cambios en caché que muestren existencias viejas por más de cinco minutos.
- Evidencia · 2026-12-29 · La ficha utiliza la existencia total y el umbral configurado. Se comprobó el cambio de presentación con cero, una, dos y tres unidades y el umbral desactivado en Chromium y WebKit. Ficha, bolsa y checkout comparten los rangos y la hora de corte. Sin configuración no se promete una fecha. Las pruebas incluyen agotados, virtuales y encargos. La ficha responde con revalidación obligatoria a los 300 segundos en el ensayo. La cotización por destino y los valores reales quedan en WEB-11.

###### VEN-07 · Activar reseñas y estrellas con un interruptor en BSC Admin

- [x] P1 · Ficha y administración · 2–3 d · Depende de -
- Añadir en BSC → Configuración el interruptor «Reseñas y estrellas», apagado por defecto para conservar el estado actual. Encendido: formulario solo para compradores verificados, moderación previa, estrellas en ficha y tarjetas solo cuando hay al menos una reseña aprobada, y `aggregateRating` en datos estructurados solo con reseñas reales. Apagado: no se muestran formularios, estrellas ni datos estructurados de valoración.
- **Aceptación.** Con el interruptor apagado el HTML no cambia respecto al actual. Encendido, una reseña de prueba de un comprador verificado queda pendiente, se aprueba y aparece; la de un no comprador se rechaza. Ninguna puntuación inventada, como exige CAP-10. Diseño acorde con la ficha en móvil y escritorio.
- Evidencia · 2026-12-29 · Con WooCommerce aislado pasaron 21 pruebas de reviews-integration.php. Interruptor apagado sin formulario ni aggregateRating. Encendido, comprador real de ensayo, validación de sesión y puntuación, moderación, aprobación y rechazo al no comprador. La marca de verificación depende de la evidencia individual. Se comprobó el formulario y el resultado en Chromium a 360, 390 y 1440 px. Se eliminaron los datos ficticios. No se activó en producción.

###### VEN-08 · Aligerar la portada en móvil

- [x] P1 · Frontend y rendimiento · 2–3 d · Depende de -
- En producción, con red móvil y CPU lenta, la portada tarda unos 12 s en LCP, 124 solicitudes y 2,6 MB. Servir miniaturas con `srcset` y `sizes` reales en lugar de 1536×1536, precargar solo la imagen principal, reducir Font Awesome a los íconos usados y no cargar en portada los scripts de filtros del plugin. Reutilizar `tests/storefront-performance.cjs` de WEB-07. Corregir el carrusel «Favoritos», que repite el mismo protector solar.
- **Aceptación.** Mismo perfil de red y CPU antes y después, tres repeticiones: LCP de portada menor de 4 s en laboratorio local y peso menor de 1,2 MB, sin perder íconos ni diseño en 360, 768 y 1440 px. Ningún producto repetido en un mismo carrusel.
- Evidencia · 2026-12-29 · Prueba reproducible con tests/storefront-performance.cjs y --home. Chromium a 390 px, CPU cuatro veces más lenta, 75 ms y 5 Mbps. Tres cargas en frío en la copia local con fotografías dieron LCP de 988, 900 y 1008 ms, 609.784 bytes y 49 solicitudes. En el mismo perfil la referencia pública con peticiones dinámicas bloqueadas dio 1.820.432 bytes y 124 solicitudes. Los catálogos y servidores difieren. Se comprobó una única descarga de la imagen prioritaria en 360, 768, 800, 801 y 1440 px, sin desbordamiento, filtros heredados, iconos ausentes ni duplicados en los ocho carruseles. Pasó la prueba con una selección repetida. Las métricas reales de clientes siguen en WEB-07.

###### VEN-09 · Publicar una política de cookies completa

- [ ] P1 · Legal y contenidos · 1 d · Depende de VEN-01
- Ampliar `page-cookies.php` con el estilo de las páginas legales: qué es una cookie, tabla por cookie (finalidad, proveedor, duración y si es necesaria) para WooCommerce, atribución de pedidos, Wompi, GA4 y Meta, cómo aceptar, rechazar y revocar desde el pie, transferencia a terceros, derechos según la Ley 1581 de 2012 y contacto. Corregir el enlace del pie, que en producción lleva a `/cookies/` y da 404, y enlazar la política desde el aviso.
- **Aceptación.** La tabla coincide con las cookies que realmente instala la tienda en primera visita, tras aceptar y tras rechazar. `/cookies/` responde 200 en local y tiene una fecha de actualización. Dirección revisa el texto antes de publicarlo.
- Avance · 2026-12-29 · `page-cookies.php` reescrita con tabla por cookie, revocación, transferencias y Ley 1581. La página `cookies` se crea sola con el arranque del tema y `/cookies/` responde 200 en local. Hallazgo: ni la copia local ni producción tienen política de privacidad publicada; el checkout enlaza a un borrador. Requiere datos legales de la empresa.
- Bloqueo · Decisión · Faltan los datos legales, la revisión de Dirección y la política de privacidad publicada con enlace válido.

###### VEN-10 · Medir el embudo de compra con datos completos

- [ ] P1 · Analítica · 1 d · Depende de VEN-01, MED-03
- Comprobar que con permiso se envían `view_item_list`, `view_item`, `add_to_cart`, `begin_checkout`, `add_payment_info` y `purchase` con valor en COP, y documentar cómo leer el embudo en GA4 y el informe de BSC → Conversión. Añadir al panel la proporción de pedidos pendientes y fallidos de Wompi por día para detectar rechazos.
- **Aceptación.** Un recorrido local con GA4 interceptado registra cada evento una sola vez y en orden. El panel distingue pedidos creados, pagados, fallidos y vencidos. Guía corta en esta ficha de dónde mirar cada paso.
- Avance · 2026-12-29 · [Guía de lectura](docs/medicion-shopping.md). En GA4 → Explorar, seguir de view_item_list a purchase. En BSC → Conversión, comparar pagos por fecha, estados de Wompi y recepción HTTP. Pasan 78 escenarios de navegador entre Chromium y WebKit, incluidos rechazo, recarga, errores y recorrido interceptado. El control diario se ejecuta en modo lectura con OAuth. Pendientes dependencias y recepción real.

- Evidencia · 2026-12-30 · Para #86 y #87, ejecutar `node tools/bsc-checkout-coverage.cjs AAAA-MM-DD` con las conexiones de lectura de GA4 y de la tienda. Comparar inicios, pedidos creados y pagos web, cada uno con su fecha. `checkout_errors` separa los fallos del navegador por etapa e informa si falta detalle o si excede el total. `wompi` resume resultados del servidor por fecha de creación del pedido. Una espera agotada en pantalla no acredita rechazo. Mantener los informes en privado.
- Bloqueo · Medición · Completar MED-03 y contrastar la atribución con una compra consentida después de que GA4 procese los eventos. Los cortes del 27, 29 y 30 de diciembre no devolvieron desglose de errores por etapa. El último corte era parcial.

###### VEN-11 · Pulir páginas de error y mapa del sitio

- [x] P2 · SEO y contenidos · 0–1 d · Depende de -
- Verificar que la página 404 de MVP2 sustituye a la genérica en inglés de producción. Excluir el tipo `home_slide` de `wp-sitemap.xml` y añadir la línea `Sitemap:` a robots.txt, coordinado con CAP-01. Revisar que los 66 enlaces del menú y del pie respondan 200.
- **Aceptación.** 404 en español con búsqueda y categorías. El mapa no contiene diapositivas. Recorrido automatizado de enlaces sin 404.
- Evidencia · 2026-12-29 · En el ensayo de MVP2 la página 404 ofrece búsqueda y categorías en español. El índice XML y sus tres mapas se leen sin diapositivas. El menú resuelve los términos vigentes y omite los inexistentes. Se recorrieron 27 enlaces con 14 destinos locales sin 404 y 55 destinos en producción con respuesta 200. La publicación y la validación del XML público siguen en CAP-01.

###### VEN-12 · Llevar a producción los cambios de conversión por SSH

- [ ] P0 · Operaciones · 1 d · Depende de VEN-01, VEN-02, VEN-03, VEN-04, VEN-05, OPS-06
- Con el acceso SSH que entregue Dirección: inventariar versión, PHP, caché FastCGI y cron (cierra lo pendiente de OPS-06), copia de seguridad de archivos y base, publicación por lotes reversibles según OPS-05 y purga de caché. Ajustes de base de datos que no viajan con el código: ocultar agotados, teléfono obligatorio, ID de Meta Pixel en BSC → Configuración, descripción SEO, página `cookies` y limpieza de las 23 fichas de CAP-02. Cada cambio de datos queda con su reversión escrita antes de aplicarlo.
- **Aceptación.** Antes y después del lote: portada, categoría, ficha, bolsa y checkout responden en móvil, Wompi abre y no se crea ningún pedido real. Primera visita móvil muestra el aviso y, al aceptar, GA4 recibe la visita en Tiempo real. Reversión ensayada. Sin `git push` ni cambios fuera del lote aprobado.

- Control de VEN-02 · Comparar los conteos del XML, el mapa y los listados antes y después del release. Verificar la ficha directa del agotado, las variantes parciales y la recuperación del mismo ID en la próxima reposición natural, sin editar stock. Registrar la lectura de Merchant Center en CAP-07.
- Control de VEN-05 · Guardar la descripción original de WordPress para reversión. En `blogdescription` sustituir únicamente la afirmación comercial «+15 años de experiencia» por «+8 años de experiencia». Revisar también `bsc_seo_default_description` si existe. Purgar la caché y comprobar descripción, Open Graph, Twitter, FAQ y checkout. Conservar los 15 años del testimonio personal.

##### Fase 1 · Data warehouse y conciliación

###### DW-01 · Definir ventas, caja y contrato de cierre

- [ ] P0 · Finanzas y datos · 1–2 d · Depende de -
- Versionar el diccionario en `plugins/bsc-business/` con ejemplos por producto, entrada, mixto, anticipo, flete, IVA, cupón, devolución, parcial y gratuito. Acordar qué documento acredita transferencia.
- **Aceptación.** Prueba fija con producto de 120.000 ya descontado, entrada de 80.000 y envío de 10.000. Neto 200.000, caja 210.000, un pedido. Devolver 20.000 de producto al mes siguiente resta 20.000 solo allí. El panel conserva el desglose.
- Avance · 2026-12-22 · Contrato v1 y reporte comprobados con 200.000 COP netos y 210.000 de caja. `tests/warehouse/contract.php` y `load.php` verifican el cambio de mes. Se exige abono bancario único por pago. Pendiente validación de Finanzas. El 29 de diciembre se repitieron en MySQL desechable 27 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre contrato y separación de venta y caja.
- Bloqueo · Decisión · Finanzas debe validar el contrato de caja, la evidencia de transferencia y el tratamiento del abono y la devolución.

###### DW-02 · Preparar almacén aislado y migraciones

- [ ] P0 · Infraestructura y datos · 2–3 d · Depende de DW-01
- Crear migrador CLI versionado, conexión de lotes, rol de lectura de agregados y libro de ejecuciones. Verificar recursos, backups, permisos, zona y programación en staging. Mantener inerte por defecto.
- **Aceptación.** Instalación limpia y segunda ejecución sin cambios. Simular fallo en mitad de una migración, reanudar y restaurar. El lector no escribe y la tienda compra con el almacén caído.
- Avance · 2026-12-22 · MySQL 8 local reanudó DDL interrumpido y restauró las 15 tablas. El lector no escribe ni consulta detalle. `tests/warehouse/woo.php` confirma un pago sintético con el DW caído. Faltan recursos, permisos y cron del servidor de ensayo. El 29 de diciembre se repitieron en MySQL desechable 5 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre migración interrumpida, reinicio y permisos de lector.

###### DW-03 · Extraer pedidos y movimientos verificables

- [ ] P0 · Backend y finanzas · 3–5 d · Depende de DW-02
- Extender `plugins/bsc-business/store.php` por adaptador realmente incremental, paginado con última modificación e ID. Compartir `inc/analytics/orders.php`, incorporar aprobaciones de Wompi, pagos manuales y devoluciones por ID propio. Conservar causa de exclusión.
- **Aceptación.** Dos pedidos con igual fecha, dos reembolsos iguales con ID distinto, devolución tardía, intento rechazado y notificación repetida cuadran tras tres reejecuciones. Cero dobles. Se mantienen los seudónimos rotativos de `mine`.
- Avance · 2026-12-22 · En WooCommerce se probaron pedidos clásicos y HPOS con pago y devolución posterior al cierre. `tests/warehouse/load.php` repite tres veces sin duplicados. Pendiente contrastar aprobaciones históricas tras validar DW-02. El 29 de diciembre se repitieron en MySQL desechable 9 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre pedidos, movimientos y reembolsos.

###### DW-04 · Reconocer líneas de producto y taller

- [ ] P0 · Datos y talleres · 2–3 d · Depende de DW-03
- Resolver línea original al devolver, incluyendo variante, tipo de entrada, cantidad y descuentos. Separar asistencia de venta. Guardar flete, impuesto, recargo y devolución sin desglose fuera de la suma de artículos.
- **Aceptación.** Conciliar pedido mixto con dos plazas, una crema y devolución de una plaza. Una orden, una cesta y una plaza neta. Reembolso sin líneas abre pendiente y evita declarar cierre definitivo.
- Avance · 2026-12-30 · [Ensayo de venta mixta en #147](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/147#issuecomment-8225622656). [WooCommerce](tests/warehouse/woo.php) conservó un pedido, una cesta, una plaza neta y 160.000 COP tras devolver una de dos plazas. Dos cargas consecutivas con HPOS y pedidos clásicos dieron el mismo resultado. [La conciliación](tests/warehouse/load.php) impide cerrar una devolución sin desglose. Sigue pendiente DW-03.

###### DW-05 · Unificar venta asistida, showroom y encargos

- [ ] P0 · Operación y backend · 2–4 d · Depende de DW-03
- Añadir origen declarado, cierre, asistencia y medio a `admin/bsc-showroom-page.php` y pedidos manuales. Importar libro de transferencias autorizado en staging, anular duplicados por referencia y resolver discrepancias. Vincular `includes/class-bsc-showroom-deposits.php`.
- **Aceptación.** WhatsApp pagado por enlace, venta presencial con transferencia y dos abonos generan tres cierres al completarse. El anticipo solo aparece en caja. Sin evidencia, canal desconocido. Sin pago conciliado, pendiente.
- Avance · 2026-12-22 · Pruebas de pagos mixtos, referencia única y conflicto en MySQL 8. Registro manual opcional. Pendiente contrastar extractos autorizados con los cierres reales. El 29 de diciembre se repitieron en MySQL desechable 5 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre abonos, chat y venta presencial.

###### DW-06 · Incorporar costos históricos y rentabilidad

- [ ] P0 · Compras y finanzas · 3–5 d · Depende de DW-04, DW-05
- Importar costo puesto en bodega por lote y vigencia, empaque, comisión real, subsidio de flete, gasto de atención, kit y costo por taller. Definir prorrateo de costos comunes y criterio de retorno de mercancía vendible.
- **Aceptación.** Cambiar el costo actual no modifica un mes cerrado. Los centavos distribuidos suman el importe origen. Un costo ausente reduce la cobertura y deja margen pendiente. Contrastar diez operaciones con soportes.
- Avance · 2026-12-22 · Costos por lote y vigencia, gastos reales del libro o CSV, reparto exacto y retorno explícito en `tests/warehouse/finance.php`. Pendiente contraste de diez soportes reales. El 29 de diciembre se repitieron en MySQL desechable 4 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre costes históricos y distribución.

###### DW-07 · Fotografiar inventario, reservas y demanda insatisfecha

- [ ] P1 · Compras y datos · 2–3 d · Depende de DW-02
- Leer `BSC_Stock` y `BSC_Order_Stock` por variante y sede. Documentar si la cantidad ya descuenta reserva. Separar encargos, lotes y vencimientos cuando existan. Capturar días disponibles, vistas y peticiones agotadas sin textos.
- **Aceptación.** Probar compra web simultánea con showroom sobre la última unidad, liberación y devolución. Una sola asignación, sin stock negativo. Antes del primer corte, disponibilidad desconocida.
- Avance · 2026-12-22 · `tests/warehouse/race.php` enfrenta dos procesos Woo reales en paralelo. Última unidad asignada una sola vez entre web y showroom, liberación y reposición repetidas sin duplicar. Lotes y solicitudes de agotados probados con agregados sintéticos. Pendiente enlazar sus fuentes reales. El 29 de diciembre se repitieron en MySQL desechable 11 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre reservas, última unidad y reposición.

###### DW-08 · Cargar histórico y explicar diferencias

- [ ] P0 · Datos y finanzas · 2–4 d · Depende de DW-04, DW-05, DW-10
- Crear comandos de simulación, carga por rango, reanudación y cierre. Comparar 12–24 meses disponibles con Woo, caja, abonos, pasarela y venta externa. Empezar por un mes cerrado y después ampliar.
- **Aceptación.** Interrumpir en segunda página, reanudar y repetir. Mismos totales por medio, fecha y divisa. Cero diferencias sin explicar. Faltantes etiquetados y periodo sin cobertura visible.
- Avance · 2026-12-22 · Simulación sin escritura, fallo en segunda página, reanudación, repetición y control por medio en `tests/warehouse/load.php`. DW-10 verificado con datos sintéticos. Pendientes aprobación de privacidad y conciliación con el histórico. El 29 de diciembre se repitieron en MySQL desechable 6 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre interrupción y reanudación del histórico sintético.

###### DW-09 · Automatizar cortes y detección de anomalías

- [ ] P0 · Datos y operación · 2–3 d · Depende de DW-06, DW-07, DW-08
- Construir agregados con lote y marca de tiempo, bloqueo de ejecución y cambios tardíos. Registrar duración, faltantes y cola. Publicar cuando sumas y conteos cierren, manteniendo la anterior válida.
- **Aceptación.** Dos tareas concurrentes, cierre de mes de Bogotá, corrección y caída de origen. Un solo corte, sin blancos convertidos a cero. Alerta por retraso y recuperación sin duplicar.
- Avance · 2026-12-22 · Bloqueo entre conexiones, reversión ante un centavo de diferencia, detección de costos nuevos, retraso y recuperación al día. `tools/bsc-dw-cron.sh` preparado. Falta activar y medir el programador y su alerta en ensayo. El 29 de diciembre se repitieron en MySQL desechable 5 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre corte desactualizado, bloqueo y conservación del último corte.

###### DW-10 · Proteger datos y ensayar recuperación

- [ ] P0 · Infraestructura y privacidad · 2–3 d · Depende de DW-02
- Aprobar matriz rol, finalidad, minimización y plazo por fuente. Configurar eliminación de claves, exportación por derechos, respaldo y restauración aislada. Aplicar antes de cargar datos personales. Coordinar con DAT01 para el chat.
- **Aceptación.** Restaurar copia sintética, medir tiempos, comparar conteos y comprobar que bajas y borrados sobreviven. Un rol sin permiso no obtiene líneas ni detalles por CLI delegada, REST o panel.
- Avance · 2026-12-22 · Restauración local en MySQL 8 con 15 tablas, conteos y corte idénticos. `tests/warehouse/privacy.php` deniega permisos, bloquea la exportación hasta reaplicar las bajas y comprueba sus totales. Pendiente aprobación de plazos y recuperación en infraestructura de ensayo. El 29 de diciembre se repitieron en MySQL desechable 13 comprobaciones por modalidad, con HPOS y con pedidos clásicos de WooCommerce 11.1.2, sobre restauración, eliminación y recuperación de bajas.

##### Fase 2 · Analítica y diagnóstico comercial

###### WA-01 · Comparar la demanda histórica de WhatsApp

- [ ] P0 · Comercial y privacidad · 1–2 d · Depende de -
- Identificar aplicación, dispositivo y cobertura. Probar `tools/bsc-wa-resumen.cjs` con datos ficticios. Con autorización, comparar dos periodos equivalentes y codificar resultados en revisión local. Evitar exportación a herramientas externas.
- **Aceptación.** Tabla mensual sin texto personal con archivos aceptados, descartados y periodo realmente cubierto. Clasificar ausencia de datos, demora, stock y objeciones sin inferir cobros. Si no hay histórico, iniciar medición prospectiva.
- Avance · 2026-12-29 · Se probaron en memoria dos meses ficticios con 17 historiales. Se aceptaron 12 y se identificaron duplicado, fecha inválida, formato no admitido, varios remitentes y falta de uno de los roles. Se verificaron las medianas de respuesta y la ocultación de temas con menos de cinco archivos. Un historial sin respuesta de la tienda puede quedar fuera del denominador. Falta confirmar aplicación, dispositivo, cobertura y autorización para comparar datos reales. Los resultados de ejemplo no describen la demanda ni acreditan pagos.
- Bloqueo · Datos · Falta el histórico autorizado de consultas o una fuente de medición prospectiva con cobertura verificable.

###### BI-01 · Reconstruir caída y efecto de canal

- [ ] P0 · Analista comercial · 2–3 d · Depende de DW-08, WA-01
- Extender `plugins/bsc-business/analysis.php`. Explicar cambio por pedidos, ticket y devoluciones con ventanas homogéneas. Separar registro, canal, taller, concentración y descontados. Mostrar fuentes ausentes.
- **Aceptación.** Puente en COP cierra con la diferencia observada. Con cero previo no hay porcentaje inventado. Entregar tres hipótesis con evidencia favorable, contraria, grado de certeza y siguiente prueba.
- Avance · 2026-12-29 · Comparación privada de los primeros 28 días de octubre, noviembre y diciembre en Informes BSC. Se contrastaron noviembre y diciembre con estados de WooCommerce. Falta conciliar fecha de pago, agrupar reintentos y aislar campañas, festivos, descuentos, talleres y disponibilidad.

###### BI-02 · Medir sesiones y oportunidades hasta pago

- [ ] P0 · Frontend y datos · 3–4 d · Depende de DW-01
- Definir `event_id`, sesión consentida, episodio, fuente, campaña y referencia de pedido. Instrumentar ficha, carrito, tarifa, checkout, intento, error y retorno en `inc/analytics/`. Deduplicar refresh, pestañas y tráfico interno.
- **Aceptación.** Recorrer compra móvil, salida a Wompi, regreso tardío y rechazo de cookies. Solo la aprobación acreditada genera venta. Reportar cobertura de enlace y abandono por etapa sin usar eventos como sesiones.
- Conciliar los resultados de MED-03, MED-04, MED-05 y MED-06 sin duplicar la instrumentación. Separar web, WhatsApp y talleres. Medir clics de ayuda, permisos y eventos fuera de sesión en agregado cuando corresponda. Identificar pruebas internas, automatizaciones y búsquedas de ejemplo antes de interpretar la demanda.

###### BI-03 · Alinear atribución de campaña, chat y tienda

- [ ] P1 · Datos y marketing · 2–3 d · Depende de BI-02, DW-08, BI14, BI15, VT17
- Consumir los adaptadores del chat y la inversión por día/moneda con versión de ventana. Mantener un crédito principal por venta y asistencias no aditivas. Aislar plataformas observadas y resultados internos.
- **Aceptación.** Anuncio → chat → compra web con dos notificaciones, Pixel, CAPI, GA4 y devolución. Queda una compra neta. Validar proveedores reales por CNX09 antes de usar importes para escalar.

###### BI-04 · Publicar panel de contribución y meta

- [ ] P0 · BI y administración · 3–4 d · Depende de DW-09, DW-10, BI-01
- Ampliar la pestaña `negocio` en `admin/bsc-reports-page.php`. Meta configurable privada, neto por línea, caja, brecha, días restantes, pedidos, ticket y mediana, margen, coberturas y tres acciones con responsable.
- **Aceptación.** Filtrar canal y taller, revisar fecha del último corte, comparar CSV agregado y total. Fallos de permisos y corte incompleto bloquean detalles y previsiones. Comprobar móvil y teclado. En la vista diaria distinguir pedidos creados, aprobados, pendientes, rechazados, devoluciones, neto, caja, fletes, costo de producto y margen por canal y referencia. Incluir inversión, antigüedad del dato y diferencias abiertas. Señalar costos faltantes y evitar interpretarlos como cero.

###### BI-05 · Medir recompra, rotación y pérdida de servicio

- [ ] P1 · BI y operación · 2–4 d · Depende de BI-04, BI-02
- Ampliar `plugins/bsc-business/insights.php` con cohortes observables a 30/60/90 días, demanda disponible, tasa de cierre por hora, ingresos por sesión, entrega a tiempo y casos reabiertos. Integrar CNX05 cuando esté listo.
- **Aceptación.** Separar invitadas desconocidas, devoluciones y cohortes sin ventana completa. Mostrar cada denominador y tamaño de muestra. Sin tiempo o exposición suficiente, evitar ranking y atribución. Definir cliente nuevo por primer pago acreditado y recurrente por un pago previo. Declarar cuánto histórico existe, identidades sin vínculo e invitados desconocidos. Comparar margen y recompra por segmento sin asumir que cada invitado es nuevo.

##### Fase 3 · Captación y compra autónoma

###### CAP-01 · Corregir mapas XML y comprobar descubrimiento

- [x] P0 · Web y SEO · 1–2 d · Depende de -
- Localizar la salida prematura en arranque, plugins, tema o servidor sin recortar toda la respuesta. Identificar si el alojamiento sirve un `robots.txt` estático. Declarar el índice una sola vez. Revisar las seis URL de `home_slide`, retirar las internas del sitemap y decidir el destino de cada una. Coordinar el envío con CAP-06.
- **Aceptación.** Índice y todos los hijos vigentes válidos sin recorte en frío y caliente, sin páginas privadas ni diapositivas internas. Registrar lectura y páginas detectadas en Search Console. Comparar clics e impresiones cuando haya datos. Nunca prometer indexación.
- Avance · 2026-12-29 · Dos lecturas públicas del índice y los cuatro mapas hijos confirmaron un salto de línea antes de la declaración XML. La redirección /?sitemap=index también devuelve ese único byte. /robots.txt no cita el mapa y /?robots=1 lo declara dos veces. Las seis rutas de home_slide respondieron 200 sin noindex. En MVP2 las reglas antiguas las convertían en copias de portada. Tras corregirlas las seis devuelven 404 con noindex, la portada conserva los seis banners y los tres mapas hijos y el índice pasan dos lecturas estrictas. Ambos robots locales anuncian el mapa una sola vez. Se comprobó el HTML de las 745 URL del mapa local final, con 578 fichas, ocho páginas y 159 categorías. La propuesta de mapa incorpora ocho categorías padre con oferta y omite 81 rutas sin productos disponibles ni contenido propio. Mantiene las fichas agotadas y 26 categorías con contenido y sin existencias. No se redirigen ni eliminan las rutas omitidas. Falta revisar esas exclusiones con datos de Search Console, aislar la salida temprana y la respuesta estática o de caché en el alojamiento, comprobar destinos equivalentes, publicar con revisión y validar en Search Console. El índice público devolvió HTTP 200 y un salto de línea antes de la declaración XML. La lectura estricta falla y la lectura tras quitar el byte inicial reconoce el índice. En la copia aislada con mapas habilitados solo para esta prueba pasaron el índice y tres archivos secundarios, con ocho páginas, 634 productos y 229 categorías. La copia volvió al estado anterior. En el ensayo local con indexación habilitada para la prueba se leen el índice y sus tres mapas sin diapositivas. El dominio público aún entrega un salto de línea antes de la declaración XML, incluye home_slide y omite la directiva de mapa en robots.txt. El dominio ya excluye home_slide. Persisten un salto de línea inicial en XML y XSL, y la falta de directiva en /robots.txt. WordPress sí proporciona la directiva en /?robots=1. Con el mismo salto inyectado, las dos rondas de índice, tres mapas y dos XSL pasaron en la copia aislada. Se limpia exclusivamente el salto aislado en el búfer PHP predeterminado antes del renderizado. [Ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · El índice y los tres hijos pasaron dos lecturas públicas. Se identificó el emisor de la línea inicial en el complemento anterior y la respuesta de robots servida por el alojamiento. En WordPress se evita duplicar el índice y modificar reglas de otros rastreadores. 30 dic · Se respaldó la respuesta del servidor y se publicó el índice una sola vez en robots.txt. Verificado con y sin parámetro, con lectura independiente de WordPress y dos lecturas estrictas del índice y los tres mapas hijos. 30 dic · Se confirmó acceso directo a Search Console, se compararon dos períodos de 28 días y se volvió a enviar el mismo índice tras verificarlo. Google aceptó el envío y conservó una sola entrada. El último registro del índice es del 21 de diciembre y la lectura del mapa de productos es del 30.
- Evidencia · 2026-12-30 · [CAP-01 #160](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/160). Search Console procesó el índice el 30 de diciembre. Solo figuran los tres mapas vigentes, todos correctos. La consola informa 631 páginas descubiertas en el índice. Sus lecturas por mapa son de fechas distintas y muestran 9 páginas, 373 productos y 243 categorías. Dos lecturas actuales del XML público sin recortar confirmaron 9 páginas, 373 productos y 231 categorías, sin rutas privadas ni diapositivas. El mapa de categorías de Google corresponde al 24 de diciembre. Ambas respuestas de robots anuncian el índice una sola vez. Las cifras de descubrimiento no equivalen a páginas indexadas. La comparación de tráfico queda en CAP-06.

###### CAP-02 · Limpiar fichas y recuperar inventario crítico

- [ ] P0 · Catálogo y compras · 1–3 d · Depende de -
- Inventariar los 23 registros con restos editoriales y las fichas sin formato, validar títulos, imágenes y variante. Revisar físicamente NINELESS, top consultados, sustitutos y fecha del proveedor. Prevenir recurrencia en importador y feed.
- **Aceptación.** Listado previo con copia reversible, revisión de los disponibles primero. Cero marcadores en feed y ficha, precio y stock concordantes en diez muestras. No reactivar anuncios ni cambiar existencias sin comprobación.
- Avance · 2026-12-29 · De 634 productos públicos, 375 disponibles. Hay 23 textos con `contentReference` u `oaicite`, 12 disponibles. Priorizar 345 Relief Cream, 147 Barrier Cream y PDRN Pink Collagen Capsule Cream por sus enlaces desde portada. Verificar las cuatro referencias agotadas de Dr. Melaxin, limpiadores y esencias con compras. MVP2 limpia las importaciones. Al ensayar la limpieza en las 23 fichas públicas se conservaron las etiquetas y no quedaron referencias. En 76 fichas seleccionadas por sus opciones, 11 precios visibles diferían del feed y la API. Dos superaban el anunciado, COLORGRAM 12668 y MEDICUBE 69636. Distinguir formatos y muestras como VT 12649. En la API pública, cinco artículos disponibles superaban $200.000. Al ordenar Skin Care por precio descendente se veían cuatro y al aplicar el máximo predeterminado desaparecían los cuatro. MVP2 deja el tope abierto hasta elegirlo, ordena y filtra por el precio visible y comprueba las existencias de cada presentación antes de paginar. Se identificó en Local una ficha marcada disponible con cero unidades en ambos inventarios. Falta validar cada presentación, limpiar el origen, comprobar stock físico y contrastar después de publicar. Se volvió a comprobar que la ficha pública de Crema 345 respondió HTTP 200, con su propia canónica y residuos editoriales. La misma ruta local devuelve 404. No conviene eliminar ni redirigir esa ficha pública. Nuevo corte de la API con 634 referencias públicas y 374 con disponibilidad. La ficha 345 sigue con restos editoriales. Once de las 76 fichas de la muestra servida contienen marcadores. El precio del feed resulta inferior a cualquier presentación disponible en 12668 y 69636. [Ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · Copia privada y reversión ensayada de 23 descripciones, 13 con existencias declaradas. Sin marcadores en las 76 fichas revisadas ni en el RSS generado y publicado. El importador limpia descripción e ingredientes antes de guardar. 30 dic · Respaldo y limpieza transaccional de las 23 descripciones en producción. Se confirmaron las huellas previstas y cero marcas en los 23 HTML y en las 653 ofertas del nuevo corte. Se preparó el conteo físico por ubicación con ventas pagadas de los últimos 28 días completos.
- Bloqueo · Catálogo · Confirmar el conteo físico por presentación, los sustitutos y la reposición del proveedor. No se modificaron las existencias.

###### CAP-03 · Publicar dos rutas de alta intención

- [ ] P1 · Comercial y frontend · 2–4 d · Depende de CAP-02, BI-02
- Preparar dos páginas por necesidad y presupuesto con producto disponible, uso aprobado, formato, precio entregado, preguntas, acceso a asesoría y compra directa. Reutilizar `plugins/bsc-growth/` y catálogo.
- **Aceptación.** Medir enlace, selección, pago y margen por sesión frente al recorrido habitual. Sin afirmaciones médicas, sin artículos forzados. Variante agotada permite elegir otra o solicitar aviso.
- Probar primero protectores solares y una rutina por necesidad. Comparar piel grasa, manchas, barrera cutánea, referencias virales y kits por debajo de COP 150.000 según disponibilidad, consultas y margen. Evaluar 345 Relief Cream, Kojic Acid de Sungboon Editor, Dual Barrier de Celimax, la mascarilla de Biodance y Vita-A de Celimax sin interpretar los contadores de vista como ventas.

###### CAP-04 · Vender plazas de la siguiente fecha rentable

- [ ] P1 · Talleres y marketing · 1–3 d · Depende de DW-04, DW-06
- Definir aforo, kit, mínimo de equilibrio y calendario. Separar espera de promoción. Preparar enlace por fecha, QR de compra y sustitución de cupo autorizada en `plugins/talleres/`.
- **Aceptación.** Dos intentos sobre última plaza, caducidad, confirmación y devolución liberan o consumen una vez. Reporte de plazas, ingresos, costo y contribución por fecha sin sumar la cesta dos veces.

###### CAP-05 · Recuperar tráfico cualificado y medir captación

- [ ] P1 · Marketing y catálogo · 2–3 d · Depende de CAP-01, CAP-03, DW-06, CAP-09
- Revisar diagnósticos y fichas rechazadas en Merchant, ficha local, Creators y publicaciones por intención. Calendario de dos semanas, enlaces UTM trazables por pieza, segmentación por cobertura y límite por CAC.
- **Aceptación.** Informe por pieza con sesiones, conversaciones, nuevos compradores y margen. Ensayo de agotado retira oferta. Para campañas de catálogo en Google verificar CAP-07. Antes de pauta real completar BI-03, CNX09 y autorización de gasto.

###### CAP-07 · Verificar Merchant Center y los códigos de producto

- [ ] P1 · Catálogo y marketing · 2–4 d · Depende de -
- Localizar la cuenta de BSC, [verificar y reclamar la tienda](https://support.google.com/merchants/answer/176793?hl=es) si procede. Revisar la fuente ya existente, última descarga, país, moneda, transporte, devoluciones y fichas gratuitas. En `inc/merchant-center-feed.php` distinguir identificador sin investigar de producto sin identificador asignado. Verificar [GTIN](https://support.google.com/merchants/answer/6324461?hl=es), marca y MPN por variante desde envase o fabricante, sin inventarlos.
- **Aceptación.** Clasificar los registros por identificador confirmado, inexistente o pendiente. Corregir el uso de [identifier_exists](https://support.google.com/merchants/answer/6324478?hl=es). Contrastar diez ofertas prioritarias con ficha y checkout. Documentar exclusiones, última sincronización, elegibles, aprobadas y rechazadas por motivo. Evitar una segunda fuente duplicada.
- Avance · 2026-12-29 · XML válido, 633 artículos y 374 disponibles. Los 633 declaraban `identifier_exists=no` sin GTIN ni MPN. El taller 70321 redirige y se excluye. Hay 34 marcas con doble codificación y cinco con el nombre de la tienda. MVP2 evita ambos problemas y distingue códigos suministrados, pendientes y ausencia confirmada. Las 569 ofertas locales coincidieron con el catálogo y se documentaron diez exclusiones. Para 25 productos con opciones se contrastó la API. Diez recorridos por navegador en Chromium y WebKit mantuvieron el importe hasta checkout. Falta verificar códigos físicos, separar ofertas por variante personalizada y comprobar el diagnóstico y la última sincronización de Merchant Center. Feed público leído en XML estricto con 633 ofertas únicas. El precio y la disponibilidad por URL coinciden con la API. El taller 70321 está fuera del feed y devuelve redirección. La coincidencia entre estas fuentes no acredita el precio por presentación ni la recepción en Google. Nueva descarga del 29 de diciembre con 633 artículos, 373 disponibles y 260 agotados, todos sin GTIN ni MPN. En MVP2, Productos → Google Shopping permite auditar precio, estado, presentación, códigos, enlace y exclusiones. Las etiquetas de fabricante quedan pendientes mientras no se hayan revisado. 30 dic · Se revisaron los avisos de Search Console sobre envío, política de devoluciones y fecha de vigencia de las ofertas. El acceso disponible en Merchant Center deriva a un registro nuevo. No se abrió una cuenta ni se creó una fuente adicional.
- Bloqueo · Acceso · Localizar el panel del comercio de BSC, validar la fuente activa y comparar el historial de descargas y aprobaciones por oferta.

###### CAP-08 · Corregir paginación, encabezados y metadatos

- [x] P1 · SEO y frontend · 1–3 d · Depende de -
- Revisar `inc/seo/meta.php`, `inc/seo/structured-data.php`, portada, tienda y plantillas. Aplicar [canonical propio por página](https://developers.google.com/search/docs/specialty/ecommerce/pagination-and-incremental-page-loading), enlaces rastreables y títulos distintos. Dar a cada plantilla un encabezado principal descriptivo y ordenar los secundarios. Completar descripciones de páginas comerciales y textos alternativos útiles.
- **Aceptación.** Ejecutar `tests/storefront-seo-integration.php` y contrastar el HTML servido. Comprobar página 2 de solares, sérums, hidratantes y tónicos. ItemList corresponde al listado visible y su orden. Product refleja marca, imagen, precio COP y disponibilidad en artículos disponibles y agotados. Conservar noindex en búsqueda, cuenta y checkout.
- Avance · 2026-12-29 · La copia aislada del catálogo público permitió comprobar las nueve páginas de solares, sérums, hidratantes y tónicos, incluidas las cuatro segundas páginas. Los títulos son distintos, hay un H1 por página, enlaces rastreables, canónica propia y 176 posiciones de ItemList iguales a las tarjetas. Se contrastaron 578 ofertas locales y se revisaron en HTML dos fichas, búsqueda, acceso a cuenta, checkout, portada y tienda.
- Evidencia · 2026-12-29 · Pasaron los 15 controles de storefront-seo-integration.php. En HTML se cotejaron marca, imagen, COP, precio y estado disponible o agotado. Búsqueda, cuenta y checkout conservan noindex. Categorías con 35, 54, 47 y 40 tarjetas respectivamente, sin duplicados.

###### CAP-09 · Contrastar Instagram, campañas y consultas por WhatsApp

- [ ] P1 · Marketing y analítica · 1–2 d · Depende de -
- Comparar las mismas ventanas de BI-01 con inversión, impresiones, clics, llegadas, pedidos, reintentos y aprobaciones por dispositivo. Separar Instagram orgánico y pagado cuando haya evidencia. Definir UTM para anuncios, biografía, Creators y WhatsApp. Revisar que los enlaces conservan el origen durante el consentimiento y el retorno de Wompi.
- **Aceptación.** Una visita de ensayo por canal conserva el origen sin exponer datos del cliente. Diferenciar clic a WhatsApp de conversación iniciada y venta pagada. Informar cobertura, desconocidos y coste por compra atribuible. Si se usa Google Ads, elegir una conversión principal por compra y comprobar que la importación de GA4 y la etiqueta directa no dupliquen la optimización. Registrar URL inicial y final tras redirecciones y regreso del banco. Revisar si aparece Wompi como origen, si se pierde la campaña o si hay autorreferencias. Corregir solo tras reproducirlo. No etiquetar enlaces internos como campañas.
- Avance · 2026-12-29 · En producción cayeron los pedidos creados y los enviados con origen Instagram. En MVP2 se ensayaron enlaces con utm_source y utm_medium para instagram/paid_social, instagram/social, creators/affiliate y whatsapp/messaging. En ocho recorridos de Chromium y WebKit los cuatro parámetros de campaña llegaron desde la portada al checkout con permiso y se eliminaron al revocar. El evento whatsapp_click mide solo un clic de salida y omite destino, teléfono y texto. Conversión muestra canal, dispositivo, cobertura y devoluciones sin convertir referencias de Instagram en anuncios por defecto. Faltan gasto, llegadas, conversaciones, pruebas en aplicaciones reales, retorno Wompi y comprobar medición automática de clics y duplicados de Google Ads.
- Bloqueo · Datos · Faltan enlaces de anuncios activos, costes por canal y conversiones principales en las cuentas publicitarias.

###### CAP-10 · Reforzar confianza y reseñas de compra verificada

- [ ] P1 · Contenidos y atención · 1–2 d · Depende de -
- Revisar en las fichas prioritarias autenticidad, tamaño, uso, plazo estimado, asistencia, políticas y opciones de pago realmente disponibles. Unificar antigüedad y condiciones de envío entre portada, ficha, preguntas frecuentes y checkout. Comprobar si WooCommerce admite reseñas y diseñar moderación e invitación con los permisos correspondientes.
- **Aceptación.** Comprobar en móvil la información previa al pago. Una reseña de ensayo de comprador verificado se modera en staging. No publicar opiniones ficticias ni añadir puntuaciones sin respaldo. Si no hay reseñas, medir las primeras solicitudes y respuestas reales por separado. Elegir diez fichas por consultas, pagos e inventario verificable. Indicar uso, contenido y presentación, cambios, contacto y costos claros. Registrar solicitudes autorizadas tras entrega, reseñas verificadas publicadas y cobertura por ficha sin premiar una calificación positiva.
- Avance · 2026-12-29 · El catálogo público devolvió cero reseñas en los 634 productos. Esto no descarta testimonios fuera de WooCommerce. En MVP2 se sustituyeron los cinco corazones sin respaldo por un único adorno sin valor de puntuación. Se comprobaron 36 tarjetas en portada sin valoraciones ficticias. Pendientes moderación de una reseña de prueba en staging, condiciones de envío y medición de invitaciones autorizadas.
- Bloqueo · Datos · Faltan solicitudes y respuestas de compradores reales que hayan autorizado el contacto y una selección por demanda comprobada.

###### CAP-11 · Igualar precio, presentación y stock en tienda y feed

- [x] P0 · Catálogo e integración · 2–3 d · Depende de -
- Reproducir los desacuerdos de CAP-02 por referencia y presentación. Contrastar tarjeta, ficha, oferta estructurada, API, feed, bolsa y checkout con la misma selección. Revisar precio desde, muestras, promociones, vencimiento y caché. CAP-07 conserva identificadores, fuente y aprobación en Merchant Center.
- **Aceptación.** Repetir las 76 fichas de la muestra anterior o documentar bajas. Cero diferencias inexplicadas para la misma opción activa. Comprobar URL que abre la opción anunciada, actualización de precio y retiro de agotados. Aislar ofertas incoherentes hasta corregirlas. Adjuntar cotejo del feed generado y publicado.
- Avance · 2026-12-29 · Se repitieron las 76 fichas públicas y se documentó una redirección adicional. En 65 coinciden los importes y en 11 difieren. En ocho el precio anunciado no está entre las opciones disponibles. Se reprodujeron las 11 con opciones públicas, disponibilidad binaria y recursos auxiliares ficticios. El precio inicial del lote coincide con la ficha, el XML generado, Product y Store API. Las 16 presentaciones recorrieron bolsa y checkout de WooCommerce, un único flete en Cundinamarca y total correcto, sin guardar pedidos. Quedan URL de opción, vigencia de promociones, cambio de inventario y diagnóstico del canal. Se replicaron en el candidato corregido de PHP 8.3 los 11 casos con 16 opciones y totales de compra. No hubo divergencias en ensayo. Se verificaron enlaces por presentación, precio, promoción, ProductGroup, oferta, GA4 y cambio de stock en tests/shopping-integration.php. El corte público de diez fichas detectó discrepancias en Collagen Jelly Cream de Medicube y Madagascar Centella Ampoule. Se reprodujeron los precios de 110 ml, 55 ml y 100 ml con inventario sintético. Pasan 34 comprobaciones de Shopping. Repetir la muestra tras publicar y revisar la caché por parámetro bsc_option.
- Evidencia · 2026-12-30 · [Ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · La generación directa coincide con las 654 ofertas publicadas. Se verificaron las 76 fichas históricas, 105 ofertas de la muestra y los 126 enlaces por presentación del catálogo. Sin diferencias inexplicadas para la misma opción. Se verificaron cambio de precio, invalidación de caché y retiro individual al agotar existencias. La fuente descargada por Google y su aprobación siguen en CAP-07.

###### CAP-12 · Retirar promociones y llamados a talleres sin disponibilidad

- [ ] P1 · Contenidos y talleres · 1–2 d · Depende de -
- Revisar carrusel, portada, Talleres, enlaces de WhatsApp y campañas. Asociar cada pieza a una oferta, vigencia y destino. Consultar cupo y estado de la fecha antes de ofrecer reserva. Coordinar las fechas rentables con CAP-04 sin esperar su análisis para retirar una invitación inválida.
- **Aceptación.** Con cupo cero o fecha vencida, ninguna pieza ofrece reservar esa edición. Con próxima fecha confirmada el enlace lleva a la correcta. Verificar caché, teclado, móvil y escritorio. Si no hay fecha, permitir consultar o solicitar aviso con permiso, sin alta automática.
- Avance · 2026-12-29 · En la revisión móvil se vieron «Cupos agotados» y una invitación a asistir en la página pública. La copia local ya muestra el aviso de nuevas fechas. Falta cotejar el carrusel, la publicación y los destinos. Pasaron las pruebas de textos de talleres con cupo cero, sin fecha, fecha vencida, cierre anticipado, aforo completo y reserva abierta. Se verificaron la clave de reserva, la cuenta regresiva y la medición del aviso con consentimiento. La portada local ahora usa «Ver fechas y cupos» para la invitación antigua. Preserva campañas internas y enlaces de otras piezas. Pasaron 26 controles de tienda y los ensayos de competencia por el último cupo con MySQL, incluidas cinco rondas de doble pago ficticio.
- Bloqueo · Contenido · Falta la programación de campañas externas y el destino de cada invitación activa a talleres.

###### CAP-13 · Recuperar enlaces históricos y controlar páginas de filtros

- [ ] P1 · SEO y catálogo · 2–3 d · Depende de -
- Cruzar enlaces internos, antiguas fichas, campañas y páginas de entrada con códigos de respuesta. Decidir qué combinaciones de filtros merecen página propia. Reservar redirecciones permanentes para sustitutos equivalentes. Mantener una ficha agotada temporalmente si conserva utilidad. Reutilizar las comprobaciones de CAP-01 y CAP-08.
- **Aceptación.** Entregar tabla de URL, estado, destino, canonical, indexabilidad y motivo. Verificar variantes de filtros, páginas siguientes, fichas retiradas y enlaces de alto tráfico sin bucles ni destinos genéricos. Probar recuperación de 404 y pedir inspección de una muestra al responsable de CAP-06.
- Avance · 2026-12-29 · Se creó Entradas-SEO-BSC.csv con 764 filas. Integra un rastreo local previo de 753 URL de los mapas, doce lecturas locales adicionales sin JavaScript y una lectura pública. Las doce rutas se abrieron sin redirecciones. La navegación filtrada no se indexa, la página dos tiene canónica propia y el buscador del 404 permitió recuperar resultados de 345. La ficha de Crema 345 existe en producción aunque en la copia local falta. No se redirigió. Faltan entradas históricas y páginas de alto tráfico de Search Console y campañas.
- Bloqueo · Datos · Faltan las entradas históricas de campañas y las páginas con clics de Search Console para priorizar destinos.

###### WEB-01 · Probar compra invitada y costo final en móvil

- [ ] P0 · Frontend y QA · 2–3 d · Depende de -
- Revisar `inc/checkout-account.php`, resumen, puntos y tarifas antes de datos extensos. Probar Android e iOS, compra sin cuenta, correo existente, transferencia y Wompi en las tres zonas.
- **Aceptación.** Probar COP 299.999, 300.000 y 300.001 tras cupón. Una tarifa en ficha, carrito, pago y recibo. Sin campos bloqueantes invisibles. Registrar fallo por etapa y dispositivo. Registrar también teclado y autocompletado, dirección incompleta, recuperación de ciudad o tarifa fallida y cambio de destino al volver del banco. Una tarifa anterior nunca habilita un cobro incorrecto. Verificar el recibo y el acceso al pedido sin exigir una cuenta.
- Hacer visibles etiquetas persistentes y campos opcionales. Revisar la necesidad de la cédula, el código postal y el orden de datos, cupón y resumen. Mostrar la acción de pago junto a su siguiente paso. La bolsa y WhatsApp no deben tapar campos, errores ni botones. Compartir los resultados con BI-02.
- Avance · 2026-12-29 · MVP2 muestra rótulos permanentes, Wompi y el total junto al botón de pago. Se reprodujo y corrigió la pérdida de ciudad al guardar direcciones y códigos de localidades como Briceño. Pasan 11 casos de tests/checkout-city-integration.php y 19 de cuentas. A 360, 390 y 1440 px se conservó Medellín tras recargar. tests/checkout-summary-total.php verificó cinco totales y tres zonas a 299.999, 300.000 y 300.001 COP tras descuento, con y sin tarifa gratuita nativa. Se reprodujo una bolsa de $110.000 con $60.000 al lado del pago tras cambiar cantidad. MVP2 unifica las actualizaciones, retira la tarifa provisional si falta el departamento y mantiene separadas la ciudad de facturación y la de entrega. El recibo toma el total y la moneda del pedido, incluye ajustes, impuestos y reembolsos y muestra puntos solo si hay constancia. Pasaron 25 casos locales de tests/checkout-shipping-integration.php con objetos en memoria y 25 recorridos de navegador en cinco configuraciones. Faltan la compra de ensayo con el proveedor, el recibo emitido por la pasarela y los dispositivos físicos. En el primer candidato sobre main, la ficha sintética de COP 119.900 llegó con un artículo y un único botón al checkout. Las tres tarifas configuradas dieron totales de 129.900 en Bogotá, 137.900 en Medellín y 157.900 en San Andrés. Se verificaron en Chromium y WebKit. Los cinco casos de revisión del checkout de MVP2 pasaron en cada motor. Sin pedido de cliente ni cargo. En tres zonas pasaron las verificaciones de COP 299.999, 300.000 y 300.001 tras descuento. Los recorridos de WebKit en móvil y escritorio probaron tarifas, cantidades y recuperación de fallos HTTP y de ciudad. El lote de ensayo cotejó ocho pedidos ficticios sin cuenta con nueve intentos en Sandbox. Queda verificar autocompletado en teléfono físico y el flujo completo desde el navegador integrado hasta el recibo. Con los pedidos de Sandbox se recorrieron ocho recibos en Chromium y WebKit sin iniciar sesión. Solo el rechazo ofreció reintento. El recibo anulado pidió esperar y el enlace incorrecto no mostró el importe. Se verificaron cabeceras sin almacenamiento en caché. En el candidato ampliado se verificaron envío, total de bolsa y total junto al pago en Bogotá, Medellín y San Andrés. Los tres importes de prueba fueron 129.900, 137.900 y 157.900 COP. Se eliminó la dependencia de un ID fijo en la prueba de tarifas. Pasaron los 25 controles con WooCommerce aislado. El candidato en PHP 8.3 pasó los controles de ciudad, resumen y flete. Se repitieron tres cambios de zona en Chromium y WebKit, sin enviar un cobro ni abrir cuentas.
- Bloqueo · Dispositivos · Falta comprobar el teclado, autocompletado y retorno desde Instagram en iPhone y Android físicos.

###### WEB-02 · Asegurar pago único y conciliación diaria

- [ ] P0 · Backend y caja · 3–4 d · Depende de DW-03, WEB-01, WEB-04
- Ejecutar matriz contra `inc/payments/wompi-security.php`, recibos y stock en sandbox. Validar entorno, importe, moneda, referencia, transacción y aprobación. Contrastar el extracto y dejar incierto en revisión.
- **Aceptación.** Aprobado, rechazado, caducado, doble aviso, evento tardío, pago sin retorno, reembolso parcial y evidencia falsa. Una reserva, un cobro reconocido, una notificación, un asiento. Nunca aceptar captura como pago. Iniciar ya la matriz del proveedor con WEB-04. La dependencia de DW-03 corresponde al cierre contable. Antes de publicar cambios de cobro, adjuntar el cotejo del pedido de ensayo contra el proveedor, incluida la liberación de stock y la devolución cuando proceda.
- Avance · 2026-12-29 · Wompi Sandbox confirmó nueve intentos en ocho pedidos con comercio, referencia, importe, moneda y método verificados. Se repitió cada notificación en el manejador local contra la API del proveedor. Los rechazos repusieron la unidad y no se duplicaron reservas ni aprobaciones. Una anulación posterior a la aprobación de tarjeta quedó marcada para revisión. Reembolso parcial simulado solo en WooCommerce. Pasaron 26 verificaciones de WooCommerce con API interceptada. Falta conciliar extracto, asiento, avisos externos y procedimiento de devolución del proveedor. El recibo comunica la anulación y BSC detiene el correo en cola antes de buscar el destinatario.

- Evidencia · 2026-12-30 · En la copia local pasaron 150 controles de conciliación, 32 de Wompi con WooCommerce y HPOS, 9 de reutilización de reserva y 40 de medición comercial, incluidas devoluciones parciales. El proveedor estaba interceptado. Los ensayos no agregan movimientos a la matriz de Sandbox.
- Bloqueo · Proveedor y contabilidad · Cotejar extracto, avisos externos, devolución y asiento con el proveedor y DW-03. Comprobar el webhook y los retornos de WEB-04 en la matriz física de WEB-01.

###### WEB-03 · Recuperar pago y carrito sin presión

- [ ] P1 · Conversión y CRM · 2–3 d · Depende de WEB-02, BI-04, AUT-01, OPS-04
- Ofrecer reintento seguro sobre el pedido válido sin cambiar total ni duplicar puntos. Unificar `inc/abandoned-cart.php`, correo de seguimiento y bloqueo del chat. Mantener solo rescate en sesión hasta validar permiso de contacto.
- **Aceptación.** Un cobro posterior, baja, falta de stock o incidencia cancela recordatorio. Enlace expirado no muestra datos. Comparar pagos adicionales y margen por carrito elegible frente a control. Separar el reintento durante la sesión, que se ensaya con WEB-04, del recordatorio posterior. El último requiere permiso comprobado en AUT-01 y una prueba de entrega de OPS-04 por el canal usado.
- Avance · 2026-12-29 · En Local bastaba escribir un correo al pagar para que el navegador intentara guardar datos de contacto. La petición se interceptó con datos ficticios. En MVP2 la compra invitada conserva la bolsa en la sesión. Para guardar o enviar se requieren una cuenta, autorización específica verificable y coordinación con el chat. Sin esos controles el envío queda en pausa. Se validan presentación, precio, unidades, compra posterior, baja y vigencia del enlace. Chromium y WebKit mantuvieron el subtotal y limpiaron un enlace inválido sin intentar capturar el formulario. Pasaron 39 controles simulados y 18 de WordPress local, sin contactos. El panel distingue carritos con pedido de ventas cobradas. Faltan fuente de permisos, coordinación real, reintento de pago con proveedor y comparación de margen con control. Se volvieron a validar 39 casos aislados y 18 en WooCommerce, además de las 12 rondas de conflicto entre correo y chat. No se activó ninguna comunicación a clientes.

###### WEB-05 · Mostrar el siguiente paso después de agregar a la bolsa

- [x] P1 · Frontend y QA · 1–2 d · Depende de -
- Conservar el ícono original del carrito y su contador sin rótulo adicional. En tarjeta, mostrar solo la cantidad entre los controles − y +. La ficha puede mostrar «en bolsa» si hay espacio. Anunciar el cambio, el subtotal y el estado del envío de forma accesible. Permitir seguir explorando y entrar directamente al pago desde el ícono.
- **Aceptación.** En móvil y escritorio se llega al checkout con un toque en el ícono. Comprobar que la tarjeta muestra «− 1 +» y que al incrementar solo cambia el número. Probar doble toque, última unidad, eliminación, error de red y navegación atrás. Un alta correcta produce un solo evento con permiso y un error no suma unidades.
- Avance · 2026-12-29 · El ícono original lleva a checkout con un toque. La tarjeta muestra solo la cifra entre los dos controles. La regresión ampliada comprobó error de red, límite, ocupación, doble toque, 1 → 2 → 1 → 0, bloqueo de la última unidad y vuelta atrás. Con consentimiento, cada alta correcta generó un evento y los fallos ninguno. Se validó el anuncio del subtotal y la navegación sin mensajes flotantes. El despliegue se controla en OPS-05 y la capacidad en WEB-08.
- Evidencia · 2026-12-29 · tests/e2e/regression/inline-cart.spec.js pasó en los cinco perfiles de Chromium y WebKit. checkout-review.spec.js confirmó en móvil y escritorio WebKit el acceso directo, la tarifa y el cambio de cantidades.

###### WEB-06 · Recuperar búsquedas vacías y ordenar por intención

- [x] P1 · Catálogo y frontend · 1–2 d · Depende de -
- Unificar `js/search.js`, `inc/ajax/search-actions.php` y `search.php`. Añadir equivalencias y tolerancia a tildes y errores. Enter sin selección abre los resultados completos. Priorizar productos pertinentes disponibles frente a sugerencias genéricas. Para marca agotada mostrar alternativas identificadas y aviso voluntario.
- **Aceptación.** «Bloqueador» devuelve protectores solares, «boster» encuentra «booster», «protector solar piel grasa» prioriza solares, «345» abre la ficha elegida y Dr. Melaxin no promete existencias. Verificar teclado y táctil, consultas rápidas y caché tras actualizar stock.
- Avance · 2026-12-29 · MVP2 superó las cinco consultas de aceptación con referencias controladas en WooCommerce. Las sugerencias y la página completa coincidieron. Bóster y boster encuentran booster. Bloqueador devuelve solares y protector solar piel grasa ordena por necesidad. Dr. Melaxin aparece agotado sin inventar existencias. Elegir una de dos fichas 345 por teclado o tacto abrió el producto correcto. La venta de la última unidad y la reposición invalidaron la caché. Los avisos por WhatsApp son borradores que decide enviar la persona.
- Evidencia · 2026-12-29 · Diez pruebas de intención, cinco consultas con WooCommerce aislado, dos cambios de stock, cuatro selecciones de 345 en Chromium y WebKit y 16 recorridos en tests/e2e/regression/search-stock.spec.js.

###### WEB-07 · Medir velocidad real y regresiones de navegación

- [ ] P1 · Frontend y operaciones · 1–2 d · Depende de -
- Medir portada, categoría, ficha y checkout con red móvil, diferentes permisos y caché fría y caliente. Separar tiempo de servidor, peso, carga principal, estabilidad y respuesta al toque. Revisar fuentes, imágenes, fragmentos del carrito y la segunda navegación por `bsc_meta_view`.
- **Aceptación.** Guardar condiciones y tres repeticiones por recorrido, comparativa antes y después y registro de errores. Informar LCP, INP y CLS de campo por dispositivo si existe muestra. Señalar ausencia de datos de campo y evitar inferir ventas perdidas a partir del laboratorio. Repetir en dispositivos físicos desde el navegador integrado de Instagram y desde el navegador del sistema. Anotar red, caché, errores al tocar y tiempos hasta producto, tarifa y apertura del pago. Separar la muestra de campo del ensayo controlado.
- Avance · 2026-12-29 · tests/storefront-performance.cjs completó 96 visitas locales antes y después con red móvil simulada, caché fría y caliente, dos preferencias y tres repeticiones. Se retiró la precarga del carrito de bloques en el checkout clásico y se reutilizaron cantidades y cupones ya renderizados. Medianas en frío de checkout de 767 a 390 KiB, de 104 a 52 solicitudes y de 3 a 1 AJAX. En la ficha el CLS pasó de 0,043 a 0,0006 al reservar la fila de miniaturas. Hubo dispersión de servidor y el LCP de checkout en caliente pasó de 796 a 834 ms. Sin errores registrados en esa matriz. Faltan proveedores reales, costo de la primera aceptación de Meta y datos de campo. El toque de menú de laboratorio no mide INP. En otra prueba el chat tardío reducía 56 px la anchura de compra en WebKit. Al reservar el espacio desde el HTML, el control conservó sus dimensiones en 20 recorridos locales. Una carga simultánea obtuvo HTTP 502 de Local. No hay evidencia de ese fallo en producción.
- Bloqueo · Dispositivos · Falta muestra de campo y prueba con navegación integrada de Instagram en teléfonos físicos.

###### WEB-08 · Evitar bloqueos de bolsa por acumulación de solicitudes

- [x] P1 · Backend y QA · 1 d · Depende de -
- Verificar cómo cuenta las acciones de la bolsa [el limitador](inc/security/security-hooks.php) en instalaciones con y sin caché persistente. Distinguir la actividad de varios invitados en una misma red de los reintentos seguidos. Conservar los límites de protección y el tratamiento de errores en la interfaz.
- **Aceptación.** Simular el reloj y las operaciones concurrentes sin enviar tráfico de carga a producción. Comprobar el límite en ráfaga, la recuperación al finalizar el intervalo y la continuidad de una sesión normal. Si se rechaza un cambio, ningún artículo o evento se duplica. Verificar la configuración del alojamiento y la proporción real de bloqueos sin guardar datos personales.
- Avance · 2026-12-29 · Se reprodujo en Local el bloqueo de la operación 31 incluso con 30 segundos entre acciones. En MVP2 los cuatro contadores de bolsa conservan su vencimiento. Se mantiene el rechazo de la ráfaga. La interfaz indica el tiempo de espera y distingue el límite de un bloqueo temporal de la base de datos. Durante pruebas repetidas la carga de ciudades devolvió 429 por la misma acumulación. Las consultas de ciudades, resumen y lista de cupones ahora conservan el vencimiento y respetan los límites existentes. La ciudad ofrece reintentar junto al campo. La búsqueda conserva el límite de 60 consultas por minuto sin prolongar el bloqueo y ofrece la búsqueda completa. Pasaron 74 controles de tiempo, caché y redes compartidas, 29 en WordPress con una segunda conexión y cinco recorridos de error y reintento en Chromium y WebKit sin duplicados. Monitoreo separa por acción e invitado o cuenta el volumen, el porcentaje limitado y los fallos temporales. Las nuevas estadísticas usan totales diarios con retención de siete días. Los invitados de una misma IP aún comparten el límite. Falta validar el tipo de caché, el origen de la IP y la frecuencia real en producción. Se repitieron 74 pruebas de la ventana de solicitudes y la integración con la base local. En cinco perfiles se verificó que un fallo de red, un límite 429 y una respuesta de ocupación 503 no suman unidades ni eventos. Se repitieron en el candidato aislado 74 comprobaciones de la ventana y 29 de integración de los contadores. Persisten las comprobaciones de frecuencia efectiva del alojamiento. El lote de contador pasó 74 pruebas del intervalo y 29 integradas en PHP 8.3. La operación 30 se acepta sin prolongar el plazo. Los encabezados públicos de cart y checkout declaran private, no-cache y no-store.
- Evidencia · 2026-12-30 · [Segundo ensayo del 30 de diciembre](docs/ensayo-catalogo-2026-12-30.md) · Reloj y caché, 74 casos. Integración, 29. Reintento sin duplicados, cinco perfiles. Verificados almacenamiento, origen de la dirección, límites del alojamiento y los archivos instalados. En las 57 decisiones de bolsa observadas hubo cero rechazos y cero fallos temporales. Muestra limitada a agregar y consultar cantidades.

###### WEB-09 · Recuperar productos ocultos por filtros y paginación

- [x] P0 · Catálogo y QA · 1–2 d · Depende de -
- Separar de WEB-06 la navegación por categorías. Comparar las referencias elegibles de Skin Care, Hair Care y Make Up contra el listado completo. Revisar tipo de piel, categoría, marca, precio abierto, orden, combinación sin resultados, enlace compartido y botón Atrás. Compartir pruebas con CAP-08.
- **Aceptación.** Con inventario equivalente al publicado, recorrer todas las páginas sin omitir ni repetir referencias. Verificar la pertenencia al filtro en cada página con y sin JavaScript. Incluir un precio mayor de COP 200.000, una variante agotada, recarga, cambio de orden y recuperación tras error móvil.
- Avance · 2026-12-29 · Se reconstruyeron categorías, precios públicos y disponibilidad con las 634 referencias públicas. Con y sin JavaScript se recorrieron 12 páginas de Skin Care con 273 elegibles, dos de Hair Care con 25 y cuatro de Make Up con 77. El filtro de piel grasa devuelve 223 referencias en diez páginas. La base 69603 pertenece a Maquillaje y tiene una etiqueta de necesidad, queda fuera de la rama de Rutina de Skin Care. Las existencias internas por presentación se probaron aparte en WooCommerce local.
- Evidencia · 2026-12-29 · 56 páginas del catálogo y filtro con y sin JavaScript, sin repeticiones ni faltantes dentro de cada grupo. Pasaron 46 controles de filtrado, la prueba de presentación barata agotada, 28 recorridos de filtros y cuatro repeticiones con historial. Incluye precios mayores de COP 200.000, orden, recarga, retroceso y reintento móvil.

###### WEB-10 · Llevar Entrega inmediata a productos comprables

- [x] P1 · Tienda y bodega · 1–2 d · Depende de -
- Definir con bodega qué califica para despacho inmediato, hora de corte y restricciones por zona. Enlazar desde el pie y la navegación un catálogo con existencias reales por presentación, precio y filtros. Si solo se puede confirmar stock, comunicar disponibilidad sin prometer entrega el mismo día.
- **Aceptación.** Comprobar el destino desde móvil y escritorio con una referencia disponible, otra agotada y un encargo. Poder llegar a bolsa, cambiar filtro y volver. Retirar la última unidad vendida y ofrecer una salida útil si se agota el listado.
- Avance · 2026-12-29 · Productos disponibles conserva el filtro de familia, la paginación y la bolsa. El ensayo de WooCommerce en base aislada filtró una referencia agotada, otra por encargo, otra virtual y una sin precio. La única referencia disponible desapareció al reservar la última unidad. El listado vacío ofreció quitar filtros y el producto regresó tras liberarse el stock. La etiqueta evita prometer una entrega sin plazo confirmado.
- Evidencia · 2026-12-29 · Cinco perfiles de Chromium y WebKit pasaron el recorrido de navegación y bolsa con cambio de filtro y Atrás. En WooCommerce aislado se validó el paso de una unidad a cero y de vuelta a una.

###### WEB-11 · Estimar flete y fecha antes de pedir datos de pago

- [ ] P1 · Checkout y logística · 2–3 d · Depende de -
- Permitir cotizar por destino en la ficha y antes de iniciar checkout con el cálculo que usa WooCommerce. Distinguir preparación y tránsito, días hábiles, zona, hora de corte, pedido mixto, cobertura y umbral después de cupón. Confirmar los rangos con logística.
- **Aceptación.** Para las tres zonas verificar importe, rango de fechas y cambio de destino con COP 299.999, 300.000 y 300.001. Repetir con cupón y fin de semana. Si la cotización falla, retirar la anterior y permitir reintento. Sin fecha inventada ni dirección completa para hacer la consulta.
- Avance · 2026-12-29 · Validado el cálculo en checkout para tres zonas y COP 299.999, 300.000 y 300.001 después de descuento y cupón de envío. Al cambiar de destino desde Chromium y WebKit con una compra de COP 119.900 el total pasó de 137.900 a 157.900 y luego 129.900. Aún falta llevarlo a la ficha y a la bolsa con plazos confirmados. La ficha, bolsa de WooCommerce y checkout usan la misma tabla de plazos configurados. La estimación por destino antes de entrar al checkout y la validación de fin de semana siguen pendientes.
- Bloqueo · Logística · Faltan los plazos por zona, la hora de corte, el calendario de despacho y las reglas para combinar encargos con existencias.

###### WEB-12 · Mostrar Mis puntos según la sesión y volver al iniciar sesión

- [x] P1 · Cuenta y fidelización · 1–2 d · Depende de -
- En la vista pública de Bubble Points ofrecer «Inicia sesión para consultar tus puntos». Conservar la ruta interna de regreso al autenticar, registrarse o recuperar contraseña. Revisar page-bubble-points.php, page-login.php, la vista de saldo y la caché por sesión.
- **Aceptación.** Invitado sin saldo ni controles de canje. El acceso vuelve a Mis puntos con el saldo de la cuenta correcta. Comprobar saldo cero y positivo, inicio fallido, otra cuenta, cierre, Atrás y caché. Un destino externo o desconocido cae en Mi cuenta.
- Avance · 2026-12-29 · La vista de invitado pide iniciar sesión sin exponer saldo ni controles de canje. Se comprobó el inicio fallido, la conservación del destino, el saldo de 5.017 puntos de una cuenta ficticia, el cierre de sesión y la navegación Atrás, el alta de otra cuenta con saldo cero y la redirección segura a Mi cuenta ante destinos externos o desconocidos. La respuesta incluye no-store. No se enviaron correos.
- Evidencia · 2026-12-29 · Recorridos con dos identidades sintéticas por motor en Chromium y WebKit. La vista de invitado y los destinos se verificaron en cinco perfiles de Playwright con tests/e2e/regression/availability-points.spec.js.

###### WEB-13 · Guiar la selección por tipo de piel, necesidad y presupuesto

- [ ] P1 · Comercial y experiencia web · 2–4 d · Depende de WEB-09, CAP-02
- Ofrecer un recorrido opcional sin registro con facetas y criterios editoriales aprobados. Mostrar por qué encaja cada opción, precio y stock por presentación. Evitar diagnósticos, guardar respuestas sensibles o sustituir filtros manuales. Reutilizar las reglas de catálogo de la asesora cuando proceda.
- **Aceptación.** Probar al menos cinco combinaciones incluidas piel grasa, piel sensible, tope de presupuesto y cero coincidencias. Se pueden editar o borrar respuestas. Medir selección, altas en bolsa y pagos por sesión elegible frente a navegar por categoría.

###### WEB-14 · Permitir comprar una rutina editable en un solo paso

- [ ] P1 · Comercial y WooCommerce · 3–5 d · Depende de CAP-11, CAP-02
- Desde una selección editorial, dejar quitar pasos, elegir presentaciones y ver el costo total antes de agregar. Confirmar precio y existencias en servidor. Reutilizar los productos normales de WooCommerce y conservar la bolsa anterior. No requiere un recomendador automático.
- **Aceptación.** Probar dos rutinas con precio, cupón, último artículo agotado y doble toque. Ante cambio de stock o precio volver a pedir confirmación sin adiciones parciales silenciosas. Una venta con líneas correctas, cantidades editables y margen medible por rutina.

###### WEB-15 · Ofrecer alternativas disponibles en fichas agotadas

- [ ] P1 · Catálogo y experiencia web · 1–2 d · Depende de CAP-02
- Ampliar a la ficha y tarjetas agotadas el comportamiento de búsqueda de WEB-06. Proponer opciones revisadas por finalidad, presentación y precio. Separar sustituto de aviso de reposición. Reutilizar NEG01 si corresponde. No condicionar la consulta a dejar datos.
- **Aceptación.** En móvil, probar producto totalmente agotado, una opción disponible y ausencia de sustituto. No seleccionar ni agregar automáticamente. Revalidar al tocar. Medir selección y compra del sustituto. El aviso queda apagado hasta verificar permisos y atención con AUT-01 y RET-01.
- Avance · 2026-12-29 · Productos vinculados admite hasta tres referencias revisadas. La ficha agotada descarta las que pierdan stock. Se probaron selección consentida y ausencia de sustituto. Falta configurar referencias reales y comprobar compra atribuida. El contacto por WhatsApp no activa suscripciones.
- Avance · 2026-12-31 · Al tocar un sustituto, su ficha se pide sin caché de página y lee el stock actual. Si se agotó entre tanto, lo informa y no agrega nada. `tests/sold-out-alternatives-integration.php` cubre en local los tres casos: agotado con sustitutos, opción disponible y ausencia de sustituto (36 comprobaciones). Falta probar en móvil real y medir selección y compra con tráfico real.

###### OPS-04 · Comprobar correo transaccional y tareas de tienda

- [ ] P1 · Operación y soporte · 1–2 d · Depende de -
- Inventariar transportador SMTP, remitente del dominio, SPF, DKIM, DMARC, rebotes, WP-Cron y Action Scheduler. Separar respuestas de la pasarela, mensajes a cliente y avisos al equipo. Revisar duplicados de pedido fallido, colas atascadas y caducidad. Usar buzones y pedidos de ensayo.
- **Aceptación.** Acreditar entrega en buzón y autenticación de cada tipo de mensaje de ensayo. Un evento repetido no duplica la misma notificación al mismo destinatario. Probar alerta de cola vencida y recuperación sin contactar clientes reales. Registrar responsable y canal de contingencia.
- Avance · 2026-12-29 · En Local se reprodujeron avisos duplicados de fallo y reembolso y un error con pedidos eliminados. MVP2 evita repeticiones automáticas, descarta avisos atrasados que contradicen al pedido, conserva el aviso operativo y distingue los retrasos de cobro, correo y medición. Pasan 20 comprobaciones con HPOS y transporte interceptado y 23 de colas, incluida la recuperación. El dominio público respondió con un registro SPF y sin registro DMARC en dos consultas DNS. Verificar en servidor el proveedor activo, DKIM, DMARC, cron, entregas y rebotes en buzones de ensayo, responsable y canal según la [guía operativa](docs/correo-y-colas.md). El correo de compra de BSC se detiene antes de consultar el destinatario cuando Wompi anula un pago ya aprobado. La prueba local verifica que una confirmación en cola no sale tras una anulación. Se ejecutaron 20 verificaciones de correos y colas en el lote de ensayo sin entrega a destinatarios. Las comprobaciones incluyeron recuperación de una tarea vencida y retirada de los datos de prueba.
- Bloqueo · Acceso · Se necesita un buzón de ensayo y cabeceras de entrega para validar autenticación y llegada sin contactar clientes.

##### Fase 4 · Venta conversacional y traspaso

###### BOT-01 · Preparar catálogo y evaluación de la asesora

- [ ] P1 · Comercial y QA · 2–4 d · Depende de CAP-02, WA-01
- Transformar objeciones agrupadas en 30 escenarios ficticios con catálogo autorizado y reglas de uso, presupuesto y existencias. Probar `plugins/bsc-chat/src/Application/Simulation/`. Coordinar IA34, OPS10 y SIM06.
- **Aceptación.** Incluir negación, producto ambiguo, piel sensible, pago incierto, última unidad y proveedor caído. Cero precios inventados, diagnósticos o pedidos sin aceptación. Registrar fallos por escenario.

###### BOT-02 · Conectar selección y pago con el almacén

- [ ] P0 · Backend y datos · 2–4 d · Depende de BOT-01, WEB-02, BI14, QA12
- Vincular episodio, versión aceptada, pedido Woo, reserva y evento de pago a la capa de datos. Reutilizar `WhatsAppOrder`, `WompiCheckout` y el gestor. Revisar ventas, puntos, perfil, cambio de dirección y facturación invitada.
- **Aceptación.** Prueba integrada local con dos destinos, reintento y cambio de precio. Si cambia el total se vuelve a solicitar confirmación. Sin compra repetida ni atribución doble. Importe del bot procede del servidor.

###### BOT-03 · Validar operación supervisada por canal

- [ ] P0 · Operaciones y QA · 2–3 d · Depende de BOT-02, FIN01, STG01, QA06, QA05, VT19, LAN01, LAN02
- Aplicar [preflight](docs/chat-bsc/operacion/preflight-salida.md) a tienda, correo, Meta y entorno de pagos. Establecer turnos, tiempo objetivo, alertas de cola, tope de IA y traspaso. Confirmar qué número usa la familia y plan de retorno.
- **Aceptación.** Ensayar sin salida real hasta obtener permisos de piloto. Una asesora toma el hilo y el bot se detiene. Restaurar ante caída y conciliar estados inciertos. Adjuntar acta por canal sin credenciales.

###### BOT-04 · Subir autonomía solo en tareas validadas

- [ ] P1 · Responsable de atención · 2–4 d · Depende de BOT-03, OPS-01, LAN03, LAN04
- Medir Web al 10 %, ampliar por cohortes y WhatsApp supervisado siguiendo el tablero. Activar primero preguntas frecuentes, disponibilidad y guías verificadas. Instagram requiere LAN07 por separado. Selección y pago solo después de control.
- **Aceptación.** Auditar primeros 20 hilos de cada nivel y todos los incidentes. Cero errores críticos, traspaso disponible y tiempo p95 de checkout dentro del límite. Comparar cierre neto con atención habitual. Interruptor por capacidad ensayado.

##### Fase 5 · Despacho y servicio

###### LOG-01 · Preparar picking y autorizar salida

- [ ] P0 · Bodega y backend · 2–3 d · Depende de DW-07, WEB-02
- Crear bandeja de pedidos acreditados, preparación por código de ubicación, cantidades, verificación de variante, lote, dirección y empaque. Distinguir recogida, encargo, taller y venta física. Conservar intervención del equipo de bodega.
- **Aceptación.** Entrada sola, pedido mixto, pago incierto y cambio de dirección. Solo el bulto de mercancía autorizado pasa a guía. Escaneo erróneo detiene salida sin perder stock.

###### LOG-02 · Cotizar y emitir una guía por paquete

- [ ] P1 · Logística e integración · 2–4 d · Depende de LOG-01, POS06
- Validar contrato de primera transportadora, cobertura, dimensiones, costo y recogida en entorno de ensayo. Usar referencia estable por paquete y conservar registro manual. Registrar flete real para margen.
- **Aceptación.** Ante timeout después de solicitar, consultar antes de reintentar. El doble clic no factura otra guía. Si no hay respuesta concluyente, dejar en revisión. Comparar factura del operador y costo cargado.

###### LOG-03 · Dar seguimiento y atender incidencias

- [ ] P1 · Atención y bodega · 2–3 d · Depende de LOG-02, CNX04, VT14, VT15
- Separar guía creada, recogida, tránsito, entrega, novedad y retorno. Conservar historial y estimación por zona. Integrar `admin/bsc-orders-page.php` con chat y correo. Un reclamo abierto suspende promociones.
- **Aceptación.** Evento duplicado o antiguo no retrocede estado. Solo comprador verificado ve guía. Demora, daño y faltante abren caso con dueño y plazo. Si falla el bot se conserva acceso manual al caso.

###### LOG-04 · Conciliar devolución y cierre de servicio

- [ ] P1 · Finanzas y atención · 2–4 d · Depende de LOG-03, DW-09
- Aprobar devolución con responsable, reconciliar reintegro, estado de artículo, costo de retorno, stock vendible, puntos y comunicaciones. Diferenciar entrega confirmada y guía generada.
- **Aceptación.** Devolución parcial y total repetidas afectan una vez el saldo correcto. Artículo dañado no vuelve al disponible. Se cierra caso, se revierte crédito comercial y se conserva auditoría.

##### Fase 6 · Retención, capacidad y crecimiento

###### RET-01 · Activar recompra y avisos con permiso

- [ ] P1 · CRM y atención · 2–3 d · Depende de BI-05, WEB-03, SEG01, SEG02, MKT14, VT16, DAT01, LAN05
- Usar periodo observado por artículo y última compra elegible para una propuesta de reposición. Coordinar carrito, puntos, stock y avisos en un único calendario. Al enviar, releer compra, baja, inventario y caso abierto.
- **Aceptación.** Una persona en dos listas recibe como máximo un contacto válido. Ejercitar baja y nueva compra entre planificación y envío. Comprobar no contacto y grupo de reserva. Informe de quejas y recompra. Incluir un aviso puntual de reposición solicitado desde la ficha. Aislarlo de recurrencia y carrito, comprobar la variante disponible al enviar y cerrar la solicitud después del aviso o de su baja.

###### RET-02 · Medir continuidad después del taller

- [ ] P1 · Talleres y datos · 1–3 d · Depende de CAP-04, BI-05
- Enlazar asistencia de `plugins/talleres/` con QR, cesta, redención y recompra posterior por identidad comprobada. Medir grupos comparables con y sin recordatorio autorizado. Respetar permiso por finalidad.
- **Aceptación.** Entrada y producto en una orden no duplican el ingreso por cliente. Mostrar costo por asistente, margen de fecha y ventas posteriores separadas. Excluir ventanas inmaduras y declarar personas sin vínculo.

###### RET-03 · Validar margen adicional y presupuesto

- [ ] P1 · Dirección y analítica · 2–3 d · Depende de BI-03, RET-01, LAN06, CNX05, BI16
- Definir prueba con muestra y horizonte antes de lanzar, control por persona elegible y métricas de seguridad. Comparar margen neto por elegible, costos de canal y devoluciones maduras. Registrar impacto de desplazamiento entre medios.
- **Aceptación.** Prueba con ventas atribuidas pero sin incremento devuelve resultado inconcluso o negativo. Sin subir presupuesto por aperturas o ventas brutas. Solo considerar ahorro de caja efectivamente evitado.
- Avance · 2026-12-31 · Evaluador sin conexión en [incrementalidad](docs/incrementalidad.md): plan con huella antes del lanzamiento, control por persona elegible, margen neto con devoluciones maduras y ahorro de caja evitado. Ventas atribuidas sin incremento dan inconcluso o negativo. Faltan la primera prueba real y los agregados desde BI-03 y RET-01.

###### AUT-01 · Unificar autorizaciones y bajas de mensajes comerciales

- [ ] P1 · Privacidad y CRM · 2–3 d · Depende de -
- Definir con atención quién administra el permiso por finalidad y canal. Conectar formularios de tienda, correo y chat con los registros ya previstos en Chat BSC. Guardar origen, versión, fecha, vigencia y retiro mínimos. Separar comunicaciones operativas, permiso de seguimiento y permiso comercial.
- **Aceptación.** Con contactos ficticios ensayar alta, falta de prueba, baja entre planificación y envío, pedido pagado, incidencia abierta y dos automatizaciones en conflicto. Un solo contacto permitido o ninguno. Exigir registro de decisión, límite de frecuencia, pausa general y prueba sin salida antes de cualquier piloto.
- Avance · 2026-12-29 · Pasaron 25 suites de autorizaciones, marketing, bajas y talleres, con contactos ficticios y transporte apagado. Se hizo una prueba de concurrencia de correo y chat con MySQL durante 12 rondas. Se verificaron ausencia de evidencia, retirada antes de contactar, pago posterior, incidencia, límite de siete días y módulo en pausa. La tienda todavía no registra un proveedor del permiso específico de recuperación por correo. Sin proveedor se omite el contacto.
- Bloqueo · Decisión · Atención debe definir quién administra las autorizaciones, qué texto se acepta por finalidad y cuál es la fuente verificable de los permisos de correo. La integración de los formularios sigue pendiente.

###### AUT-02 · Alertar al equipo por agotados y demanda sin atender

- [ ] P1 · Compras y datos · 1–2 d · Depende de DW-07
- Combinar inventario vendible por variante, reservas, búsquedas sin resultado, interés en agotados y pedidos fallidos por stock. Priorizar por margen disponible y plazo de reposición cuando haya datos. Alimentar OPS-02 sin enviar mensajes a clientes ni crear órdenes de compra.
- **Aceptación.** Simular caída bajo mínimo, demanda sin existencias, error de sincronización y reposición. Una alerta interna por referencia e incidente, con responsable, motivo, fecha del dato y acción. Cerrar al recuperarse. Distinguir señal de interés, persona y venta.

###### RET-04 · Hacer visibles los beneficios y conciliar Bubble Points

- [ ] P1 · Fidelización y caja · 2–3 d · Depende de WEB-12, WEB-01
- Explicar cómo se obtienen, cuándo están disponibles y cuánto descuentan los puntos según las reglas aprobadas. Mostrar el impacto antes del canje y en el recibo. Conciliar movimientos por pedido, reintento, anulación, vencimiento si aplica y devolución.
- **Aceptación.** Probar invitado, cuenta sin saldo y con saldo, dos pestañas, cupón, compra repetida y devolución parcial y total. Un solo cargo o abono por movimiento. El total coincide con WooCommerce y caja. Medir canje, recompra y margen tras descuentos.

###### OPS-01 · Operar fallos sin detener el negocio

- [ ] P0 · Infraestructura y QA · 2–4 d · Depende de DW-10, WEB-02
- Instrumentar alertas de pago sin orden, cola, stock negativo, chat sin responsable, gasto, corte atrasado y guía incierta. Probar copia, reversión y flags del chat, almacén y transportadora por separado. Preparar tareas permanentes fuera del ciclo del tema.
- **Aceptación.** Con proveedor lento y diez chats, acuse p95 inferior a 1 s y checkout p95 hasta 10 % sobre la base. Comprobar restauración y canal manual. Repetir OPS08 y QA09 en infraestructura autorizada para chat real.

###### OPS-02 · Reponer según caja, margen y demanda

- [ ] P1 · Compras · 2–3 d · Depende de DW-06, DW-07, BI-05
- Calcular sugerido por variante con ventas en días disponibles, plazo y variación del proveedor, inventario entrante, vencimientos, mínimo de compra y tope de capital. Simular contra la regla actual. Conservar aprobación de compras.
- **Aceptación.** Agotado prolongado no equivale a demanda nula. Referencia nueva queda en revisión. Evaluar error en semanas posteriores, capital y agotados. Ninguna orden automática sin aprobación.

###### OPS-03 · Decidir el siguiente escalón de ventas

- [ ] P2 · Dirección y finanzas · 1–2 d · Depende de BI-04, CAP-05, RET-02, OPS-01
- Revisar semanalmente la brecha y mensualmente el paso 5 → 10 → 15 → 20 millones, con aforo, rotación, capital de trabajo, costo de equipo, devoluciones y resultados por canal. Revisar por separado autonomía completa y FIN02.
- **Aceptación.** Acta de continuar, repetir o frenar con cifra, propietario y fecha. Ampliar solo los flujos ya aprobados. No exigir que el chat esté terminado para vender desde web o presencial.

<!-- bsc-plan:end -->

#### Control de salida

**Comprobación del recorrido.** Ejecutar `node tools/bsc-storefront-probe.cjs public RUTA_ABSOLUTA_DEL_ESTADO` desde un ejecutor privado con Playwright. Usar un archivo JSON exclusivo fuera de la carpeta pública y ejecuciones sucesivas, sin solapamiento. Este modo consulta solo páginas públicas y termina en la ficha antes de modificar la bolsa. El modo `local` exige una instalación aislada en el puerto 18717, un artículo de prueba crema-bsc-qa de COP 119.900, cinco unidades, tarifa de Bogotá de COP 10.000 y Wompi simulado. Usar otra ruta de estado. Ante dos fallos consecutivos se emite una señal `alert`, que se mantiene como incidente con código de salida 2. Avisar una vez por señal y otra al recibir `recovered`. El código 1 requiere revisar el ejecutor. Si falla la compra tras un despliegue, confirmar manualmente, pausar el lote y restaurar el código anterior sin sustituir los pedidos por una copia antigua. Si falta stock, comprobar primero la referencia. No enviar avisos a compradores.

**Cada día.** Una persona responsable por turno revisa pagos no conciliados, pedidos listos sin preparar, guías detenidas, conversaciones que esperan a una persona, referencias críticas y fecha del corte. El sistema propone las siguientes tres acciones ordenadas por pérdida de servicio, riesgo y margen recuperable. La prioridad de una incidencia de cliente supera una promoción.

**Cada semana.** Dirección revisa neto por línea frente a meta, contribución, nuevos compradores, cohortes de recompra, costo de adquisición, agotados ponderados, pedidos entregados a tiempo y minutos humanos por pedido. Calcular autonomía como pedidos elegibles entregados sin intervención comercial manual sobre elegibles entregados. Informar cobertura sobre todos los pedidos, exclusiones y tareas físicas aparte. Mostrar contactos que reabren en 72 h junto a resolución del bot. Conservar comentarios comerciales en categorías agregadas.

**Cada liberación.** Datos ficticios → staging aislado → piloto interno → segmento controlado → ampliación por canal. Verificar la [secuencia de salida del chat](docs/chat-bsc/operacion/preflight-salida.md) y [despliegue](DEPLOYMENT.md) mediante MVP2 y revisión hacia main. Registrar código, versión de configuración, responsable de guardia, conteos de prueba, tiempo de reversión y decisión. Ensayar compra web directa con el bot y el almacén apagados.

- El bot puede informar desde catálogo, sugerir, armar borrador y ofrecer pago después de aceptación explícita. La tienda decide stock, precios, cupones, totales y reserva. Solo la conciliación de un [evento de Wompi](https://docs.wompi.co/docs/colombia/eventos/) o el flujo autorizado de otro medio acredita dinero.
- Verificar titularidad antes de leer datos privados. Consultas clínicas, reclamaciones delicadas, descuentos excepcionales, devoluciones, cambios de dirección tras pago, compras a proveedores y validación física requieren revisión humana. Un mensaje comercial exige permiso vigente, canal autorizado y límite de frecuencia. Diferenciar avisos del pedido y campañas.
- Cortar automáticamente la capacidad afectada ante cruce de identidad, cobro, guía o reserva duplicada, contacto no autorizado o monto inconsistente. Congelar tarea incierta y consultar al proveedor antes de reintentar. Devolver el hilo a una persona, mantener caja y no borrar evidencias. Tras corregir, reproducir el caso y reiniciar con segmento pequeño.
- Si el almacén está atrasado, mostrar antigüedad y suspender decisiones automáticas basadas en el corte. Si la analítica difiere de la caja, preservar ambas versiones y explicar la diferencia. Ningún algoritmo ajusta precios, ordena mercancía o aumenta inversión por una correlación.

**Cierre de la iniciativa.** Exigir evidencia operativa de todas las etapas habilitadas, margen favorable, cohortes maduras, estabilización de la meta y control de costos y soporte. La meta comercial y la aceptación técnica de Chat BSC son hitos independientes.

### Histórico anterior al plan de automatización

Tickets recientes integrados/completados:

- Account edit iOS select height: normalizar selects de "Tipo de piel" y "Sensibilidad" para Safari/iPhone.
- Bubble Creators required social links: Instagram/TikTok obligatorios como URL valida de plataforma.
- Bubble Creators success/email routing: success sin recuadro/emoji y email dedicado `bsc_creator_email`.
- Checkout/cart/coupon/shipping audit: alinear totales, cupones, envio y resumen.
- Checkout empty cart state: redirigir checkout vacio a cart empty state.
- Empty cart recommended products: mostrar recomendados bajo "Volver a la tienda".
- Footer account link orders: "Mi cuenta" del footer apunta a ordenes.
- Menu nav image category links: imagenes del mega menu apuntan a group category roots.
- Group category filters: filtros en top-level groups.
- Hide zero dual-stock products: ocultar productos con stock dual total cero.
- Mobile description typography: arreglar bloque SCSS mobile para `.bsc__description`.
- PHP bootstrap refactor phase 1: mover hooks runtime a `inc/security`, `inc/performance`, `inc/routing`, `inc/product`.
- Shop breadcrumbs two-step groups: ocultar breadcrumb intermedio en grupos principales.
- Shop subcategory full-width layout: links de sub-subcategoria full width y sidebar debajo.
- Full codebase audit roadmap: auditoria consolidada en este roadmap.

Tickets historicos que quedan como referencia/seguimiento:

- Green Grape add-to-cart failure: verificar producto especifico en home y PDP si vuelve a aparecer.
- PHP refactorization audit plan: seguir refactors por fases, empezando por bajo riesgo.
- Deep theme audit: base de los P0/P1/P2 listados abajo.

La [conciliación de requisitos históricos #317](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/317#issuecomment-8225973481) enlaza cada antecedente con su evidencia y los pendientes que conserva. El [índice de tienda #301](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/301) permite consultar los controles por código.

## Changelog consolidado

Unreleased/MVP2:

- Pre-GO deploy/url hardening: `lint:local-urls` bloquea hosts locales en codigo productivo, previews de email usan `example.invalid`, y el roadmap documenta deploy, rollback, cache, search-replace dry-run y checklist de configuracion productiva.
- SCSS source-of-truth: admin CSS, Bubble Points admin y coming soon migrados a entrypoints en `sass/`; `compile:css`, `lint:scss` y `lint:css-build` cubren todos los entrypoints y bloquean CSS sin fuente Sass.
- Post-MVP2 hardening tickets 4-10: stock report server-side, CSS build sync gate, WooCommerce template audit, checkout edge smoke, fixture seed bootstrap, stock/Bubble Points domain guards, dependency/assets audit and PHP output/request baselines.
- P3 admin CRM slice: panel Newsletter BSC con filtros, busqueda, CSV, estados y notas; panel Bubble Creators alineado a estados `nuevo/contactado/aprobado/descartado`, origen visible y notas internas.
- P3 dashboard operativo: filtro de periodo en Dashboard BSC, ventas ocultas para roles sin permisos financieros y accesos rapidos filtrados por permiso.
- P3 recomendaciones: helper central filtra productos publicados, comprables y en stock; estrategia deterministica por relacionados, categorias y fallback de ultimos productos.
- P3 emails operativos: log por orden para correos transaccionales/followups con dedupe por tipo y tracking, visible en Emails BSC.
- P3 monitoreo post-launch: panel BSC > Monitoreo con owner editable, checklist diario, procedimiento de incidente, senales de PHP/JS, checkout, emails, followup cron y picos de rate limit.
- P2 release-slice cerrado: `lint:encoding` bloqueante contra mojibake, auditor incremental `audit:php-requests`, smoke de formularios publicos y gate Playwright de errores de consola.
- Calidad frontend P2: limpieza de mojibake en comentarios/scripts/admin, `cart.js` sin emojis corruptos en `console.error`, y desactivado el slider legacy `bsc-filter-slider-script` en archivos de producto porque rompia categorias sin el markup antiguo.
- QA P2: nuevos tests `tests/e2e/smoke/public-forms.spec.js` y `tests/e2e/smoke/console-errors.spec.js` cubren home/categoria/PDP/cart/contacto/creators en mobile, tablet y desktop.
- Seguridad/calidad PHP P2: cupones centralizan lectura de `coupon_code` en helper sanitizado y contacto usa el rate limiter uniforme `bsc_rate_limit`.
- P1 release-slice cerrado: rate limiter helper por scope/IP/user, limites para carrito/cupones/review/city reload/newsletter/creator/Bubble Points.
- Admin hardening: dashboard clear-cache por POST+nonce, cupones con delete POST+nonce y validacion de porcentaje/fecha, panel BSC Creators con filtros, estados y CSV.
- UX/accesibilidad P1: mega menu y profile dropdown con `aria-expanded`, `hidden`, Escape/focusout; search con listbox/combobox, keyboard navigation y abort de fetch anterior.
- Performance/estabilidad P1: product cards con `wp_get_attachment_image`, `sizes`, `loading` y `decoding`; cache de busqueda versionado por cambios de producto/categoria; helper Playwright robusto con lazy images.
- Email previews: rutas admin-only con `X-Robots-Tag` noindex y nonce compatible con links admin sin romper fixtures read-only.
- Roles custom `bsc_operator` y `bsc_employee`.
- Admin menu BSC con Pedidos, Productos, Venta Presencial, Informes, Configuracion.
- Pedidos admin con filtros, paginacion, estado inline y tracking.
- Estados custom `wc-preparing` y `wc-shipped`.
- Email de envio HTML con tracking.
- CSV de pedidos y packing print view.
- Informes con KPIs y top productos.
- Stock dual bodega/tienda con clase `BSC_Stock`.
- Venta presencial/showroom con carrito JS y descuento de tienda.
- Cache de busqueda y sliders.
- `BSC_THEME_VERSION` para assets.
- Sizes de imagen BSC y cards con `wp_get_attachment_image`.
- Nonce CSRF en registro.
- Responsive fixes en cuenta, pedidos mobile y direcciones.
- Bubble Points con tickets usados/vencidos y flujo de ledger.
- Scripts condicionales, Swiper/Font Awesome locales, cleanup de assets externos.

Notas de version 1.1.0:

- Swiper y Font Awesome migrados a local.
- Trust signals en checkout.
- Fallback hero estatico.
- Guards ABSPATH y nonces en AJAX criticos.
- Newsletter JS extraido.
- Bubble Creators landing funcional.
- Notices de cupones/search mejorados.
- Cart badge sincronizado.
- Mobile menu cleanup.
- Checkout submit vuelve a WooCommerce.
- Thank-you escaping corregido.
- Transient guard para default pages.

Notas de version 1.0.0:

- Tema inicial basado en Underscores.
- Integracion WooCommerce.
- Hero Swiper CPT.
- Mega menu desktop y mobile sidebar.
- Favoritos.
- Bubble Points interno.
- Paginas custom checkout/cart/mi-cuenta/bubble-points.
- AJAX cart/checkout/coupons/filters/search/newsletter.
- Responsive mobile/desktop.

## Resumen ejecutivo

Estado observado:

1. El custom theme concentra frontend, WooCommerce, admin operativo, inventario, Bubble Points, emails y AJAX publico.
2. El repo tiene una superficie de cambios grande y actualmente hay muchos archivos modificados/no rastreados; antes de release se necesita separar lo que entra de lo que queda fuera.
3. Hay buenas bases de seguridad en varios endpoints: `defined( 'ABSPATH' )`, nonces AJAX y capabilities en admin.
4. La aplicacion no tiene una politica uniforme para rate limiting, validacion, errores de email, exportaciones pesadas, cache e invalidacion.
5. Hay riesgo visible de encoding/mojibake en PHP, JS y comentarios que puede filtrarse a textos de usuario.
6. Hay un bug HTML concreto en reportes de stock que renderiza texto `class="..."` dentro de la pagina admin.
7. Bubble Points ya tiene ledger, pero todavia existen rutas/clases que pueden mutar balances fuera del ledger o sin transaccion real.
8. El sistema de inventario tiene buenos updates atomicos, pero necesita pruebas de concurrencia y proteccion contra doble deduccion en ventas presenciales/manuales.
9. La UI publica depende de JS globales; algunos scripts no tienen guards completos ni accesibilidad de teclado suficiente.
10. La validacion visual existe, pero Safari/iPhone/WebKit no esta cubierto de forma confiable, justo donde la cliente reporto diferencias.

Uso recomendado:

- Registrar nuevas tareas en el frente correspondiente del [roadmap de GitHub](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/219).
- Resolver primero P0, despues P1, despues P2/P3.
- No mezclar refactors grandes con fixes visuales pequenos.
- Cada ticket debe pasar `npm run lint`, `npm run test:e2e:smoke` y, si toca UI, `npm run test:e2e:visual`.
- Para P2/code-quality correr tambien `npm run audit:php-requests` y revisar el inventario no bloqueante.
- Para tickets que tocan checkout, carrito, cuenta, inventario, puntos o admin, agregar QA manual antes de aceptar.

Leyenda de prioridad:

- P0: bloquea release o puede romper ventas, datos, seguridad o operacion diaria.
- P1: alto impacto, debe entrar antes de estabilizar MVP2 si no retrasa un P0.
- P2: mejora importante de calidad, performance, mantenibilidad o UX.
- P3: backlog de producto/operacion, no bloquea release si P0/P1 estan sanos.

## Gate de release recomendado

Antes de deploy:

1. Worktree limpio o con lista aprobada de archivos incluidos.
2. `npm run lint` verde.
3. `npm run test:e2e:smoke` verde.
4. `npm run test:e2e:visual` verde con snapshots actualizados y revisados.
5. QA manual en Chrome desktop, mobile viewport, iPhone/Safari real o WebKit equivalente.
6. Compra completa: catalogo -> producto -> carrito -> checkout -> pago/metodo disponible -> thank you -> cuenta.
7. Operacion admin: pedidos, cambio de estado, tracking, inventario, showroom, reportes, cupones.
8. Emails: contacto, Bubble Creators, orden, tracking, followups y preview admin.
9. Seguridad: roles BSC, access control, endpoints AJAX, nonces y rate limits.
10. Backup y rollback documentados.

---

# P0 - Bloqueadores de release

## BSC-RM-001 - Congelar alcance de cambios y limpiar release slice

Prioridad: P0
Area: Proceso, release, control de riesgo

Problema:
El worktree tiene muchos cambios simultaneos y archivos no rastreados. Sin una frontera clara, cualquier fix pequeno puede salir mezclado con modulos de runtime, CSS compilado, snapshots o artefactos locales.

Evidencia:
- `functions.php` carga modulos nuevos en `inc/performance`, `inc/security`, `inc/product` e `inc/routing`.
- Hay cambios en Sass/CSS, Woo templates, admin, JS, tests y snapshots.
- Existen artefactos locales como `admin.zip`, `admin2.zip`, `Videos/`, `playwright-report/`, `test-results/` y `node_modules/`.

Archivos a inspeccionar:
- `functions.php`
- `style.css`
- `style.css.map`
- `.gitignore`
- `package.json`
- Secciones "Estado actual de release" y "Go-live checklist" en este archivo.

Implementacion minima:
- Crear un ticket de release hygiene.
- Clasificar cada archivo modificado en: entra a MVP2, queda fuera, generado/local, pendiente de decision.
- Asegurar que zip/reportes/videos/resultados no entren a commits.
- Recompilar CSS desde Sass si `style.css` esta desalineado.
- Documentar decision en changelog o release status.

Criterios de aceptacion:
- `git status --short` solo muestra archivos intencionales antes del commit.
- No hay artefactos generados ni zips incluidos en el paquete.
- El release status indica exactamente que tickets entran.

QA:
- Ejecutar `npm run lint`.
- Ejecutar smoke completo.
- Revisar `npm run bundle` o proceso de paquete si aplica.

Riesgo:
Alto. Mezclar cambios sin frontera puede introducir regresiones invisibles en checkout, admin o CSS.

## BSC-RM-002 - Restaurar baseline visual verde y registrar diferencias reales

Prioridad: P0
Area: QA visual, UI

Problema:
La suite visual existe, pero hay evidencia de snapshots desalineados y reportes generados. Si los baselines estan obsoletos, la suite deja de servir como gate.

Evidencia:
- Carpetas `tests/e2e/visual/*` y snapshots existen.
- `playwright-report/` y `test-results/` aparecen en el workspace.
- Reportes anteriores mencionan diffs visuales pequenos en cuenta.

Archivos a inspeccionar:
- `tests/e2e/visual/*.spec.js`
- `tests/e2e/visual/*-snapshots/*`
- `playwright.config.js`
- Seccion "Estado actual de release" en este archivo.

Implementacion minima:
- Correr visual suite en estado controlado.
- Separar fallos reales de snapshots obsoletos.
- Actualizar snapshots solo despues de revision humana.
- Agregar nota de vista/viewport a cada cambio visual aceptado.

Criterios de aceptacion:
- `npm run test:e2e:visual` verde.
- Cada snapshot actualizado tiene motivo en ticket/changelog.
- No se aceptan cambios visuales "porque paso local" sin screenshot revisado.

QA:
- Revisar screenshots de home, catalogo, producto, carrito, checkout, mi cuenta, login y admin critico.

Riesgo:
Alto. Sin baseline confiable se escapan regresiones de layout.

## BSC-RM-003 - Instalar o habilitar validacion WebKit/Safari/iPhone

Prioridad: P0
Area: QA cross-browser
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- Se agrego gate dedicado `npm run test:e2e:webkit`.
- Playwright activa proyectos WebKit solo cuando `PW_ENABLE_WEBKIT_GATE=1`, evitando que smoke/visual base dupliquen costo.
- Cobertura WebKit actual: cuenta/edit-account con controles de fecha/select robustos, producto, carrito y checkout en `webkit-iphone` y `webkit-desktop`.
- Validado con `npm run test:e2e:webkit`: 4 passed.

Problema:
La cliente reporto diferencias en Safari/iPhone y el entorno local no garantiza WebKit. Los fixes CSS pueden verse correctos en Chrome y fallar en iOS.

Evidencia:
- Reporte reciente de selects del perfil distintos en Safari/iPhone.
- Playwright WebKit no estaba disponible de forma confiable en la maquina.

Archivos a inspeccionar:
- `playwright.config.js`
- `tests/e2e/smoke/*.spec.js`
- `tests/e2e/visual/*.spec.js`
- `sass/pages/_page-account.scss`
- `woocommerce/myaccount/form-edit-account.php`

Implementacion minima:
- Agregar proyecto WebKit en Playwright si el runtime lo soporta.
- Si local no soporta WebKit, definir BrowserStack/LambdaTest/device real como gate manual.
- Crear smoke visual especifico para `/my-account/edit-account/` en mobile Safari.

Criterios de aceptacion:
- Existe evidencia de captura Safari/WebKit para cuenta, carrito, checkout y producto.
- El gate de release documenta como se valida Safari.

QA:
- iPhone Safari real: mi cuenta, selects, checkout city/state, add to cart, mobile menu.

Riesgo:
Alto. iOS es el navegador de la cliente y ya produjo un bug visible.

## BSC-RM-004 - Corregir HTML roto y encoding en Reportes de stock

Prioridad: P0
Area: Admin UI, calidad

Problema:
La pagina de reportes de stock renderiza un atributo duplicado como texto visible. Ademas el archivo contiene mojibake severo.

Evidencia:
- `admin/bsc-reports-page.php:508` contiene el input correcto.
- `admin/bsc-reports-page.php:509` contiene una segunda linea `class="bsc-admin-reports__stock-search-input">`.
- El mismo archivo contiene cadenas corruptas tipo mojibake UTF-8 mal decodificado.

Archivos a inspeccionar:
- `admin/bsc-reports-page.php`
- `js/admin/bsc-reports.js`
- `sass/admin/_bsc-reports.scss` o Sass admin equivalente

Implementacion minima:
- Eliminar HTML duplicado.
- Reparar textos visibles en espanol.
- Evitar tocar logica SQL en este ticket salvo que sea necesario.
- Agregar assertion smoke/admin para que el texto `class="bsc-admin-reports__stock-search-input"` no aparezca visible.

Criterios de aceptacion:
- Reportes de stock no muestra texto roto.
- El buscador de stock funciona.
- No hay mojibake visible en labels principales de reportes.

QA:
- Abrir WP Admin -> BSC -> Informes -> Stock.
- Buscar por nombre/SKU.
- Cambiar filtros y orden.

Riesgo:
Medio. Es visible para operacion y erosiona confianza en admin.

## BSC-RM-005 - Restringir dashboard BSC y evitar fuga de KPIs a roles bajos

Prioridad: P0
Area: Seguridad, roles, admin

Problema:
El menu principal BSC usa capability `read`; el dashboard puede mostrar KPIs, pedidos recientes y stock a usuarios con acceso basico.

Evidencia:
- `admin/bsc-admin-menu.php` registra el top-level menu con capability amplia.
- Subpaginas usan helper de acceso, pero el dashboard principal puede quedar demasiado abierto.

Archivos a inspeccionar:
- `admin/bsc-admin-menu.php`
- `admin/bsc-access-page.php`
- `includes/class-bsc-permissions.php`
- `includes/class-bsc-roles.php`

Implementacion minima:
- Aplicar `bsc_current_user_has_bsc_page_access` o capability equivalente tambien al dashboard.
- Si un rol no tiene permisos, mostrar pantalla de acceso denegado sin KPIs.
- Revisar que operadores/empleados mantengan solo las paginas necesarias.

Criterios de aceptacion:
- Usuario con solo `read` no ve KPIs ni pedidos.
- Shop manager/admin conservan acceso.
- Roles BSC custom ven solo paginas autorizadas.

QA:
- Probar con admin, shop_manager, bsc_operator, bsc_employee y subscriber.

Riesgo:
Alto. Exposicion de datos operativos y clientes.

## BSC-RM-006 - Usar email configurable de contacto y manejar fallos de wp_mail

Prioridad: P0
Area: Formularios, operacion, emails

Problema:
La pagina de ajustes expone emails operativos, pero el formulario de contacto sigue usando constante/admin email. Ademas los formularios pueden devolver exito aunque `wp_mail` falle.

Evidencia:
- `functions.php` define `BSC_CONTACT_EMAIL`.
- `admin/bsc-admin-menu.php` guarda `bsc_contact_email` y `bsc_creator_email`.
- `inc/ajax/contact-actions.php` usa fallback constante/admin.
- `inc/ajax/creator-actions.php` llama `wp_mail` sin validar resultado.

Archivos a inspeccionar:
- `inc/ajax/contact-actions.php`
- `inc/ajax/creator-actions.php`
- `admin/bsc-admin-menu.php`
- `emails/bsc-email-helpers.php`
- `js/contact.js`
- `js/creator-apply.js`

Implementacion minima:
- Crear helper unico para resolver emails operativos.
- Contacto debe enviar a `bsc_contact_email`.
- Bubble Creators debe enviar a `bsc_creator_email`.
- Si `wp_mail` falla, registrar error y devolver mensaje honesto al usuario.
- Mantener mensaje publico generico para no filtrar config.

Criterios de aceptacion:
- Emails llegan al destino configurado en BSC Settings.
- Formulario no reporta exito si mail falla.
- Hay log admin/debug seguro para fallos de envio.

QA:
- Configurar emails distintos para contacto y creators.
- Enviar ambos formularios.
- Simular mail failure si es posible.

Riesgo:
Alto. Leads y mensajes pueden perderse o mezclarse con quejas/contacto.

## BSC-RM-007 - Unificar Bubble Points en un solo flujo ledger-safe

Prioridad: P0
Area: Datos, fidelizacion, dinero/promos

Problema:
Bubble Points tiene un ledger, pero la clase `BSC_Bubble_Points` todavia permite `add`, `deduct` y `set` directos sobre user meta. Eso puede crear balances sin historial o desalineados.

Evidencia:
- `plugins/bubble-points/includes/store.php` implementa ledger y lock por usuario.
- `plugins/bubble-points/classes/class-bsc-bubble-points.php` muta `bsc_bubble_points` directamente.
- Hay fallback legacy con `_bsc_bp_points` y `_bsc_bp_log`.

Archivos a inspeccionar:
- `plugins/bubble-points/includes/store.php`
- `plugins/bubble-points/classes/class-bsc-bubble-points.php`
- `plugins/bubble-points/includes/redeem.php`
- `plugins/bubble-points/ajax/redeem.php`
- `plugins/bubble-points/admin/admin-actions.php`
- `plugins/bubble-points/admin/admin-handlers.php`
- `plugins/bubble-points/seeds/demo1.php`

Implementacion minima:
- Hacer que toda mutacion pase por `bsc_bp_add_ledger_entry`.
- Dejar metodos directos como wrappers con reason/meta obligatoria o deprecarlos.
- Crear reconciliacion: balance meta = SUM ledger.
- Agregar comando/admin tool de auditoria de balances.

Criterios de aceptacion:
- No hay mutacion directa de `bsc_bubble_points` fuera del store autorizado.
- Cada cambio tiene ledger row con reason.
- Reconciliacion detecta y corrige diferencias.

QA:
- Completar orden y otorgar puntos.
- Redimir puntos.
- Ajuste manual desde admin.
- Recalcular y comparar balance.

Riesgo:
Alto. Los puntos equivalen a descuentos y pueden afectar dinero real.

## BSC-RM-008 - Blindar inventario contra doble deduccion y carreras

Prioridad: P0
Area: Inventario, operaciones, ventas

Problema:
El sistema de stock hace updates atomicos, pero las rutas de deduccion presencial/manual necesitan locks/idempotencia igual de estricta que pedidos web.

Evidencia:
- `includes/class-bsc-stock.php` usa SQL atomico para no dejar stock negativo.
- La deduccion web marca allocation por order item.
- `deduct_tienda()` no evidencia un guard idempotente equivalente por venta presencial o evento manual.

Archivos a inspeccionar:
- `includes/class-bsc-stock.php`
- `admin/bsc-showroom-page.php`
- `admin/bsc-orders-page.php`
- `admin/bsc-products-page.php`
- `tests/e2e/smoke/*stock*`

Implementacion minima:
- Definir idempotency key por venta/item/admin action.
- Rechazar segunda deduccion del mismo evento.
- Agregar tests de concurrencia basicos para dos requests compitiendo por ultima unidad.
- Agregar logs de rollback claro.

Criterios de aceptacion:
- Dos clicks repetidos no descuentan doble.
- Stock nunca queda negativo.
- El log muestra una sola salida por venta/item.

QA:
- Crear producto con 1 unidad tienda y simular dos ventas simultaneas.
- Repetir click de registrar venta.
- Revisar stock log.

Riesgo:
Alto. Puede vender inventario inexistente o perder trazabilidad.

## BSC-RM-009 - Corregir carrito con productos duplicados/variaciones y keys obligatorias

Prioridad: P0
Area: Carrito, checkout, ventas

Problema:
Al actualizar cantidad se envia `product_id` y opcionalmente `cart_item_key`. Si falta key, el backend puede tocar el primer item que coincida por producto, lo cual falla con variaciones o lineas duplicadas.

Evidencia:
- `inc/ajax/cart-actions.php` acepta `cart_item_key` pero mantiene fallback por `product_id`.
- `js/cart.js` calcula key desde `data-item-key`, pero no todos los contextos garantizan key.

Archivos a inspeccionar:
- `inc/ajax/cart-actions.php`
- `js/cart.js`
- `woocommerce/cart/cart.php`
- `components/checkout/*`
- `page-cart.php`

Implementacion minima:
- Renderizar `data-item-key` en todos los controles de carrito/checkout.
- En backend, requerir key para decrement/increment cuando hay mas de una linea candidata.
- Cubrir variaciones y bundles si existen.

Criterios de aceptacion:
- Cantidad se actualiza en la linea correcta.
- Variaciones del mismo producto no se mezclan.
- Si falta key, respuesta de error es clara y no muta carrito.

QA:
- Agregar dos variaciones o dos lineas con metadata distinta.
- Incrementar/decrementar cada linea.
- Remover cada linea.

Riesgo:
Alto. Mutar el item equivocado afecta la compra.

## BSC-RM-010 - Reparar mojibake visible y fijar encoding UTF-8

Prioridad: P0
Area: Calidad visual, contenido, DX

Problema:
Hay cadenas corruptas en PHP y JS por mojibake UTF-8 mal decodificado. Algunas son comentarios, pero otras son textos visibles como botones, emails, admin y formularios.

Evidencia:
- `front-page.php` contiene texto corrupto donde deberia decir "Ultimos" con acento.
- `js/contact.js`, `js/newsletter.js`, `js/mobile-menu.js`, `plugins/bubble-points/ajax/redeem.php` contienen mojibake en mensajes.
- `woocommerce/myaccount/form-edit-address.php` muestra textos corruptos.
- `admin/bsc-reports-page.php` tiene mojibake severo.

Archivos a inspeccionar:
- `front-page.php`
- `js/*.js`
- `admin/*.php`
- `inc/scripts/enqueue-scripts.php`
- `woocommerce/myaccount/*.php`
- `plugins/bubble-points/**/*.php`

Implementacion minima:
- Inventariar textos visibles corruptos.
- Corregir archivos a UTF-8 sin BOM.
- Agregar check simple en lint o script: fallar si aparecen secuencias comunes de mojibake en strings visibles.

Criterios de aceptacion:
- No hay mojibake visible en frontend/admin principales.
- Los archivos corregidos siguen en UTF-8.
- Tests smoke no ven textos corruptos conocidos.

QA:
- Revisar home, cuenta, direcciones, contacto, newsletter, Bubble Points y reportes.

Riesgo:
Alto. Deteriora UI y puede ocultar errores reales en textos.

## BSC-RM-011 - Validar checkout completo despues de cambios de ciudad/envio

Prioridad: P0
Area: Checkout, ventas

Problema:
El checkout depende de recarga AJAX de ciudad, mutation de `$_POST`, resumen custom y `update_checkout`. Es una zona fragil para conversion.

Evidencia:
- `js/checkout.js` recarga `#billing_city_field`, dispara `update_checkout` y refresca resumen.
- `inc/ajax/checkout-actions.php` renderiza campo ciudad.
- `inc/woocommerce.php` muta destinos y shipping.

Archivos a inspeccionar:
- `js/checkout.js`
- `inc/ajax/checkout-actions.php`
- `inc/woocommerce.php`
- `components/checkout/*`
- `woocommerce/checkout/*`

Implementacion minima:
- Crear smoke que selecciona departamento/ciudad y verifica shipping/total.
- Evitar dependencia de side effects en `$_POST` si se puede encapsular.
- Manejar errores de ciudad sin dejar campo bloqueado.

Criterios de aceptacion:
- Cambiar departamento actualiza ciudad y shipping.
- Checkout no queda en loading infinito.
- Resumen muestra envio solo cuando hay destino suficiente.

QA:
- Chrome desktop, mobile viewport, Safari/iPhone.
- Departamento sin ciudad, cambio rapido entre departamentos, submit con campo incompleto.

Riesgo:
Alto. Puede bloquear pedidos.

## BSC-RM-012 - Revisar rutas coming soon para no bloquear APIs/checkout/admin

Prioridad: P0
Area: Routing, disponibilidad

Problema:
El guard de coming soon puede incluir template para guests en muchas rutas. Debe excluir admin, AJAX, REST, cron, feeds, checkout si negocio lo requiere y webhooks.

Evidencia:
- `functions.php` carga `inc/routing/frontend-routing.php`.
- El modulo nuevo afecta runtime global.

Archivos a inspeccionar:
- `inc/routing/frontend-routing.php`
- `functions.php`
- WooCommerce settings de coming soon

Implementacion minima:
- Crear matriz de rutas permitidas/bloqueadas.
- Excluir `wp-admin`, `admin-ajax.php`, REST, cron, webhooks, assets, login y callbacks de pago.
- Definir si checkout debe bloquearse solo cuando tienda esta realmente cerrada.

Criterios de aceptacion:
- Guests ven coming soon solo donde corresponde.
- Admin/AJAX/REST/webhooks funcionan.
- No se rompen assets ni pagos.

QA:
- Abrir home guest, producto guest, admin, REST, AJAX search, checkout callback/pago si aplica.

Riesgo:
Alto. Puede dejar la tienda inutilizable o romper pagos.

Estado local 2026-08-03:
- `bsc.local` omite el parking en PHP solo cuando `WP_ENVIRONMENT_TYPE=local`, sin modificar la opción guardada.
- Los demás hosts, incluida producción, conservan el estado `coming-soon` configurado.
- El icono guest del header fija el token de texto para no heredar el azul del navegador.
- QA focalizada: `php tests/frontend-routing-local-host.php` y baseline visual desktop del header.

---

# P1 - Seguridad, datos y operacion

## BSC-RM-013 - Estandarizar rate limiting de AJAX publico

Prioridad: P1
Area: Seguridad, performance

Problema:
Algunos endpoints publicos tienen limites y otros no. Un usuario con nonce de pagina puede spamear carrito, cupones, review summary o city reload.

Evidencia:
- Rate limiting existe en newsletter/contact/creator/search.
- Cart/coupon/review/city no tienen limites consistentes.

Archivos a inspeccionar:
- `inc/security/security-hooks.php`
- `inc/ajax/cart-actions.php`
- `inc/ajax/coupons-actions.php`
- `inc/ajax/review-summary-actions.php`
- `inc/ajax/checkout-actions.php`
- `plugins/bsc-catalog/classes/class-bsc-catalog-ajax-controller.php`

Implementacion minima:
- Crear helper `bsc_rate_limit( $scope, $limit, $window )`.
- Aplicar limites por IP + user ID cuando exista.
- Responder 429 con mensaje seguro y retry.

Criterios de aceptacion:
- Endpoints criticos tienen budget documentado.
- No se rompe UX normal.
- Tests cubren limite en al menos dos endpoints.

QA:
- Simular multiples requests a search, coupon, cart y city reload.

Riesgo:
Medio-alto. Limites agresivos pueden afectar usuarios reales; limites flojos pueden afectar servidor.

## BSC-RM-014 - Hacer rate limiter robusto para proxy/CDN y concurrencia

Prioridad: P1
Area: Seguridad, infraestructura

Problema:
El rate limiter usa `REMOTE_ADDR` y transients con get/set no atomico. En proxy/CDN puede agrupar usuarios o usar IP equivocada; bajo concurrencia puede undercount.

Evidencia:
- `inc/security/security-hooks.php` lee `$_SERVER['REMOTE_ADDR']`.
- Transients se incrementan con lectura/escritura simple.

Archivos a inspeccionar:
- `inc/security/security-hooks.php`
- Config de hosting/CDN

Implementacion minima:
- Definir trusted proxy headers permitidos.
- Usar clave con user ID cuando haya sesion.
- Evaluar update atomico via option/cache o tabla pequena.
- Agregar logs de rate limit sin PII excesiva.

Criterios de aceptacion:
- IP real solo se toma desde headers confiables.
- No se bloquea a todo un grupo de usuarios por proxy.
- Race basica no permite saltar limite facilmente.

QA:
- Probar con y sin `X-Forwarded-For` segun entorno controlado.

Riesgo:
Medio-alto. Error en IP puede bloquear clientes reales.

## BSC-RM-015 - Migrar newsletter de option gigante a tabla/lista administrable

Prioridad: P1
Area: Datos, CRM, performance

Problema:
Newsletter guarda suscriptores en un option array que crece indefinidamente. Esto no escala, no tiene estado, export robusto ni control de duplicados avanzado.

Evidencia:
- `inc/ajax/newsletter-actions.php` usa `get_option('bsc_newsletter_subscribers', [])` y `update_option`.

Archivos a inspeccionar:
- `inc/ajax/newsletter-actions.php`
- `admin/bsc-admin-menu.php`
- `emails/*`

Implementacion minima:
- Crear tabla `bsc_newsletter_subscribers` o CPT/admin page liviana.
- Guardar email normalizado, fecha, IP hash, source, consent.
- Export CSV paginado.
- Migrar option antiguo una sola vez.

Criterios de aceptacion:
- No se escribe mas en option gigante.
- Admin puede listar/exportar.
- Duplicados se manejan por email normalizado.

QA:
- Suscribir nuevo email, duplicado, email invalido.
- Exportar CSV.

Riesgo:
Medio. Migracion debe preservar datos existentes.

## BSC-RM-016 - Migrar Bubble Creators applications a flujo administrable

Prioridad: P1
Area: Leads, admin, datos

Problema:
Las solicitudes de creators se guardan en un option array sin workflow, busqueda, export, estado ni retencion.

Evidencia:
- `inc/ajax/creator-actions.php` usa `bsc_creator_applications`.

Archivos a inspeccionar:
- `inc/ajax/creator-actions.php`
- `page-bubble-creators.php`
- `js/creator-apply.js`
- `admin/bsc-admin-menu.php`

Implementacion minima:
- Crear tabla/CPT `bsc_creator_application`.
- Campos: nombre, email, instagram, tiktok, mensaje, status, source, created_at.
- Admin page con filtros, export y cambio de estado.
- Migrar option antiguo.

Criterios de aceptacion:
- Solicitudes no se pierden si falla email.
- Equipo puede revisar solo creators sin mezclarlos con contacto.
- Instagram/TikTok quedan validados server-side y client-side.

QA:
- Crear solicitud valida.
- Rechazar links no validos.
- Ver solicitud en admin y exportar.

Riesgo:
Medio. Es informacion comercial sensible.

## BSC-RM-017 - Nonce y metodo seguro para acciones GET de admin

Prioridad: P1
Area: Seguridad admin

Problema:
Hay acciones admin por GET o con nonce parcial. Limpiar cache/reportes/exportar/eliminar debe estar blindado contra CSRF y accidental clicks.

Evidencia:
- `admin/bsc-admin-menu.php` tiene accion de limpiar cache dashboard via GET.
- `admin/bsc-reports-page.php` limpia cache/exporta por GET con nonces en algunas rutas.
- `admin/bsc-coupons-page.php` elimina cupones via GET.

Archivos a inspeccionar:
- `admin/bsc-admin-menu.php`
- `admin/bsc-reports-page.php`
- `admin/bsc-coupons-page.php`

Implementacion minima:
- Convertir acciones destructivas a POST cuando sea viable.
- Agregar nonce en cada accion GET que permanezca por compatibilidad.
- Confirmacion UI para delete/clear.

Criterios de aceptacion:
- No hay clear/delete/export sensible sin nonce.
- Usuario sin capability correcta no puede ejecutar accion.

QA:
- Intentar ejecutar URLs sin nonce.
- Ejecutar con nonce desde UI.

Riesgo:
Medio. Cambiar metodo puede romper enlaces existentes.

## BSC-RM-018 - Normalizar `wp_unslash` y sanitizacion en admin/AJAX

Prioridad: P1
Area: Seguridad, calidad PHP

Problema:
Hay multiples lecturas de `$_POST`/`$_GET` sin `wp_unslash` antes de sanitize. WordPress espera unslash antes de sanitize para datos de request.

Evidencia:
- `admin/bsc-admin-menu.php` guarda settings con `$_POST` directo.
- `admin/bsc-products-page.php`, `admin/bsc-orders-page.php`, `inc/ajax/cart-actions.php` tienen lecturas mixtas.

Archivos a inspeccionar:
- `admin/*.php`
- `inc/ajax/*.php`
- `plugins/bubble-points/admin/*.php`

Implementacion minima:
- Crear helper pequeno para request scalar/array si encaja con el codigo.
- Aplicar a settings y endpoints mas criticos primero.
- Agregar PHPCS o grep guard para nuevas lecturas directas.

Criterios de aceptacion:
- Settings BSC usan `wp_unslash` antes de sanitize.
- Nuevos endpoints siguen una convencion consistente.

QA:
- Guardar settings con caracteres especiales.
- Enviar formularios AJAX normales.

Riesgo:
Medio. Cambiar sanitizacion puede alterar datos guardados.

## BSC-RM-019 - Validar y limitar cupones admin

Prioridad: P1
Area: Promociones, dinero

Problema:
La creacion/edicion de cupones necesita reglas estrictas para montos, porcentajes, expiracion, uso y combinaciones.

Evidencia:
- `admin/bsc-coupons-page.php` administra cupones custom.
- `js/coupons.js` aplica/remueve cupones en carrito/checkout.

Archivos a inspeccionar:
- `admin/bsc-coupons-page.php`
- `inc/ajax/coupons-actions.php`
- `js/coupons.js`

Implementacion minima:
- Validar `percent <= 100`, montos no negativos, fechas validas y usage limit.
- Definir si cupones son combinables.
- Mostrar errores admin especificos.
- Tests para aplicar/remover y totales.

Criterios de aceptacion:
- Admin no puede crear cupon invalido.
- Frontend muestra mensaje claro si cupon no aplica.
- Totales se sincronizan en carrito y checkout.

QA:
- Cupon fijo, porcentaje, expirado, uso agotado, no combinable.

Riesgo:
Medio-alto. Descuentos incorrectos impactan ingresos.

## BSC-RM-020 - Hacer exportaciones grandes seguras

Prioridad: P1
Area: Admin, performance

Problema:
Reportes y pedidos exportan CSV recorriendo pedidos/productos en request web. En catalogos/historial grandes puede agotar memoria o timeout.

Evidencia:
- `admin/bsc-reports-page.php` exporta pedidos en bloques dentro del request.
- `admin/bsc-orders-page.php` tiene bulk export.

Archivos a inspeccionar:
- `admin/bsc-reports-page.php`
- `admin/bsc-orders-page.php`
- `admin/class-bsc-orders-table.php`

Implementacion minima:
- Definir maximo de rango por export directo.
- Para export grande, usar job/background o paginacion descargable.
- Streaming CSV con headers correctos y flush controlado.

Criterios de aceptacion:
- Export de rango grande no tumba admin.
- UI avisa limites o progreso.
- CSV mantiene columnas correctas.

QA:
- Exportar 1 dia, 30 dias y rango grande con muchos pedidos.

Riesgo:
Medio. Puede afectar operacion diaria.

## BSC-RM-021 - Invalidar cache de busqueda y catalogo en cambios de producto

Prioridad: P1
Area: Cache, catalogo

Problema:
La busqueda AJAX cachea por query, pero no hay invalidacion clara al cambiar producto/precio/stock/imagen.

Evidencia:
- `inc/ajax/search-actions.php` usa transients `bsc_search_*`.
- Cache de sliders/menu se limpia en otros hooks, pero busqueda/catalogo necesita politica propia.

Archivos a inspeccionar:
- `inc/ajax/search-actions.php`
- `inc/setup/theme-setup.php`
- `inc/admin/product-covers.php`
- `admin/bsc-products-page.php`

Implementacion minima:
- Agregar version key global para busqueda.
- Incrementar version en `save_post_product`, cambios de terminos, stock/precio.
- TTL razonable y cache key con contexto necesario.

Criterios de aceptacion:
- Cambiar titulo/precio/imagen se refleja tras guardar.
- Cache no queda stale por horas.

QA:
- Buscar producto, editar precio/titulo, buscar de nuevo.

Riesgo:
Medio. Cache stale confunde a clientes.

## BSC-RM-022 - Proteger preview de emails en produccion

Prioridad: P1
Area: Seguridad, privacidad

Problema:
Los previews de email son utiles, pero deben estar limitados a admin/capability, noindex y sin datos reales innecesarios.

Evidencia:
- `emails/bsc-email-previews.php` se carga globalmente desde `functions.php`.

Archivos a inspeccionar:
- `emails/bsc-email-previews.php`
- `emails/bsc-email-helpers.php`
- `functions.php`

Implementacion minima:
- Requerir capability alta.
- Agregar nonce si hay acciones.
- Usar datos fake por defecto.
- Header noindex/noarchive.

Criterios de aceptacion:
- Guest no puede ver preview.
- Usuarios sin capability no pueden ver preview.
- No se filtra informacion de pedidos reales por URL predecible.

QA:
- Abrir preview como guest, subscriber, admin.

Riesgo:
Medio-alto. Emails pueden contener PII.

## BSC-RM-023 - Definir retencion y privacidad para datos de formularios

Prioridad: P1
Area: Privacidad, compliance
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- Se agrego `inc/privacy-data.php` para metadata de privacidad, hash de IP y retencion configurable.
- Newsletter y Bubble Creators guardan consentimiento, `ip_hash`, version de politica y dias de retencion; no guardan IP cruda.
- Admin de Newsletter y Creators permite eliminar registros individuales con POST+nonce y exporta columnas de privacidad.
- Configuracion BSC expone `bsc_form_data_retention_days` con minimo 30 dias.
- `page-privacy.php` documenta formularios, leads y retencion configurable.

Problema:
Contacto, newsletter, creators y logs pueden guardar PII sin retencion ni export/delete.

Evidencia:
- Newsletter/creators guardan options.
- Contacto envia emails.
- Logs de stock/puntos guardan admin/user/order metadata.

Archivos a inspeccionar:
- `inc/ajax/newsletter-actions.php`
- `inc/ajax/creator-actions.php`
- `emails/*`
- `includes/class-bsc-stock.php`
- `plugins/bubble-points/includes/store.php`

Implementacion minima:
- Documentar que se guarda, por cuanto tiempo y donde.
- Agregar delete/export si aplica.
- Evitar guardar IP cruda; usar hash si se necesita abuso/rate limit.

Criterios de aceptacion:
- Politica tecnica de PII documentada.
- Admin puede borrar datos de creators/newsletter si se solicita.

QA:
- Crear y borrar un registro de prueba.

Riesgo:
Medio. Datos personales sin control elevan riesgo legal/operativo.

## BSC-RM-024 - Revisar hardcoded localhost/URLs absolutas

Prioridad: P1
Area: Deploy, SEO, portability
Estado MVP2: cerrado pre-GO el 2026-05-23.

Problema:
El contenido de ejemplo y algunos snippets usan `http://bsc.local`. URLs absolutas pueden colarse a produccion.

Evidencia:
- La peticion del usuario trae HTML con `http://bsc.local`.
- Backlog existente menciona hardcoded localhost.

Archivos a inspeccionar:
- `components/**/*.php`
- `page-*.php`
- `sass/**/*.scss`
- `js/**/*.js`
- Database/content via WP admin si aplica

Implementacion minima:
- Grep para `bsc.local`, `localhost`, `127.0.0.1`, dominios viejos.
- Reemplazar en codigo por helpers `home_url`, `site_url`, `get_permalink`.
- Documentar si hay contenido en DB que requiere search-replace.

Implementacion MVP2:
- Se agrego `tools/check-local-urls.js`.
- Se agrego script `npm run lint:local-urls`.
- `npm run lint` ahora incluye el guard de URLs locales.
- El guard escanea archivos productivos y permite solo tests, Playwright, documentacion y config local explicita.
- Se reemplazo `preview.customer@bsc.local` por `preview.customer@example.invalid` en previews de email.
- Se documento search-replace dry-run para DB antes del GO.

Criterios de aceptacion:
- Codigo versionado no contiene URLs locales salvo fixtures o tests.
- Navegacion/product cards usan URLs dinamicas.
- `npm run lint:local-urls` queda verde.

QA:
- Smoke en entorno local y staging con dominio distinto.
- Validado con `npm run lint:local-urls`: verde.

Riesgo:
Medio. Links rotos en produccion afectan ventas/SEO.

## BSC-RM-025 - Auditar WooCommerce templates contra version instalada

Prioridad: P1
Area: Compatibilidad WooCommerce
Estado MVP2: cerrado strict el 2026-05-24.

Resultado:
- Se agrego `npm run audit:woocommerce-templates`.
- Cierre strict actual: 44 overrides, 42 ok, 0 outdated, 0 missing y 2 custom-reviewed.
- Se actualizaron versiones/compatibilidad de `cart/cart.php`, `cart/cross-sells.php`, `cart/mini-cart.php`, `cart/shipping-calculator.php` y `checkout/form-login.php`.
- Se actualizaron `myaccount/form-edit-account.php` a compatibilidad WooCommerce 10.5.0 y `myaccount/view-order.php` a 10.6.0.
- `view-order.php` preserva hooks de terceros con `woocommerce_view_order` sin duplicar la tabla default `woocommerce_order_details_table`.
- Se agregaron headers revisados a overrides custom de archive/product/account.
- `tools/woocommerce-template-review.json` documenta decisiones para `coming-soon.php` y `myaccount/my-orders.php`, que no tienen upstream versionado aplicable.
- Validado con `npm run audit:woocommerce-templates -- --strict`.

Problema:
Hay muchos overrides WooCommerce con versiones distintas. Si WooCommerce actualizo templates, pueden faltar hooks, seguridad o markup esperado.

Evidencia:
- `woocommerce/cart/cart-totals.php` version 2.3.6.
- `woocommerce/checkout/review-order.php` version 5.2.0.
- Otros templates van de 2.0.0 a 9.9.0.

Archivos a inspeccionar:
- `woocommerce/**/*.php`
- WooCommerce System Status templates

Implementacion minima:
- Comparar cada override contra version WooCommerce instalada.
- Clasificar: actualizado, necesita merge, puede eliminarse.
- Mantener solo overrides realmente custom.

Criterios de aceptacion:
- No hay templates critical outdated sin decision.
- Hooks requeridos por WooCommerce siguen presentes.

QA:
- Cart, checkout, my-account, lost password, payment, thankyou.

Riesgo:
Medio-alto. Overrides viejos rompen flujos despues de updates.

## BSC-RM-026 - Endurecer redemption de Bubble Points y cupones generados

Prioridad: P1
Area: Fidelizacion, cupones, abuso

Problema:
Redimir puntos crea cupones dinamicos. Faltan guardrails como expiracion, trazabilidad, limites por usuario y limpieza de cupones no usados.

Evidencia:
- `plugins/bubble-points/ajax/redeem.php` crea `shop_coupon` y descuenta puntos despues.
- Coupon tiene `usage_limit` 1 y `customer_email`, pero no expiry ni meta de owner clara para auditoria.

Archivos a inspeccionar:
- `plugins/bubble-points/ajax/redeem.php`
- `plugins/bubble-points/includes/store.php`
- `inc/ajax/coupons-actions.php`

Implementacion minima:
- Agregar expiry razonable a cupones de puntos.
- Guardar meta `_bsc_bp_user_id`, `_bsc_bp_points_used`, `_bsc_bp_ledger_id`.
- Rate limit redemption.
- Job para limpiar cupones expirados/no usados si negocio lo acepta.

Criterios de aceptacion:
- Cada cupon de puntos es trazable a usuario/ledger.
- No se pueden generar cupones en loop sin limite.

QA:
- Redimir, aplicar cupon, intentar reutilizar, revisar meta/admin.

Riesgo:
Medio-alto. Puede generar descuentos indebidos.

## BSC-RM-027 - Reconciliacion de stock y auditoria admin

Prioridad: P1
Area: Inventario

Problema:
Hay logs de movimiento, pero se necesita reconciliacion operativa: stock actual vs movimientos vs ordenes.

Evidencia:
- `includes/class-bsc-stock.php` registra movimientos.
- `admin/bsc-products-page.php` muestra stock/log.
- `admin/bsc-reports-page.php` reporta stock.

Archivos a inspeccionar:
- `includes/class-bsc-stock.php`
- `admin/bsc-products-page.php`
- `admin/bsc-reports-page.php`

Implementacion minima:
- Reporte de diferencias: stock meta vs sumatoria esperada.
- Export de movimientos por producto/rango.
- Alerta para stock negativo/imposible aunque SQL lo prevenga.

Criterios de aceptacion:
- Admin puede auditar un producto end-to-end.
- Diferencias quedan visibles.

QA:
- Ajuste manual, venta web, venta showroom, rollback/fallo simulado.

Riesgo:
Medio. Sin reconciliacion, errores pequenos se acumulan.

## BSC-RM-028 - Centralizar respuesta AJAX y manejo de errores

Prioridad: P1
Area: Calidad, UX, soporte

Problema:
Algunos endpoints devuelven `wp_send_json_success`, otros devuelven fragments de Woo directamente. El JS tiene que adivinar forma de respuesta.

Evidencia:
- `inc/ajax/cart-actions.php` usa `WC_AJAX::get_refreshed_fragments()` en rutas de exito.
- `js/cart.js` trata success false y fragments sin success.

Archivos a inspeccionar:
- `inc/ajax/cart-actions.php`
- `inc/ajax/coupons-actions.php`
- `inc/ajax/review-summary-actions.php`
- `js/cart.js`
- `js/coupons.js`

Implementacion minima:
- Documentar contrato por endpoint.
- Para endpoints custom, responder siempre `{ success, data, message }`.
- Encapsular compatibilidad con fragments en helper JS.

Criterios de aceptacion:
- JS no depende de formas ambiguas.
- Errores se muestran sin tocar DOM antes de confirmar exito.

QA:
- Add, remove, increment, decrement, coupon apply/remove.

Riesgo:
Medio. Cambiar contrato puede romper flows si no se hace por etapas.

---

# P1 - UI, UX y accesibilidad

## BSC-RM-029 - Accesibilidad de mega menu y profile dropdown

Prioridad: P1
Area: Navegacion, accesibilidad

Problema:
El menu desktop depende de hover. El profile dropdown no tiene null guard y puede lanzar error si faltan nodos.

Evidencia:
- `js/navigation.js` registra hover en `.bsc__menu-nav--button`.
- `profileBtn.addEventListener` se llama sin verificar `profileBtn`/`dropdown`.

Archivos a inspeccionar:
- `js/navigation.js`
- `components/header.php`
- `components/header/header-menu-config.php`
- Sass de header/menu

Implementacion minima:
- Guard para nodos faltantes.
- Soporte focus/blur, Escape, aria-expanded y aria-controls.
- Navegacion por teclado en menu.

Criterios de aceptacion:
- No hay error JS en paginas sin profile button.
- Menu abre con teclado y cierra con Escape.
- Hover sigue funcionando.

QA:
- Desktop keyboard only.
- Mobile no queda afectado.

Riesgo:
Medio. Navegacion es flujo critico.

## BSC-RM-030 - Unificar menu mobile/desktop y rutas de imagenes del mega menu

Prioridad: P1
Area: Navegacion, UX

Problema:
El menu desktop y mobile tienen estructuras separadas y riesgo de divergencia. Las imagenes del menu deben apuntar a su categoria root correcta.

Evidencia:
- Se ajustaron links de `.bsc__menu-nav-image` recientemente.
- Backlog existente menciona unificar mobile/desktop menu.

Archivos a inspeccionar:
- `components/header.php`
- `components/header/header-menu-config.php`
- `js/mobile-menu.js`
- `sass/components/header/*`

Implementacion minima:
- Una sola fuente de configuracion para grupos/categorias/imagenes.
- Renderers separados solo para markup responsive.
- Tests smoke para links de imagenes y links de texto.

Criterios de aceptacion:
- Cambiar una categoria actualiza desktop y mobile.
- Imagen de Skin Care lleva a `/product-category/group-skin-care/` y equivalentes.

QA:
- Click en imagenes de cada grupo.
- Mobile menu open/close/search/account/cart.

Riesgo:
Medio. Menu roto impacta descubrimiento de productos.

## BSC-RM-031 - Busqueda con keyboard navigation, abort y aria completo

Prioridad: P1
Area: UX, accesibilidad, performance

Problema:
La busqueda renderiza resultados con role option, pero no tiene listbox completo, active descendant, arrow navigation ni abort controller para fetch en carrera.

Evidencia:
- `js/search.js` usa fetch y cache session-only.
- Resultados tienen `role="option"` pero no se observa control de flechas.
- Requests antiguos pueden resolver despues de requests nuevos.

Archivos a inspeccionar:
- `js/search.js`
- `inc/ajax/search-actions.php`
- `components/header.php`

Implementacion minima:
- Usar AbortController o sequence id.
- Agregar ArrowUp/ArrowDown/Home/End/Escape/Enter.
- Roles `combobox`, `listbox`, `aria-expanded`, `aria-activedescendant`.
- Mensajes de loading/empty con `aria-live`.

Criterios de aceptacion:
- Busqueda usable sin mouse.
- No muestra resultados stale al teclear rapido.
- Mobile y desktop mantienen comportamiento.

QA:
- Teclado completo, lector basico, resize desktop/mobile.

Riesgo:
Medio. Busqueda afecta conversion.

## BSC-RM-032 - Formularios de cuenta robustos en Safari/iPhone

Prioridad: P1
Area: Cuenta, responsive, iOS

Problema:
Los selects de cuenta se vieron delgados/diferentes en Safari/iPhone. Hay que formalizar el fix y cubrir todos los inputs similares.

Evidencia:
- Ruta reportada: `/my-account/edit-account/`.
- Archivo custom: `woocommerce/myaccount/form-edit-account.php`.
- JS: `js/account-edit.js`.

Archivos a inspeccionar:
- `woocommerce/myaccount/form-edit-account.php`
- `sass/pages/_page-account.scss`
- `js/account-edit.js`
- Visual snapshots cuenta

Implementacion minima:
- CSS cross-browser para input/select/date.
- `appearance` consistente sin romper date picker.
- Min height y line-height estable.
- Visual WebKit/iPhone gate.

Criterios de aceptacion:
- Selects no se ven colapsados en iPhone.
- Labels y columnas no se superponen.
- Guardar datos sigue funcionando.

QA:
- Safari/iPhone real.
- Chrome desktop y mobile.

Riesgo:
Medio. Cuenta es zona visible para cliente y usuarios recurrentes.

## BSC-RM-033 - Product gallery y cards sin stretching ni layout shift

Prioridad: P1
Area: Producto, catalogo, UI

Problema:
Backlog existente menciona galeria estirada. Cards y sliders deben tener dimensiones estables para evitar saltos.

Evidencia:
- Hay ticket previo de gallery stretching.
- Product recommendations/cards se reutilizan en producto y carrito vacio.

Archivos a inspeccionar:
- `woocommerce/single-product.php`
- `components/products/card.php`
- `components/products/slider.php`
- Sass de product details/cards
- `js/swiper-init.js`

Implementacion minima:
- Definir aspect-ratio para imagen principal, thumbs y cards.
- `object-fit` correcto.
- Skeleton/placeholder estable si imagen demora.

Criterios de aceptacion:
- No hay imagenes deformadas.
- Cards no cambian alto al cargar precio/rating.
- Desktop y mobile estables.

QA:
- Productos con imagen vertical, horizontal, sin imagen, galeria larga.

Riesgo:
Medio. Afecta percepcion de calidad.

## BSC-RM-034 - Estandarizar empty states y mensajes de exito/error

Prioridad: P1
Area: UX, contenido

Problema:
Cada formulario/notificacion usa estructura distinta. El caso Bubble Creators fue ajustado manualmente, pero se necesita patron comun.

Evidencia:
- `js/coupons.js` crea toast complejo.
- `js/contact.js`, `js/newsletter.js`, `js/creator-apply.js` usan notices propios.
- Empty cart ahora incluye recomendaciones.

Archivos a inspeccionar:
- `page-cart.php`
- `js/contact.js`
- `js/newsletter.js`
- `js/creator-apply.js`
- `js/coupons.js`
- Sass de notices/buttons

Implementacion minima:
- Crear componente CSS para notice inline/toast.
- Estados: success, error, warning, info.
- Role/aria-live consistente.
- Copys en espanol sin mojibake.

Criterios de aceptacion:
- Formularios comparten patron visual.
- Mensajes no tienen recuadros negros inesperados ni emojis inconsistentes.
- Accesibles con screen reader.

QA:
- Contacto, creators, newsletter, cupon, checkout notice.

Riesgo:
Medio. Cambios visuales globales necesitan snapshots.

## BSC-RM-035 - Focus states visibles y controles tactiles de 44px

Prioridad: P1
Area: Accesibilidad, mobile UX

Problema:
Botones, chips, tabs, icon buttons y sliders deben tener focus visible y target tactil suficiente.

Evidencia:
- UI tiene muchos botones custom: menu, search, add-to-cart, qty, coupons, tabs, filters.

Archivos a inspeccionar:
- `sass/**/*.scss`
- `js/tabs.js`
- `js/category-filter.js`
- `js/filters.js`
- `js/cart.js`

Implementacion minima:
- Audit de focus visible por componente.
- Min target 44x44 en mobile donde aplica.
- No depender solo de color.

Criterios de aceptacion:
- Navegacion con Tab es visible.
- Botones tactiles no quedan pequenos en iPhone.

QA:
- Keyboard desktop.
- Mobile tap test.

Riesgo:
Medio. Puede cambiar spacing visual.

## BSC-RM-036 - Revisar mobile filters y category tabs

Prioridad: P1
Area: Catalogo, mobile UX

Problema:
Filtros y subcategorias usan modales/chips/client-side filtering. Necesitan validacion de estado, scroll lock, focus trap y retorno de foco.

Evidencia:
- `js/category-filter.js` implementa modal mobile.
- `js/filters.js` maneja filters y AJAX.

Archivos a inspeccionar:
- `js/category-filter.js`
- `js/filters.js`
- `plugins/bsc-catalog/classes/*`
- Sass de catalog/category filters

Implementacion minima:
- Focus trap en modal mobile.
- Escape/click outside consistente.
- Estado activo visible y persistente.
- Evitar que filtros abran/cambien layout inesperadamente.

Criterios de aceptacion:
- Usuario mobile puede filtrar y cerrar sin perder contexto.
- No hay scroll de fondo cuando modal esta abierto.

QA:
- Catalogo, categoria root, subcategoria, no-results.

Riesgo:
Medio. Catalogo es flujo principal.

## BSC-RM-037 - Contenido en espanol consistente y sin mezcla de idiomas

Prioridad: P1
Area: Copy, i18n

Problema:
Hay textos en ingles, espanol sin tildes, espanol corrupto y labels mezclados. Esto afecta percepcion y accesibilidad.

Evidencia:
- Woo templates conservan strings ingleses.
- JS usa labels como `Shopping Cart with`.
- Algunas cadenas tienen mojibake.

Archivos a inspeccionar:
- `js/*.js`
- `woocommerce/**/*.php`
- `components/**/*.php`
- `page-*.php`

Implementacion minima:
- Inventario de strings visibles.
- Definir si se usa `__()`/`esc_html__()` con text domain o strings directas.
- Corregir labels, aria labels y botones.

Criterios de aceptacion:
- Flujos principales estan en espanol coherente.
- Aria labels tambien estan localizados.

QA:
- Header, footer, carrito, checkout, cuenta, emails.

Riesgo:
Medio. Cambiar strings puede afectar snapshots.

---

# P1 - Performance y estabilidad

## BSC-RM-038 - Conditional enqueue y reducir JS global

Prioridad: P1
Area: Performance frontend

Problema:
Algunos scripts se cargan globalmente aunque solo se usan en header o sliders. Navigation/search son globales, pero deben ser pequenos, robustos y sin errores.

Evidencia:
- `inc/scripts/enqueue-scripts.php` encola navigation, mobile menu, search y slider hint en todas las paginas.

Archivos a inspeccionar:
- `inc/scripts/enqueue-scripts.php`
- `js/navigation.js`
- `js/search.js`
- `js/bsc-slider-mobile-hint.js`
- `scripts/script_init.php`

Implementacion minima:
- Auditar peso y dependencia de cada script global.
- Cargar scripts page-specific donde sea posible.
- Mantener header core sin errores y con guards.

Criterios de aceptacion:
- No hay JS global que falle si falta markup.
- Paginas simples no cargan scripts innecesarios pesados.

QA:
- Home, producto, carrito, checkout, contacto, cuenta.

Riesgo:
Medio. Desencolar mal puede romper interacciones.

## BSC-RM-039 - Optimizar imagenes y Tamaños en cards/sliders/menu

Prioridad: P1
Area: Performance, UI
Estado MVP2: cerrado tecnico el 2026-05-24; pendiente medicion productiva real.

Resultado:
- Se agrego `inc/responsive-images.php` con helpers para renderizar imagenes del theme como `<picture>` con AVIF/WebP, `srcset`, `sizes`, `width`, `height`, `loading` y fallback original.
- Se agrego `tools/optimize-visible-images.js` y `npm run optimize:images`.
- Se generaron variantes AVIF/WebP para imagenes visibles de home, marcas, about, shop/categorias, login y registro.
- Se reemplazaron imagenes estaticas en `front-page.php`, `components/shop.php`, `components/product-category.php`, `woocommerce/archive-product.php`, `template-bsc-shop-landing.php`, `page-login.php` y `page-register.php`.
- `components/swiper.php` usa `wp_get_attachment_image()` cuando el slide viene de WP Media para obtener `srcset/sizes` nativos.
- Se ajustaron SCSS de home/shop/signin para wrappers `picture` y se recompilo CSS/RTL.
- Se corrigio el fallback de `components/products/slider.php`: si una pestana de favoritos no tiene productos configurados/categorizados, cae a productos recientes elegibles y cambia cache key a `bsc_slider_v2_*`.
- QA visual completo verde con `npm run test:e2e:visual`.

Problema:
Cards, sliders, menu y hero usan imagenes de producto/categoria. Si cargan Tamaños originales o sin lazy/eager correcto, empeora LCP y scroll.

Evidencia:
- Product cards renderizan imagenes desde uploads.
- Menu usa imagenes clicables por categoria.
- Home usa hero swiper.

Archivos a inspeccionar:
- `components/products/card.php`
- `components/products/slider.php`
- `components/header/header-menu-config.php`
- `components/swiper.php`
- `front-page.php`

Implementacion minima:
- Usar `wp_get_attachment_image` con size, srcset y loading.
- LCP hero con `fetchpriority="high"` solo para imagen principal visible.
- Lazy para cards fuera de viewport.

Criterios de aceptacion:
- Imagenes tienen width/height.
- No hay CLS por imagenes.
- LCP mejora o no empeora.

QA:
- Cerrado local: `npm run optimize:images`, `npm run lint`, `npm run test:e2e:visual`.
- Pendiente productivo: Lighthouse/WebPageTest staging/produccion, CDN/cache headers y peso final de home/categorias.

Riesgo:
Medio. Cambiar sizes puede afectar nitidez.

## BSC-RM-040 - Revisar preconnect externo a fonts.cdnfonts.com

Prioridad: P1
Area: Performance, privacidad

Problema:
Se agrega preconnect a `https://fonts.cdnfonts.com`. Si no se usa realmente, crea conexion innecesaria y posible preocupacion de privacidad.

Evidencia:
- `inc/performance/frontend-cleanup.php` agrega preconnect.

Archivos a inspeccionar:
- `inc/performance/frontend-cleanup.php`
- `header.php`
- CSS/fonts en `sass` y assets

Implementacion minima:
- Confirmar si esa fuente se usa en produccion.
- Si no se usa, remover preconnect.
- Si se usa, alojar local o documentar dependencia.

Criterios de aceptacion:
- No hay preconnect externo innecesario.
- Fonts cargan sin FOIT severo.

QA:
- Network tab en home/producto.

Riesgo:
Bajo-medio.

## BSC-RM-041 - Performance de reportes de stock con paginacion real

Prioridad: P1
Area: Admin performance
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- `admin/bsc-reports-page.php` ya no renderiza todo el catalogo para filtrar en cliente.
- Stock usa consulta SQL con filtro server-side por titulo/SKU, filtros de stock, sort whitelist y paginacion.
- UI agrega busqueda, selector 25/50/100, contador de resultados y paginacion.
- `js/admin/bsc-reports.js` queda como mejora de UX del form, no como fuente de verdad de datos.
- Smoke actualizado: `tests/e2e/smoke/admin-reports.spec.js` valida busqueda, contador y empty state.
- Validado con `npx playwright test tests/e2e/smoke/admin-reports.spec.js --workers=1 --reporter=list`: 6 passed.

Problema:
El reporte de stock carga todos los productos y metadatos en una consulta grande. En catalogos grandes puede ser lento.

Evidencia:
- `admin/bsc-reports-page.php` genera tabla completa y filtro client-side.

Archivos a inspeccionar:
- `admin/bsc-reports-page.php`
- `js/admin/bsc-reports.js`

Implementacion minima:
- Paginacion server-side.
- Busqueda server-side por SKU/titulo.
- KPIs agregados separados y cacheados.

Criterios de aceptacion:
- Reporte carga rapido con catalogo grande.
- Busqueda no requiere renderizar todo el catalogo.

QA:
- Dataset grande o seed.
- Ordenar, buscar, filtrar, exportar.

Riesgo:
Medio. Cambia admin UX.

## BSC-RM-042 - Reducir llamadas redundantes en checkout/cart fragments

Prioridad: P1
Area: Performance, checkout

Problema:
Despues de cambios de carrito se refrescan fragments, review summary y update_checkout. Puede generar multiples requests por click.

Evidencia:
- `js/cart.js` llama `refreshCartFragments`, `refreshReviewSummary` y `update_checkout`.
- `js/checkout.js` refresca resumen en `updated_checkout`.

Archivos a inspeccionar:
- `js/cart.js`
- `js/checkout.js`
- `inc/ajax/review-summary-actions.php`

Implementacion minima:
- Crear coordinador/debounce para refresh de checkout.
- Evitar doble refresh cuando Woo ya emite `updated_checkout`.
- Medir requests por accion antes/despues.

Criterios de aceptacion:
- Un cambio de cantidad no dispara requests duplicadas innecesarias.
- Totales siguen correctos.

QA:
- Network tab: add, plus, minus, remove, coupon.

Riesgo:
Medio-alto. Tocar checkout/cart requiere smoke completo.

## BSC-RM-043 - CSS source of truth y maps confiables

Prioridad: P1
Area: Build, CSS
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- Se agrego `npm run lint:css-build` con `tools/check-css-build-sync.js`.
- `npm run lint` ahora falla si cualquier `.css` versionado sin excluir no corresponde a su entrypoint Sass.
- `npm run compile:css` compila `sass:./` para `style.css`, `woocommerce.css`, `woocommerce-coming-soon.css`, admin CSS, Bubble Points admin y `admin-order-label-print.css`.
- Admin styles comparten `sass/admin/_foundation.scss` con tokens y mixins.
- Validado con `npm run lint:css-build` y `npm run lint`.

Problema:
`style.css` y `style.css.map` pueden quedar fuera de sync con Sass. Esto causa diffs grandes y bugs que se arreglan en CSS compilado pero no en fuente.

Evidencia:
- Cambios recientes tocaron Sass y CSS compilado.
- Build Sass existe en `package.json`.

Archivos a inspeccionar:
- `sass/**/*.scss`
- `style.css`
- `style.css.map`
- `package.json`

Implementacion minima:
- Documentar comando unico de build CSS.
- Agregar check de CI/local que falla si Sass compilado cambia despues de build.
- No editar `style.css` manualmente salvo emergencia documentada.

Criterios de aceptacion:
- `npm run build` deja CSS estable.
- Diffs de CSS corresponden a Sass.

QA:
- Ejecutar build y comparar git diff.

Riesgo:
Medio. CSS desalineado genera regresiones invisibles.

---

# P2 - Calidad de codigo, pruebas y mantenibilidad

## BSC-RM-044 - Agregar PHP lint/static checks

Prioridad: P2
Area: Code quality PHP
Estado MVP2: cerrado incremental el 2026-05-24.

Resultado:
- `npm run lint:php` cubre syntax PHP del theme, modulos internos y tests/fixtures.
- `composer.json` queda actualizado con metadata real BSC, PHP `>=8.2`, WPCS, PHPCompatibility, PHPStan y WP-CLI i18n.
- `phpcs.xml.dist` queda alineado a PHP 8.2, WordPress/WooCommerce actuales, text domain `bsc-2-0` y prefijos `bsc`/`BSC`.
- Se agregaron `phpstan.neon`, `phpstan-bootstrap.php` y `phpstan-baseline.neon`.
- PHPStan esta verde con baseline inicial de 472 errores historicos.
- WPCS ejecuta, pero no esta verde todavia: 2.340 errores y 153 warnings en 208 archivos despues del pase PHPCBF amplio. El subset de riesgo seguridad/DB esta verde; la limpieza restante queda como deuda incremental BSC-RM-068.

Problema:
El lint actual parece centrado en JS/CSS/tests. PHP necesita gate para syntax, WordPress standards y patrones peligrosos.

Archivos a inspeccionar:
- `package.json`
- `composer.json` si existe
- `vendor/`
- `phpcs.xml` si existe

Implementacion minima:
- Agregar `php -l` sobre PHP del theme.
- Evaluar PHPCS WordPress Coding Standards en modo warning primero.
- Excluir vendor/node_modules.

Criterios de aceptacion:
- Syntax PHP rota falla antes de deploy.
- Nuevas lecturas `$_POST` directas quedan visibles.
- `npm run lint` incluye `lint:encoding`, `lint:js`, `lint:scss` y `lint:php`.
- `npm run audit:php-requests` inventaria superglobals y puede endurecerse con `--strict`.
- `composer run lint:phpstan` queda verde con baseline.
- `composer run lint:wpcs` queda disponible como gate ejecutable, aunque aun no bloqueante.

QA:
- Introducir prueba controlada o verificar comando sobre repo actual.
- Validado con `npm run lint` y `npm run audit:php-requests`.

Riesgo:
Medio. PHPCS completo puede generar mucho ruido; empezar incremental.

## BSC-RM-045 - Tests PHP para stock y Bubble Points

Prioridad: P2
Area: Tests backend
Estado MVP2: cerrado incremental el 2026-05-23.

Resultado:
- Se agrego `npm run test:domain` con `tools/test-domain-guards.js`.
- El gate protege contratos criticos por fuente: asignacion bodega-first, guard atomico contra stock negativo, locks por order item, errores de shortage, locks DB de Bubble Points, rollback de ledger, rechazo de puntos insuficientes y rate limit de redeem.
- No reemplaza un harness completo de WP integration tests, pero evita regresiones economicas en los helpers principales.
- Validado con `npm run test:domain`.

Problema:
Las zonas de mayor riesgo economico son stock y puntos. Hoy dependen mucho de QA manual.

Archivos a inspeccionar:
- `includes/class-bsc-stock.php`
- `plugins/bubble-points/includes/store.php`
- `plugins/bubble-points/ajax/redeem.php`
- `tests/`

Implementacion minima:
- Crear harness WP test o tests de integracion ligeros.
- Casos: no stock negativo, doble deduccion, ledger insert failure, insufficient points, redeem rollback.

Criterios de aceptacion:
- Tests automaticos cubren flows economicos principales.

QA:
- Ejecutar suite local.

Riesgo:
Medio. Setup WP tests puede tomar tiempo.

## BSC-RM-046 - Smoke tests para formularios publicos

Prioridad: P2
Area: QA automatizado
Estado MVP2: cerrado en corte P2 2026-05-22.

Problema:
Contacto, newsletter y Bubble Creators son leads importantes y hoy su validacion puede romperse sin smoke dedicado.

Archivos a inspeccionar:
- `tests/e2e/smoke/*.spec.js`
- `page-contact-us.php`
- `page-bubble-creators.php`
- `front-page.php`
- `js/contact.js`
- `js/newsletter.js`
- `js/creator-apply.js`

Implementacion minima:
- Tests con inputs vacios, invalidos y validos.
- Mock/spy de admin-ajax o validar respuesta si ambiente lo permite.
- Verificar mensajes sin mojibake.

Criterios de aceptacion:
- Suite falla si required de IG/TikTok deja de aplicarse.
- Contacto/newsletter muestran errores correctos.
- `tests/e2e/smoke/public-forms.spec.js` cubre newsletter invalido/exito, contacto error AJAX/exito y validacion de hosts Instagram/TikTok.

QA:
- Ejecutar smoke.
- Validado con `npx playwright test tests/e2e/smoke/public-forms.spec.js tests/e2e/smoke/console-errors.spec.js --workers=1 --reporter=list`.

Riesgo:
Bajo-medio.

## BSC-RM-047 - Smoke tests para roles/admin BSC

Prioridad: P2
Area: Seguridad admin, QA
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- Fixture Playwright crea usuarios `bsc_operator`, `bsc_employee` y `shop_manager`.
- `tests/e2e/smoke/admin-roles.spec.js` valida paginas permitidas y denegadas por rol.
- Se corrigio el cap minimo `edit_posts` para que roles operativos puedan entrar a WP admin sin ser redirigidos por WooCommerce a Mi cuenta.
- Se reforzo el redirect de roles operativos fuera de pantallas BSC.
- Validado con `npx playwright test tests/e2e/smoke/admin-roles.spec.js --workers=1 --reporter=list`: 3 passed / 6 skipped.

Problema:
El access control BSC es custom. Necesita tests por rol para evitar fugas y bloqueos.

Archivos a inspeccionar:
- `includes/class-bsc-roles.php`
- `includes/class-bsc-permissions.php`
- `admin/bsc-access-page.php`
- `admin/bsc-admin-menu.php`
- `tests/e2e/smoke/admin-*`

Implementacion minima:
- Seed de usuarios por rol.
- Test: dashboard/pedidos/productos/reportes/showroom/config segun permisos.
- Verificar denial sin datos sensibles.

Criterios de aceptacion:
- Cada rol ve solo lo autorizado.

QA:
- Ejecutar smoke admin.

Riesgo:
Medio. Admin custom es sensible.

## BSC-RM-048 - Pruebas de checkout con matriz de edge cases

Prioridad: P2
Area: QA checkout
Estado MVP2: cerrado incremental el 2026-05-23.

Resultado:
- Se agrego `tests/e2e/smoke/checkout-edge-cases.spec.js`.
- Cubre checkout vacio sin form roto, remover ultimo item hasta estado vacio y proteccion contra respuestas AJAX stale en ciudad.
- Se agrego script `npm run test:e2e:smoke:checkout` para correr smoke checkout junto con la suite base de storefront.
- Validado con `npm run test:e2e:smoke:checkout -- --reporter=list`: 53 passed / 4 skipped.

Problema:
Checkout tiene muchos edge cases: usuario guest/logged-in, shipping distinto, coupon, city reload, item removed, empty cart redirect.

Archivos a inspeccionar:
- `tests/e2e/smoke/checkout*.spec.js`
- `js/checkout.js`
- `js/cart.js`
- `js/coupons.js`

Implementacion minima:
- Matriz smoke minima:
  - guest checkout valido
  - logged-in checkout valido
  - coupon apply/remove
  - city/state change
  - remove last item on checkout redirects cart
  - submit missing required field

Criterios de aceptacion:
- Regresiones de checkout fallan automaticamente.

QA:
- Ejecutar smoke en Chromium y WebKit/device cuando posible.

Riesgo:
Medio. Tests pueden ser lentos/flaky si no se aislan datos.

## BSC-RM-049 - Definir seeds/datos de prueba estables

Prioridad: P2
Area: QA, DX
Estado MVP2: cerrado incremental el 2026-05-23.

Resultado:
- Se agrego `npm run test:e2e:seed` con `tools/bootstrap-playwright-fixtures.js`.
- El bootstrap reutiliza el fixture existente y falla si faltan producto, categoria o cupones QA.
- Fixture validado: categoria QA, producto QA, cupon fijo `qa10off`, cupon de envio `qafreeship` y ruta de cuenta.
- Aun queda como mejora futura un seed WP-CLI aislado por entorno para reset completo.

Problema:
Tests visuales/smoke dependen de productos, usuarios, stock y cupones. Si cambian datos reales, los tests flaquean.

Archivos a inspeccionar:
- `tests/`
- `plugins/bubble-points/seeds/demo1.php`
- herramientas Local/WP-CLI disponibles

Implementacion minima:
- Crear seed idempotente para productos/categorias/usuarios/cupones.
- Separar datos demo de produccion.
- Documentar reset local.

Criterios de aceptacion:
- Nuevo dev puede correr tests con datos conocidos.
- Snapshots no dependen de productos aleatorios.

QA:
- Reset local y correr smoke/visual.

Riesgo:
Medio. Seeds mal aislados pueden tocar contenido real si se ejecutan en entorno incorrecto.

## BSC-RM-050 - Auditoria de dependencias y assets externos

Prioridad: P2
Area: Seguridad, performance
Estado MVP2: cerrado el 2026-05-23.

Resultado:
- Se agrego `npm run audit:assets` y `npm run audit:deps`.
- `npm audit --omit=dev --audit-level=moderate`: 0 vulnerabilidades.
- Assets locales requeridos: 6/6 presentes para Font Awesome y Swiper.
- Baseline de referencias externas al 2026-05-24: 41 refs; incluye redes sociales/WhatsApp, fuentes, SVG namespaces, Merchant/schema.org y refs de formularios. No bloquea mientras los vendor criticos sean locales.

Problema:
El theme usa npm packages, vendor PHP, FontAwesome, Swiper y posiblemente fonts externas. Se necesita inventario de versiones y vulnerabilidades.

Archivos a inspeccionar:
- `package.json`
- `package-lock.json`
- `vendor/`
- `scripts/script_init.php`
- `inc/performance/frontend-cleanup.php`

Implementacion minima:
- Ejecutar audit npm en modo reporte.
- Revisar vendor PHP y origen.
- Listar CDNs/assets externos.

Criterios de aceptacion:
- Dependencias criticas tienen version y uso documentado.
- No hay assets externos innecesarios.

QA:
- Network tab y comandos audit.

Riesgo:
Bajo-medio.

## BSC-RM-051 - Normalizar helpers de URL y escaping

Prioridad: P2
Area: Calidad, seguridad frontend
Estado MVP2: cerrado incremental el 2026-05-23.

Resultado:
- Se agrego `npm run audit:php-output` con baseline revisado y modo strict activo.
- Baseline actual al 2026-05-24: 32 lineas revisadas, 0 no revisadas.
- Se corrigieron escapes puntuales en carrito, footer, product card, thank-you/order-received, Bubble Points coupons, social links de creators, single product y clases dinamicas de checkout/reportes.
- Se agrego cobertura de `wp_kses_post`, `esc_url`, `esc_attr` y `esc_html` en salidas de alto riesgo tocadas por este bloque.
- `npm run audit:php-requests -- --strict` queda como baseline complementario: 425 refs, 4 revisadas, 0 no revisadas.
- Strict global queda activo para ambos audits; cualquier hallazgo nuevo no revisado debe arreglarse o agregarse a allowlist con razon.

Problema:
El theme renderiza muchas URLs, HTML y atributos manualmente. Necesita convencion consistente para `esc_url`, `esc_attr`, `esc_html`, `wp_kses_post`.

Archivos a inspeccionar:
- `components/**/*.php`
- `page-*.php`
- `admin/*.php`
- `inc/bsc-url-helpers.php`

Implementacion minima:
- Audit de templates publicos primero.
- Crear checklist por PR/ticket.
- Corregir hallazgos donde haya output de datos usuario/producto.

Criterios de aceptacion:
- Outputs dinamicos principales estan escapados.
- No se introduce HTML no sanitizado desde user input.

QA:
- Revisar pagina con datos que contienen caracteres especiales.

Riesgo:
Medio. Escapar tarde puede cambiar markup esperado.

## BSC-RM-052 - Eliminar funciones duplicadas y acoplamientos de theme plugin

Prioridad: P2
Area: Arquitectura
Estado MVP2: cerrado parcial el 2026-05-24; queda refactor mayor de modulos internos como seguimiento.

Resultado:
- `plugins/bsc-catalog/index.php` carga el bridge de shortcodes legacy para mantener compatibilidad mientras el catalogo queda modularizado.
- Se agrego `plugins/bsc-importer/` como importador embebido en el theme bundle.
- La ruta legacy `wp-admin/admin.php?page=bsc-plugin` queda cubierta por el importador del theme y oculta el menu del plugin anterior si esta cargado.
- QA: `npx playwright test tests/e2e/smoke/admin-importer.spec.js --workers=1 --reporter=list` verde, 1 passed / 2 skipped.

Problema:
El theme carga "plugins" internos desde `plugins/*/index.php`. Es pragmatico, pero mezcla responsabilidades y puede crear orden de carga fragil.

Evidencia:
- `functions.php` auto-requiere `plugins/*/index.php`.
- Bubble Points define install hooks, admin, AJAX y views dentro del theme.

Archivos a inspeccionar:
- `functions.php`
- `plugins/bubble-points/index.php`
- `plugins/bsc-catalog/index.php`

Implementacion minima:
- Documentar contrato de modulos internos.
- Requerir archivos en orden explicito si el glob puede ser fragil.
- Evitar side effects pesados en load global.

Criterios de aceptacion:
- Orden de carga esta documentado.
- AJAX/admin/front hooks no dependen de casualidad del glob.

QA:
- Smoke de catalogo y Bubble Points.

Riesgo:
Medio. Cambiar orden puede romper hooks.

## BSC-RM-053 - Revisar clases JS globales y errores de consola

Prioridad: P2
Area: Frontend quality
Estado MVP2: cerrado en corte P2 2026-05-22.

Problema:
Errores JS silenciosos en una pagina pueden romper otros scripts globales. Hace falta gate de consola.

Evidencia:
- `js/navigation.js` puede lanzar error por nodos faltantes.
- `js/cart.js` y otros hacen `console.error` en fallos.

Archivos a inspeccionar:
- `tests/e2e/smoke/*`
- `js/*.js`

Implementacion minima:
- En Playwright, fallar smoke por console error no esperado.
- Whitelist explicita para errores externos conocidos.
- Agregar guards a scripts globales.

Criterios de aceptacion:
- Home/product/cart/checkout/account no generan console errors.
- `watchConsoleErrors()` falla por `console.error` y `pageerror` no permitido.
- `tests/e2e/smoke/console-errors.spec.js` cubre home, categoria, producto, carrito, contacto y Bubble Creators en los tres viewports del config.
- El error real encontrado en categoria se corrigio desactivando el script legacy `bsc-filter-slider-script` en archivos de producto.

QA:
- Ejecutar smoke con console listener.
- Validado con `npx playwright test tests/e2e/smoke/console-errors.spec.js --workers=1 --reporter=list`.

Riesgo:
Bajo-medio.

## BSC-RM-054 - Documentar flujo de deploy, rollback y cache

Prioridad: P2
Area: Operacion
Estado MVP2: cerrado pre-GO el 2026-05-23.

Problema:
Hay release docs, pero los nuevos modulos de cache/routing/performance/admin necesitan pasos explicitos de deploy y rollback.

Archivos a inspeccionar:
- `ROADMAP_BSC.md`
- `inc/performance/frontend-cleanup.php`
- `inc/routing/frontend-routing.php`

Implementacion minima:
- Agregar seccion de cache clear, CSS build, DB migrations, roles, BP schema.
- Rollback por ticket.
- Verificacion post-deploy.

Implementacion MVP2:
- Se amplio `Go-live checklist` con validacion de `home`/`siteurl`, search-replace dry-run, emails destino/remitente, retencion, roles y previews admin-only.
- Se amplio `Deploy y rollback operativo` con pre-deploy local, pre-deploy servidor, flush de rewrites/cache/transients y configuracion post-deploy.
- Se documento inicializacion no destructiva de `bsc_form_data_retention_days`.
- Se dejo rollback de codigo con `git revert`, `wp rewrite flush`, `wp cache flush` y `wp transient delete --all`.
- Se mantuvo el runbook en `ROADMAP_BSC.md` como fuente unica, sin crear `.md` sueltos.

Criterios de aceptacion:
- Cualquier dev puede desplegar siguiendo checklist.
- Rollback no depende de memoria.
- El checklist productivo cubre dominio, correos, roles, cache y smoke manual.

QA:
- Dry run local/staging.
- Validado documentalmente contra scripts y opciones existentes del tema.

Riesgo:
Bajo-medio.

## BSC-RM-055 - Crear matriz de compatibilidad mobile/responsive

Prioridad: P2
Area: UX QA

Problema:
Los bugs reportados son visuales/responsive. Se necesita matriz fija de viewports y paginas.

Archivos a inspeccionar:
- `tests/e2e/visual/*.spec.js`
- `playwright.config.js`

Implementacion minima:
- Viewports: 390x844, 430x932, 768x1024, 1024x768, 1366x768, 1440x900.
- Paginas: home, catalogo, producto, cart, checkout, cuenta, creators, contacto.
- Definir browser coverage.

Criterios de aceptacion:
- Visual suite cubre las paginas donde suele haber reclamos.

QA:
- Ejecutar visual y revisar diffs.

Riesgo:
Bajo-medio. Suite puede tardar mas.

---

# P3 - Producto, admin y mejoras operativas

Estado del bloque: Cerrado en MVP2, 2026-05-23

Evidencia:
- CRM admin Creators/Newsletter: `8d6975f`
- Dashboard operativo: `f5b3bbf`
- Recomendaciones de productos: `8bea7b8`
- Emails operativos de pedido/followup: `e3cc450`
- Monitoreo post-launch: `7c91c6e`

## BSC-RM-056 - Admin CRM para Creators y Newsletter

Prioridad: P3
Area: Producto, operacion
Estado: Cerrado en MVP2, 2026-05-22

Objetivo:
Dar al equipo una vista operativa de leads: estado, notas, export, filtros, fecha, redes sociales y origen.

Archivos a inspeccionar:
- `admin/bsc-admin-menu.php`
- `inc/ajax/creator-actions.php`
- `inc/ajax/newsletter-actions.php`

Acceptance:
- Cerrado: Admin ve solicitudes de Creators y Newsletter sin entrar a base de datos.
- Cerrado: Creators y Newsletter exportan CSV.
- Cerrado: Ambos flujos permiten marcar estado: nuevo, contactado, aprobado, descartado.
- Cerrado: Ambos flujos tienen notas internas; Creators muestra redes sociales y origen; Newsletter muestra origen y filtro por email.

## BSC-RM-057 - Dashboard operativo con filtros y permisos por rol

Prioridad: P3
Area: Admin UX
Estado: Cerrado en MVP2, 2026-05-22

Objetivo:
Dashboard BSC con KPIs utiles por rango, alertas de stock, pedidos pendientes y accesos rapidos, todo respetando permisos.

Archivos a inspeccionar:
- `admin/bsc-admin-menu.php`
- `admin/bsc-reports-page.php`
- `includes/class-bsc-permissions.php`

Acceptance:
- Cerrado: Roles sin `manage_options`/`manage_woocommerce` no renderizan ventas ni total de pedidos recientes.
- Cerrado: Admin puede filtrar KPIs de pedidos/ventas por hoy, 7 dias, 30 dias o rango personalizado.
- Cerrado: Accesos rapidos del dashboard se filtran con `bsc_current_user_has_bsc_page_access`.

## BSC-RM-058 - Mejorar recomendaciones de productos

Prioridad: P3
Area: Conversion
Estado: Cerrado en MVP2, 2026-05-22

Objetivo:
Recomendados en producto/carrito vacio deben usar estrategia clara: categoria, stock disponible, best sellers, margen o configuracion admin.

Archivos a inspeccionar:
- `components/products/slider.php`
- `components/products/card.php`
- `page-cart.php`
- `woocommerce/single-product.php`

Acceptance:
- Cerrado: Helper de recomendaciones excluye productos no publicados, sin SKU, no comprables o sin stock.
- Cerrado: Producto usa relacionados -> misma categoria -> ultimos productos en stock; carrito usa relacionados/categorias de carrito o ultimos productos si esta vacio.
- Cerrado: Sliders filtran elegibilidad y siguen renderizando `BSC_Products_Card` como componente unico.

## BSC-RM-059 - Notificaciones y estados de pedido mas robustos

Prioridad: P3
Area: Operacion, emails
Estado: Cerrado en MVP2, 2026-05-22

Objetivo:
Centralizar emails de tracking/followup, evitar dobles envios, permitir preview seguro y registrar envio por orden.

Archivos a inspeccionar:
- `emails/*`
- `admin/bsc-orders-page.php`
- `admin/bsc-followup-emails-page.php`

Acceptance:
- Cerrado: Emails transaccionales y followups asociados a orden guardan entradas en `_bsc_email_log`.
- Cerrado: Envio por estado usa dedupe por tipo/tracking para no duplicar accidentalmente.
- Cerrado: Admin Emails BSC muestra log operativo reciente por pedido, tipo, estado, destino y asunto.

## BSC-RM-060 - Monitoreo post-launch

Prioridad: P3
Area: Operacion, observabilidad
Estado: Cerrado en MVP2, 2026-05-22

Objetivo:
Tener senales basicas despues del deploy: errores PHP, errores JS, conversion checkout, fallos de email, pedidos fallidos, rate limit spikes.

Archivos a inspeccionar:
- `wp-config.php` del entorno, si aplica
- hosting logs
- `inc/security/security-hooks.php`
- `emails/*`

Acceptance:
- Cerrado: Existe dashboard/checklist diario en `BSC > Monitoreo`.
- Cerrado: Incidentes tienen owner editable, canal de escalacion y procedimiento por severidad.
- Cerrado: Panel muestra senales de PHP logs, JS smoke, checkout/pedidos, emails, followup cron y rate limit spikes.
- Cerrado: Rate limiter registra bloqueos recientes para detectar picos por scope.

---

# MVP2 - Conversion, SEO y medicion ecommerce

Estado del bloque: Cerrado en MVP2, 2026-05-23

Objetivo:
Cerrar una capa minima de crecimiento post-MVP: busqueda usable, medicion ecommerce, recuperacion de carrito, feed para Merchant Center, SEO estructurado y mejoras de conversion en catalogo/carrito/checkout sin salir del tema ni crear documentos paralelos.

Evidencia QA:
- `npm run lint`: verde.
- `npm run audit:woocommerce-templates -- --strict`: verde, 44 override(s), ok=42, outdated=0, missing=0, reviewed=2.
- `npm run test:domain`: verde.
- `npm run test:e2e:smoke:checkout -- --reporter=list`: verde, 53 passed / 4 skipped.
- `npx playwright test tests/e2e/smoke/admin-dashboard.spec.js tests/e2e/smoke/admin-emails.spec.js tests/e2e/smoke/console-errors.spec.js --workers=1 --reporter=list`: verde, 20 passed / 4 skipped.
- `npx playwright test tests/e2e/visual/email-previews.spec.js --workers=1 --reporter=list`: verde, 30 passed despues de actualizar baselines de email.
- `npm run test:e2e:webkit`: verde, 4 passed.
- Busqueda `/?s=qa`: smoke verde, sin errores de consola.
- Feed Merchant Center `?feed=bsc-google-merchant`: status 200, 312 items.

Rollback:
- Revertir el commit del bloque.
- Si se desactiva solo operacion, apagar desde `BSC > Configuracion`: GA4 Measurement ID vacio, feed Merchant desmarcado, carrito abandonado desmarcado.
- Despues de deploy o rollback del feed, ejecutar flush de rewrites/cache si el hosting lo requiere.

## BSC-RM-061 - Busqueda ecommerce product-first

Prioridad: MVP2
Area: UX, conversion, catalogo
Estado: Cerrado en MVP2, 2026-05-23

Objetivo:
Convertir la busqueda publica en una experiencia de productos, no una lista generica de posts, y medir consultas sin resultado.

Archivos tocados:
- `search.php`
- `js/search.js`
- `inc/ajax/search-actions.php`
- `sass/components/header/_header-search.scss`
- `sass/pages/_page-shop.scss`
- `style.css`

Acceptance:
- Cerrado: Resultados renderizan cards reales con `BSC_Products_Card`.
- Cerrado: Solo aparecen productos publicados, comprables y en stock.
- Cerrado: Autocomplete incluye "Ver todos los resultados" y navega a busqueda WordPress sin forzar archive de producto.
- Cerrado: Busquedas sin resultados se registran en metricas ecommerce para decisiones de catalogo.
- Cerrado: Pagina vacia muestra estado util y CTA a tienda.

Riesgo:
Medio-bajo. La busqueda usa consultas adicionales por titulo, SKU y categorias; si el catalogo crece mucho, conviene migrar a indice dedicado o cache transiente por query.

## BSC-RM-062 - Analitica ecommerce operativa

Prioridad: MVP2
Area: Admin, medicion, crecimiento
Estado: Cerrado en MVP2, 2026-05-23

Objetivo:
Tener eventos basicos para GA4/dataLayer y un resumen interno en Dashboard BSC sin depender solo de herramientas externas.

Archivos tocados:
- `inc/analytics/ga4.php`
- `inc/analytics/metrics.php`
- `js/analytics.js`
- `admin/bsc-admin-menu.php`
- `sass/admin/bsc-admin-dashboard.scss`
- `admin/bsc-admin-dashboard.css`

Acceptance:
- Cerrado: GA4 Measurement ID configurable desde `BSC > Configuracion`; si queda vacio, dataLayer sigue disponible para GTM.
- Cerrado: Eventos cubren `view_item`, `view_item_list`, `view_cart`, `begin_checkout`, `add_to_cart`, `add_payment_info` y `purchase`.
- Cerrado: Dashboard muestra vistas de producto, add-to-cart rate, conversion checkout, busquedas sin resultado, recuperacion de carrito y productos mas vistos.
- Cerrado: Retencion de metricas configurable entre 30 y 365 dias.

Riesgo:
Medio. Las metricas internas escriben en una opcion WordPress ligera; si aumenta mucho el trafico, mover a tabla propia o servicio externo.

## BSC-RM-063 - Recuperacion de carrito abandonado

Prioridad: MVP2
Area: Conversion, emails, checkout
Estado: Cerrado en MVP2, 2026-05-23

Objetivo:
Capturar carritos con email en checkout, enviar recordatorio y restaurar items mediante token seguro.

Archivos tocados:
- `inc/abandoned-cart.php`
- `js/abandoned-cart.js`
- `emails/bsc-abandoned-cart.php`
- `emails/bsc-email-previews.php`
- `emails/bsc-email-helpers.php`
- `js/cart.js`
- `page-privacy.php`

Acceptance:
- Cerrado: Checkout captura email/nombre/telefono e items cuando el carrito no esta vacio.
- Cerrado: Cron horario procesa carritos despues del retraso configurado.
- Cerrado: Email usa template propio y preview admin.
- Cerrado: Link con token restaura productos comprables/en stock y redirige a checkout.
- Cerrado: Conversion marca carrito recuperado cuando el email compra.
- Cerrado: Politica de privacidad menciona medicion operativa y recordatorio de carrito.

Riesgo:
Medio. Debe revisarse consentimiento/legal antes de produccion final y confirmar remitente real del email.

## BSC-RM-064 - SEO estructurado y feed Merchant Center

Prioridad: MVP2
Area: SEO, adquisicion, catalogo
Estado: Cerrado ampliado en MVP2, actualizado 2026-05-25

Objetivo:
Exponer datos estructurados y feed XML para que productos tengan mejor superficie en Google/Search/Merchant.

Archivos tocados:
- `inc/seo/structured-data.php`
- `inc/merchant-center-feed.php`
- `functions.php`
- `admin/bsc-admin-menu.php`

Acceptance:
- Cerrado: Productos imprimen JSON-LD de Product con marca, precio, disponibilidad e imagen.
- Cerrado: Categorias/listados imprimen breadcrumb/item-list cuando aplica.
- Cerrado: Open Graph basico usa titulo, descripcion e imagen coherente.
- Cerrado: Feed Merchant Center sale en `?feed=bsc-google-merchant` y filtra productos no aptos.
- Cerrado: Admin permite activar/desactivar feed y configurar marca fallback.
- Cerrado: Meta title, meta description, canonical, Open Graph y Twitter Cards salen desde `inc/seo/meta.php`.
- Cerrado: Reglas noindex para carrito, checkout, cuenta, busqueda, previews, 404 y filtros/query params de catalogo.
- Cerrado: Campos SEO editables en productos, paginas/posts y categorias `product_cat`.
- Cerrado: Categorias pueden tener copy SEO inferior y FAQs visibles; FAQs tambien generan schema `FAQPage`.
- Cerrado: Home expone `Organization` y `WebSite` con `SearchAction`.
- Cerrado: `robots.txt` agrega disallows para rutas privadas/filtros y referencia `/wp-sitemap.xml`; sitemap excluye paginas Woo privadas.
- Cerrado: Merchant feed y Product schema leen GTIN/MPN desde metadatos BSC cuando existan.
- Cerrado: Open Graph/Twitter usan fallback configurable `bsc_seo_default_image_url` y, si no existe, site icon/logo/placeholder del theme para evitar paginas compartidas sin imagen.
- Cerrado: `wp_robots` corre con prioridad alta para evitar robots conflictivos tipo `nofollow, follow` en rutas privadas.

Riesgo:
Medio-bajo. En produccion hay que validar el feed en Merchant Center, completar GTIN/MPN cuando existan, revisar Rich Results y medir indexacion/canonicals en Search Console cuando se levante mantenimiento.

## BSC-RM-065 - Conversion en catalogo, carrito y checkout

Prioridad: MVP2
Area: UX, conversion
Estado: Cerrado en MVP2, 2026-05-23

Objetivo:
Mejorar decisiones de compra con ordenamiento, progreso de envio gratis y resumen mas claro antes de pagar.

Archivos tocados:
- `components/product-category.php`
- `plugins/bsc-catalog/classes/class-bsc-catalog-filter-config.php`
- `plugins/bsc-catalog/classes/class-bsc-catalog-filter-sidebar-renderer.php`
- `plugins/bsc-catalog/classes/class-bsc-catalog-product-query.php`
- `plugins/bsc-catalog/classes/class-bsc-catalog-request-context.php`
- `page-cart.php`
- `components/checkout/checkout-summary.php`
- `inc/checkout-review-summary-helpers.php`
- `sass/pages/_page-cart.scss`
- `sass/components/checkout/_checkout-summary.scss`

Acceptance:
- Cerrado: Catalogo permite ordenar por recomendados, recientes, precio asc/desc y popularidad.
- Cerrado: Ordenamiento via sidebar se conecta al query real del catalogo.
- Cerrado: Carrito vacio mantiene CTA y recomendados.
- Cerrado: Carrito/checkout muestran progreso hacia envio gratis y resumen operativo.
- Cerrado: Ajustes de cantidad siguen actualizando resumen y captura de carrito abandonado.

Riesgo:
Bajo-medio. El orden por popularidad depende de `total_sales`; si no hay historial suficiente, recomendados/menu order sigue siendo fallback.

## BSC-RM-066 - Sistema visual unificado para emails BSC

Prioridad: MVP2
Area: Emails, marca, UX post-compra
Estado: Cerrado en MVP2, 2026-05-23

Objetivo:
Unificar los templates de email transaccional/followup con una base visual reutilizable, assets propios y previews admin.

Archivos tocados:
- `emails/bsc-email-design-system.php`
- `emails/bsc-email-header.php`
- `emails/bsc-email-footer.php`
- `emails/bsc-order-confirmed.php`
- `emails/bsc-order-preparing.php`
- `emails/bsc-order-shipped.php`
- `emails/bsc-order-delivered.php`
- `emails/bsc-order-cancelled.php`
- `emails/bsc-birthday-email.php`
- `emails/bsc-welcome-email.php`
- `emails/bsc-password-reset-email.php`
- `emails/bsc-followup-inactive.php`
- `emails/bsc-followup-repurchase.php`
- `emails/bsc-order-items-table.php`
- `sass/emails/bsc-email-design.scss`
- `emails/bsc-email-design.css`
- `images/emails/*`
- `tests/e2e/visual/email-previews.spec.js`
- `tests/e2e/visual/email-previews.spec.js-snapshots/*`

Acceptance:
- Cerrado: Header/footer compartidos usan helpers de diseño y assets versionados en `images/emails/`.
- Cerrado: Templates de pedido, bienvenida, password reset, cumpleaños y followups comparten tipografia, botones, hero y estructura table-based compatible con clientes de email.
- Cerrado: El email de carrito abandonado entra al manifest y a previews admin.
- Cerrado: CSS fuente vive en `sass/emails/` y salida compilada queda sincronizada por `npm run compile:css`/`lint:css-build`.
- Cerrado: Baselines visuales de email actualizados y suite `email-previews` verde.

Riesgo:
Medio. Los emails HTML dependen de soporte de clientes reales; antes de produccion conviene enviar pruebas a Gmail, Outlook/iOS Mail y revisar clipping.

## BSC-RM-067 - Performance productiva real y cache/CDN

Prioridad: Pre-GO
Area: Performance, infraestructura
Estado: Bloqueado por mantenimiento anonimo el 2026-05-25; codigo local reforzado.

Problema:
Las optimizaciones locales de imagenes y assets no sustituyen medicion real contra produccion/staging. LCP, cache, CDN, object cache y peso final dependen del hosting y del contenido final.

Implementacion minima:
- Correr Lighthouse y WebPageTest contra dominio final o staging publico.
- Revisar peso de home, categoria, producto, login/registro y checkout.
- Activar o validar cache de pagina, object cache y CDN.
- Confirmar headers de imagenes AVIF/WebP, CSS/JS y fonts.
- Documentar thresholds objetivo y regresiones aceptadas.

Acceptance:
- Bloqueado: `https://bubblesskincare.com/` sirve mantenimiento para anonimos por decision del cliente; Lighthouse/WebPageTest productivo aun no mide la tienda real.
- Baseline local `http://bsc.local/`: performance 75, accessibility 86, best practices 78, SEO 92, LCP 4.7s, CLS 0, TBT 0ms, transfer 1.606 KiB.
- Baseline local `http://bsc.local/product-category/group-skin-care/`: performance 67, accessibility 81, best practices 74, SEO 92, LCP 9.0s, CLS 0.004, TBT 0ms, transfer 1.301 KiB.
- Baseline local `http://bsc.local/login/`: performance 67, accessibility 86, best practices 78, SEO 92, LCP 6.9s, CLS 0, TBT 40ms, transfer 1.052 KiB.
- Codigo local: login cover queda `fetchpriority="high"` y la primera imagen de producto en listados de categoria usa `loading="eager"`/`fetchpriority="high"` para reducir retraso de LCP.
- Codigo local: WooCommerce Blocks se desactiva en paginas que no son carrito/checkout para reducir CSS/JS de storefront.
- Pendiente externo: cuando se levante mantenimiento, activar/validar page cache, object cache y CDN, y repetir Lighthouse/WebPageTest con cache caliente y fria.

## BSC-RM-068 - Reducir deuda WPCS hasta gate verde

Prioridad: P2
Area: Code quality PHP/WP
Estado: Cerrado incremental el 2026-05-24; gate de riesgo verde, gate total sigue como deuda legacy.

Problema:
WPCS ya esta instalado y ejecuta, pero el codigo historico no cumple WordPress Coding Standards. El gate previo reportaba 28.369 errores y 1.985 warnings en 221 archivos.

Implementacion minima:
- Separar auto-fix seguro con PHPCBF por carpetas de bajo riesgo.
- Revisar manualmente archivos de checkout, ordenes, admin y Woo overrides antes de cambios grandes.
- Evitar commits gigantes que mezclen formato con comportamiento.
- Definir si WPCS sera gate estricto total o baseline incremental por carpeta.

Acceptance:
- PHPCBF amplio corrigio 26.934 violaciones automaticas en 179 archivos.
- `phpcs.xml.dist` mantiene prefijos reales `bsc`/`BSC` y excluye solo el aviso de prefijo corto porque el prefijo de marca ya esta definido.
- Estado actual global: 2.340 errores y 153 warnings en 208 archivos; no quedan fixes mecanicos relevantes de PHPCBF.
- Subset de riesgo seguridad/DB queda verde en 238 archivos con los sniffs `WordPress.Security.ValidatedSanitizedInput`, `WordPress.Security.NonceVerification`, `WordPress.Security.EscapeOutput`, `WordPress.DB.DirectDatabaseQuery` y `WordPress.DB.PreparedSQL`.
- Remanente principal: docblocks obligatorios, text domain legacy, nombres camelCase de clases/variables, Yoda conditions, capacidades custom y algunos warnings de performance que requieren decision tecnica.
- Pendiente: no marcar WPCS total como gate obligatorio hasta cerrar por carpetas legacy o introducir un baseline tecnico dedicado.

## BSC-RM-069 - Elevar audits PHP request/output a strict

Prioridad: P2
Area: Seguridad, hardening
Estado: Cerrado el 2026-05-24.

Problema:
Los inventarios `audit:php-requests` y `audit:php-output` existian, pero aun tenian hallazgos manuales. Al inicio del cierre: 425 referencias a superglobals, 25 para revision manual; 46 lineas de output para revision manual.

Implementacion minima:
- Revisar cada hallazgo marcado por los audits.
- Confirmar nonce/capability/sanitizacion en mutaciones admin y AJAX.
- Confirmar escaping contextual en output dinamico.
- Bajar el conteo manual a cero o crear allowlist explicita revisada.

Acceptance:
- `npm run audit:php-requests -- --strict`: verde; 425 referencias, 4 revisadas, 0 no revisadas.
- `npm run audit:php-output -- --strict`: verde; 32 lineas revisadas, 0 no revisadas.
- Se corrigieron lecturas directas en admin/products, product edit, followup emails, order labels, catalog filters, Bubble Points y custom types.
- Se agregaron allowlists revisadas en `tools/php-request-audit-reviewed.json` y `tools/php-output-audit-reviewed.json`; cualquier nuevo hallazgo no revisado falla en strict.

## BSC-RM-070 - Mantenimiento pre-GO SEO, seguridad y performance

Prioridad: Pre-GO
Area: SEO, seguridad, performance, deploy
Estado: Cerrado en codigo el 2026-05-25; validacion productiva final pendiente de deploy y storefront publico.

Problema:
El sitio debe permanecer en mantenimiento para anonimos hasta terminar QA, pero el codigo productivo no debe exponer artefactos internos, endpoints innecesarios, robots confusos ni assets pesados evitables.

Implementacion minima:
- Mantener mantenimiento anonimo hasta terminar pruebas finales.
- Endurecer headers HTTP desde PHP sin romper checkout, admin ni integraciones.
- Bloquear enumeracion publica de usuarios via REST y author archives anonimos.
- Corregir robots conflictivos en rutas privadas y escribir `robots.txt` raiz desde deploy.
- Evitar OG/Twitter sin imagen en home/shop/categorias.
- Reducir assets WooCommerce Blocks fuera de carrito/checkout.
- Asegurar que bundle y webhook limpien `ROADMAP_BSC.md`, `project documentation`, tests, tools, Sass, configs y artefactos ZIP.

Acceptance:
- `npm run lint`: verde el 2026-05-25.
- `phpstan analyse --configuration=phpstan.neon --memory-limit=1536M`: verde el 2026-05-25.
- WPCS risk gate de seguridad/DB: verde el 2026-05-25.
- `git diff --check`: verde el 2026-05-25.
- `npm run bundle`: verde; el ZIP no contiene `ROADMAP_BSC.md`, `project documentation`, `composer.json`, `package.json`, `phpstan-baseline.neon`, `sass/`, `style.css.map`, `tools/`, `tests/`, `admin.zip` ni `admin2.zip`.
- Validacion local `http://bsc.local/wp-json/wp/v2/users`: anonimo responde 404, conserva `X-Robots-Tag: noindex`, aplica headers base y no expone `X-Powered-By`.
- Validacion local `http://bsc.local/cart/`: robots queda `max-image-preview:large, noindex, nofollow` sin conflicto `follow`.
- Validacion local `http://bsc.local/`: home emite `og:image` y `twitter:image` con fallback si no hay imagen configurada.
- Lighthouse produccion anonima 2026-05-25 mide mantenimiento, no storefront: mobile performance 100, accessibility 97, best practices 96, SEO 92; desktop performance 100, accessibility 97, best practices 100, SEO 92; peso 27 KiB, 7 requests. SEO 92 se debe a falta de meta description en mantenimiento y queda corregido en `woocommerce/coming-soon.php`.
- Lighthouse produccion autenticada 2026-05-25 mide home real con admin bar/no-cache, no cache anonima final: mobile performance 86, accessibility 89, best practices 96, SEO 100; desktop performance 93, accessibility 93, best practices 96, SEO 100; peso aproximado 2.4 MiB, 137 requests. Pendiente tras abrir tienda: medir anonimo real con cache/CDN.
- Pendiente post-deploy: validar en produccion headers reales, REST users 403/404, robots raiz, ausencia de artefactos publicos y Lighthouse/WebPageTest cuando se levante mantenimiento.

---

# Seguimiento de requisitos históricos

El [plan original #303](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/303) conserva la numeración de tres cifras. En [#317](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/317#issuecomment-8225973481) se documentaron las pruebas de bolsa y galería y se separaron los hallazgos de [WhatsApp #323](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/323) y [menú móvil #324](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/324).

Las 35 fichas BSC-RM sin cierre individual al consolidar el plan se revisan por código en [accesibilidad #316](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/316), [administración #325](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/325), [formularios #326](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/326), [inventario y compra #327](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/327), [navegación #328](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/328) y [caché y recursos #329](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/329). Antes de abrir otra ficha, buscar el código en [#301](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/301) y enlazar la evidencia al trabajo existente.

---

# Matriz de QA manual por area

Carrito y checkout:

- Agregar producto desde card, producto y recomendado.
- Incrementar, decrementar y remover.
- Carrito vacio muestra CTA y recomendados.
- Checkout con departamento/ciudad valido.
- Cupon aplicar/remover.
- Remover ultimo item desde checkout redirige correctamente.

Cuenta:

- Login, registro, lost password.
- Edit account en desktop y iPhone/Safari.
- Guardar nombre, cumpleanos, tipo de piel, sensibilidad y necesidades.
- Direcciones billing/shipping.

Admin:

- BSC Dashboard por rol.
- Pedidos: filtrar, cambiar estado, tracking, packing.
- Productos: stock bodega/tienda, log, editar producto.
- Showroom: buscar producto, registrar venta, rollback por fallo.
- Reportes: ventas, stock, export.
- Cupones: crear, eliminar, aplicar en frontend.
- Bubble Points: balance, historial, ajuste manual, redencion.

Frontend:

- Header menu desktop/mobile.
- Search desktop/mobile.
- Catalogo filtros/subcategorias.
- Product details, galeria, recomendados.
- Contacto, newsletter, Bubble Creators.
- Footer cart/floating cart.

Cross-browser:

- Chrome desktop.
- Chrome mobile viewport.
- Safari/iPhone real o WebKit.
- iPad/tablet para add-to-cart y menu.

---

# Definition of Done

Toda tarea de esta lista debe cerrar con:

1. Issue de GitHub vinculado a su entrega, con resultado y evidencia. Actualizar la ficha técnica correspondiente.
2. Archivos tocados limitados al objetivo.
3. Riesgos y rollback documentados en la seccion correspondiente.
4. `npm run lint` ejecutado o razon clara si no aplica.
5. `npm run test:e2e:smoke` ejecutado para cambios funcionales.
6. `npm run test:e2e:visual` ejecutado para cambios UI/layout.
7. QA manual especifico completado si toca checkout, cart, account, admin, stock, emails o puntos.
8. Estado de release actualizado dentro de este documento cuando el cambio entra a MVP2.
9. Commit limpio con resumen concreto.
