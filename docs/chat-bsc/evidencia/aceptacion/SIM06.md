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
- No se ensayaron proveedores reales, Meta sandbox, webhooks de Wompi firmados ni la vista en navegador (1366 × 768 y 390 × 844). `tests/e2e/smoke/bsc-chat-sim06.spec.js` y `ChannelEvents.jsx` de la ficha no se crearon.
- La revisión independiente queda pendiente antes de cerrar.

## Reversión

Quitar `incidents:` en `Module::simulated_compose` (o no definir la constante) deja el comportamiento anterior. Revertir el commit elimina la clase y la prueba sin tocar datos ni permisos.
