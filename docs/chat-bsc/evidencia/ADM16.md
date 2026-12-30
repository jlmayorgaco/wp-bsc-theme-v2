# ADM16 · Constructor de campañas

Ejecutor: `sonnet-ADM16`. Rama `MVP2`, sin Git que cambie estado, sin red externa. Sección de la aplicación React: `#/campanas/nueva`, enlazada desde la lista de ADM07 («Nueva campaña» y, con lista vacía, «Abrir el constructor»).

## Qué hace

`app/src/sections/campaigns/Builder.jsx`, cuatro pasos con indicador y foco en el título de cada paso:

1. **Cuándo.** Seis recetas (Recompra, Reactivación, Puntos por vencer, Te lo guardamos, Novedades de tu categoría, Desde cero) que rellenan segmento, ventana y mensaje con BAJA; nombre; fecha y hora en hora de Bogotá (UTC−5) con validación: no en el pasado, no a más de 90 días.
2. **A quién.** Segmento (los 5 de MKT01), días 1–730, número de producto o de categoría cuando el segmento lo exige. Canal: solo WhatsApp; **Instagram aparece deshabilitado con la explicación** (solo permite escribir dentro de las 24 h siguientes a la última respuesta; una campaña sale fuera de esa ventana).
3. **Qué mensaje.** Texto hasta 1000 caracteres, contador, validación de la palabra BAJA y vista previa con el texto tal cual (ejemplo, no una clienta real).
4. **Límites y revisión.** Resumen y lista de límites. *Aplican:* autorización vigente, horario 9–19 Bogotá, tope de una promoción por persona cada 7 días (MKT01/MKT10). *No disponibles* (marcados con borde discontinuo y texto): grupo de control, oferta (la campaña sale sin cupón), costo estimado, envío de prueba y plantilla.

Al «Crear borrador» (`POST campaigns`, clave de idempotencia) el panel pasa a «creada»: **Armar audiencia** (`POST campaigns/{id}/audience`), muestra el tamaño real y **Programar** (`POST …/schedule`, con confirmación). Con audiencia de cero, Programar queda deshabilitado con la razón (descrita por `aria-describedby`) y el aviso «Audiencia de cero». Al terminar, «Ver en Campañas» muestra la campaña programada con su audiencia.

Errores: 400 se explica sin reintento y conserva lo escrito; 404, 503, 5xx y falta de red ofrecen «Reintentar»; un 409 recarga la campaña (`GET campaigns/{id}`) y avisa; 401 y 403 retiran el constructor. Un 5xx o una respuesta perdida reintenta con la misma clave y no duplica el borrador; un 4xx libera la clave (ya hubo respuesta).

## Lo que el servidor no expone (no se inventó)

Solo existen las 6 rutas de MKT01. MKT10 (topes y grupo de control) y MKT12 (oferta) son lógica sin rutas REST: no hay dónde leer ni guardar un tope, un grupo de control o una oferta. Tampoco hay ruta de **envío de prueba**, **costo estimado**, **vista previa con una clienta real**, **plantilla aprobada** ni **audiencia estimada antes de crear** (el tamaño solo se conoce al armar la audiencia de un borrador, que ya existe). Consecuencias frente a los criterios:

- «No permite activar sin plantilla aprobada ni sin prueba enviada» **no se puede hacer cumplir** desde la aplicación: no hay datos. La pantalla lo dice en Límites y no lo finge. Hace falta una ficha de servidor.
- «Tamaño de audiencia en vivo»: el borrador se crea y luego se arma; no hay cálculo previo.
- «Queda en la lista con audiencia y costo»: queda con audiencia; el costo no existe.
- «Una audiencia de cero bloquea la activación» e «Instagram fuera de ventana no es posible y se explica»: cumplidos.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx` | Nuevo. |
| `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx` *(fuera de la lista; anotado)* | La lista pasa a `CampaignList` y `Campaigns` decide por la ruta: `#/campanas` lista, `#/campanas/nueva` constructor (el router solo conoce `/campanas`). Se quitó el marcador «aún no disponible» de ADM07; al volver, la lista se monta de nuevo (recarga) y recibe el foco en su título. |
| `plugins/bsc-chat/app/src/index.jsx` | Sin cambios (la ruta es la misma `/campanas`). |
| `sass/plugins/bsc-chat/assets/css/app.scss` | Bloque `.bsc-bld*` y `.bsc-cmp__field/invalid`; regla móvil. |
| `plugins/bsc-chat/assets/css/app.css(.map)` | Compilados solo de `app.scss`. |
| `plugins/bsc-chat/assets/app/app.js(.map)`, `app.asset.php` | `npm run build:app`: 303 226 B, 85 583 B gzip. |
| `tests/e2e/smoke/bsc-chat-adm16.spec.js` | Nuevo, 14 pruebas × 3 proyectos. |
| `tests/e2e/smoke/bsc-chat-adm07.spec.js` | Una aserción: la ruta nueva ya abre el constructor (`[data-form]`) y no el marcador. |

**No toqué** `Screens.php`, `App.php`, `Shell.jsx` ni `Module.php` (la sección y su ruta ya existían por ADM07).

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- `bash tools/chat-test.sh APP01 APP05 MKT01 F09`: 4 de 4.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm16.spec.js --workers=1` (con `BSC_PHP` y `PHPRC`): 42/42 (desktop, tablet, mobile). Con `bsc-chat-adm07.spec.js` juntos: 87/87.
- Cubierto: llegada desde la lista con foco en el h1 y regreso con recarga; recompra completa (receta → borrador → audiencia → programar) y aparición en la lista; validación por paso con mensaje, `aria-invalid` y foco; Instagram deshabilitado y descrito; límites sin botón de prueba ni cifra de costo; audiencia de cero; 404 con «Reintentar»; 400 sin reintento; 503 con la misma clave y respuesta perdida sin duplicar; 409; 403 y 401; ruta directa sin permiso; texto HTML como texto; teclado (flechas en recetas, Enter, foco al título del paso); 390 px sin desborde en cada paso.

## Sitio real https://bsc.local (cookie de administradora)

`#/campanas/nueva` carga; recorrí los cuatro pasos y pulsé «Crear borrador»: `POST campaigns` responde **404** (rutas sin conectar) y la pantalla muestra «El servidor todavía no ofrece las campañas (ruta no disponible). Puedes reintentar.» con «Reintentar», sin romperse y sin desborde a 1440 ni 390. No se creó nada (la ruta no existe).

## Capturas (`docs/chat-bsc/evidencia/ADM16-capturas/`, revisadas con Read)

`adm16-1440-{paso1,paso2,paso3,paso4,limites,creada,audiencia-cero,error-404}.png`, `adm16-390-{paso1,limites,creada}.png` (servidor simulado, datos sintéticos) y `real-{1440,390}-constructor.png` (sitio real con el 404).

## Lo que no funcionó / notas

- Primera corrida: `getByLabel('Recompra', {exact})` no encontraba la receta porque el nombre accesible incluye la descripción; el spec usa `input[name=recipe][value=…]`. Esa corrida tardó 6 min por los tiempos de espera; después uso `--retries=0 --timeout=15000` para diagnosticar y la corrida final va con la configuración normal.
- Un 404 libera la clave de idempotencia (criterio común de la app para 4xx), así que el reintento tras 404 usa clave nueva; el efecto no ocurrió. La misma clave se comprueba con 503 y respuesta perdida.
- Los radios heredaban `min-height: 44px` y `width: 100%` de los campos y se veían como píldoras o cuadrados; se corrigieron.
- Sin probar contra el servidor real: crear, armar y programar, por falta de rutas conectadas. Riesgo: la validación del cliente replica el contrato (nombre ≤80, días 1–730, BAJA, 90 días); si el servidor cambia reglas, el 400 se explica con un mensaje genérico.
- Reversión: borrar `Builder.jsx`, revertir el cambio de `Campaigns.jsx` y los bloques `.bsc-bld*`, y recompilar.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con Campaigns.jsx, porque el router elige entre la lista y el constructor, y con el spec de ADM07. Pendiente para una ficha de servidor: las rutas REST de MKT10 y MKT12, el envío de prueba, el costo, la vista previa con una clienta real y la plantilla aprobada; mientras tanto, el paso de límites los muestra como no disponibles.
