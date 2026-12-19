# Evidencia ADM05 · Personalidad, horario y vista previa por canal

Estado: entregado para revisión. No se marca como aprobado.

## Resumen

La pantalla del asistente tiene una pestaña nueva «Personalidad» con tono (formal, cercano, divertido), saludo (movido desde «Fuentes», mismo `data-field="greeting"`), emojis (ninguno, moderado, frecuente), horario semanal en America/Bogotá (un tramo editable por día; cierre ≤ apertura termina al día siguiente), mensaje fuera de horario, un comprobador de horario (día y hora, más el estado «ahora en Bogotá») y la vista previa del mismo mensaje en WhatsApp, Instagram y chat web (selector Saludo / Fuera de horario). La vista previa sale del editor (borrador) y no toca la versión activa. Borrador, comparación, prueba y publicación de IA07 siguen igual; la comparación incluye tono, emojis, horario y mensaje fuera de horario.

`BusinessHours` (PHP, `from_array`, `is_open`, `to_array`) valida con códigos estables (`shape_invalid`, `timezone_invalid`, `day_invalid`, `time_invalid`, `same_time`, `too_many`, `overlap`) y detecta solapes, también por medianoche y por la vuelta domingo→lunes. JS replica la misma regla.

Punto de extensión para ADM18: `data-panel` + `data-tab` nuevos son independientes; una pestaña «Guías de venta» se añade con otro `<section data-panel>` y su botón, y sus campos entran en `read()`/`fill()`/`compare()` (arreglo `labels` y `flat`). No se implementó ADM18.

## Archivos (todos propios)

- `plugins/bsc-chat/views/assistant.php` (modificado): atributo `data-personality-store`, pestaña y panel nuevos, saludo movido.
- `plugins/bsc-chat/assets/js/assistant.js` (modificado): constantes y reglas de horario/emojis, `renderPersonality`, `payload`, comparación ampliada, validación al guardar. Solo `textContent`.
- `sass/plugins/bsc-chat/assets/css/assistant.scss` (modificado, bloque final «ADM05») con tokens del módulo.
- `plugins/bsc-chat/assets/css/assistant.css` y `.css.map` (regenerados): `npx --no-install sass sass/plugins/bsc-chat/assets/css/assistant.scss plugins/bsc-chat/assets/css/assistant.css --style=expanded --source-map`.
- `plugins/bsc-chat/src/Application/Assistant/BusinessHours.php` (nuevo).
- `tests/e2e/smoke/bsc-chat-adm05.spec.js` (nuevo; 13 casos × 3 proyectos).
- `docs/chat-bsc/evidencia/ADM05.md` y `ADM05-capturas/ADM05-390.png`, `ADM05-1366.png` (sintéticas).

## Dependencias (no son archivos propios)

1. **Guardado en servidor.** `ConfigDraft` (`CommandInput.php:43`, `openapi.yaml`) admite solo `version, instructions, topics, greeting, handoff, mode, daily_limit_cents, channels`. Hay que añadir `personality` ({tone, emoji, after_hours, hours:{timezone, weekly}}) al contrato, a `CommandInput`, a `SaveDraft` (validar con `BusinessHours::from_array`, y el mismo filtro de texto que `greeting` para `after_hours`) y al `ConfigStore` (guardar y devolver por versión).
2. **Activación.** El controlador de `Menu`/pantalla debe pasar `$personality_store = true` a la vista cuando lo anterior exista. Mientras no, la pantalla avisa «todavía no se guardan en el servidor» y **no envía** `personality` (así el guardado actual no se rompe con `invalid_request`).
3. **Uso del horario** por el bot (decidir saludo o fuera de horario) queda para la integración de `ProcessTurn`; `BusinessHours::is_open` está listo.

## Comandos y resultados

PHP 8.2 de Local en `BSC_PHP`.

- Rojo previo: con solo el spec escrito, los casos de interfaz fallaron (pestaña y campos inexistentes) y el de PHP fallaba por falta de `BusinessHours.php`. No guardé el recuento exacto de esa corrida.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm05.spec.js tests/e2e/smoke/bsc-chat-ui07.spec.js --workers=1` (dos pasadas): **54 passed** y **54 passed** (incluye UI07 sin regresión).
- `npm run lint:js` OK · `npm run lint:inline-styles` OK · `npm run lint:scss` OK · `stylelint assistant.scss` OK.
- `bash tools/chat-test.sh --php -l` sobre `BusinessHours.php` y `views/assistant.php`: sin errores.
- `bash tools/chat-test.sh`: **72 de 73; falla F09** (`F09.php:189`, rutas declaradas del módulo real). Es ajeno: aparece `routes/web.php` nuevo de WEB01 sin integrar. No toqué rutas.

## Criterios

1. **Saludo en borrador visible en los 3 canales, sin afectar lo publicado:** caso «cambiar el saludo…» (sin llamadas antes de guardar; la versión activa conserva el saludo; ningún `publish`). Emojis y fuera de horario: casos propios.
2. **Horario inválido/solapado:** «horario inválido o solapado…» (misma hora, solape lunes 22–02 con martes 01–09, hora vacía; guardar queda deshabilitado, sin POST) y `BusinessHours` en PHP (solape mismo día, por medianoche y por vuelta de semana, hora/día/zona/forma inválidos, más de 4 tramos).
3. **Estados:** carga y vacío heredados de UI07 (su spec pasa); error recuperable con borrador y clave de idempotencia conservados; éxito; conflicto 409; permiso retirado (403). Teclado: orden de Tab, flechas en selects, Espacio en casillas, anillo de foco, nombres accesibles. 390 y 1366 px sin desbordamiento. Medianoche y fines de semana en el comprobador.

## No probado

- Nada contra WordPress/REST reales (servidor doble). Guardado real de `personality`: bloqueado por la dependencia 1.
- Lector de pantalla, WebKit, PHPCS y PHPStan.
- `tests/integration` PHP propio de `BusinessHours`: cubierto en el spec, no como suite `chat-test.sh`.
- Un solo tramo por día es editable; si el servidor devolviera más, se conservan sin mostrarse.

## Riesgo y reversión

Riesgo bajo: sin soporte del almacén no cambia el cuerpo enviado. El saludo cambió de pestaña (Fuentes → Personalidad). Reversión: restaurar los 5 archivos modificados desde Git y borrar `BusinessHours.php`, el spec y la evidencia.

## Ronda 2 (veredicto CORREGIR)

Pruebas escritas primero: de los 6 casos nuevos del spec fallaron 5 (el de «con soporte del almacén habilita Guardar» ya pasaba y protege la conducta existente). Después, el cambio mínimo.

1. **Alta · personalidad sin soporte del almacén.** Con `personality_store=0` un cambio de personalidad ya no marca `dirty` ni habilita Guardar; la línea de estado (visible en cualquier pestaña) dice «Ajustes de personalidad sin guardar… el servidor todavía no los admite». Guardar y publicar (con otros cambios) terminan con «Los ajustes de personalidad no se guardaron…». Un horario inválido tampoco bloquea el guardado mientras no se guarde. Aviso al salir de la página: la pantalla no tiene `beforeunload`, así que no se añadió. Pruebas: «un cambio solo de personalidad no habilita Guardar ni crea borrador» (Tono=Formal, ir a Instrucciones), «guardar y publicar avisan desde cualquier pestaña», «con soporte… sí habilita Guardar».
2. **Media · borrador idéntico al activo.** Cubierto por el punto 1 (sin POST, Guardar deshabilitado; aserción de cero llamadas con cuerpo).
3. **Baja · `"09:00\n"`.** `BusinessHours.php:140` usa `/D`. Prueba «BusinessHours rechaza una hora con salto de línea final» → `time_invalid`.
4. **Baja · ©, ® y ™.** `withEmojis` quita solo `Emoji_Presentation`, `Emoji_Modifier`, pictogramas con `FE0F` y ZWJ. Prueba «BSC™ © ® 😀» con Emojis=Ninguno → «BSC™ © ®».
5. **Baja · saludo vacío.** La vista previa muestra «Escribe un mensaje para ver la vista previa.» y ningún emoji. Prueba con Emojis=Frecuente.
6. **Extensión para ADM18.** `assistant.js` tiene un registro `sections` (`inputs`, `key`, `read`, `persisted`, `label`, `render`). `controls()`, el listener `input`, `read()` y `payload()` lo recorren; una pestaña nueva solo añade su entrada (más su `<section data-panel>` y botón de pestaña). `compare()` sigue con su lista `labels`/`flat`: allí ADM18 añade sus campos.

Verificación: ADM05 + UI07 con `--workers=1`, dos pasadas: **72 passed** y **72 passed**. `lint:js`, `lint:inline-styles`, `lint:scss` OK. `php -l` OK en `BusinessHours.php` y `views/assistant.php`. No se tocó CSS en esta ronda. La suite PHP completa no se repitió (F09 seguía fallando por WEB01).

## Integración del coordinador

- **Revisión estándar.**
  - Ronda 1: CORREGIR, porque se perdía lo escrito sin aviso con `personality_store=0` y se creaba un borrador duplicado, más detalles de regex, emojis y saludo vacío.
  - Ronda 2: APTO, sin regresiones en UI07.
- **Dependencia para la integración de H3.** Hay que añadir `personality` al contrato de IA07, a `CommandInput`, `SaveDraft` y `ConfigStore`, y pasar `$personality_store = true` a la vista. Hasta entonces la pantalla no envía estos campos y lo avisa.
- **ADM18.** Se registra en `sections` de `assistant.js` y suma sus campos a la lista de etiquetas de la comparación.
