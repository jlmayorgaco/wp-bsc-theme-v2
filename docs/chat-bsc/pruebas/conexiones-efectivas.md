# Conexiones efectivas desde el arranque (QA12)

Inventario parcial. Cubre las piezas que llegaron probadas pero sin conectar en `plugins/bsc-chat/src/Module.php` con los PRs #411, #414, #415, #416, #417 y #418. No es la matriz completa de la ficha: las demás familias (identidad, contraentrega, privacidad, referidos, talleres, campañas) quedan por inventariar.

Estados: **alcanzable** (un gancho o cron real llega a la pieza en `tests/integration/QA12.php`), **pendiente** (sin conectar, con motivo).

| Capacidad | Entrada real | Bandera (apagada de fábrica) | Composición en Module | Salida rastreable | Estado |
|---|---|---|---|---|---|
| VT11 canje de Bubble Points en la compra por WhatsApp | turno de la clienta → `whatsapp_checkout_turn()` | `BSC_CHAT_POINTS_REDEEM` y el plugin de puntos | `points_redemption()` como último argumento de `WhatsAppCheckout::advance()` | cupón en `fields['coupon']` | alcanzable (composición); el recorrido con cupón real está en `tests/bubble-points-chat-redeem-integration.php` |
| VT15 alerta de retraso de entrega | `bsc_chat_watchdog` → `periodic()` → paso `delivery_watch_unavailable` | `BSC_CHAT_POSTSALE` y opción `bsc_chat_delivery_watch_on` = `1` | `delivery_watch()`; transportadora `null` (sin adaptador real) | nota interna «Retraso de entrega…», fila `order.delivery.late`, aviso `late_delivery` al equipo | alcanzable |
| VT15 pregunta al entregar la transportadora | el mismo barrido | ídem | `$carrier` devuelve `null` | — | pendiente: no hay adaptador real de transportadora |
| SEG01 cancelar la agenda del chat por pago o baja en otro canal | `bsc_recovery_followups_cancelled` (tema) | `BSC_CHAT_POSTSALE` y `bsc_recovery_coordination_enabled` = `yes` (tema) | `connect_recovery()` → `on_recovery_cancelled()` → `CancelRecoveryFollowups` | seguimiento `cart`/`replenish` en `cancelled` con motivo `recovery_cancelled` | alcanzable |
| SEG01 anunciar la baja del chat | baja en el turno → `withdraw()`; anuncio en `flush()` (`shutdown`) | ídem | `announce_withdrawals()` | `bsc_contact_withdrawn` con `user_id`, `email` y canal | alcanzable |
| SEG01 registrar seguimientos y envíos del chat en el registro (`bsc_recovery_open`, `claim`/`finish`) | envío de seguimientos | — | — | — | pendiente: el envío del seguimiento comercial del chat pasa por `ReserveContact` y la entrega; reservar y cerrar el objeto ahí cambia la ruta de envío y merece su propia ficha |
| VT14 casos de entrega (`DeliveryCase`) | — | — | — | — | pendiente: falta el adaptador WooCommerce (hechos, cotización, escritura con bloqueo del pedido y comparación de instantánea, auditoría) |
| VT17 informe de atribución (`ChatAttribution`) | — | — | — | — | pendiente: falta decidir la salida (REST con permiso o panel) y su contrato OpenAPI |
| REV02 A1 re-verificar la autonomía al enviar | — | — | — | — | pendiente: el mensaje encolado no guarda su intención, así que la entrega no sabe qué nivel aplicar; comprobar sin intención frenaría avisos de servicio y de posventa |

## Ganchos

Con las tres banderas encendidas el arranque añade exactamente un gancho: `bsc_recovery_followups_cancelled` (prioridad 10, 2 argumentos) hacia `Module::on_recovery_cancelled`. VT11 y VT15 no añaden ninguno: viven dentro de un turno y del cron que ya existían. Apagadas, la lista es idéntica a la de antes.

`tests/integration/F01.php` fija la lista exacta del arranque por defecto. Ahora incluye, de forma explícita, los tres cierres de `ConsultationPdf` (`wp_ajax_bsc_routine_upload`, `admin_post_bsc_routine`, `admin_post_nopriv_bsc_routine`), que ya se registraban en supervisión desde cff99c0 y hacían fallar la suite en MVP2.
