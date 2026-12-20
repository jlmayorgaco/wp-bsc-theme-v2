# Evidencia MKT10 · Convivencia, topes y grupo de control

Ejecutor: sonnet-MKT10. Estado: entregado para revisión. No conectado en `Module.php`.

## Resumen

Árbitro puro que se consulta antes de cada envío promocional, sea de campaña (MKT01) o de automatización (carrito, recompra, inactividad). No envía, no reserva y no escribe: responde `send`, `service`, `defer`, `skip`, `control` o `error`. Quien envía sigue pasando después por `ContactPolicy` y `ReserveContact`, que conservan la última palabra sobre permiso, baja, incidencia y canal. No se modificó ningún archivo existente.

Orden de las reglas: forma válida → servicio (pasa, ni cuenta ni se bloquea) → exclusión → prioridad entre rivales del mismo día → grupo de control → tope → silencio.

- **Prioridad.** Base por origen: cart 90, repurchase 70, replenish 60, inactive 50, campaign 30, más un `rank` de 0 a 9 que desempata dentro del origen. Empate total: vence antes y, si también empata, la referencia menor. Rivales = misma persona y mismo día calendario de America/Bogota. Un rival excluido ni gana ni quita el turno; un mensaje de servicio tampoco.
- **Tope.** 1 promoción por persona en 7 días móviles (configurable), contando cualquier canal y origen. Frontera: una marca a exactamente 7 días ya no cuenta; una marca futura sí cuenta; una marca corrupta (no entera, ≤0) bloquea con `error`.
- **Silencio.** 9:00 a 19:00 America/Bogota (igual que MKT01). Fuera de horario devuelve `defer` con `retry_at` en la próxima apertura (cambio de día y de año probados).
- **Control.** `ControlGroup` reparte con HMAC-SHA256 de `campaña|persona` y un secreto de la cuenta: estable, reproducible, independiente del orden y del tamaño de la audiencia (una persona conserva su grupo si la audiencia cambia), distinto por campaña y por secreto. Máximo 50 % (5000 puntos base). Solo aplica a campañas, no frena automatizaciones. Se decide DESPUÉS de la prioridad: el control es quien habría recibido el mensaje ganador, y ese día tampoco recibe el de menor prioridad.
- **Resultados.** `CampaignResults::compute` compara por asignación (intención de tratar): cada persona cuenta en su grupo haya recibido o no el mensaje, y las compras del control cuentan igual. Solo suman compras de la audiencia, dentro de la ventana (1 a 90 días) y con importe entero no negativo; un pedido cuenta una vez (se ordenan las compras antes de deduplicar para que no dependa del orden de entrada). Devuelve por grupo tamaño, enviados, compradores, pedidos, ingreso, conversión e ingreso por persona; diferencia absoluta y relativa; z de dos proporciones; significancia al 95 % solo con ≥30 personas por grupo. Si alguien del control recibió el mensaje: `contaminated` y sin significancia.

## Diff por archivo (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/FrequencyCap.php` | 149 |
| `plugins/bsc-chat/src/Domain/Outreach/ControlGroup.php` | 74 |
| `plugins/bsc-chat/src/Application/Outreach/ArbitrateSend.php` | 189 |
| `plugins/bsc-chat/src/Application/Outreach/CampaignResults.php` | 152 |
| `plugins/bsc-chat/tests/integration/MKT10.php` | 384 |

Reversión: borrar los cinco archivos. Sin migración ni tablas: todo es función pura sobre datos que entrega quien llama.

## Comandos y resultados

```
bash tools/chat-test.sh MKT10 MKT01 OUT03 OUT02
Pasaron 4 de 4.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT10.php
MKT10 OK   (salida real: chat-test.sh oculta la salida si pasa; se comprobó que se ejecuta)
bash tools/chat-test.sh --php -l <los 5 archivos>   sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <los 5 archivos>   0 errores, 0 advertencias
```

PHPCS se limpió con `phpcbf` (solo alineación de docblocks) y con tipos `array<int,string>` en vez de `list<>` en parámetros (el sniff no acepta `list<>` ahí). PHPStan no se ejecutó.

## Qué prueba MKT10

Datos sintéticos (claves sha256), sin base de datos ni red; la suite corre tres veces (orden normal, invertido, normal) y compara una huella de todas las decisiones.

- Dos campañas el mismo día: sale solo la de mayor prioridad; empates; automatización de carrito gana a campaña; otro día y otra persona no compiten.
- Servicio con tope agotado y de noche sale; no quita turno.
- Tope: 7 días exactos, marca futura, 5 historias corruptas, tope 2.
- Silencio: 6 instantes de frontera, incluido fin de año.
- Exclusión de rival y de sí mismo; 7 candidatos mal formados y rival de otra persona dan `error`.
- Control: 4000 personas, orden, reproducibilidad, proporción (±60 de 400), subconjunto estable, otra campaña, otro secreto, proporción 0, configuraciones inválidas; en el árbitro, el miembro de control no recibe ni la campaña de menor prioridad y las automatizaciones salen.
- Resultados: 1000 personas; compras de control y tratados; 6 compras de ruido (repetida, antes y después de la ventana, ajena, negativa, decimal) descartadas con su motivo; reproducible al invertir las entradas; contaminación; muestra pequeña; sin compras; solicitudes inválidas.
- Composición con las clases reales `ContactPolicy` y `ReserveContact` (reservas y evidencia en memoria): lo que el árbitro deja salir, la reserva lo acepta; tras enviar, el árbitro devuelve `weekly_limit` y `ReserveContact` devuelve `WEEKLY_LIMIT`; `ContactPolicy` con `promotion_count_7d` calculado por `FrequencyCap::recent` coincide.

## Fallos inyectados (copias en el scratchpad, el código real no se tocó)

| # | Mutación | Resultado |
|---|---|---|
| M1 | tope `<` → `<=` | FALLA: «dentro de siete días: tope» |
| M2 | prioridad invertida | FALLA: «gana la campaña de mayor prioridad» |
| M3 | el control nunca aparta a nadie | FALLA: «proporción cercana al 10 %» |
| M4 | resultados ignoran compras del control | FALLA: «las compras del control cuentan» |
| M5 | servicio sin salida libre | FALLA: «servicio sale con tope agotado y de noche» |
| M6 | silencio siempre falso | FALLA: «silencio 2026-12-15 03:00:00» |
| M7 | sin deduplicar pedidos | FALLA: «compradores tratados» |
| M8 | control también a automatizaciones | FALLA, pero por un camino lateral («la automatización de carrito gana a la campaña», porque el campo `campaign` falta): detectado, aunque la prueba específica («el control de campaña no frena automatizaciones») no fue la que saltó |

Las 8 se detectan.

## Plan de conexión (no hecho; `Module.php` es ajeno)

1. Construir `new FrequencyCap( 1, 7, 9, 19 )`, `new ControlGroup( $secreto, $puntos_base )` y `new ArbitrateSend( $cap, $control )`. El secreto debe ser propio de la cuenta (derivado con `Crypto` o guardado en opciones) y el módulo debe guardar `puntos_base` con la campaña al programarla: cambiar cualquiera de los dos reparte de nuevo.
2. Un punto único de paso antes de enviar, en el despachador de trabajos `held` de MKT01 y en las compuertas de OUT03/OUT04 (carrito, recompra, inactividad): armar `$mine` y `$rivals` (trabajos abiertos de la misma persona con vencimiento el mismo día; MKT01 ya los tiene en `FollowupStore`) y la historia (`ContactReservations` con estados `held|sent|reconcile` de 7 días, que es lo que ya mira `ReserveContact::recent`). Solo `send` continúa hacia `ContactPolicy` → `ReserveContact`; `defer` reprograma a `retry_at`; `skip` y `control` cierran el trabajo con el motivo; `error` lo deja para reintento.
3. Al programar una campaña (MKT01 `ScheduleCampaign`), aplicar `ControlGroup::holds_out` y registrar la pertenencia en `campaign_members` (columna nueva o `skipped` con motivo `control`), para que ADM16/ADM17 la lean sin recalcular.
4. Resultados: una consulta que reúna audiencia, enviados y compras pagadas (centavos enteros; mismo origen que `$buyers` de MKT01) y llame a `CampaignResults::compute`. Exponerlo por `ReportsController` (BI10, ajeno) o un endpoint nuevo.
5. Bandera apagada por defecto; apagada, nada se construye y las rutas actuales no cambian.

## Decisiones pendientes

1. **Tope por defecto.** 1 por 7 días, igual que `ContactPolicy`; confirmar con el negocio si debe haber excepciones por origen (p. ej. carrito aparte).
2. **Prioridades base** (carrito > recompra > reposición > inactividad > campaña) son una propuesta; confirmar.
3. **Perdedor del día.** Hoy `skip/outranked`: no se reprograma. Alternativa: aplazarlo al día siguiente, donde probablemente el tope lo detenga igual.
4. **Control y el resto del día.** El control no recibe tampoco la campaña de menor prioridad ese día (evita contaminar la comparación, pero reduce alcance). Confirmar.
5. **Tope contado en el control.** El control no cuenta como envío, así que no gasta su cupo semanal; es lo coherente, confirmar.
6. **Propósito `campaign`** en `ContactPolicy`/`ReserveContact` (heredado de MKT01): `ReserveContact` solo acepta `cart|repurchase|inactive`, así que las campañas aún no pueden reservar.
7. **Atribución.** Ventana fija de N días desde el inicio de la campaña, sin diferenciar el canal de compra ni devoluciones (los importes negativos se descartan, no se restan). Confirmar si se necesitan reembolsos.
8. **Horario** 9–19 todos los días, a confirmar (igual que MKT01).

## Lo que no funcionó / incidentes

- **Dependencia del orden detectada por la propia prueba.** Primera versión: si un mismo pedido venía repetido con dos personas distintas, ganaba el primero en llegar. Corregido ordenando las compras por `(at, order, person, amount)` antes de deduplicar. Segunda: `plan()` devolvía las claves en el orden de entrada; ahora hace `ksort`.
- PHPCS rechazó `list<>` en parámetros y un `@throws` ausente; se cambió el tipo y el rival de otra persona devuelve `error` en vez de lanzar.
- Por descuido ejecuté `python3 --version` una vez (la regla prohíbe ejecutar python). Solo imprimió la versión; no se ejecutó código ni se tocó ningún archivo.
- No se probó contra MySQL ni contra WooCommerce: el ticket es lógica pura y no hay conexión todavía. La composición con `ReserveContact` usa reservas y evidencia en memoria, no el almacén sobre `bsc_chat_events`.
- Los 4 casos de `MKT01 OUT03 OUT02` pasan, pero `chat-test.sh` oculta la salida cuando pasa y MKT01 imprime `SALTADO MySQL` si no hay base; no comprobé si en esta corrida MySQL estaba disponible.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Antes de producción: la revisión especializada. Pendiente: el propósito campaign en ReserveContact, que Marketing confirme las prioridades base y la conexión.
