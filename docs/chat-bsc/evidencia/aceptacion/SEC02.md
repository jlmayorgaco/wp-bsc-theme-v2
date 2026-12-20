# SEC02 · Secretos protegidos y rotación verificable — evidencia

Base `57deea9` (rama MVP2, con cambios ajenos sin confirmar en el árbol). Ejecutor: sonnet-sec02. Todo con claves inventadas, MySQL desechable y sitio sintético `example.invalid`; ningún archivo `.env` ni `wp-config.php` reales abiertos; cero solicitudes a proveedores.

## Estado inicial (antes del cambio)

- `bash tools/chat-test.sh F05 ADM20`: pasan. ADM20 ya cubría guardado, orden de fuentes, archivo fuera de la raíz, 0600/atómico, testigo de la clave y que ninguna clave aparece en respuestas, auditoría y registro.
- Faltaba: fallo a mitad de cambio (auditoría/base) y excepción ajena. Reproducido: con una excepción que lleva el valor dentro de su mensaje, `ProviderKeys::save` la dejaba salir tal cual (`SEC02 FALLÓ: detalle interno con sk-sec02-…`). Con el cambio, todo fallo inesperado es `unavailable` (503) sin texto ni excepción encadenada.
- La UI mostraba `BSC_CHAT_DEEPSEEK_KEY` como texto principal de cada tarjeta.

## Cambios

- `plugins/bsc-chat/src/Application/Operations/ProviderKeys.php`: `write()` captura `Throwable` y lo vuelve `OperationRejected('unavailable')`. El archivo ya conservaba la versión anterior (la auditoría corre antes del renombrado atómico); ahora además no puede filtrar texto.
- `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`: cada clave dice para qué sirve (`data-purpose`) y el nombre técnico queda como detalle secundario («Nombre técnico en el servidor: …», `data-tech`); lo mismo en la clave de cifrado. Tras un guardado o borrado rechazado por el servidor (409/503) aparece «La clave anterior sigue vigente: el cambio no se aplicó» (`data-notice-keep`); ante pérdida de red no se afirma nada. El desplegable de copias incluye cambio y retiro de claves y la advertencia de que la de cifrado no se cambia desde aquí. Los textos que APP04 fija no cambiaron.
- `docs/chat-bsc/operacion/secretos.md` (nuevo): dónde vive cada secreto, rotación de proveedor, respaldo, verificación sin revelar valores, qué hacer ante cada aviso y pendientes del titular.
- `plugins/bsc-chat/tests/integration/SEC02.php` y `tests/e2e/smoke/bsc-chat-sec02.spec.js` (nuevos).

## Criterios

| Criterio | Esperado | Observado |
| --- | --- | --- |
| Centinela fuera de JSON, HTML, mensajes, logs, tablas, opciones | Ningún valor de ensayo aparece | SEC02.php (3 pasadas de orden directo, inverso y directo): respuestas, errores, registro, tablas del prefijo y opciones sin ninguna clave; filas de proveedor y de cifrado con solo los campos previstos; valor de <12 caracteres sin terminación. E2E: DOM, atributos, valores de campos, almacenamiento y respuestas sin clave, también tras recargar. |
| Configuración local fuera del paquete | `bsc-chat.env`, `*.env`, dotfiles y temporales excluidos | La prueba toma la expresión real de `tools/bundle-theme.js` y comprueba 6 rutas excluidas y que el código no lo está; `git ls-files` no versiona ningún archivo de claves con contenido (existe un `.env` vacío versionado en la raíz del tema, 0 bytes). La ruta pública `wp-content/bsc-chat.env` se rechaza (503) y no se crea. |
| Fallo de rotación mantiene versión válida | Archivo idéntico byte a byte; estado muestra la terminación anterior | Auditoría fuera de servicio: PUT y DELETE dan 503, archivo sin cambios, `last4` anterior, sin auditoría; con la auditoría de vuelta el mismo cambio se completa. Carpeta ausente: 503 y archivo igual; valores mal formados: 400 y sin cambios. Excepciones con el valor dentro: solo el código. |
| Sustituir, revocar y volver al valor previo | Cada paso aplicado y auditado sin valor | `set.deepseek, set.deepseek, set.openai, delete.deepseek, set.deepseek`; borrar lo inexistente no audita; el archivo no conserva versiones viejas. |
| Clave de cifrado | No se rota ni se borra desde la pantalla | PUT/DELETE sobre `encryption` → 400; generar con una vigente → 409; archivo y testigo intactos; otra clave por fuera apaga el módulo con `mismatch` y la original lo reactiva. Sin campo `last4`. |
| Quién lee secretos | Solo adaptadores previstos | Exploración de `src/` (sin comentarios): solo `Module.php` y `SpeechTranscriber.php` llaman `Secrets::get/status`; exportador de privacidad, consultas de auditoría y reportes no mencionan secretos. |
| 1366 × 768 y 390 × 844 | Navegación nativa visible, teclado, recuperación tras error, cero solicitudes reales | E2E en ambos tamaños: lateral de WordPress (1366) o botón de menú de la barra (390), sin desborde; 503, red perdida y 409 seguidos de recuperación solo con teclado (escribir + Enter, foco devuelto al campo); Escape cancela el borrado y devuelve el foco; permiso retirado cierra la pantalla; `state.foreign` vacío (cualquier host distinto del sitio sintético se aborta y falla la prueba). |

## Comandos y resultados

- `bash tools/chat-test.sh SEC02 F05 ADM20 F03 QA07` → «Pasaron 5 de 5».
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sec02.spec.js --project=desktop --workers=1 --retries=0` (bundle compilado a una carpeta temporal e interceptado; `assets/` no se tocó) → 8 pasan.
- Regresión APP04 contra el bundle recompilado (copia temporal del spec, borrada) → 32 pasan.
- `php -l` en `ProviderKeys.php` y `SEC02.php`: sin errores. `node docs/chat-bsc/plan/tablero.cjs check`: correcto. `git diff --check`: sin errores de espacios (solo avisos de CRLF del repositorio).

## Límites sin verificar

- La rotación real de claves de producción y de la clave de cifrado no se operó ni se simuló contra producción: queda en manos del titular (`operacion/secretos.md`, sección 8).
- **El módulo no soporta rotar la clave de cifrado**: usa una sola versión `v1`, sin versiones anteriores ni recifrado de columnas y huellas. La clase `Encryption` sí admite varias versiones; falta cablearlo en `Module.php`. Es una ficha aparte; aquí solo se documenta y se prueba que la pantalla no la rota.
- Permisos `0600` solo comprobables en Linux; en Windows los decide la ACL. El e2e usa una REST sintética: la ruta real queda cubierta por SEC02.php.
- Coincidencia visual de los nuevos textos con SCSS: no se tocó SCSS; las clases reutilizadas (`bsc-set__note`, `bsc-set__name`) existen. Las capturas se adjuntan al informe de Playwright y no se escribieron en `MVP01-capturas`.

## Reversión

Revertir `ProviderKeys.php` y `Providers.jsx` al commit base y recompilar el bundle; eliminar `SEC02.php`, el spec y `operacion/secretos.md`. No hay datos ni permisos que migrar.
