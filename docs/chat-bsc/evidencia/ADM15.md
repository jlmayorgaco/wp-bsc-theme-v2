# ADM15 · Calendario de campañas

Ejecutor: `sonnet-ADM15`. Rama `MVP2`, sin Git que cambie estado, sin red externa. Sección de la aplicación: `#/campanas/calendario`, enlazada desde la lista («Calendario») y desde el constructor.

## Decisión sobre los datos del calendario (anotada a petición del coordinador)

No hay ruta REST del calendario. **Inyecté las fechas en los datos de arranque** (`config.calendar`) desde `App::calendar_data()`:
- Solo si la persona tiene `bsc_chat_configure`; sin ese permiso devuelve `available:false, reason:'forbidden'` y listas vacías (la pantalla lo dice y sigue mostrando campañas).
- Es cálculo puro: `SeasonCalendar::from_file( config/calendario-co.php )` para el año en curso y el siguiente. Sin servicios, sin base de datos, sin datos de clientas. Si el calendario no carga, `reason:'invalid'` y la pantalla ofrece «Recargar».
- Entrega por fecha: clave, nombre, fecha, anticipación (`lead_days`), inicio de preparación, día de salida propuesto (ajustado por festivos), segmento y texto con BAJA; además los festivos y las fechas pendientes (con motivo).
Alternativa descartada: reimplementar las reglas (Pascua, traslados, domingos móviles) en JavaScript duplicaría MKT06.

## Qué hace

`app/src/sections/campaigns/Calendar.jsx`:
- **Mes** con navegación (Mes anterior/siguiente, «Hoy»), acotado al año en curso y el siguiente. Cada día: festivo, fecha comercial y campañas de MKT01 (`GET campaigns?limit=100`) por su día de salida en Bogotá; hoy marcado con `aria-current="date"`. Resumen del mes en región `aria-live`.
- **Aviso de fecha próxima sin campaña:** si hoy está dentro de la anticipación de la fecha (`prepare_from ≤ hoy < fecha`) y ninguna campaña viva o terminada la nombra, un bloque «Fechas próximas sin campaña» y la marca «Falta campaña» en su día, con «Preparar campaña de …» que abre `#/campanas/nueva?temporada=<clave>&fecha=<día>`. Fuera de ventana solo hay el enlace «Preparar», sin alarma; las fechas pasadas y las ya cubiertas no ofrecen nada.
- **Receta de temporada** (`Builder.jsx`, `seasonFromHash`): el constructor lee esa URL contra `config.calendar` y llega con nombre «Día de la Madre 2027», segmento, texto con BAJA y salida propuesta (la propuesta del calendario o mañana si ya pasó, a las 9:00), con una nota «Receta de temporada». Se puede ajustar todo antes de crear.
- **Solapamiento:** dos o más campañas vivas (borrador, lista, programada) el mismo día para la misma audiencia (mismo segmento y mismo producto o categoría) generan un bloque «Campañas que se solapan» y una advertencia en el día, explicando el tope de una promoción cada 7 días de MKT10. Las canceladas y otras audiencias no cuentan.
- **Automatización activa:** lee `GET rules` y muestra «seguimiento de carrito a los N minutos» si está habilitado; si no se puede leer, lo dice sin bloquear.
- **Móvil (≤ teléfono):** la cuadrícula se vuelve lista por fecha: sin encabezados, sin huecos ni días vacíos, con la fecha escrita («vie 1 de enero»). Es el mismo DOM (una lista de días), sin duplicar contenido para lector de pantalla.
- Estados: cargando; mes vacío; error de campañas con «Reintentar» (sin afirmar «sin campaña» mientras no se leyeron); calendario no disponible por permiso o por error; 401 y 403 retiran la pantalla.

## Lo que no se hizo

- **Fechas propias:** no existe ruta ni almacén para guardarlas; la pantalla dice «Las fechas propias todavía no se pueden agregar desde aquí». Hace falta una ficha de servidor.
- «Campañas programadas» sin límite: se leen hasta 100; con más, las más antiguas no aparecen.
- La noción «cubierta» es por nombre (la campaña menciona el nombre de la fecha). Una campaña legítima con otro nombre no la cubre y el aviso persiste hasta renombrarla.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/sections/campaigns/Calendar.jsx` | Nuevo. |
| `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx` | Enlace «Calendario» en la lista y ruta `/campanas/calendario` en el selector de vista. |
| `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx` *(ADM16, mío)* | `bogotaYmd`, `seasonFromHash` y la receta de temporada. |
| `plugins/bsc-chat/src/Admin/App.php` *(fuera de la lista; anotado)* | `'calendar' => self::calendar_data()` en `config()` y el método `calendar_data()`. |
| `sass/.../app.scss`, `assets/css/app.css(.map)` | Bloque `.bsc-cal*` y regla móvil; compilado solo de `app.scss`. |
| `plugins/bsc-chat/assets/app/app.js(.map)`, `app.asset.php` | `npm run build:app`: 314 412 B, 88 747 B gzip. |
| `plugins/bsc-chat/tests/integration/ADM15.php` | Nuevo: permiso, forma, fechas móviles, festivos, pendientes, sin secretos; directo, inverso y directo. |
| `tests/e2e/smoke/bsc-chat-adm15.spec.js` | Nuevo, 15 pruebas × 3 proyectos. |

No toqué `Screens.php`, `Shell.jsx`, `index.jsx` ni `Module.php`.

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- `bash tools/chat-test.sh ADM15 APP01 APP05 MKT01 MKT06 F09`: 6 de 6.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm15.spec.js --workers=1`: 45/45 (desktop, tablet, mobile). Junto con ADM07 y ADM16: 132/132.
- En el spec, el PHP real dibuja la página y se sustituye `calendar` por fechas fijadas respecto de hoy (el cálculo real lo prueba `ADM15.php`); los datos son sintéticos.
- Cubierto: llegada desde la lista y foco; aviso y receta de temporada hasta crear la campaña (cuerpo y `send_at` comprobados); desaparición del aviso con la campaña; fechas fuera de ventana, pasadas y cubiertas; solapamiento y su ausencia; campañas, festivo y automatización en su día; mes por teclado, «Hoy» y extremos; mes vacío; calendario por permiso y roto; 404 con «Reintentar» sin afirmar «sin campaña»; reglas ilegibles; 403, 401 y ruta sin permiso; texto HTML como texto; 390 px sin desborde.

## Sitio real https://bsc.local (cookie de administradora)

`#/campanas/calendario` carga con las fechas calculadas por el servidor: diciembre de 2026 muestra Navidad (25) y los festivos del 8 y del 25. `GET campaigns` y `GET rules` responden 404 (sin conectar): la pantalla muestra «No se pudieron cargar las campañas. Puedes reintentar.» con «Reintentar», resume «campañas sin leer» y no afirma ningún «sin campaña». Sin desborde a 1440 ni 390; solo lecturas.

## Capturas (`docs/chat-bsc/evidencia/ADM15-capturas/`, revisadas con Read)

`adm15-1440-{calendario,aviso,solapamiento,error-404}.png`, `adm15-390-{calendario,aviso}.png` (sintéticas) y `real-{1440,390}-calendario.png` (sitio real).

## Lo que no funcionó / notas

- El atributo `data-today` lo usaban el botón «Hoy» y el día actual; se renombró el del día (`data-is-today`).
- Primera captura móvil: «Halloween» y «Preparar» salían pegados y el resumen repetía el mes; se corrigió (fecha como fila flexible, sin anuncio duplicado).
- Un test comparaba el texto con `innerText` (afectado por `text-transform`); ahora usa `textContent`.
- Sin probar: el aviso y el solapamiento con campañas reales del servidor (rutas sin conectar). El tope de 7 días que se cita es el de MKT10, que tampoco está conectado: el texto lo describe como regla, no como algo ya aplicado.
- Reversión: revertir `App.php` (método y clave), `Campaigns.jsx` y `Builder.jsx`, borrar `Calendar.jsx`, `ADM15.php` y el spec, quitar `.bsc-cal*` y recompilar.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con App.php (calendar_data en los datos de arranque, restringido a bsc_chat_configure), Campaigns.jsx, Builder.jsx y la prueba ADM15. Pendiente: fechas propias (no hay almacén), cubrir una fecha por campaña y no por nombre, y el tope de MKT10, que no está conectado.
