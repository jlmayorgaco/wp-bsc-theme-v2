# CAN06 · Capacidades por canal y degradación clara de formatos

**Integrada en la bandeja y en el tratamiento de medios.** Validada con datos sintéticos, sin credenciales externas.

## Base

Rama `MVP2`, árbol de trabajo con cambios ajenos sin confirmar (Codex). PHP 8.2 de Local, base Docker de pruebas, bundle compilado fuera del repo (scratchpad). Fecha de las pruebas: 2026-12-21.

## Qué cambió

- `ChannelPolicy::capabilities()` es la única fuente de la matriz por canal, versión y cuenta (WhatsApp y Instagram `v1`, Web `web1`): texto, botones, lista numerada, lista nativa, tarjeta, plantilla, imagen/audio/documento de salida, nota de voz e imagen recibidas; límites de Meta (3 botones de 20 caracteres, cuerpo de 1024, 1000 bytes en Instagram, 16 MB de audio, 5 MB de imagen, retención de 30 días del medio de WhatsApp) y ventana de 24 h. Cada formato no admitido lleva motivo cerrado y texto en español. `resolve()` decide nativo, degradado o bloqueado; `check_media()` cubre archivo caducado, grande o no conservado; `screen_identifiers()` rechaza tarjetas, cuentas y documentos completos en una conversación de pago.
- `InteractiveCodec::encode( $mensaje, $canal, $matriz )`: con matriz, botones sin soporte pasan a lista numerada en texto y la tarjeta a texto con su estado y enlace; devuelve `degraded` con formato, destino y motivo. Sin salida permitida lanza `channel_blocked` (tampoco sale la alternativa). Sin matriz el comportamiento anterior no cambia (CX01 verde).
- `EventCodec::present()`, `context()` e `identity()`: presentación por tipo (mensaje, eco, reacción, retirada, historia, comentario, adjunto, acuse, desconocido), historia caducada (≥ 24 h), reacción a mensaje ausente e identidad distinta por canal/cuenta aunque el identificador visible coincida. Un comentario nunca es permiso de DM.
- `HandleMedia`: cierre opcional de capacidades. Sin salida permitida no sale ni el acuse y queda un aviso interno con el motivo; una nota de voz sin transcripción deja constancia de la alternativa humana. Sin el cierre, nada cambia.
- `InboxQueries`: octavo argumento opcional; proyecta `capabilities` por hilo (`capability_view`) y deja ver los avisos `[capability:…]` en el historial, sin enlaces ni marcas ajenas.
- `Composer.jsx`: panel plegable «Qué se puede enviar en este canal» (texto además del estado: Disponible / Se degrada / No disponible), bloqueo con motivo cuando la matriz no deja enviar y control del límite (bytes en Instagram). `Thread.jsx`: resumen de degradación en la cabecera y avisos de canal en el hilo.
- Contrato `docs/chat-bsc/contratos/CapacidadesCanal.yaml`, registrado en `registro.json` y `API.md`.

## Resultado por criterio

| Criterio | Esperado | Observado |
|---|---|---|
| Matriz por versión y cuenta con motivo; producto no elegible, archivo caducado, identificadores completos | Cada formato no admitido explica por qué | `CAN06.php`: todos los formatos con motivo en español; `product_not_eligible`, `file_expired`, `file_too_large`, `full_identifier` rechazados |
| Cuenta sin capacidad: texto seguro o revisión; sin permiso no sale la alternativa | Degrada o bloquea | Botones → lista numerada; sin permiso, ventana cerrada o política ausente → `channel_blocked` y `review` |
| Mismo ID en tres fuentes, historia caducada, reacción ausente, tipo desconocido sin perder el lote | Ningún hecho se pierde | Lotes reales de Instagram (7 hechos) y WhatsApp (4) completos; tres identidades distintas |
| Comentario sin permiso de DM; actividad fuera de ventana no reactiva lo comercial | `window_closed` | Comprobado con `decide()` y con la matriz |

## Comandos y resultados

- `bash tools/chat-test.sh CAN01 CAN02 CAN03 IA31 META01 META02 META03 META04 META05 META06 META07 MSG02 F03 CX01 IA16` → 15 de 15.
- `bash tools/chat-test.sh QA07 F02 IA25 F09 ADM19 OPS03` → 6 de 6.
- Pasaron CAN06, CAN02, META06 e IA31 con el módulo integrado. Se comprueba la diferencia entre la ventana humana y la automática y el orden del aviso interno y del único acuse.
- E2E con bundle propio, `--workers=1`: `bsc-chat-can06.spec.js` 7 de 7; `bsc-chat-ia31.spec.js` + `bsc-chat-msg02.spec.js` 8 de 8.
- `node tools/check-chat-contracts.cjs --strict` pasó sin divergencias. Los guiones de fábrica viven en el dominio y la demo no carga el catálogo de la tienda.
- `node docs/chat-bsc/plan/tablero.cjs check` → correcto. `git diff --check` sin errores de espacios en lo tocado.

## Límites sin verificar

- Verificar con una cuenta de prueba el envío enriquecido y el aviso de formato alternativo al operador.
- Los límites de Meta son de la política `v1` y pueden cambiar: revisar al conectar cada cuenta. Las listas nativas y los adjuntos de salida no se envían todavía (motivo `not_sent_by_bsc`).
- La caducidad de la historia es una cota (24 h desde la respuesta); no se conoce la hora de publicación.
- Un archivo caducado en la transcripción real se refleja como `voice_untranscribed:<motivo cerrado>`; `file_expired` solo se evalúa en `check_media`.
- Solo se probó contra dobles; ningún mensaje real.
- Bundle compilado fuera del repo; el coordinador debe recompilar `assets/app`.

## Reversión

Quitar el octavo argumento de `InboxQueries` y el cierre de `HandleMedia` (opcionales, sin ellos todo vuelve al comportamiento anterior) o revertir los archivos listados; borrar `CapacidadesCanal.yaml` y su entrada en `registro.json` y `API.md`.

## Revisión de integración con venta integral

CAN06 pasó 181 comprobaciones y las siete pruebas de navegador. El bundle servido coincide con las fuentes actuales. Queda pendiente el ensayo con permisos de las cuentas reales.
