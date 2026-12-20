# Evidencia MKT06 · Calendario comercial y campañas de temporada

Ejecutor: sonnet-MKT06. Estado: entregado para revisión. **No conectado** en `Module.php`. Sin red, sin Git que cambie estado.

## Resumen

Un calendario de fechas comerciales de Colombia y de festivos, calculado por año desde reglas (nada escrito por año). `PrepareSeasonal` crea, para cada fecha que entra en su ventana de anticipación, UNA campaña en `draft` (la entidad de MKT01), sin audiencia y sin trabajos en la agenda. Solo un humano la arma (`BuildAudience`) y la programa (`ScheduleCampaign`); al salir, cada trabajo vuelve a pasar por `ContactPolicy` y por el árbitro de MKT10.

Reglas:
- **Fechas móviles calculadas.** Día de la Madre (2.º domingo de mayo), Día del Padre (3.er domingo de junio), Amor y Amistad (3.er sábado de septiembre), Black Friday (viernes tras el 4.º jueves de noviembre), Cyber Monday (+3 días). Fijas: San Valentín, Día de la Mujer, Halloween, Navidad.
- **Festivos** (18 al año, 17 si dos coinciden): fijos, trasladados al lunes (Ley 51 de 1983, vigente desde 1984; solo se calculan de 1984 en adelante) y los de Pascua (algoritmo gregoriano propio, sin la extensión `calendar`).
- **Una sola vez.** El id de la campaña sale de `hash(cuenta|equipo|clave|año)` con forma de UUID. Repetir la corrida, cambiar de instancia o perder una carrera con otro proceso devuelve `exists`. Un borrador cancelado no se recrea.
- **Salida propuesta.** `send_before` días antes de la fecha a las 9:00 Bogotá; si cae en festivo retrocede al día anterior que no lo sea; nunca en el pasado y siempre dentro de horario (`Campaign::window_start`).
- **Ventana.** Se prepara desde `lead_days` días calendario antes (medianoche local) hasta antes del día de la fecha; tope 60 días (cabe en los 90 de `Campaign`). Cruza el año (una fecha de enero se prepara en noviembre).
- **Pendientes.** `dia_sin_iva` (lo decreta el Gobierno cada año) y `aniversario_bsc` (decide el negocio) tienen regla `pending` con motivo: no generan borrador y `run()` los devuelve en `pending`.
- **Fallo aislado.** Si una fecha falla (almacén caído, texto sin BAJA), las demás siguen; la fallida queda en `failed` y se reintenta en la corrida siguiente.
- **Configuración estricta.** Regla desconocida, mes 13, 29 de febrero fijo, 5.º domingo, anticipación 0 o >60, `send_before` > anticipación, segmento inválido, pendiente sin motivo, clave mala o zona distinta de America/Bogota → `invalid_calendar`. Año fuera de 1900–2199 → `invalid_year`.

## Diff por archivo (todos nuevos; ningún archivo existente se tocó)

| Archivo | Líneas | Contenido |
|---|---|---|
| `plugins/bsc-chat/config/calendario-co.php` | 293 | Reglas de 11 fechas comerciales (2 pendientes) y 18 festivos |
| `plugins/bsc-chat/src/Domain/Outreach/SeasonalDate.php` | 104 | Fecha de un año: validación, ventana de preparación, día de salida |
| `plugins/bsc-chat/src/Application/Outreach/SeasonCalendar.php` | 345 | Cálculo de reglas, Pascua, festivos, `due()`, `pending()`, `send_day()` |
| `plugins/bsc-chat/src/Application/Outreach/PrepareSeasonal.php` | 137 | Crea los borradores que faltan (solo `find` e `insert` en el almacén) |
| `plugins/bsc-chat/tests/unit/MKT06.php` | 612 | Prueba en memoria, sin MySQL, sin disco, sin red |

Reversión: borrar esos 5 archivos y esta evidencia. Si algún día se conecta y se crearon borradores, quedan en `campaigns` con id derivado (estado `draft`); se cancelan con la operación normal de MKT01.

## Comandos y resultados

```
bash tools/chat-test.sh MKT06 MKT01
→ Pasaron 2 de 2.

bash tools/chat-test.sh --php -l <los 5 archivos>
→ sin errores de sintaxis

bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist \
  config/calendario-co.php SeasonalDate.php SeasonCalendar.php PrepareSeasonal.php
→ 0 errores, 0 advertencias (tras phpcbf en el config y en SeasonCalendar para alineación)
```
PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). No se ejecutaron PHPStan ni la suite completa (otros ejecutores editan en paralelo).

## Qué prueba MKT06 (7 escenarios, en orden directo y luego invertido)

- `moviles`: Día de la Madre, Amor y Amistad, Black Friday y Cyber Monday de 2024 (bisiesto) a 2028 con fechas escritas a mano; fijas en 2024/2025/2028; contraste con el cálculo relativo de PHP (`second sunday of may`, etc.) de 2024 a 2040.
- `festivos`: Pascua 2024–2028; los 18 festivos completos de 2024 y de 2026; el 15 de agosto de 2026 se traslada al lunes 17; de 1984 a 2150 la Pascua es domingo y cada festivo trasladado cae en lunes (incluida la coincidencia Sagrado Corazón / San Pedro, p. ej. 2025).
- `ventana`: la preparación del Día de la Mujer empieza el 23-feb-2024 (bisiesto), 22-feb-2025 y 23-feb-2028; bordes al segundo; `due()` el 29 de febrero, el 20 de diciembre, en julio y a finales de agosto.
- `borrador`: una fecha próxima crea un borrador en `draft`, sin audiencia, con segmento, texto con BAJA y salida dos días antes a las 9:00; solo `find` e `insert`; repetir, otra instancia y cancelado no duplican; otra cuenta tiene el suyo; sin borrador un segundo antes de la ventana, ni el día de la fecha, ni después; sí a medianoche exacta.
- `salida`: bisiesto (6 de marzo de 2028), Navidad (22 de dic.), fuera de horario (9:00 del día siguiente), dentro de horario y pasada la hora propuesta (sale ya), festivo (retrocede al 16 de agosto de 2026), cruce de año.
- `adverso`: cuenta 0, equipo 0, canal distinto de WhatsApp y persona 0 → `invalid_scope` sin tocar el almacén; un alta que falla no frena a las demás y el reintento completa solo lo que faltaba; carrera con otro proceso (`conflict` → `exists`); texto sin BAJA no guarda nada; años 1899/2200 y festivos de 1983 rechazados.
- `config`: 16 configuraciones inválidas rechazadas, una válida aceptada, rutas inexistentes y de directorio rechazadas, fecha con hora rechazada, el archivo no contiene años escritos.

Sin residuos: todo vive en memoria (reloj y almacén falsos), no se escribe en disco y la segunda pasada no carga archivos nuevos.

## Fallos inyectados (copia en el scratchpad; el código real no se tocó)

| # | Mutación | Resultado |
|---|---|---|
| M1 | 2.º domingo → 3.º (`7 * $nth`) | FALLA: «dia_madre 2024 cae el 2024-05-12» |
| M2 | Traslado al «martes» (`7 - $weekday`) | FALLA: «festivos 2024» |
| M3 | Id de campaña sin el año | FALLA: «otro año u otra cuenta, otro identificador» |
| M4 | El día de la fecha todavía prepara (`<=`) | FALLA: «el día mismo, ya no» |
| M5 | La salida no esquiva festivos | FALLA: «festivo: la salida retrocede al 16» |
| M6 | Constante errada en la Pascua | FALLA: «pascua 2025» |
| M7 | El borrador arma audiencia (`replace_members`) | FALLA: «solo find e insert» |
| M8 | Salida sin respetar el horario | FALLA: «tarde: sale a las 9:00 del día siguiente» |
| M9 | Un conflicto de alta se relanza en vez de contar como existente | FALLA: «el conflicto cuenta como existente» |
| M10 | Black Friday sin el desfase de +1 día | FALLA: «black_friday 2024 cae el 2024-11-29» |

Las 10 se detectan.

## Plan de conexión (no hecho; `Module.php` es ajeno)

1. En `Module::resolve()`: `SeasonCalendar::from_file( BSC_CHAT_DIR . '/config/calendario-co.php' )` (se construye una vez; si lanza `invalid_calendar`, no se registra la tarea y se registra el motivo) y `new PrepareSeasonal( $calendar, $campaign_store, $clock )` con el mismo `CampaignStore` y el mismo reloj de MKT01.
2. Disparo: una tarea diaria (WP-Cron o la del motor de agenda de OUT02) a las 6:00 Bogotá que llame `run( $scope, $actor )` por cada cuenta y equipo con WhatsApp activo. `$actor` es una persona real del equipo (p. ej. quien administra el canal); si no hay, no se corre.
3. Revisión humana: un listado de campañas en `draft` creadas por esta ruta (el nombre termina en el año) en el panel de ADM15, que desbloquea esta ficha. El texto y el segmento propuestos solo se editan creando otra campaña: `Campaign` no tiene operación para editar un borrador (ver decisiones).
4. No se llama a `BuildAudience` ni a `ScheduleCampaign` desde aquí. Al programar, MKT10 (`ArbitrateSend`: prioridad 30 para campañas, tope de una promoción cada 7 días, grupo de control) y `ContactPolicy` siguen decidiendo por persona; una fecha cercana a otra (Black Friday y Cyber Monday) queda cubierta por ese tope.
5. Si se activa MKT12, la oferta se adjunta a la campaña ya creada; este ticket no la crea.

## Decisiones pendientes (de negocio)

- **Día sin IVA**: el Gobierno publica las fechas por decreto; hay que cargarlas a mano (otra regla `fixed` con año o un mecanismo de excepciones) cuando existan.
- **Aniversario de BSC**: fecha y si habrá campaña.
- **Anticipación y salida por fecha**: los valores (14 a 35 días de aviso, 2 días de salida, 3 para Navidad) son propuesta mía, no cifras del negocio.
- **Texto y segmento por defecto**: «cliente que no compra hace 180 días» y un texto genérico con BAJA. Falta el texto aprobado por fecha y, si se quiere, un segmento distinto por fecha.
- **Fechas sin tradición local clara**: Halloween y Cyber Monday se incluyeron como «otras»; el negocio decide si se quedan.
- **Equipo y cuenta del borrador**: quién es `$actor` y a qué cuentas se aplica (ver plan de conexión).
- **Editar borradores**: `Campaign` no admite cambiar nombre, texto ni salida. Si se quiere ajustar el texto sugerido, hace falta una operación nueva en MKT01 (fuera de los archivos de esta ficha).
- **Coincidencia de festivos**: cuando Sagrado Corazón y San Pedro caen el mismo lunes (p. ej. 2025) el calendario los cuenta como un solo día con dos nombres. Conviene confirmarlo con un calendario oficial del año antes de usarlo para algo más que esquivar la salida.

## Lo que no funcionó (y cómo se resolvió)

- Primer intento de la prueba de festivos desde 1950: falló porque la Ley Emiliani rige desde 1984. `holidays()` ahora rechaza años anteriores (`invalid_year`) y la prueba empieza en 1984.
- La misma prueba buscaba cada festivo por nombre exacto y falló en 1984 porque Sagrado Corazón y San Pedro coinciden y sus nombres se unen: se busca por contenido.
- `SeasonCalendar` dejaba escapar `invalid_seasonal_date` en vez de `invalid_calendar` ante una anticipación 0; lo detectó la prueba de configuración. Ahora se envuelve.
- La comprobación «no carga archivos de más» falló en la primera pasada porque el `require` del config ocurre dentro de un escenario; ahora se mide solo en la segunda pasada.
- PHPCS: alineación de flechas en el config (la clave larga `aniversario_bsc` descuadraba el resto), `@throws` y un `for` con llamada en la condición; corregidos con `phpcbf` y a mano.
- Un primer intento de escribir la prueba con un solo comando de shell excedió el límite de Windows; se escribió con la herramienta de archivos.
- No se ejecutó nada contra WordPress ni MySQL: `PrepareSeasonal` solo usa el puerto `CampaignStore`, probado con un doble en memoria. El comportamiento de `Db\CampaignStore::insert` ante un id repetido (`conflict`) se toma de la evidencia de MKT01 y no se repitió aquí.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Pendiente de negocio: la fecha del Día sin IVA, el aniversario de BSC, cuánto antes se prepara cada campaña y el texto por fecha. Pendiente técnico: que MKT01 permita editar un borrador de Campaign, y la conexión.
