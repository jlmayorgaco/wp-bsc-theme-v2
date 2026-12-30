# Evidencia ADM11 · Equipo, horarios y asignación

Estado: entregado para revisión. No se marca como aprobado.

## Resumen

Pantalla **Equipo** (`bsc-chat-team`, sección «equipo», capacidad `bsc_chat_assign`) y el caso de uso que reparte las esperas.

- **Horario por persona** (`Shift`): tramos `D HH:MM-HH:MM` (día ISO) en la zona horaria de la persona. El inicio cuenta y el fin no; un tramo no cruza la medianoche; los tramos del mismo día no se cruzan; máximo 28. Sin disponibilidad nadie está en turno.
- **Reparto** (`AutoAssign::distribute`): toma las esperas sin responsable, de la más antigua a la más reciente, y se las da a quien está en turno, atiende el canal y tiene menos chats (empate: identificador menor). La escritura es la toma normal del dominio (`Conversation::take`) con la versión leída: un chat que otra persona tomó entre la lectura y el guardado se omite, **nunca se reasigna**. Fuera de turno, o con el reparto apagado, la espera queda como está (Por revisar).
- **Aviso a supervisión**: una espera que supera el tiempo máximo (60 s a 24 h; 15 min por defecto) avisa **una sola vez por espera**. El registro y el envío van en la misma unidad: si el envío falla se deshace el registro y la pasada siguiente lo reintenta.
- **Pantalla**: resumen de esperas con la nota «Nadie está en turno…», ajustes (reparto automático y minutos), lista de personas con estado en texto y forma (En turno, Fuera de turno, No disponible, Sin horario), carga y tramos, y un diálogo para editar el horario.

Las tres rutas (`Team_roster`, `Team_shift`, `Team_settings`) quedan **declaradas pero inertes**; el reparto no tiene disparador. Ver «Integración pendiente».

## Archivos (todos propios de la ficha)

- `plugins/bsc-chat/src/Domain/Inbox/Shift.php`
- `plugins/bsc-chat/src/Application/Inbox/AutoAssign.php`
- `plugins/bsc-chat/src/Infrastructure/Db/TeamStore.php`
- `plugins/bsc-chat/migrations/010_team.php` (tablas `team_shifts`, `team_settings`, `team_alerts`)
- `plugins/bsc-chat/routes/team.php`, `plugins/bsc-chat/screens/team.php`, `plugins/bsc-chat/views/team.php`
- `plugins/bsc-chat/assets/js/team.js`
- `sass/plugins/bsc-chat/assets/css/team.scss`, `plugins/bsc-chat/assets/css/team.css` y `team.css.map` (compilados solo este archivo: `sass --style=expanded --source-map`)
- `tests/integration/ADM11.php`, `tests/e2e/smoke/bsc-chat-adm11.spec.js`
- `docs/chat-bsc/contratos/ADM11.yaml` (`openapi.yaml` sin tocar)
- `docs/chat-bsc/evidencia/ADM11.md`

Modificados: ninguno. `estado.json` figuraba modificado antes de empezar y no lo toqué.

## Integración pendiente (dependencia del coordinador)

1. **Conectar las rutas.** Un `RouteHandler` o `Routes::bind()` en `Module` para `Team_roster` → `AutoAssign::roster( Actor )`, `Team_shift` → `save_shift( Actor, user_id, timezone, windows, available )` y `Team_settings` → `save_settings( Actor, auto_assign, max_wait_seconds )`. Las dos escrituras lanzan `OperationRejected` (`forbidden`, `invalid_request`), ya traducido por `Errors`. Sin la conexión la pantalla dice «No se pudo cargar el equipo» con Reintentar.
2. **Construir `AutoAssign` en `Module`** con trece dependencias: reloj, `ChatStore` como `ConversationStore`, `UnitOfWork`, y diez cierres que delegan en `TeamStore` (`shifts`, `settings`, `waiting`, `loads`, `record_alert`, `save_shift`, `save_settings`) más tres que no existen aún:
   - `people( team )`: personas con `bsc_chat_read` y `bsc_chat_reply` en el equipo, con nombre visible (`list<array{user_id,name}>`).
   - `eligible( agent, team, channel )`: membresía de la persona en el canal. `TeamPolicy::can_take` no sirve aquí porque exige la sesión activa de quien consulta.
   - `notify( team, thread, waited )`: aviso a supervisión. Lo consume el canal de avisos de ADM12 (`NotifyTeam`); aquí no se llama a nada externo.
3. **Disparador.** Un trabajo periódico (y/o el gancho de «entró una espera») que llame a `AutoAssign::distribute( team )` por equipo. Sin él no se reparte ni se avisa.
4. **Instalar la migración 010** con `Schema::migrate()` (se descubre sola; `Schema::rejected()` no la lista).
5. **Esperas pospuestas (CX06).** `TeamStore::waiting()` no excluye hilos con posposición activa porque la tabla `snoozes` es de CX06 y aún no está integrada. Al integrarla, un chat pospuesto no debería repartirse ni avisar.

Aviso menor: la barra de navegación y el marco de la pantalla usan `home.css` (ADM01), por eso `screens/team.php` lo encola junto a `team.css`.

## Comandos y resultados

Ejecutados con PHP 8.2.27 de Local (`BSC_PHP`); `php` no está en el PATH de este equipo. MySQL 8.0 desechable de Docker (`bsc-chat-test-mysql`, `127.0.0.1:33406`, usuario sin privilegios, prefijo aleatorio que se limpia).

```
bash tools/chat-test.sh ADM11 F09 DB01 F03 OPS03
Pasaron 5 de 5.
(CX06 y su migración 011 ya están en el árbol: F09 pasa con ambas.)

ADM11.php directo con la base desechable configurada (el ejecutor oculta la salida si pasa):
ADM11 OK turnos, reparto, aviso a supervisión, edición, rutas, pantalla, contrato y migración superados.
(sin línea «SALTADO»: la parte MySQL se ejecutó)

bash tools/chat-test.sh --php -l <8 PHP propios>   «No syntax errors detected» en los 8

npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm11.spec.js --workers=1
33 passed (11 casos × proyectos mobile, tablet y desktop)

npm run lint:js            OK (incluye team.js)
npm run lint:inline-styles Inline style check passed
npm run lint:scss          OK sass/plugins/bsc-chat/assets/css/team.scss
npx --no-install stylelint sass/plugins/bsc-chat/assets/css/team.scss   sin avisos
git diff --check           sin hallazgos
```

**Rojo previo.** `ADM11.php` se escribió antes que el código y su primera corrida falló (`Class "BSC\Chat\Domain\Inbox\Shift" not found`). Las pruebas de la pantalla (Playwright) y las de cada regla no se observaron en rojo por separado: escribí el spec antes del código, pero lo corrí por primera vez con la implementación hecha.

## Criterios de aceptación

1. **Dos asesoras en turno, dos esperas, una cada una.** `adm11_distribution`: lunes 09:00 en Bogotá (14:00 UTC), Ana (21) y Bruno (22) en turno; Carla no disponible y Diego sin tramo hoy. La espera más antigua queda con 21 y la otra con 22, cada una con una; el resultado lista dos asignadas; repetir la pasada no cambia nada. También: con 21 cargada con tres chats, cuatro esperas dan tres a 22 y una a 21.
2. **Sin nadie en turno, Por revisar y aviso al vencer.** `adm11_nobody_on_duty`: domingo 09:00, la espera queda `Waiting` sin dueño y figura en `review`; a los 300 s de 600 no hay aviso; a los 601 s sale uno con el tiempo esperado; 20 min después no se repite. Playwright «sin nadie en turno…»: la pantalla muestra «Nadie está en turno… Por revisar… 10 min».
3. **Camino normal y adverso, sin residuos ni orden.** Cada suite crea sus datos en memoria o con prefijo aleatorio y borra las tablas en `finally` (comprobado: 0 tablas con el prefijo al terminar).

Adversos cubiertos:
- Chat tomado por otra persona entre la lectura y el guardado: sigue con su dueño y no entra en `assigned`. Versión cambiada por un mensaje nuevo: no se pisa y el mensaje se conserva.
- Persona que no atiende el canal: se omite. Reparto apagado: no asigna pero avisa al vencer.
- Aviso que falla: no queda marcado y se reintenta; una espera nueva del mismo chat puede avisar otra vez (clave primaria `thread_id, waiting_since`, probada con la segunda inserción ignorada en MySQL).
- Permisos y datos: sin `bsc_chat_assign` → `forbidden` (lectura, horario y ajustes); persona ajena al equipo, zona desconocida, tramo invertido, vacío, solapado, día 0 u 8, hora 25:00 o 09:60, 29 tramos → `invalid_request`; tiempo máximo 59 s y 86 401 s rechazados; los rechazos no escriben.
- Pantalla: tramo invertido y solapado no envían; doble clic envía una sola petición; 29.º tramo imposible; error 400 y 403 de escritura se explican sin cerrar el diálogo ni bloquear la pantalla (un 403 de **escritura** no es permiso retirado; solo 401/403 de la lectura bloquea); 503 con Reintentar; 401 «Sesión vencida»; 403 de lectura retira los controles; sin correos, teléfonos ni secretos en el DOM.
- Aislamiento: otro equipo no ve horarios ajenos (`TeamStore::shifts` por `team_id`).
- Migración: instalada dos veces en MySQL; pasa las validaciones de `Schema::discover_migrations` (F09).

Accesibilidad e interfaz: foco al abrir el diálogo, Tab contenido, Escape devuelve el foco al botón; sin desbordamiento horizontal a 320, 390, 768, 1024 y 1536 px; objetivos de 44 px; el estado va en texto y en forma (círculo lleno, hueco o cuadrado), no solo en color. La ficha no pide capturas y no se generaron.

## Lo que no se probó

- Nada contra WordPress real: la vista se renderiza con PHP y dobles de funciones de WP; el servidor REST de Playwright es sintético. No se verificó el encolado real ni `Menu::screen`.
- Las rutas no se ejecutan de punta a punta (falta la conexión) ni se comprobó la capacidad contra `Routes` con una sesión real.
- `TeamStore` se probó contra MySQL con un adaptador mínimo de `wpdb`, no con el `wpdb` de WordPress. La carrera real entre dos conexiones reclamando la misma espera no se probó con dos procesos: la garantía descansa en la versión condicional de `ChatStore::save` (cubierta por DB04) y la simulación en memoria.
- Zona horaria con cambio de hora de verano: la lógica usa `DateTimeZone` de PHP, pero el caso de transición no tiene prueba propia (Bogotá no la tiene).
- No se corrió PHPStan ni PHPCS. No se comprobó WebKit.

## Riesgos

- **Última escritura gana (riesgo aceptado por el coordinador para el equipo actual).** Dos supervisoras que editan el horario de la misma persona a la vez se pisan; no hay versión por fila. Aceptable en un equipo pequeño; conviene versionar si crece.
- `distribute` lee hasta 200 esperas por pasada y la pantalla cuenta hasta 200 (`review.waiting` se satura ahí).
- Una persona sin horario (`configured: false`) nunca recibe chats hasta que se le guarde uno; es deliberado (fuera de horario nadie recibe asignación).
- La carga cuenta chats en estado `human` por persona; no distingue chats antiguos sin actividad.
- Si el aviso a supervisión se cae de forma permanente, cada pasada reintenta y falla otra vez (contado en `notify_failed`); no hay límite de reintentos.
- El nombre visible de las personas viaja en la respuesta de lectura (solo para quien tiene `bsc_chat_assign`).

## Reversión

Borrar los archivos nuevos de la lista. La migración 010 solo crea tablas nuevas con `IF NOT EXISTS`; al desactivar o revertir el código no se borran datos, y las tablas pueden quedar vacías sin efecto. No hay opciones ni cambios en archivos compartidos. Sin el disparador (pendiente) el reparto no corre, así que mientras no se conecte, quitar el código no cambia el comportamiento del módulo.

## Ronda de corrección (veredicto CORREGIR)

Para cada punto, la prueba se escribió antes del cambio.

1. **Carrera con `UnitOfWork` y `ChatStore` reales (mayor).** `AutoAssign::claim()` ahora usa una transacción propia por chat (`run`, no `run_or_join`) y atrapa `DomainException` fuera de ella: perder la versión revierte solo ese intento y se omite el chat, sin `operation_aborted`. `distribute()` protege cada espera (`Throwable`): una que falla queda por revisar, sigue la cola y se cuenta en el nuevo `claim_failed`. `claim()` exige no estar dentro de otra transacción (lo hace el trabajo periódico). Pruebas en `ADM11.php`: caso en memoria «un fallo al reclamar no detiene a las demás» y, en MySQL desechable, la carrera real: otra conexión toma a mano el primer chat entre la lectura y el guardado; la pasada termina, ese chat queda `human:99`, las otras dos esperas se reparten una por asesora, no queda transacción abierta y una segunda pasada no cambia nada. Rojo observado: con el `claim()` anterior la prueba falla (`claim_failed` 1 en vez de 0 y la espera pierde su asignación).
2. **Ajustes tras un fallo (menor).** `team.js` guarda lo escrito (`kept`) cuando falla la escritura de ajustes y `render()` lo respeta hasta que se guarda con éxito; lo demás se relee. Prueba Playwright «tras un fallo al guardar el reparto se conservan los valores escritos» (en rojo antes: la casilla volvía a «marcada»; reintento con éxito envía lo escrito).
3. **Horario sin versión.** Última escritura gana, riesgo aceptado por el coordinador (ver «Riesgos»).
4. **Zona horaria.** `Shift::zone_valid` exige un identificador de `DateTimeZone::listIdentifiers()` (IANA o `UTC`). Prueba: `EST`, `est` y `GMT+5` rechazados; `America/Bogota` y `UTC` aceptados (en rojo antes con `EST`).

Verificación de la ronda: `bash tools/chat-test.sh ADM11 F09 DB01 F03 OPS03` (5 de 5), `ADM11.php` directo con la base desechable (sin «SALTADO»), `php -l`, Playwright 33 de 33, `lint:js`, `lint:inline-styles`, `lint:scss`.

## Integración del coordinador

- Revisión: CORREGIR (carrera del reparto con `UnitOfWork` real, formulario pisado tras error, abreviaturas de zona). Corregido en la segunda ronda con prueba de dos conexiones en MySQL; el coordinador verificó `AutoAssign::claim()` sobre el código y con las suites, sin una segunda revisión completa.
- Decisión del coordinador: el horario mantiene «última escritura gana» (riesgo aceptado para el equipo actual).
- Requisito del disparador: `distribute()` debe ejecutarse fuera de una transacción exterior, porque cada `claim()` abre la suya.
- Dependencia de integración con dueño por asignar: `bind` de `Team_roster`, `Team_shift` y `Team_settings`; cierres de `AutoAssign` (personas, `eligible` por canal, `notify` de ADM12); trabajo periódico; excluir pospuestos de CX06 en `TeamStore::waiting()`.
