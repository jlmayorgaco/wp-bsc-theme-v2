# Recorridos locales S01–S15 (QA11)

Qué parte de cada historia de [SIMULACION.md](../plan/SIMULACION.md) se comprobó, y dónde. **«Parcial» o «no» no son aprobados.** Base `1ccde6a5`, datos sintéticos, sin proveedores reales.

- **Simulador:** `QA11.php` (jornada de 37 pasos e historias de `qa11_stories`), dos veces con un controlador armado por la prueba y una vez con el que resuelve `Module`, en MySQL temporal.
- **Servicio:** suites PHP del producto, con dobles de proveedor.
- **Navegador:** specs de `tests/e2e/smoke`, app compilada en memoria y `SimulationController` real cuando aplica, en 390 × 844 y 1366 × 768 salvo que el spec fije otro tamaño.

| Historia | Simulador | Servicio | Navegador | Queda abierto |
|---|---|---|---|---|
| S01 Web: crema, programación, reacción | Sí (historia S01) | VENTA02, IA29 | No | Recorrido en el widget web. |
| S02 Dos líneas, tope, última unidad | Parcial: dos líneas, cotización y aprobación | VENTA01–05 | Parcial: QA11 y SIM04 (una línea) | Cambio de tope y agotar la última unidad dentro de la jornada. |
| S03 Checkout, cambio de envío, doble pulsación | Parcial: un pedido, repetición del acuse y doble clic al agregar | VENTA06–08 | Parcial: QA11 | Cambiar el envío en checkout y doble pulsación al confirmar en la interfaz. |
| S04 Wompi rechazado, duplicado, tardío, parcial | Parcial: rechazado, aprobado, duplicado y tardío | PAGO01–02 | Parcial: QA11 (rechazado y aprobado) | La devolución parcial no existe en el simulador (solo total). |
| S05 Instagram pide persona; dos toman | Parcial: dos pestañas toman (canal WhatsApp) | CAN03 | SIM06, MSG01 | Historia completa en Instagram con dos cuentas de asesora. |
| S06 Timeout, ventana y permiso | Parcial: envío incierto y reinicio | SUP01–02, SEC03, SIM06 (ventana vencida) | SIM06, SEC04 | Reanudar WhatsApp con Web activo en un solo recorrido. |
| S07 IA lenta, foto, instrucción maliciosa, borrador | No | IA26–IA31, SIM06, IA34 | No en este lote | Todo en el simulador. |
| S08 Última plaza, dos escaneos | No | CNX03, TAL05 | No | Todo en el simulador. |
| S09 Despacho incierto, guía, «no me llegó» | No (el `meta_timeout` es de mensajería, no de guía) | ENV01 | No | CNX04 no tiene suite con ese nombre. |
| S10 Mes, cumpleaños, carrito, reposición, baja | No | BAJA01, SEG01 (recuperación y recompra sin duplicar, sin base de datos) | No | SEG02 no tiene suite con ese nombre; falta el recorrido con reloj. |
| S11 Campaña con control, respuesta, reembolso | No | BI16 | No | MKT14–16 y BI14–15 no tienen suite con ese nombre. |
| S12 Revocar, exportar, retirar, reiniciar | Parcial: permiso retirado (403/404) y reinicio | DAT01, SIM01 | SEC04, QA11 (permiso retirado) | Exportar y retirar perfil con un acuse en vuelo. |
| S13 Selector en vuelo, dos pestañas, ocho áreas | Parcial: las ocho áreas leen sin cambiar nada | SIM08, SIM09 | SIM03, SIM09, QA11 | — en navegador lo cubre SIM09; no se repitió dentro de la jornada QA11. |
| S14 Ráfaga, corrección, eco, lectura invertida, caída | Parcial: ráfaga, acuses invertidos y reinicio | MSG02, CAN05, CAN02 y SIM06 (eco) | MSG02, CAN05 | Corrección dentro de la ráfaga. La respuesta desde la app nativa detiene al bot en Instagram, no en WhatsApp (ver abajo). |
| S15 Captura con pago e instrucciones; voz con baja | No | IA31–IA33 (dobles de visión y voz), IA34 (texto de captura), BAJA01 (baja por nota de voz) | No en este lote | No hay lector OCR ni transcripción reales. |

## Resultados de la corrida

- Simulador: `QA11 OK`, huella `29dd1310e948160d41fc8f9da0fc66a1fbd7a1036d5e7ee3553dcfd18e73c3b9`; 1465 comprobaciones en el proceso principal y 730 en el de `Module`, misma huella.
- Servicio, todas `OK`: VENTA01–08, PAGO01–02, CAN01–03, CAN05, CX02, SUP01–02, SEC03, SEC05, IA05, IA26–IA34, CNX03, TAL05, ENV01, BAJA01, DAT01, MSG02, META05, SIM01, SIM02, SIM04–06, SIM08, SIM09, QA03, BOT01, OPS09, OPS11, QA11, BI16 y las pruebas directas `Practice`, `PracticeAdvice` y `PracticeDesk`.
- Aparte, sin base de datos: `run.php SEG01` → `OK`, 20 comprobaciones (recuperación y recompra sin duplicar, del lado del chat).
- Navegador: `bsc-chat-sim03/04/05/06/09` y `bsc-chat-qa11`, 33 de 33; `bsc-chat-msg01/msg02/sec04/can03/can05`, 42 de 42.

## Eco de la app nativa: corregido en Instagram, pendiente en WhatsApp

La corrida de arriba encontró que una respuesta humana desde la app del canal no detenía la automatización ([ARQUITECTURA.md](../ARQUITECTURA.md), «Acuses»). Después se corrigió para Instagram: el hilo queda en espera, marcado para revisión, y el eco propio no lo detiene. Se verificó con CAN02 (MySQL temporal) y SIM06 (en memoria), con dobles de Meta; el recorrido no pasa por el simulador ni por el navegador. El lote añadió además a WEB05 un turno por canal en una misma bandeja.

WhatsApp sigue sin cubrir: su adaptador no interpreta los ecos de coexistencia. Detalle, reglas y límites en [SIM06.md](../evidencia/aceptacion/SIM06.md).
