# Simulación de recuperación de compras

`inc/recovery-simulation.php` evalúa bolsas y pedidos pendientes sintéticos o anónimos sin consultar WooCommerce, programar tareas ni contactar a nadie (`contacts_sent` siempre es 0). Sirve para revisar la política antes de habilitar recordatorios (épica #104, tickets #91 y #92).

## Uso

```bash
php tools/recovery-simulate.php --example
php tools/recovery-simulate.php --input lote.json [--now UNIX_TIME]
php tools/recovery-simulate.php --initial antes.json --latest despues.json [--now UNIX_TIME]
```

Cada archivo es un objeto JSON con listas `carts` y `orders`. La consola solo muestra totales: nunca identificadores, correos ni celulares.

## Reglas

- **Bolsa frente a pedido.** Si la persona ya tiene un pedido pendiente elegible, se recupera el pedido y la bolsa queda como `pending_order_exists`.
- **Pagos.** Un pedido pagado (`payment_approved`) o incierto (`payment_uncertain`: en espera, en revisión o con transacción) se excluye. Además, suprime a la persona en todas las bolsas, pedidos y canales del lote (`suppressed_identity`).
- **Canales.** Cada candidato declara `channel`: `email` (predeterminado) o `whatsapp`. Un canal desconocido invalida la fila.
- **Permiso por canal.** `consent` puede ser un booleano, que se aplica al canal del candidato, o un mapa por canal, por ejemplo `{"email": true, "whatsapp": false}`. El permiso del correo nunca vale para WhatsApp.
- **Contacto usable.** El correo exige `email_valid`. WhatsApp exige `phone_valid` y una cuenta, un correo o un `phone` de 7 a 15 dígitos.
- **Bajas y frecuencia.** Una baja o un recordatorio previo en cualquier canal suprime a la persona en todos.
- **Una persona, un contacto.** Las filas que comparten cuenta, correo o celular se tratan como la misma persona, aunque lleguen por canales distintos. El segundo candidato queda como `duplicate_channel` si llega por otro canal, o como `duplicate_order` o `duplicate_cart` si llega por el mismo.

## Resultado

`eligible_orders`, `eligible_carts`, `eligible_people` (personas con un único contacto previsto), `eligible_by_channel` y `excluded` por motivo. Con dos cortes, `recheck_excluded` cuenta los elegibles del primer corte que dejaron de serlo en el segundo.

Un resultado elegible no autoriza a contactar. Los envíos siguen desactivados.
