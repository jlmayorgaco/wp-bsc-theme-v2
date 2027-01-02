# SIM06 · Evidencia local

## Entorno

MVP2 desde `babc0a9`, rama `ticket/SIM06-caidas-traspaso`. PHP 8.2 de Local, PHPRC en `.git/bsc-chat-local/php`. Reloj fijo en 2026-03-02T15:00:00Z. Sin WordPress, sin base de datos y sin red: cada proveedor es un cierre guionado que cuenta sus llamadas.

## Qué se ensaya

`plugins/bsc-chat/tests/integration/SIM06.php` recorre el camino real del turno (`ProcessTurn` → `ComposeReply` → herramientas de lectura → `GroundingGuard`) y de la entrega (`DeliverMessage` → `Meta\Transport`) con dobles en memoria. Para cada caída se comprueba lo mismo: no se inventa texto ni precio, se avisa con la plantilla aprobada, se conserva la conversación, el hilo pasa a una asesora con su resumen, repetir el evento no duplica nada y el incidente queda anotado sin datos personales.

| Proveedor caído | Observado |
| --- | --- |
| Modelo de IA al redactar (`writer_timeout`, `writer_unavailable` con detalle técnico y teléfono en la excepción), en web, WhatsApp e Instagram | Traspaso con la plantilla `handoff`, hilo en espera con motivo `action_or_classification_unavailable`, un aviso al equipo y una sola salida. `ThreadSummary` muestra a la asesora lo que pidió la clienta y por qué espera. Uso del modelo conciliado como fallido. La reentrega del evento con la revisión vieja se descarta sin segunda salida, aviso ni llamada al modelo. |
| Clasificador caído o sin proveedor | Traspaso con motivo y aviso al equipo. No sale texto a la clienta porque sin modelo no hay respuesta aprobada para esa intención (ver pendientes). |
| Almacén/WooCommerce caído (la consulta del catálogo lanza) | Traspaso `tool_error` con la plantilla, sin respuesta del modelo ni precio. |
| Almacén lento que responde (reloj adelantado 25 s en la consulta) | Respuesta con el nombre y el precio del catálogo ($150.000), sin incidente. |
| Recuperación del modelo | Durante la caída, un aviso. Tras devolver el hilo al bot, una respuesta con el precio real. El historial conserva los dos mensajes de la clienta y hay un solo incidente. |
| WhatsApp/Meta: tiempo agotado, 503 | Entrega incierta tras un intento. El reintento no repite un envío que quizá salió. |
| WhatsApp/Meta: token vencido (401) | Fallo definitivo, sin reintento. |
| WhatsApp/Meta: límite de tasa (429/130429) | Pendiente. Al recuperarse sale una sola vez, con el mismo texto, y un tercer intento no reenvía. |
| Transportadora (`CarrierSandbox` con `down` en consulta) | Sin guía, enlace ni estado inventados. Al volver responde la misma guía de ensayo. Nunca es una integración activa. |
| Wompi | Ya cubierto por PAGO01: solo el evento verificado acredita el pago; «ya pagué» no cambia el pedido. Se reejecutó sin cambios. |

## Cambio de código

Nuevo `Application/Operations/ProviderIncident`: anota proveedor de una lista cerrada (`ai`, `store`, `meta`, `payments`, `carrier`), código corto (cualquier otro queda como `unknown`), huella SHA-256 del hilo y hora UTC. No guarda texto, contacto, importes ni el mensaje de la excepción. Un destino roto no rompe el turno.

`ComposeReply` acepta un registro opcional y lo usa en dos puntos: fallo del redactor (`ai` con el código del proveedor) y fallo de una herramienta (`store`, `tool_error`). Sin registro no cambia nada. `Module` solo lo conecta si `BSC_CHAT_PROVIDER_INCIDENTS` está definida en verdadero, y entonces escribe una línea JSON en `error_log`. Por defecto está apagado.

## Reproducción

```text
bash tools/chat-test.sh SIM06
bash tools/chat-test.sh APP03 IA14 IA15 IA19 IA25 IA26 IA29 IA32 CAN01 CAN05 CAN06 CON02 PAGO01 ENV01 POS04 SIM01 SIM05 SIM09 MSG02
```

SIM06 pasa 90/90 comprobaciones. Una mutación que quita el registro de la tienda y añade el detalle técnico al código de la IA hace fallar 8 comprobaciones.

## Límites sin verificar

- Con el clasificador caído la clienta no recibe aviso, solo el equipo. Avisar con la plantilla de traspaso en ese caso cambia el comportamiento de IA15 e IA25 y requiere decisión del negocio.
- No hay plazo máximo por consulta al almacén. Un WooCommerce lento que no falla alarga el turno. Un plazo duro necesita medir latencias reales.
- El registro de incidentes escribe en `error_log`. Un panel o alerta en Salud de la tienda queda para OPS.
- No se ensayaron proveedores reales, Meta sandbox ni webhooks de Wompi firmados. La vista en navegador se añadió después (ver «Lote 18»); `ChannelEvents.jsx` sigue sin crear.
- La revisión independiente queda pendiente antes de cerrar.

## Reversión

Quitar `incidents:` en `Module::simulated_compose` (o no definir la constante) deja el comportamiento anterior. Revertir el commit elimina la clase y la prueba sin tocar datos ni permisos.

## Lote 18 · traspaso a una persona (base `1ccde6a5`)

Lo anterior (90 comprobaciones) se conserva. `SIM06.php` suma las secciones 8 a 13, sin base de datos ni red.

| Escenario | Camino real | Observado |
| --- | --- | --- |
| Toma concurrente | `Transfer` + `DeliverMessage` | Un dueño; la segunda toma con la misma versión da `stale_thread`; ni el bot pendiente ni la otra asesora llegan al proveedor; la dueña envía una vez |
| Dos pestañas | `PracticeSession` + `Run` | La versión vieja da conflicto; repetir el mismo evento no duplica mensaje ni envío; un `meta_timeout` queda incierto y visible |
| Fuera de horario y festivo | `EscapeHatch` + `BusinessHours` | Domingo, noche y festivo dicen cuándo vuelven, sin minutos; dentro de horario no; pedirlo dos veces no duplica |
| Ventana vencida | `Meta\ChannelPolicy` | A 86 399 s sale una vez; a 86 400 s, 0 llamadas; un eco no la reabre; motivo en español para la asesora |
| Eco y acuses | `ProcessEvent`, `Delivery` | El eco propio se concilia una vez, sin mensaje ni turno; el de la app nativa detiene el hilo (ver abajo); no puede construirse como turno; lo incierto se resuelve y lo confirmado no retrocede |
| Costo | `ComposeReply` + `GuardBudget` | Una reserva y un costo por llamada; el evento repetido no cobra; sin cupo, 0 llamadas, plantilla y aviso |

**Resultado:** `php plugins/bsc-chat/tests/run.php SIM06` → 137 pasaron, 0 fallaron (116 antes de la corrección del eco). La sección 12 conserva las comprobaciones del eco propio, el eco falso y la ráfaga, y suma la detención, las reglas de reconocimiento y los estados.

**Mutaciones** de las secciones 8 a 13 (primera entrega), cada una hace fallar la suite: entrega sin comprobar dueño; toma sin versión; horario ignorado; ventana sin límite; eco como turno; sin reserva de cupo; simulador sin versión; acuse que retrocede.

**Cruce con MySQL temporal** (`OK`): CAN01, CAN02, CAN03, CAN05, CX02, IA05, META05. La carrera de toma está en CAN03; la cancelación auditada y la conciliación del eco, en CAN01 y CAN02. En `SIM06.php` la concurrencia es de versiones en memoria.

Degradación: `run.php CAN06` (sin base) → `OK`, 181 comprobaciones.

**Navegador:** `tests/e2e/smoke/bsc-chat-sim06.spec.js`, 390 × 844 y 1366 × 768, 2 de 2: pestaña duplicada, conflicto visible, toma única, red cortada y reintento con una sola respuesta, envío incierto visible, teclado, sin solicitudes externas. Sin la comprobación de versión, falla en los dos tamaños. Es de la primera entrega: no se repitió con la corrección del eco, que no cambia la app.

### Eco de la app nativa (corregido en Instagram)

La primera entrega dejó abierto que una respuesta escrita en la app del canal no detenía al bot, contra [ARQUITECTURA.md](../../ARQUITECTURA.md), «Acuses». Ahora `ProcessEvent` pasa el eco a `HaltOnNativeReply`, que en la misma transacción bloquea identidad e hilo, concilia con `Receipts` y decide con `NativeEcho`:

| Eco recibido | Efecto |
| --- | --- |
| ID de un envío guardado, o el texto exacto de un envío en curso (trabajo `message.send` en `in_flight` con la reserva vigente) | Es propio: nada cambia |
| Plantilla con ID desconocido y un texto del bot con `https://` que la explica: en curso con la reserva vigente, o aceptado, entregado o leído con `sent_at` a 300 s o menos de la hora del eco, antes o después | Es la ficha de producto: nada cambia |
| Plantilla con ID desconocido sin ese envío | Hilo a `waiting` con `echo_unverified` |
| Otro eco que no coincide con nada propio | Hilo a `waiting` con `native_reply` |
| Coincide con un envío incierto o abandonado (`in_flight` sin reserva vigente), o hay un envío sin confirmar que no es de texto (enlace, ficha o plantilla) | Hilo a `waiting` con `echo_unverified`: no se adivina |
| Repetido | Descartado por la deduplicación del evento |

**Plantillas.** La ficha sale en dos fragmentos y solo se guarda el ID del primero, así que el segundo vuelve como un eco `template` desconocido. El tipo no prueba el origen: la primera versión de esta corrección daba por propia toda plantilla y, sin ningún envío nuestro en el hilo, el bot seguía respondiendo. El margen es `NativeEcho::TEMPLATE_MARGIN` (300 s).

**Orden de bloqueo.** `MessageDeliveryStore::record` toma el hilo antes que su `JOIN` de trabajo, mensaje e hilo, igual que `start` y que el eco (identidad, hilo, mensajes). Sin ese paso, un eco propio que llegaba junto a la respuesta de la API provocaba un interbloqueo (1213) que abortaba `record`: el mensaje, ya aceptado por el proveedor, quedaba en `in_flight` sin ID.

**Trabajo vigente.** El estado `in_flight` del mensaje no caduca solo. El eco solo lo cuenta como envío en curso si su trabajo `message.send` sigue en `in_flight` con `lease_until` futuro; con el trabajo `uncertain` o la reserva vencida se trata como incierto. El trabajo se lee sin bloquearlo y después del hilo, porque `start` toma primero el trabajo.

Al detener: sube la generación, se cierran los turnos pendientes y la salida del bot se cancela al intentar enviarse. Si el hilo estaba con el bot, el equipo recibe un aviso. Un hilo con asesora dueña no cambia. Un eco anterior al cierre no toca un hilo resuelto; uno posterior lo deja resuelto y marcado, y el siguiente mensaje de la persona lo pone en espera, sin turno. La cuenta del evento debe ser la configurada para el canal. No se crea identidad ni hilo a partir de un eco.

**Pruebas:** `CAN02.php` suma siete escenarios en MySQL temporal, en ambos órdenes (detención y repetición; eco propio y carrera; plantillas; resuelto y ámbito; bloqueo con una segunda conexión; cruce con `record`; envío abandonado): `CAN02 OK`, 25 escenarios, tres corridas. El cruce ejecuta el `record` real en una segunda conexión, mientras el eco tiene el hilo bloqueado y antes de mirar los envíos abiertos, y exige que no haya 1213, que el mensaje quede `accepted` con su ID, que el hilo siga en `bot` y que haya una sola llamada al proveedor. El envío abandonado compara trabajo incierto, reserva vencida y envío en curso con el mismo texto. El escenario de plantillas comprueba que detienen, con 0 salidas nuevas y sin cambios al repetir el eco: sin envíos previos, con solo un texto sin enlace, con un enlace aceptado fuera del margen hacia cualquiera de los dos lados y con un enlace incierto; y que no detienen con el enlace en curso, aceptado, entregado o leído dentro del margen. El enlace se escribe en el cuerpo cifrado de un saludo ya enviado: no se generó una ficha desde el catálogo. Se retiró de «eco propio y carrera» la plantilla que seguía a un saludo sin enlace y esperaba `bot`, y en SIM06 la regla sin ningún envío ahora espera `echo_unverified`: ambas fijaban el defecto. La batería anterior no detectaba el defecto: el único eco nativo de CAN02 caía sobre un hilo que ya estaba en espera.

**Mutaciones** sobre una copia aislada, cada una hace fallar CAN02 o SIM06: sin detener; dando por propia toda plantilla (la regla anterior, fallan CAN02 y SIM06); plantillas sin margen de tiempo; sin exigir el enlace; sin admitir el envío en curso; sin la regla de envío en curso; `reopen` sin la hora del mensaje; sin cerrar turnos al detener; sin cerrar turnos al reabrir; ignorando el ID conocido; sin marcar la plantilla en el adaptador; sin el bloqueo del hilo en `record` (`CAN02` falla con 1213); tomando todo `in_flight` por envío en curso (`CAN02` deja en `bot` el hilo con el trabajo incierto).

### Un turno por canal en una bandeja

`WEB05.php` suma un mensaje por web, WhatsApp e Instagram, con el mismo identificador de remitente en los dos de Meta: tres identidades, hilos y turnos; la bandeja muestra cada uno con su canal; la repetición no agrega nada; cada respuesta de la asesora sale solo por su canal y cuenta, y la visitante web recibe solo la suya. `WEB05 OK`.

### Regresión

Primera corrección del eco: 124 suites PHP relacionadas con bandeja, canales, IA, venta, pagos y permisos: 122 en la primera pasada; F06 e IA06 fallaron porque `node` no estaba en el `PATH` y pasan con él. `tablero.cjs check`, `git diff --check` y `check-chat-contracts.cjs --strict` sin errores. No se ejecutaron `npm run check`, PHPCS, PHPStan ni specs de navegador.

Tras la regla de plantillas se repitieron en MySQL temporal, sin fallos: CAN01, CAN02, CAN03, CAN05, SIM06 (137 comprobaciones), QA07, WEB05, QA11, SEC01, SEC03, MSG02, META05, META07, IA31, DB02, DB03, DB05, F01, OPS09, OPS12, VT15, CX02 e IA05.

Antes, tras el bloqueo en `record` y la regla del trabajo vigente se repitieron, en MySQL temporal: las suites que usan la entrega o la cola (ADM10, CAN01–06, CX08, DB02, DB03, DB05, F01, IA16, IA19, IA25, IA31, IAR31, META05, META07, MKT01, MSG02, OPS03, OPS07, OPS09, OPS12, PAGO02, POS01, POS02, QA07, SALE05, SALE08, SIM06, VT15, WEB01, WEB05 y QA03) y además CX02, IA05, IA06, IA34, F06, SIM01, QA11, SEC01, SEC03, DAT01, OPS11, ADM20, SEG01, PERF03, PAGO01 y BAJA01: sin fallos. QA04 no corrió porque exige el contenedor Docker.

### Límites

- **WhatsApp no detecta la respuesta nativa.** El adaptador solo lee el campo `messages`; los ecos de coexistencia (`smb_message_echoes`) no se interpretan y `ProcessEvent` solo reenvía ecos de Instagram. Hay que implementarlo antes de activar coexistencia en un número. No se supuso la forma del evento.
- **Falta un indicador de origen.** El eco no trae un dato verificado de qué aplicación lo envió, y de la ficha de producto solo se guarda el ID del primer mensaje. Con ese dato se podría separar sin duda lo propio de lo humano.
- Casos que quedan: un enlace en curso puede causar una pausa de más (`echo_unverified`); si la persona escribe en la app el mismo texto que un envío en curso o que el único envío incierto, se toma como propio; un eco nativo atrasado, que llegue después de devolver el hilo al bot, lo detiene otra vez; respuestas automáticas de Meta u otra herramienta conectada cuentan como otro cliente; un eco a alguien sin hilo no deja marca y el bot atendería su primera respuesta; la respuesta pública a un comentario no se atribuye.
- Un envío cuya reserva (60 s) venza antes de registrarse deja de explicar su eco: el hilo se pausa de más.
- Un mensaje abandonado en `in_flight` no se concilia con su eco; queda así hasta una revisión.
- `start` toma el hilo antes que la identidad, al revés que la entrada de la clienta y el eco. La revisión independiente reprodujo el cruce: en sus dos corridas MySQL abortó la transacción que hacía de eco y el mensaje salió una sola vez. No se forzó el caso en que pierde `start`; por código, el error llega antes de iniciar el transporte y el trabajo se reintenta. No se cambió aquí.
- Una plantilla ajena que llegue mientras sale un enlace del bot, o a 300 s o menos de uno aceptado, se toma por propia. Vale para cualquier texto del bot con enlace, haya salido o no como ficha.
- Una ficha propia cuyo eco venga con una hora a más de 300 s del envío, o cuyo resultado quede incierto, pausa de más.
- La forma del eco de una plantilla y los demás usos del adjunto `template` no están verificados contra Meta. Si la ficha volviera con otra forma, el hilo se pausaría de más.
- Sin proveedores reales. `ChannelEvents.jsx` sigue sin crear (depende de #444).
- Con un menú de WordPress real a 390 px no se probó: la carcasa del fixture no tiene barra de administración.
- Frente a #444 solo se comprobó que `ProcessEvent.php`, `Module.php` e `Instagram.php` se combinan sin conflictos de texto (`git merge-file`). Faltan las pruebas integradas con #437, #439 y #444 y la revisión independiente.

### Reversión

Pruebas de la primera entrega: borrar las secciones 8 a 13 de `SIM06.php` y `bsc-chat-sim06.spec.js`. Corrección del eco (código de producto): revertir `ProcessEvent`, `Conversation`, `ThreadSummary`, `Instagram`, `Module` y `MessageDeliveryStore`, borrar `NativeEcho`, `HaltOnNativeReply` y `NativeEchoStore`, quitar los casos añadidos a CAN02 y WEB05 y restaurar la sección 12 de SIM06. Sin migración ni permisos nuevos; los hilos ya detenidos quedan en espera y se devuelven al bot desde la bandeja.
