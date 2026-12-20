# APP03 · Asistente en la aplicación

Ejecutor: sonnet-APP03. Rama `MVP2`. Sin commits (no se pidieron).

## Qué se hizo

Las cinco pantallas del asistente viven ahora en la aplicación, en `#/asistente/personalidad|conocimiento|guias|autonomia|pruebas`. Usan las rutas REST existentes (`settings`, `knowledge`, `playbook`, `autonomy`, `playground`). Las vistas PHP antiguas siguen intactas hasta APP05.

- Personalidad: seis pestañas internas, vista previa por canal, prueba y publicación, versiones (comparar, restaurar, abrir borrador).
- Conocimiento: respuestas y preguntas sin respuesta, editor con confirmaciones, «Pregúntale al asistente».
- Guías de venta: editor, vista previa del servidor, publicar y despublicar.
- Autonomía: matriz por intención y canal, cambios en espera con «Aplicar», diálogo con tres ejemplos al subir, historial.
- Campo de pruebas: conversación simulada, explicación por turno, guardar como caso.

**Ediciones y conflictos.** Un 409 nunca borra lo escrito: se muestra el aviso y la versión de la otra persona, y se guarda sobre ella a petición. La personalidad guarda lo no guardado en memoria y lo recupera al volver a la sección; avisa al cerrar la pestaña si hay cambios.

**Idempotencia.** Doble clic o respuesta perdida reutilizan la misma `Idempotency-Key`, y un solo efecto en el servidor.

**Redirecciones.** Cada `page=` legacy del asistente redirige a su ruta `#/asistente/...`. Se hace con el mismo patrón que APP02: `App::redirect_legacy_assistant()` se llama al final de `Menu::add_menu()`, sin ganchos nuevos.

## Diff por archivo

Nuevos (carpeta `plugins/bsc-chat/app/src/sections/assistant/`): `Assistant.jsx`, `Knowledge.jsx`, `Playbook.jsx`, `Autonomy.jsx`, `Playground.jsx`, y fuera de la lista del ticket `common.jsx` y `personality.js` (ayudas compartidas y reglas puras de horario).
Otros nuevos: `tests/integration/APP03.php`, `tests/e2e/smoke/bsc-chat-app03.spec.js`.

Modificados:

| Archivo | Cambio |
|---|---|
| `app/src/index.jsx` | registra las cinco vistas |
| `app/src/api.js` | añade `del()` (DELETE con clave de idempotencia); archivo compartido |
| `src/Admin/App.php` | `LEGACY_ASSISTANT`, `redirect_legacy_assistant()`, `assistant_data()` (`config.assistant`: preguntas de guía y términos de categoría, solo con `bsc_chat_configure`) |
| `src/Admin/Menu.php` | 1 línea: llama `App::redirect_legacy_assistant()` |
| `sass/plugins/bsc-chat/assets/css/app.scss` | bloque `.bsc-asst__*` (~830 líneas) |
| `assets/css/app.css(.map)` | regenerado |
| `assets/app/app.js(.map)`, `app.asset.php` | recompilado: 192 830 B, 56 214 B gzip |

`Routes.php` no se tocó. No se tocó `Outreach`, `Domain/Sales`, `Application/Sales` ni `messages/`.

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`, `lint:scss-quality`, `lint:encoding`: todos pasan.
- `bash tools/chat-test.sh APP01 APP02 APP03 F01 OPS07`: Pasaron 5 de 5.
- PHPCS sobre `App.php`, `Menu.php` y `APP03.php`: sin errores.
- `npx playwright test tests/e2e/smoke/bsc-chat-app03.spec.js` (proyectos desktop, mobile y tablet): 81 pasan. Una segunda pasada con 1 worker en desktop: 27 pasan.
- El spec usa un REST doble en memoria con versiones, idempotencia y permisos. Cubre las cinco pantallas, conflictos, doble clic y respuesta perdida, permisos retirados, sin desborde horizontal a 1440, 1120, 760 y 390 px, y cero errores de consola.

## Errores que se arreglaron

- `Fragment is not defined` en el sitio real: faltaba el import.
- El estado «Entrada publicada.» se borraba al recargar la lista (en Conocimiento, Guías y Autonomía): ahora solo se limpia el mensaje «Cargando…».
- El título de Personalidad perdía el foco al pasar de «cargando» a «listo»: la estructura del DOM ahora es la misma.

## Sitio real (https://bsc.local, modo Simulación)

- Las cinco rutas cargan dentro de wp-admin sin errores de página.
- Personalidad: cambié el tono a Formal, salí a Conocimiento y volví (se recuperó), guardé («Borrador v1 guardado», 201) y lo deshice con otro guardado a «Cercano» (v2).
- Conocimiento: validaciones, «Pregúntale» (devuelve «Sin respuesta aprobada») y pestaña de preguntas vacía. Guardar una entrada devuelve **503 en el servidor**; la UI conserva el texto y ofrece «Reintentar» (captura `real-1440-conocimiento-error-503.png`).
- Guías: vista previa del servidor, rechazo de un dato concreto (enlace) y guardado del borrador de «Precio y stock» (200).
- Autonomía: todas las celdas en «Sugerencia a la asesora». Subir está bloqueado: 0 de 20 desenlaces.
- **Residuo en la BD local, ya limpiado:** 2 borradores en `wp_bsc_chat_configs` y 1 en `wp_bsc_chat_playbook_drafts` (actor 2). Las 7 tablas del chat quedaron en 0 filas, como estaban. La interfaz no permite borrar borradores de personalidad ni de guías.

## Lo que no funcionó o no se pudo probar

1. **Campo de pruebas en el sitio real: no se pudo.** Las rutas de `routes/playground.php` no tienen controlador (ADM06 ya documentó el `PlaygroundController` pendiente y su `Routes::bind`). `GET playground` devuelve 404. La UI lo dice con claridad (`data-unavailable`). Se probó completa contra el doble en Playwright. Dependencia: falta conectar `PlaygroundController` en el servidor (tocaría `Module.php`; fuera de este ticket).
2. **`POST knowledge` devuelve 503 en bsc.local.** No es de la UI. El `KnowledgeController` está enlazado, así que la causa está en el servidor (la transacción o el almacén de conocimiento). No lo investigué más. Por eso no se pudo crear, publicar ni borrar una entrada de conocimiento en el sitio real; esos flujos solo están probados con el doble.
3. Autonomía: no se pudieron probar escrituras en el sitio real (no hay muestra para subir y nada puede bajar).
4. La publicación de personalidad y guías no se ejecutó en el sitio real, a propósito.
5. El bundle sigue siendo uno solo (como en APP02): 56 KB gzip, bajo el límite de 150 KB, pero sin dividir por sección.
6. En las capturas del doble, las casillas del horario se ven vacías: la carcasa de wp-admin no carga `forms.css`. En el sitio real se ven marcadas (`real-1440-personalidad.png`).

## Capturas

`docs/chat-bsc/evidencia/APP03-capturas/`: `app03-1440-*` y `app03-390-*` (doble) y `real-1440-*` (sitio real). Las revisé con Read; las de 390 px no desbordan y el editor y la prueba se alternan con botón.

## Riesgo y reversa

Todo es aditivo, salvo una línea en `Menu.php`. Para revertir, quita la llamada a `App::redirect_legacy_assistant()` y las vistas vuelven a las pantallas PHP, que siguen intactas.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió para incluir common.jsx, personality.js, api.js (del), index.jsx, App.php y Menu.php. Pendiente del servidor: conectar PlaygroundController (GET playground da 404) e investigar el 503 de POST knowledge en bsc.local. Lo resuelve una ficha de conexión.
