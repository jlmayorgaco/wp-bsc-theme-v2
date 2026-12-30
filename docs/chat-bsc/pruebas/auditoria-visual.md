# Auditoría visual de la app de Chat BSC (UX11)

Recorrido de todas las pantallas de la app de wp-admin en tres anchos y cinco estados. Todo dato es sintético, sin capturas reales y sin solicitudes a proveedores (el spec aborta y cuenta cualquier destino ajeno al sitio de prueba; el resultado fue 0).

- Spec: `tests/e2e/smoke/bsc-chat-ux11.spec.js`. Lista ejecutable de defectos: `tests/e2e/smoke/bsc-chat-ux11.defects.json` (cada defecto es también un `test.fixme` con su nombre).
- Bundle y hoja de estilos: los versionados en `plugins/bsc-chat/assets/app/app.js` y `assets/css/app.css` (compilados desde lo confirmado, `75d5f9a`). No se recompiló nada.
- Evidencia de la ficha: `docs/chat-bsc/evidencia/aceptacion/UX11.md`.

## Estado actual: D01–D06 corregidos

Los seis defectos (y D02b) se corrigieron en archivos limpios, sin tocar ninguno de Codex. El spec ya no tiene `test.fixme`: cada defecto es ahora una prueba normal («UX11 · defectos corregidos») que exige cero fallos en sus celdas. Verificado con un bundle y un CSS compilados aparte desde lo confirmado más estos cambios (el árbol no compila limpio por el trabajo sin confirmar): matriz completa de 242 celdas, zoom y Tab completo, sin fallos. Hay que recompilar `assets/` desde lo confirmado para que lleguen al producto.

| Id | Corrección | Archivo |
|---|---|---|
| D01 | `.bsc-app__card a` pasa a `.bsc-app__card a:not(.bsc-app__button)`: el botón vuelve a su texto blanco | `sass/plugins/bsc-chat/assets/css/_base.scss` |
| D02 / D02b | Límite de errores por vista (`ViewBoundary`): si una vista falla al dibujar, cabecera, «Secciones» y título siguen, y la vista muestra «No se pudo mostrar esta sección» con «Reintentar». Cada vista de `index.jsx` queda envuelta | `plugins/bsc-chat/app/src/shell/States.jsx`, `plugins/bsc-chat/app/src/index.jsx` |
| D03 | Reevaluado: el error de esas siete vistas sí se anuncia (están en regiones `role=status` / `aria-live`); lo que faltaba era que se viera como aviso. Se les da el fondo y el borde del aviso de Campañas con `:has()` sobre el botón «Reintentar». Gravedad bajada a baja | `_sections.scss` |
| D04 | `:focus-visible` ahora cubre `textarea`, `summary`, `[role="tabpanel"]` y `.bsc-asst__fields` (y se quita el `outline: none` de `textarea:focus`) | `_base.scss` |
| D05 | `.bsc-asst__day-name`: `inline-flex` con `min-height: 24px` | `_sections.scss` |
| D06 | `.bsc-set__support summary`: `flex` con `min-height: 24px` | `_sections.scss` |

**Pendiente y propuestas para archivos de Codex.** Ningún defecto exige tocarlos. Opcional, en `plugins/bsc-chat/app/src/sections/settings/Channels.jsx` (línea del bloque de carga, hoy `<div className="bsc-set__load" data-load role="status" aria-live="polite">`): `role={firstFailed ? 'alert' : 'status'}`, para que la lectura fallida interrumpa en vez de esperar su turno. `Home.jsx`, `Shell.jsx`, `Header.jsx`, `Nav.jsx`, `Inbox.jsx`, `Cart.jsx` y `store.js` no necesitan cambios por esta auditoría. El campo de pruebas no tiene indicador propio de «cargando» (límite 5, no defecto).

## Zoom 200 % y teclado completo

- **Zoom 200 %.** Se midió con un viewport de 683×384 (1366×768 a 200 %; WordPress pasa a su diseño móvil) en las 15 rutas con datos: 0 desbordes horizontales, cabecera y «Secciones» presentes, y 0 textos cortados salvo el extracto de cada fila de la bandeja, que se corta con puntos suspensivos a propósito (el mensaje entero está en la conversación) y se excluye de la medida.
- **Tab completo.** Sin tope fijo (hasta salir de la app o 700 pasos), con datos, en Inicio, Conversaciones y Ajustes › Canales, a 1366 y a 390: Inicio 8 y 6 paradas, Conversaciones 37 y 34, Canales 13 y 9. En todas Tab sale de la app (sin trampa), cada parada tiene indicador de foco y nombre accesible y queda dentro de la pantalla.

## Qué se recorrió

| Eje | Valores |
|---|---|
| Rutas (`router.js`, todas con permiso) | `/inicio`, `/conversaciones`, `/campanas`, `/automatizaciones/seguimiento`, `/automatizaciones/acciones`, `/asistente/personalidad`, `/asistente/conocimiento`, `/asistente/guias`, `/asistente/autonomia`, `/asistente/pruebas`, `/reportes`, `/equipo/horarios`, `/ajustes/canales`, `/ajustes/proveedores`, `/ajustes/privacidad` |
| Anchos | 1366×768, 1024×768, 390×844 |
| Estados | vacío, cargando, error, sin permiso, con datos |
| Simulación | demostración con datos, demostración caducada, lectura de la demostración en error, selector ausente sin el permiso `bsc_chat_simulate` |
| Aparte | recuperación tras error con teclado (1366 y 390) y permiso retirado de raíz (`control` 403) en los tres anchos |

Total: 225 celdas ruta × estado × ancho, 12 de Simulación, 2 de recuperación y 3 de permiso retirado = 242 celdas.

**Doble REST.** La tienda es un servidor en memoria que contesta lo mismo a todo salvo `control` y `agents`: 200 sin elementos (vacío), sin respuesta (cargando), 500 (error) o 403 (sin permiso). «Con datos» no usa la tienda: es la demostración de SIM09, un proceso PHP con el `SimulationController` real y la semilla fija 1, escenario `tienda_completa` (50 perfiles, 6 meses). Así cada sección lee datos con la forma de producción. La página PHP es la real (`App::render`), dentro de una carcasa de wp-admin con las hojas de WordPress (barra superior, menú lateral, `.wrap`).

## Qué se mide en cada celda

| Comprobación | Criterio |
|---|---|
| Desborde | Sin scroll horizontal del documento ni de la app; ningún elemento visible fuera de la ventana salvo dentro de un contenedor que recorta |
| Objetivos | Todo enlace, botón, campo, `summary` o rol interactivo mide ≥ 24×24 px (WCAG 2.5.8). Se excluyen los enlaces dentro de una frase; casillas y radios cuentan con su etiqueta |
| Foco | Tab desde la barra de WordPress hasta 12 pasos dentro de la app; cada elemento enfocado debe dibujar contorno o sombra |
| Contraste | Todo texto visible: 4,5:1 (3:1 si es ≥ 24 px, o ≥ 18,66 px en negrita), con el fondo real compuesto con sus alfas. Se omiten fondos con imagen o degradado y controles desactivados |
| Cabecera | Banda rosa (`.bsc-app__bar`) con «Secciones» a la derecha (margen derecho ≤ 40 px y comienzo pasado el 40 % del ancho) |
| Lateral | Escritorio (1366, 1024): el menú nativo de WP se ve, nada lo tapa y la app no lo invade. 390: el botón «Menú» de la barra de WP se ve |
| Lenguaje | Mismo tipo de letra, título h1 y banda que Conversaciones |
| Estado | La app monta, hay h1, sin `pageerror` ni errores de consola, y el estado pedido se ve (componente común o texto/aviso propio) y se anuncia (`role=alert` en el error) |

## Matriz por ruta y estado (hallazgos iniciales, antes de corregir)

`ok` = ningún fallo en los tres anchos. Los códigos son defectos de la sección siguiente.

| Ruta | Vacío | Cargando | Error | Sin permiso | Con datos |
|---|---|---|---|---|---|
| `/inicio` | ok | ok | ok | ok | D01 |
| `/conversaciones` | ok | ok | ok | ok | ok |
| `/campanas` | ok | ok | ok | ok | ok |
| `/automatizaciones/seguimiento` | ok | ok | D03 | ok | ok |
| `/automatizaciones/acciones` | ok | ok | D03 | ok | ok |
| `/asistente/personalidad` | D04, D05 | ok | ok | ok | D04, D05 |
| `/asistente/conocimiento` | D04 | D04 | D03, D04 | ok | D04 |
| `/asistente/guias` | ok | ok | ok | ok | ok |
| `/asistente/autonomia` | D02, D02b | ok | ok | ok | ok |
| `/asistente/pruebas` | ok | ok¹ | ok | ok | ok |
| `/reportes` | ok | ok | ok | ok | ok |
| `/equipo/horarios` | ok | ok | D03 | ok | ok |
| `/ajustes/canales` | ok | ok | D03 | ok | ok |
| `/ajustes/proveedores` | ok | ok | D03 | ok | D06 |
| `/ajustes/privacidad` | ok | ok | D03 | ok | ok |

¹ El campo de pruebas muestra su aviso según el interruptor de simulación del servidor y no según su lectura inicial; en «cargando» no hay indicador propio. No se cuenta como defecto (límite 5).

Simulación (3 anchos): demostración con datos → D01; demostración caducada, lectura en error y sin permiso → ok. Recuperación tras error: «Reintentar» se alcanza con Tab y, con la red sana, el error desaparece (1366 y 390). Permiso retirado de raíz: pantalla «Tu permiso de Chat BSC fue retirado» sin fallos en los tres anchos.

## Lo que hoy cumple (el spec lo afirma)

- **Cabecera rosa y «Secciones»:** idéntica en las 15 rutas y los 3 anchos (fondo `247,192,205`, 58 px de alto, «Secciones» a 20 px del borde derecho).
- **Barra lateral nativa:** visible y sin solapes a 1366 y 1024; a 390 el botón «Menú» de WP está visible y la app ocupa todo el ancho útil.
- **Sin desbordes horizontales:** 0 de 242 celdas, ni con la lista larga de Campañas a 390.
- **Mismo lenguaje que Conversaciones:** misma familia tipográfica (`-apple-system`, `Segoe UI`), mismo h1 (24 px, 700, `#29262a`) en las 14 secciones y la misma banda; Conversaciones usa su título de hilo a 17 px por diseño.
- **Contraste:** salvo D01, ningún texto medido (unos 32 nodos por celda) baja de 4,5:1 (3:1 el grande).
- **Objetivos táctiles:** salvo D05 y D06, nada mide menos de 24 px (unos 10 controles por celda).
- **Foco:** salvo D04, todo lo alcanzado con Tab dibuja contorno.
- **Estados:** los 5 estados se ven en las 15 rutas salvo lo anotado; el permiso retirado purga y avisa; la demostración caducada ofrece «Abrir otra demostración» o «Volver a la tienda».

## Defectos (hallazgos iniciales; todos corregidos, ver arriba)

Gravedad: **alta** impide usar o leer una función principal; **media** deja a alguien sin aviso o sin indicador; **baja** molestia medible sin bloqueo. Las capturas están en `test-results/ux11/` y las regenera el spec (Playwright vacía `test-results` en cada ejecución).

| Id | Sección | Ancho | Gravedad | Captura | Archivo responsable |
|---|---|---|---|---|---|
| **UX11-D01** «Ver el siguiente chat» tiene el texto granate (`#6b2340`) sobre fondo `#302d30`: contraste 1,26:1. Es el botón principal de Inicio. Causa: `.bsc-app__card a` fija `color` con más especificidad que `.bsc-app__button--solid` | Inicio con datos; Simulación (demostración) | 1366, 1024, 390 | alta | `test-results/ux11/con-datos-1366-inicio.png`, `con-datos-1024-inicio.png`, `con-datos-390-inicio.png` | `sass/plugins/bsc-chat/assets/css/_base.scss` (regla `.bsc-app__card a`) |
| **UX11-D02** Autonomía cae entera si la lectura `autonomy` llega con otra forma (`TypeError … reading 'length'`): desaparecen cabecera, «Secciones», título y avisos, sin mensaje. El doble contestó `{items: []}`; un servidor real con la forma correcta no lo provoca, pero nada contiene el fallo | Asistente › Autonomía, vacío | 1366, 1024, 390 | alta | `test-results/ux11/vacio-1366-asistente-autonomia.png` (y `vacio-1024-…`, `vacio-390-…`) | `plugins/bsc-chat/app/src/sections/assistant/Autonomy.jsx` (lee `levels` sin validar) |
| **UX11-D02b** Misma caída: sin cabecera rosa ni «Secciones» no hay salida de la pantalla. No existe ningún límite de errores en la app | Asistente › Autonomía, vacío | 1366, 1024, 390 | alta | las mismas de D02 | `plugins/bsc-chat/app/src/shell/Shell.jsx` e `index.jsx` (añadir límite de errores que conserve la cabecera) |
| **UX11-D03** Siete vistas muestran el error como texto suelto: sin `role=alert`, sin el componente común `ErrorState` y sin su estilo. Quien usa lector de pantalla no se entera | Automatizaciones › Seguimiento y Acciones internas; Asistente › Conocimiento; Equipo; Ajustes › Canales, Proveedores y Privacidad; en error | 1366, 1024, 390 | media | `test-results/ux11/error-1366-automatizaciones-seguimiento.png`, `error-1366-ajustes-canales.png`, `error-1366-ajustes-privacidad.png` (y las demás `error-1366-<ruta>.png`) | `sections/automations/Automations.jsx`, `automations/Extensions.jsx`, `assistant/Knowledge.jsx`, `team/Team.jsx`, `settings/Channels.jsx`, `settings/Providers.jsx`, `settings/Privacy.jsx` (usar `ErrorState` de `shell/States.jsx`) |
| **UX11-D04** Foco sin indicador: el panel de pestañas de Conocimiento (`role=tabpanel`, `tabindex=0`), el bloque de campos de Personalidad (`.bsc-asst__fields`, con scroll) y los `textarea` (contorno transparente) reciben el foco y no se dibuja nada. La regla `:focus-visible` solo cubre `a`, `button`, `select` e `input`. Medido a 390; en 1366 y 1024 no se observó dentro de los 12 pasos de Tab | Asistente › Conocimiento y Personalidad | 390 | media | `test-results/ux11/vacio-390-asistente-conocimiento.png`, `vacio-390-asistente-personalidad.png` | `sass/plugins/bsc-chat/assets/css/_base.scss` (regla `:focus-visible`, líneas 41-44); `sections/assistant/common.jsx` (TabPanel) |
| **UX11-D05** Casillas de los días de la jornada (`.bsc-asst__day-name`): 100×22 px, bajo los 24 px | Asistente › Personalidad (vacío y con datos) | 1366, 1024, 390 | baja | `test-results/ux11/vacio-1366-asistente-personalidad.png` (y 1024, 390) | `sass/plugins/bsc-chat/assets/css/_sections.scss`; `sections/assistant/Assistant.jsx` |
| **UX11-D06** «Detalles para soporte»: `summary` de 146×21 px | Ajustes › Proveedores, con datos | 1366, 1024, 390 | baja | `test-results/ux11/con-datos-1366-ajustes-proveedores.png` | `sass/plugins/bsc-chat/assets/css/_sections.scss` (`.bsc-set__support summary`); `sections/settings/Providers.jsx` |

Por gravedad: alta D01, D02, D02b; media D03, D04; baja D05, D06. Para vigilar un defecto nuevo: añadirlo a `defects` del JSON (el spec lo ejecuta como `test.fixme`) y, al corregirlo, pasarlo a `fixed`.

Con las correcciones, ya no hay fallos graves abiertos.

## Cómo repetir

```bash
export PATH="$(ls -d $HOME/AppData/Roaming/Local/lightning-services/php-8.2*/bin/win64|head -1):$PATH"
export BSC_PHP="$(command -v php)"
NODE_PATH="$PWD/node_modules" npx --no-install playwright test tests/e2e/smoke/bsc-chat-ux11.spec.js --workers=1 --retries=0
# Matriz completa en test-results/ux11/matriz.json:   UX11_DUMP=1
# Solo una parte (separados por comas):                UX11_VPS=1366,390  UX11_STATES=error  UX11_ROUTES=/campanas
```

Con Git Bash, `export MSYS_NO_PATHCONV=1` para que `/campanas` no se convierta en una ruta de Windows (y `BSC_PHP` entonces con ruta de Windows). Playwright vacía `test-results` al empezar: las capturas de la última ejecución son las únicas que quedan, así que para conservar las de los defectos hay que ejecutar todo lo que se quiera ver en una sola orden.

El spec solo corre en el proyecto `desktop` (fija sus propios anchos) y tarda unos 7 minutos.

## Límites

1. **Selector «Datos demo» y práctica guiada (límite justificado).** Codex no los ha confirmado, así que no entran en el bundle versionado y no se auditan hasta entonces. `DemoSelector.jsx` y `Practice.jsx` son trabajo sin confirmar y no están en el bundle versionado (`app.js` no contiene «Datos demo»). No hay nada que auditar: el spec los audita solo cuando el bundle los trae (`HAS_SELECTOR`). La demostración se entra con el evento `bsc-chat:demo`. Repetir cuando integración recompile.
2. **Zoom.** Medido a 200 % (683×384). El 400 % no se midió; a 390 px de ancho (parecido a 400 % de 1366) no hubo desbordes.
3. **Revisión humana.** Las medidas son automáticas. Falta una persona que mire las capturas y el orden de lectura; por eso la ficha sigue pendiente de segunda revisión.
4. **Foco.** La matriz recorre 12 pasos de Tab por celda; el recorrido completo solo se hizo en Inicio, Conversaciones y Ajustes › Canales. Las demás pantallas no tienen Tab completo.
5. **Pantallas sin lectura inicial.** El campo de pruebas no depende de la lectura al abrir; sus estados «cargando» y «error» solo se ven al ensayar un turno, y no se midieron.
6. **Contraste.** Se omiten fondos con imagen o degradado y no se mide el contraste de bordes ni de iconos (1.4.11).
7. **Reloj.** La demostración usa semilla fija y el reloj real; las horas relativas («61 h 20 min») cambian entre ejecuciones y no afectan a las medidas.
8. **Datos de la tienda.** «Vacío», «cargando», «error» y «sin permiso» usan el doble de la tienda con respuestas genéricas: sirven para ver cómo reacciona cada vista, no para validar su lógica. La forma exacta de cada respuesta real la cubren los specs de cada ficha.
