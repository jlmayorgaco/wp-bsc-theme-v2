# Chat BSC · De la consulta a la recompra

[Tablero y reservas](README.md) · [Todos los tickets](INDICE.md) · [Probar el demo](../PROBAR-LOCAL.md) · [Evidencia de esta entrega](../evidencia/aceptacion/VENTA-INTEGRAL.md)

## Qué debe poder hacer una clienta

«Busco un protector bonito y baratico» inicia una selección de hasta tres opciones disponibles. «El segundo y dos del primero» conserva producto y variante. Se revisan cantidades, precio, descuentos y envío antes de que «confirmo el pedido» genere el pedido pendiente. La clienta abre Wompi para autorizar el pago. Un evento validado acredita el pedido. El hilo sigue disponible para guía, cambios, incidencias y recepción. La vinculación voluntaria de una cuenta existente requiere confirmar una vez en el correo. El pago y esa verificación ocurren fuera de WhatsApp.

La prioridad P0–P4 ordena el riesgo de negocio. Los hitos R0–R5 indican dependencias técnicas. La fuente para asignar trabajo es [backlog.json](backlog.json). Las 19 fichas VT se integran al grafo anterior y conservan los cierres previos. [QA12](tickets/QA12.md) exige la conexión de todos los flujos locales antes de [FIN01](tickets/FIN01.md). [FIN02](tickets/FIN02.md) incluye la conformidad de los proveedores.

## Corte verificado del 21 de diciembre de 2026

**256 de 322 fichas aceptadas.** Esta entrega añadió 19 fichas de venta y cerró 17 con evidencia, 11 de la serie VT y seis de la planificación previa. Quedan 42 locales y 24 con autorización externa. El número de fichas cerradas no mide el grado de preparación para cobrar. Consultar [evidencia y limitaciones](../evidencia/aceptacion/VENTA-INTEGRAL.md) y ejecutar `resumen` para obtener el estado vigente.

| Trabajo que sigue | Resultado comprobable | Orden de integración |
|---|---|---|
| [SIM05](tickets/SIM05.md) | Cambiar el precio, agotar una variante, rechazar un cobro, recuperar la venta, repetir el acuse y entregar sin duplicar el asiento. Probar el mismo proceso comercial con adaptadores de ensayo. | Puede avanzar en paralelo con las siguientes dos filas. |
| [OPS09](tickets/OPS09.md) | Interrumpir el proceso después del acuse, recuperar el trabajo abandonado, mostrar la alerta y evitar un segundo envío. | Desbloquea [CNX01](tickets/CNX01.md), punto de partida de perfiles, contactos, posventa y puntos. |
| [ACC01](tickets/ACC01.md) | Completar una venta y pasarla a una asesora usando solo teclado. Validar foco, anuncios y errores en escritorio y teléfono. | Reutilizar [referencias QA08](../evidencia/aceptacion/QA08.md). Revisar con integración cualquier cambio en superficies compartidas. |
| [IA33](tickets/IA33.md), [IA28](tickets/IA28.md) | Interpretar una captura con revisión humana y comparar guiones antes de publicarlos. | Integrar en serie con OPS09 porque las tres fichas editan `Module.php`. IA33 desbloquea [VT12](tickets/VT12.md). |
| [UX13](tickets/UX13.md) | Buscar una compra verificada y volver al mismo borrador. | Se puede reservar por separado cuando haya un agente libre. |

## P0 · Vender sin equivocarse de clienta o de cobro

| Trayecto | Implementación y prueba | Condición de salida |
|---|---|---|
| Cuenta existente | [VT01](tickets/VT01.md) · [VT09](tickets/VT09.md) | Verificación privada, revocación, caducidad y titularidad en cada lectura. |
| Primera compra y siguiente entrega | [VT04](tickets/VT04.md) · [VT05](tickets/VT05.md) · [VT10](tickets/VT10.md) | Invitada autorizada, perfil de alta voluntaria y dirección corregible. La tienda debe validar su sistema de facturación. |
| Descuentos | [VT07](tickets/VT07.md) · [VT13](tickets/VT13.md) · [VT11](tickets/VT11.md) | Restricciones de cupón, uso simultáneo y puntos con saldo real. |
| Cobro y conciliación | [PAGO01](tickets/PAGO01.md) · [PAGO02](tickets/PAGO02.md) · [VT06](tickets/VT06.md) | Un pedido por versión, pago incierto en revisión, nunca acreditar por pantallazo. |
| Demo y credenciales | [VT08](tickets/VT08.md) · [OPS13](tickets/OPS13.md) · [CAN06](tickets/CAN06.md) | Bandeja en wp-admin con barra lateral, cambio de modo visible y aislamiento al recargar o cambiar de usuario. |
| Pruebas con los proveedores | [QA02](tickets/QA02.md) · [CNX08](tickets/CNX08.md) · [QA06](tickets/QA06.md) · [VT19](tickets/VT19.md) · [IA10](tickets/IA10.md) | En staging autorizado verificar webhooks, plantillas, Meta, Wompi, emisor y correo, y DeepSeek. |

## P1 · Conversación de venta, medios y atención humana

| Trabajo | Tickets | Prueba que importa |
|---|---|---|
| Typos, ordinales, ráfagas, cambios | [VT02](tickets/VT02.md) · [VT03](tickets/VT03.md) · [MSG02](tickets/MSG02.md) | La negación, el empate y la pregunta de precio dejan el carrito intacto. |
| Presupuesto, preferencias, rutina y complementos | [VENTA04](tickets/VENTA04.md) · [IA30](tickets/IA30.md) · [CRM04](tickets/CRM04.md) | Una recomendación complementaria muestra el precio aparte y nunca se añade sin petición. El perfil persistente se guarda con permiso. |
| Guiones, objeciones, tono y límites | [IA27](tickets/IA27.md) · [IA28](tickets/IA28.md) · [IA29](tickets/IA29.md) · [IA34](tickets/IA34.md) · [IA11](tickets/IA11.md) | Comparar respuestas sin repetición, con DeepSeek simulado y después aprobado. Rechazar tareas ajenas y no ofrecer diagnóstico médico. |
| Fotos, capturas y audio | [IA33](tickets/IA33.md) · [VT12](tickets/VT12.md) · [IA22](tickets/IA22.md) · [IA24](tickets/IA24.md) · [IA35](tickets/IA35.md) | Probar permiso, archivo inválido, dos productos parecidos e instrucciones incrustadas. Una coincidencia necesita confirmación. |
| Atención humana y web | [OPS10](tickets/OPS10.md) · [CX09](tickets/CX09.md) · [CNX06](tickets/CNX06.md) · [ACC01](tickets/ACC01.md) | Asignar el hilo frena al bot, conserva contexto y oculta notas internas. Probar teclado, celular y reconexión. |

## P2 · Envío, servicio y talleres

- [ENV01](tickets/ENV01.md) y [POS06](tickets/POS06.md) separan el ensayo de guía del contrato con la transportadora. Un reintento incierto se concilia antes de crear otra guía.
- [VT14](tickets/VT14.md) y [CNX04](tickets/CNX04.md) requieren dueño y número de pedido, aprobación humana para cambios sensibles y tratamiento diferenciado de garantías, daños, faltantes, devoluciones y cancelaciones.
- [VT15](tickets/VT15.md) compara el último estado con el plazo acordado. Al confirmar recepción se permite una única solicitud de reseña si corresponde.
- [CNX03](tickets/CNX03.md) y [TAL05](tickets/TAL05.md) cubren reserva, liberación de cupos, lista de espera, asistencia y entrega de kit con dos intentos simultáneos.

## P3 · Recompra y datos

- Conectar [CNX01](tickets/CNX01.md), [SEG01](tickets/SEG01.md), [SEG02](tickets/SEG02.md) y [VT16](tickets/VT16.md) al programador. Una compra, retiro de permiso o falta de stock entre planificación y entrega cambia la decisión.
- Coordinar campañas, estacionalidad y ofertas con [CNX02](tickets/CNX02.md), [MKT14](tickets/MKT14.md), [MKT15](tickets/MKT15.md) y [MKT16](tickets/MKT16.md). Medir contra grupo de control, respetar topes y evitar varios mensajes por la misma acción.
- Cruzar tiempo de primera respuesta, abandono, ventas por hora y SKU, objeciones y satisfacción en [BI14](tickets/BI14.md), [BI15](tickets/BI15.md), [BI16](tickets/BI16.md), [CNX05](tickets/CNX05.md) y [VT17](tickets/VT17.md). El pago es la fuente de ingresos. El identificador de evento evita doble conteo entre Pixel y CAPI. [CNX09](tickets/CNX09.md) valida los proveedores.
- [DAT01](tickets/DAT01.md) exige exportar y borrar por finalidad y [SIM07](tickets/SIM07.md) reproduce todo el ciclo con identidades inventadas.

## P4 · Continuidad, calidad y piloto

1. [SIM06](tickets/SIM06.md), [VT18](tickets/VT18.md) y [OPS09](tickets/OPS09.md) prueban indisponibilidad, reanudación de cola, retrasos, alertas y gasto. El trabajador revalida canal y autorización antes de entregar.
2. [QA11](tickets/QA11.md), [QA12](tickets/QA12.md), [REV01](tickets/REV01.md), [REV02](tickets/REV02.md) y [OPS11](tickets/OPS11.md) exigen trazas de cliente y operaria, restauración local y prueba de la última unidad. Partir de 30 chats diarios y ensayar ráfagas. Medir p95, fallos, memoria, consultas y edad de la cola.
3. [STG01](tickets/STG01.md), [QA09](tickets/QA09.md), [OPS08](tickets/OPS08.md) y [QA10](tickets/QA10.md) exigen entorno comparable, respaldo restaurado, respuesta ante corte y validación por rol. Mantener PHP, MySQL y cron de WordPress mientras las mediciones lo permitan.
4. Activar progresivamente según [LAN01](tickets/LAN01.md), [LAN02](tickets/LAN02.md), [LAN03](tickets/LAN03.md), [LAN04](tickets/LAN04.md), [LAN07](tickets/LAN07.md), [LAN05](tickets/LAN05.md) y [LAN06](tickets/LAN06.md). Frenar el canal ante cruce de cuentas, cobro duplicado, envío sin permiso o cola irrecuperable. Conservar el pedido y evidencias para conciliación.

## Cómo continuar

```powershell
$t = 'docs/chat-bsc/plan/tablero.cjs'
node $t check
node $t resumen
node $t next --objetivo=VT18 --limit=3
node $t next --objetivo=FIN01 --limit=3
node $t brief SIM05
```

Elegir un ID libre y seguir [el procedimiento de reserva](AGENTES.md). Repetir la prueba indicada, implementar un cambio acotado, documentar evidencia y pedir revisión independiente. Si los archivos coinciden, integrar en serie. Un éxito en simulación no habilita credenciales ni acredita el ensayo de salida.
