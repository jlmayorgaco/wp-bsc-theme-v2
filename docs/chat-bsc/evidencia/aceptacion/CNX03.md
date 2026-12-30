# CNX03 · Reservas de talleres conectadas al chat y aviso de cupos

Base: `f2a84b2` (MVP2) más el árbol de trabajo sin confirmar de otras fichas. Datos sintéticos, sin red, sin mensajes reales. WooCommerce y WordPress son dobles; Talleres (`store.php`, `orders.php`) y `BSC_DB_Lock` son los reales sobre la base desechable.

## Qué se encontró antes de cambiar (resultado inicial)

- `TAL02`, `TAL03`, `CON01` pasaban (3 de 3). Existían `OnBookingConfirmed` (aviso de reserva, ya cableado a los ganchos de pedido) y `NotifySeats` (lista de espera), pero:
  1. **Nadie copiaba el hilo al pedido.** `WorkshopCheckout::add` dejaba el hilo en la sesión de tienda «hasta que el tema lo copie», y ningún código lo hacía: todo pedido llegaba sin `_bsc_chat_thread_id` y `OnBookingConfirmed::handle` devolvía `ignored`. La confirmación real nunca salía.
  2. **`NotifySeats` no estaba conectado** a nada del módulo (ni libro, ni gancho).
  3. Un **segundo pago por la última plaza** (sin fila de reserva) quedaba en `settling` para siempre: sin incidencia.
  4. `seats_changed` ofrecía **la misma plaza a todas** las esperas a la vez, sin orden de llegada.

## Qué cambió

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Store/WorkshopCheckout.php` | `bind_session` (hilo de la sesión → pedido con plazas de taller, una vez, sin pisar vínculos); libro de esperas (`wish`, `save_wish`, `move`, `waiting`, `promised`, `title`) en una opción de WordPress bajo `BSC_DB_Lock`, por ámbito (equipo y canal); línea `full` cuando Talleres ya no puede dar la plaza. |
| `src/Application/Workshops/OnBookingConfirmed.php` | `released()` (talleres con plazas liberadas por un pedido sin pago, una vez por pedido y líneas) y `forget_release()` (devuelve la marca si falla el aviso). Pago acreditado con línea `full` = pago tardío: una nota interna y una marca de revisión, una vez. |
| `src/Application/Workshops/NotifySeats.php` | `seats_changed` ofrece por orden de llegada y descuenta las plazas ya prometidas (en la pasada y, con el libro `promised`, las agendadas). Un grupo nunca se ofrece parcial. `inventory_changed` mantiene su contrato. |
| `src/Module.php` | Ver «Hunks de Module». |
| `tests/integration/CNX03.php` | Suite nueva (ver abajo). |

### Hunks de Module (solo inserciones; los hunks de Codex quedaron intactos)

1. `use BSC\Chat\Application\Workshops\NotifySeats;` (línea ~256).
2. `self::connect_workshop_checkout();` junto a `self::connect_workshops();` (línea ~557).
3. Docblock «Cuelga, una sola vez, los ganchos que copian al pedido el hilo…» y `connect_workshop_checkout()` (línea ~5862).
4. Tras `on_workshop_order`: `self::announce_seats( (int) $order_id );` y los métodos `on_workshop_checkout`, `on_workshop_checkout_saved`, `bind_workshop_order`, `announce_seats`, `seat_notifier` (línea ~5901).

Los ganchos de checkout van en un método aparte para no cambiar el recuento de seis ganchos de `OPS04`.

## Flujo de punta a punta

1. Chat: `PrepareBookingLink` → `WorkshopCheckout::add` (Talleres valida cupo en el servidor) → sesión de tienda con hilo y equipo.
2. Checkout: `woocommerce_checkout_create_order` / `woocommerce_store_api_checkout_order_processed` → `bind_session` copia `_bsc_chat_thread_id` y `_bsc_chat_team_id` al pedido y suelta la sesión.
3. Pedido (pago, estado, vencimiento): ganchos a prioridad 20 → `on_workshop_order` → `OnBookingConfirmed::handle` (confirmación, vencimiento o pago tardío) y `announce_seats`.
4. `announce_seats`: `released()` (una vez) → por taller y bajo cerrojo `workshop-seats:<id>` → `NotifySeats::seats_changed` agenda el borrador por orden. Si algo falla, `forget_release` y el siguiente evento reintenta.
5. Envío: `before_send` / `finished` (permiso, baja, ventana, relectura de cupos). **Hoy no sale nada**: ver límites.

## Resultados por criterio

| Criterio | Esperado | Observado |
|---|---|---|
| Dos pagos por una plaza | Una reserva, una incidencia, sin cobro del bot | `double_pay`: una fila confirmada; el segundo pago queda `late`, una nota interna y `late_payment`; repetir el evento da `duplicate`; el chat no escribe en pedidos ni reservas (se vigila el registro de escrituras). |
| Carrera por el último cupo | Una gana, otra recibe «sin cupo» | 3 rondas con dos procesos: `ok` y `bsc_workshop_full`, una sola fila efectiva. |
| Cancelar libera una vez | Una lista, luego vacía | `release_order`: 1.ª llamada `[taller]`, repeticiones `[]`; 2 procesos a la vez: una lista y una vacía (3 rondas). |
| Avisa al siguiente con permiso | Por orden, una oferta por plaza | `release_order`: con 1 plaza libre solo se agenda a la primera a quien le cabe; la siguiente espera; repetir el barrido no ofrece la misma plaza. Con permiso retirado o ventana cerrada no sale (`consent`). |
| Sin reserva parcial de grupo | Un grupo de 2 no se avisa con 1 plaza | `group`, y el grupo de 2 se salta en `release_order` sin bloquear a quien espera 1. |
| Sin duplicados | Un aviso por espera | `already_sent`; `move` condicional: 1 de 2 procesos gana; 2 guardados simultáneos de esperas no se pierden. |
| Desorden / interrupción | Resultado trazable | `disorder`: plaza retomada antes de enviar → cancela y vuelve a esperar; nueva liberación reagenda; `forget_release` + reintento libera y agenda una vez; apagado no lee ni escribe; pago/hook repetido confirma una vez. |
| Hilo vinculado | Confirmación al hilo correcto | `bind`: reserva, pago, `handle` → un mensaje en el hilo; un pedido posterior, un pedido físico, datos manipulados y un vínculo previo no se tocan. |
| IA | No confirma reservas ni pagos | No se tocó ningún camino de IA; la confirmación la deriva del estado de Talleres. |

## Comandos y resultados

```
bash tools/chat-test.sh CNX03 TAL01 TAL02 TAL03 TAL04 OPS04 OPS06 CON01 BAJA01 QA07 F01 F03 OPS03 ADM19
→ Pasaron 14 de 14.
node docs/chat-bsc/plan/tablero.cjs check → Validación correcta · 303 fichas
git diff --check (archivos de la ficha) → sin avisos
php -l a cada PHP tocado → sin errores
```

La suite corre directa e invertida. Mutantes comprobados a mano (cada uno rompe CNX03 y se revirtió): quitar `full` de pago tardío, quitar el presupuesto de plazas, quitar la marca única de liberación y ordenar al revés.

Una primera ejecución falló `TAL02` (el adaptador no puede escribir con SQL propio), `TAL03` (paso por referencia) y `OPS04` (recuento de ganchos). Se corrigió: el libro usa `get_option`/`update_option`; `inventory_changed` pasa una variable; los ganchos de checkout van aparte.

## Ampliación: aviso real y entrada a la lista de espera

- `WorkshopContactFacts` (Infrastructure): permiso explícito (la petición «avísame» guardada por `record_request`, vigente 45 días), baja BAJA01 leída de `ConsentStore` (marketing `withdrawn`) y, en web, la petición. Si el historial falla, no se avisa.
- `SeatWindow`: la política de salida real (`ChannelPolicy`). WhatsApp fuera de 24 h → `template` si `workshop_seat_available` está aprobada, si no `template_not_approved`; Instagram fuera de ventana → `window_closed`; web sin sesión → `session_expired`; hilo con asesora → `advisor_handling`.
- **Motivo de servicio `seat_notice`** (`ScheduleFollowup`, `ContactPolicy`, `FollowupStore`): el aviso que la clienta pidió es un mensaje de servicio, no una promoción. Por eso Instagram dentro de su ventana sale (la regla `instagram_commercial_disabled` sigue para lo comercial, probado) y el tope semanal de promociones no lo cuenta. La petición explícita es el permiso vigente (`explicit_request` en los hechos); la baja gana siempre. Hechos reales para la agenda: `Module::seat_job_facts`.
- **Web**: se anota con la petición explícita (`wait_joined_web`); no usa la agenda de Meta. El aviso sale solo si su sesión sigue viva; si no, queda `session_expired` y la espera sigue agendada.
- **Plantilla** `workshop_seat_available` (`SeatTemplate`): UTILITY, `es_CO`, variables {{1}} taller y {{2}} horario. `TemplateSender` y `Transport` aceptan ahora variables del cuerpo (sin variables el cuerpo enviado es idéntico al de antes). Se registra en `window_policies()` solo si figura aprobada (`seat_templates()`); se envía con `send_seat_template`, respetando la pausa del canal.
- `DeliverSeatNotice`: `before_send`, texto libre en ventana o plantilla fuera de ella; anota el motivo si no sale. `AnnounceSeats`: cierra esperas al comprar (`purchase`), lee plazas liberadas, agenda por orden de llegada, entrega.
- `RequestSeatWait` + `after_sales_turn`: «avísame si se libera un cupo» lo responde el servidor con `workshop.md` (`wait_*`), sin IA.
- Un aviso por persona y taller (`person_wishes`); grupo completo; «no apartamos cupo».
- Pruebas en `CNX03`: `entry`, `evidence`, `channels`, `baja`, `e2e`, `instagram`, `web`, `template` (con `TemplateSender` y transporte falsos, sin red) y `c3_last_seat` (dos pagos simultáneos por la última plaza, dos conexiones, 5 rondas: uno confirma, el otro `bsc_workshop_full`, una sola fila).
- Copy: `node tools/build-bsc-chat-copy.cjs` regenerado; `generated/copy.php` trae `wait_joined`, `wait_joined_web`, `wait_exists`, `wait_notified`, `wait_available`, `wait_which`, `wait_withdrawn` y `wait_blocked`.
- Resultado: 14 ids + WEB05 + CAN01 con `bash tools/chat-test.sh` → Pasaron 16 de 16; `check-chat-contracts --strict` solo con la divergencia ajena de `ProjectViews`; `tablero check` correcto.

## Lista FIN02

| Plantilla | Categoría | Idioma | Variables | Estado |
|---|---|---|---|---|
| `workshop_seat_available` | UTILITY | `es_CO` | {{1}} taller, {{2}} horario | Declarada y probada con emisor falso; falta registrarla y aprobarla en Meta (también figura en la lista FIN02 de `CAN01.md`) |

## Límites sin verificar

- No se envió nada a Meta: el cuerpo de la petición con variables se comprobó solo con un transporte falso.
- La plantilla no se activa mientras Meta no la apruebe y no figure en las plantillas aprobadas de la configuración.
- Una espera web depende de que la visitante deje la ventana abierta; no hay baja web (no existe almacén de consentimientos para web).
- `Module` no se ejecuta entero en CNX03: el cableado se comprueba por texto y los servicios con dobles; sin WooCommerce real. `FollowupStore::evidence` con `seat_notice` no se ejecutó contra la base real (su cambio es una condición adicional).
- No hay endpoint de asesora: la ficha no lo pide. El clasificador de IA no se tocó (regla local).
- Ventana de interrupción: si el proceso muere entre reclamar la liberación y agendar, ese evento no se repite solo.
- El libro guarda hasta 500 esperas en una opción de WordPress; para volumen alto conviene tabla propia.

## Reversión

Apagar `BSC_CHAT_WORKSHOPS` desactiva los ganchos. Para volver atrás: revertir los archivos tocados (incluidos `ContactPolicy`, `ScheduleFollowup`, `FollowupStore`, `Transport`, `TemplateSender`) y borrar `CNX03.php`, `RequestSeatWait`, `DeliverSeatNotice`, `AnnounceSeats`, `SeatWindow`, `SeatTemplate` y `WorkshopContactFacts`. Opciones `bsc_chat_workshop_wishes` y `bsc_chat_workshop_requests` pueden borrarse sin afectar reservas.