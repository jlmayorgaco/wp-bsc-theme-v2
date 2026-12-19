# Evidencia ADM03 · Conocimiento y preguntas sin respuesta

Estado: **parcial**, entregado para revisión. La pantalla cumple el contrato REST de IA13 contra un servidor doble. Queda para la ficha de integración conectar las rutas en `Module` y resolver dos huecos del servidor (abajo). No se marca como aprobado.

Ejecutor: sonnet-ADM03.

## Resumen

Pantalla «Conocimiento» (sección Asistente, slug `bsc-chat-knowledge`, capacidad `bsc_chat_configure`, `order` 15, entre Asistente y Autonomía). Dos pestañas con roles `tablist`/`tab`/`tabpanel`, flechas, Inicio y Fin.

- **Respuestas.** Lista con título, estado en texto (Publicada, Borrador, Vencida, Aún no vigente), tema, fuente (o «Sin fuente»), vigencia y fecha de actualización. Filtros por estado y tema, y «Cargar más» con el cursor. «Nueva entrada» y «Editar» abren un diálogo con tema, título, respuesta, fuente y vigencia (fechas de Colombia). Solo un borrador tiene «Borrar».
- **Preguntas sin respuesta.** Grupos de más a menos frecuentes, con conteo («12 veces»), última vez, tema probable y estado. Filtro Abiertas, Resueltas, Descartadas y Todas. Desde un grupo abierto: «Crear entrada» (abre el editor con la pregunta de origen a la vista y el tema sugerido; envía `gap`) o «Descartar». Un grupo con borrador enlazado muestra «Borrador enlazado: …» y «Abrir entrada». Un grupo resuelto dice con qué entrada.
- **«Pregúntale».** Cuadro de prueba sobre `GET /knowledge/answer`: muestra título, texto, fuente, vigencia y coincidencia, o «Sin respuesta aprobada… pasaría a una persona». No guarda la pregunta (así lo declara el contrato).
- **Una acción solo se aplica al confirmarla.** Publicar, guardar cambios de una publicada y pasar a borrador abren un diálogo de confirmación que nombra la entrada y el efecto. Borrar un borrador y descartar una pregunta también. Cancelar o Escape no envía nada y devuelve el foco al botón de origen. Cerrar el editor con texto sin guardar pregunta antes de descartar. Enter dentro de un campo no envía.
- **Conflicto 409.** Relee la entrada, conserva lo escrito en los campos, toma la versión nueva, muestra la versión guardada por la otra persona y ofrece «Guardar sobre la versión actual» (clave nueva; si va a publicar vuelve a pedir confirmación) o «Descartar mi cambio». Si la entrada ya no existe (404 al releer) no ofrece reaplicar. Un 409 al crear es el tope de 500 entradas.
- **Error 5xx o de red.** El editor sigue abierto con el texto, y «Reintentar» reutiliza la misma `Idempotency-Key` (mapa por método, ruta y cuerpo; se descarta con cualquier respuesta 4xx). Igual para borrar y descartar desde la lista (aviso de página con «Reintentar» que no vuelve a pedir confirmación).
- **Privacidad.** De cada grupo solo se pintan `sample`, `hits`, `last_seen`, `topic`, `state` y `entry_id`. La prueba añade al servidor campos extra (`email`, `phone`, `customer`) y comprueba que no salen.
- **Permisos.** 401/403 de lectura ocultan todo y dicen por qué. Un 403 de escritura avisa, conserva el texto y no bloquea. Un error al cargar solo una de las dos listas no oculta la otra y se reintenta aparte.

## Archivos (todos propios, todos nuevos)

- `plugins/bsc-chat/screens/knowledge.php` (25 líneas): descriptor para F09.
- `plugins/bsc-chat/views/knowledge.php` (176): estructura y rótulos fijos; dos diálogos (editor y confirmación).
- `plugins/bsc-chat/assets/js/knowledge.js` (539): solo `textContent` y `.value`; sin estilos inline.
- `sass/plugins/bsc-chat/assets/css/knowledge.scss` (324), `plugins/bsc-chat/assets/css/knowledge.css` y `.css.map`, compilados con `npx --no-install sass sass/plugins/bsc-chat/assets/css/knowledge.scss plugins/bsc-chat/assets/css/knowledge.css --style=expanded --source-map`.
- `tests/e2e/smoke/bsc-chat-adm03.spec.js` (26 casos × mobile, tablet y desktop).
- Capturas sintéticas: `docs/chat-bsc/evidencia/ADM03-capturas/ADM03-{respuestas,preguntas,editor}-{390,1366}.png` (con `BSC_ADM03_SHOTS=<carpeta>`).

No se tocó ningún archivo existente: ni `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `openapi.yaml`, `generated/copy.php`, tablero, `backlog.json`, `estado.json`, ni archivos de IA13, WEB02 o IA14. **OPS03 y F09 no cambian por el descriptor**: F09 lo acepta tal cual y no declara rutas nuevas.

## Comandos y resultados

PHP 8.2.29 de Local en `BSC_PHP`.

- Rojo previo: con solo el spec, `--project=desktop`: fallaron los casos (no existían vista, JS ni CSS). No guardé el recuento exacto de esa corrida.
- Primera pasada verde parcial: 25 de 26 en desktop; el que fallaba (reintentar el borrado volvía a pedir confirmación) se corrigió en el JS.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm03.spec.js --workers=1 --retries=0`, dos pasadas completas: **78 passed** y **78 passed** (26 casos × 3 proyectos, sin reintentos).
- `npm run lint:js` OK · `npm run lint:inline-styles` OK · `npm run lint:scss` OK (incluye `knowledge.scss`) · `stylelint knowledge.scss` OK · `lint:scss-quality` OK.
- `php -l` sobre `screens/knowledge.php` y `views/knowledge.php`: sin errores. PHPCS (`tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist`) sobre los dos: 0 errores y 0 avisos.
- `bash tools/chat-test.sh` (suite completa): **Pasaron 78 de 78** (F09 incluido).
- Finales de línea LF en los 7 archivos (0 retornos de carro).

## Criterios

1. **Convertir una pregunta en entrada publicada la resuelve sola.** Caso «convertir una pregunta en entrada publicada…»: abre el editor desde el grupo 10, publica con confirmación, el cuerpo lleva `gap: 10` y `status: published`, el grupo desaparece de Abiertas y aparece en Resueltas con el título de la entrada. La resolución la hace el servidor (IA13, misma transacción); la pantalla relee ambas listas. Caso aparte: con borrador el grupo sigue abierto con «Borrador enlazado», se reabre con «Abrir entrada» y al publicar envía el mismo `gap`.
2. **Dos personas, conflicto sin perder texto.** Caso de 409 al editar: la otra persona cambia título y texto; la pantalla conserva los campos de la primera, muestra la versión ajena y reaplica con versión nueva y clave distinta. Variantes: descartar sin enviar, y entrada desaparecida. Con doble: no hay prueba de dos conexiones reales.
3. **Estados, teclado y accesibilidad.** Carga (con retraso), vacío (entradas y preguntas), error recuperable (503 con Reintentar, por lista), éxito, sesión vencida (401) y permiso retirado (403 de lectura; 403 de escritura sin bloqueo). Teclado: flechas, Inicio y anillo de 2 px en las pestañas; Enter abre el editor; el foco no sale del diálogo en 14 Tab; Escape devuelve el foco; Escape con texto sin guardar pregunta antes. Nombres accesibles en todos los controles y acciones que dicen sobre qué actúan («Editar «título»», «Descartar la pregunta: …»). Objetivos ≥ 44 px y sin desbordamiento a 320, 390, 412, 768, 1024, 1366 y 1536 px, en las dos pestañas y con el editor abierto (dentro del ancho). Contraste ≥ 4,5:1 medido sobre el fondo efectivo en listas, resultado de la prueba, preguntas (todas), editor, aviso de error y diálogo de confirmación; el caso es del mismo tipo que el de ADM02.
4. **Capturas** de escritorio y móvil con datos sintéticos (sin datos reales).

Adversos cubiertos: validación local sin título, sin respuesta o sin fuente al publicar (nada se envía, foco en el campo, `aria-invalid`); 400 por etiquetas HTML que conserva el texto; doble clic (un POST); borrar con versión cambiada (relee, no borra, «Cerrar aviso» y se puede reintentar con la versión nueva); HTML y `<script>` del servidor pintados como texto; ausencia de secretos y teléfonos en el DOM.

## Riesgo y reversión

Riesgo bajo mientras no se conecte: sin `handler` en las rutas de IA13 la pantalla se abre y muestra el error recuperable de carga. Al conectar, el riesgo es que el doble difiera del servidor real en el orden de los grupos o en el mensaje de los errores (la pantalla no depende del texto de los errores, solo del código HTTP). Reversión: borrar los 7 archivos nuevos y la carpeta de capturas. Sin migraciones ni cambios en archivos existentes.

## Dependencias y plan de conexión (el coordinador, fuera de mis archivos)

1. **Conectar las 8 rutas de IA13 en `Module`** (`KnowledgeController::bind()` con `Actor`, `FindAnswer`, `SaveEntry`; OPS03 pasa de 40 a 48 según la evidencia de IA13). Sin eso la pantalla no recibe datos.
2. **Pantalla:** `screens/knowledge.php` se descubre sola (`Screens`). Aparece bajo «Asistente» en la barra y en ADM01. No hay cambios en `Menu.php` ni `Assets.php`.
3. **Prueba «pregúntale» sobre un borrador: falta en el servidor.** El ticket pide probar el borrador, pero `Knowledge_answer` «solo cuenta lo publicado y vigente hoy». La pantalla lo dice (aviso fijo) y prueba lo publicado. Para probar un borrador hace falta un parámetro nuevo o una ruta (p. ej. `entry_id` o `include_draft`, solo con `bsc_chat_configure`) en un ticket que lo liste; no lo inventé.
4. **Puerta de IA21 al publicar: no aplica todavía.** IA21 protege `PublishConfig` (configuración del asistente), no `SaveEntry`. Si se quiere pasar el conocimiento por una puerta, el servidor deberá devolver un rechazo con motivo (409/422 con `blocked_by`); la pantalla hoy trataría ese caso como error genérico y conservaría el texto.
5. **Sin reabrir grupos.** El contrato permite `state: open`. La pantalla solo descarta; reabrir un descartado o resuelto queda fuera (el filtro Descartadas los muestra sin acciones).
6. **Publicar desde la lista.** Solo se publica desde el editor, para ver el texto antes de confirmar.
7. **Sin autoactualización.** Lee al abrir y tras cada escritura; no hay sondeo.

## No probado

- Nada contra WordPress, REST ni MySQL reales: servidor doble en Playwright. No hay prueba de carrera entre dos conexiones.
- Lector de pantalla y WebKit; el tema de alto contraste de Windows.
- `Idempotency-Key` real (`RequestGuard`): solo se comprueba que la pantalla la envía y la reutiliza.
- La redacción real de datos personales: la pantalla confía en `sample` ya redactado por IA13 y solo pinta los campos del contrato. Esa redacción la prueba IA13.
- Más de 25 grupos con paginación de la lista de preguntas (la de entradas sí, con 30).
- PHPStan: no aplica (sin clases nuevas).

## Ronda 2 (veredicto CORREGIR)

Pruebas escritas primero: con el spec ampliado (y el doble más estricto) fallaron 4 casos en desktop (403, sesión vencida con editor, `tabindex`, clave de creación) y pasaron 29. Después, el cambio mínimo.

1. **403 de escritura no bloquea.** `removeEntry` y `dismissGap` llaman a `deny()` solo con 401, como `saveEntry`. Un 403 avisa («Sin permiso para borrar/descartar…») y deja la pantalla. Caso nuevo «403 al borrar y al descartar…».
2. **401 con el editor abierto.** `deny()` ya no quita el editor si hay texto: lo deja en solo lectura (`readOnly` en campos de texto, selector y botones deshabilitados), con el aviso «Sesión vencida… Tu texto sigue aquí para copiarlo» y la pantalla de fondo oculta. El texto se puede seleccionar. «Cancelar» sigue pidiendo confirmar y, al confirmar, cierra y retira los diálogos. Sin editor abierto, el comportamiento anterior. Caso nuevo «sesión vencida con el editor abierto…» (incluye selección con Ctrl+A).
3. **Doble fiel a `IA13.yaml`.** Ahora: filtros `live` y `expired`; escrituras sin `Idempotency-Key` dan 400 y una clave repetida devuelve lo ya guardado; 400 por tema, título, respuesta, estado o fechas inválidos, vigencia invertida, etiquetas, publicar sin fuente, `version` ausente (update y DELETE), `state` inválido y `question` ausente o larga; `cursor` de `unanswered` como posición. Casos nuevos: filtros de vigencia, paginación de preguntas (cursor `25`) y 400 mostrado sin perder texto (sin «Reintentar»; al corregir va otra clave), más la vigencia invertida avisada antes de enviar. Los 26 casos anteriores pasan con el doble estricto: no destapó fallos de la interfaz.
4. **`tabindex="0"`** en los dos `tabpanel` (vista). Caso nuevo.
5. **Clave de creación fija.** `send()` recibe el estado del editor para las creaciones: la clave se crea en el primer intento y se conserva mientras no haya respuesta definitiva (5xx o red), aunque se edite el texto. Un éxito o cualquier 4xx la libera. Las ediciones y borrados siguen con clave por cuerpo. **Corregido en la ronda 3**: la suposición de que el servidor devuelve lo guardado con la misma clave y otro cuerpo era falsa (`RequestGuard` responde 409). Con el mismo cuerpo, el reintento repite lo guardado; con otro cuerpo, ver ronda 3. Caso con el doble (ver ronda 3 para el comportamiento correcto).

### Comandos y resultados

- Playwright `--workers=1 --retries=0`, dos pasadas: **99 passed** y **99 passed** (33 casos × 3 proyectos).
- `lint:js`, `lint:inline-styles` y `lint:scss` OK. `php -l` y PHPCS sobre vista y descriptor: sin errores ni avisos. LF.
- Suite `bash tools/chat-test.sh`: **78 de 79**. Falla ADM18, ajeno (prueba nueva sin seguimiento de otro agente: «falta assets/css/playbook.css»); no toca mis archivos. El resto, incluido F09, pasa.

### No probado en esta ronda

Dos conexiones reales, la idempotencia real de `RequestGuard` y el 401 con el editor abierto en un lector de pantalla.

## Ronda 3 (solo el punto 5)

El revisor comprobó en `src/Http/RequestGuard.php:177-178` que la misma clave con otro cuerpo da **409**, no lo guardado. El doble y la evidencia de la ronda 2 asumían lo contrario. Opción 1 del revisor:

- **Doble corregido:** guarda la clave con la huella del cuerpo. Mismo cuerpo repite la respuesta guardada; otro cuerpo da 409.
- **Prueba en rojo:** el caso «crear: la clave se fija…» falló (esperaba el aviso nuevo). Ahora cubre tres escenarios: mismo texto tras una respuesta perdida (repite lo guardado, una sola entrada); texto editado (409 de idempotencia); servidor que no guardó (misma clave, se guarda lo editado). Caso nuevo: el 409 por el tope de 500 conserva su mensaje, sin botón nuevo.
- **Cambio:** al crear, `send()` marca el error con `keyConflict` si el 409 llega al reenviar con clave retenida y cuerpo distinto. La pantalla muestra «Un intento anterior pudo haberse guardado con otro texto. Revisa la lista antes de guardar de nuevo» (el texto se conserva) y el botón «Guardar como nuevo intento». Ese 409 **no libera la clave**: guardar otra vez sin pulsar el botón repite el 409. El botón no reenvía: libera la clave y recarga la lista (así aparece la primera redacción si existe). Después, «Guardar» envía con clave nueva. El 409 sin cambio de cuerpo sigue siendo el tope de 500.
- **Límite:** la lista queda detrás del diálogo del editor; se actualiza pero para verla hay que cerrar el editor (y perder el texto, salvo copiarlo). Lo dejo así por la decisión del coordinador; una vista previa de la lista dentro del aviso sería un cambio aparte.

### Comandos y resultados

- Playwright `--workers=1 --retries=0`, dos pasadas: **102 passed** y **102 passed** (34 casos × 3 proyectos). `lint:js` OK.

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. Hallazgos:
  - un 403 de escritura ocultaba la pantalla;
  - un 401 eliminaba el editor;
  - el doble no era fiel a `IA13.yaml`;
  - a los `tabpanel` les faltaba `tabindex`;
  - la clave por cuerpo.
- Ronda 2: CORREGIR. El reintento editado suponía que el servidor devuelve lo guardado, pero `RequestGuard` responde 409.
- Ronda 3: la verificó el coordinador. Playwright dio 102/102 y los lints pasan. Era el único arreglo pendiente que había pedido el revisor.

**Decisión del coordinador:** ante un 409 de idempotencia se avisa y se ofrece «Guardar como nuevo intento», que recarga la lista antes de liberar la clave.

**Ficha parcial.** Quedan para la ficha de integración:
- conectar las 8 rutas de IA13 en `Module`;
- «pregúntale» sobre borradores;
- la puerta de IA21;
- la prueba con WordPress real.
