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
| Eco y acuses | `ProcessEvent`, `Delivery` | El eco se concilia una vez, sin mensaje ni turno; no puede construirse como turno; lo incierto se resuelve y lo confirmado no retrocede |
| Costo | `ComposeReply` + `GuardBudget` | Una reserva y un costo por llamada; el evento repetido no cobra; sin cupo, 0 llamadas, plantilla y aviso |

**Resultado:** `php plugins/bsc-chat/tests/run.php SIM06` → 116 pasaron, 0 fallaron.

**Mutaciones**, cada una hace fallar la suite: entrega sin comprobar dueño; toma sin versión; horario ignorado; ventana sin límite; eco como turno; sin reserva de cupo; simulador sin versión; acuse que retrocede.

**Cruce con MySQL temporal** (`OK`): CAN01, CAN02, CAN03, CAN05, CX02, IA05, META05. La carrera con dos conexiones está en CAN03; la cancelación auditada y la conciliación del eco, en CAN01 y CAN02. En `SIM06.php` la concurrencia es de versiones en memoria.

Degradación: `run.php CAN06` (sin base) → `OK`, 181 comprobaciones.

**Navegador:** `tests/e2e/smoke/bsc-chat-sim06.spec.js`, 390 × 844 y 1366 × 768, 2 de 2: pestaña duplicada, conflicto visible, toma única, red cortada y reintento con una sola respuesta, envío incierto visible, teclado, sin solicitudes externas. Sin la comprobación de versión, falla en los dos tamaños.

### Abierto

- **El eco de la app nativa no detiene al bot**, contra [ARQUITECTURA.md](../../ARQUITECTURA.md), «Acuses». La suite lo imprime como `ABIERTO`. Detalle en [recorridos-locales.md](../../pruebas/recorridos-locales.md).
- No se añadió un caso propio para «un turno por canal llega a una bandeja sin mezclar identidades».
- Sin proveedores reales. `ChannelEvents.jsx` no se creó (depende de #444).
- Con un menú de WordPress real a 390 px no se probó: la carcasa del fixture no tiene barra de administración.
- Repetir tras integrar #437, #439 y #444. Revisión independiente pendiente.

### Reversión

Borrar las secciones 8 a 13 de `SIM06.php` y `bsc-chat-sim06.spec.js`. No hay cambios de producto, datos ni permisos.
