# Simulación de recompra

`inc/repurchase-simulation.php` calcula los segmentos de reposición a partir de pedidos pagados y devuelve solo conteos agregados (issue #99, RET-01). No programa tareas ni contacta a nadie: `contacts_sent` siempre es 0. La pestaña **Informes → Recompra (simulación)** aparece solo con la opción `bsc_repurchase_simulation_enabled`, apagada por defecto.

## Segmento

- **Periodo de reposición por producto.** Es la mediana de los días entre compras pagadas del mismo producto por la misma persona. Hacen falta al menos `min_gaps` intervalos (3); sin ellos el producto queda como `sin_periodo_observado`.
- **Ventana.** La última compra pagada del producto debe tener entre 1 y `window_factor` periodos (3). Antes es `aun_no_toca`; después, `cliente_perdido`.
- **Un contacto por persona.** Si a alguien le tocan varios productos, se elige el más atrasado.
- El segmento se nombra por el periodo: hasta 45 días, de 46 a 90, de 91 a 180 o más de 180.

## Exclusiones

| Motivo | Regla |
|---|---|
| `devolucion` | La persona devolvió o le reembolsaron ese producto, total o parcialmente. Un pedido `refunded` o una línea devuelta entera no cuentan como compra. |
| `sin_existencias` | El producto no está publicado, no se puede comprar o está agotado. |
| `precio_cambiado` | El precio actual supera en más de `max_price_increase` (10 %) el último precio unitario pagado. |
| `enlace_no_valido` | El enlace no pasó la revisión (ver abajo). |
| `compra_reciente` | Compró cualquier producto en los últimos `recent_days` días (30). |
| `pedido_pendiente` | Tiene un pedido `pending` u `on-hold` de los últimos `pending_days` días (30). |
| `baja` | Se dio de baja del boletín o la devuelve el filtro `bsc_repurchase_opted_out`. |
| `limite_de_frecuencia` | Tope compartido entre campañas. Excluye a quien recibió cualquier contacto en `cap_days` días (30) o `cap_max_contacts` contactos (2) en `cap_window_days` días (90). Cuentan los correos ya registrados de recompra, inactividad y solicitud de reseña, el filtro `bsc_repurchase_last_contact` y `bsc_repurchase_contact_log`. |
| `sin_permiso` | No hay permiso verificable en el canal simulado (`channel`, por defecto `email`). El filtro `bsc_repurchase_contact_consent` recibe el canal como cuarto argumento. El permiso de un canal no vale para otro. |

Las reglas se ajustan con el filtro `bsc_repurchase_simulation_options`. El resultado las repite en `definition`.

## Enlace

`bsc_repurchase_reorder_link()` arma la ficha del producto con `utm_source`, `utm_medium` y `utm_campaign`. No lleva precio, cupón, carrito, correo, teléfono ni identificador de persona: el precio y las existencias se leen en la tienda al abrir el enlace. `bsc_repurchase_link_is_safe()` lo rechaza si cambia de dominio, lleva un fragmento, una `@`, un número de 7 dígitos o más, o cualquier parámetro que no sea de campaña ni del propio enlace permanente.

## Pruebas

```bash
php tests/repurchase-segments-offline.php            # sin WordPress, datos sintéticos
bash rt2.sh <worktree> tests/repurchase-simulation-integration.php   # BSC_LOCAL_INTEGRATION=1
```

## Pendiente

Un resultado contactable no autoriza a escribir. Antes de cualquier envío falta:

- el permiso verificable por canal (RET-01/AUT-01);
- la aprobación de textos y canales por el negocio;
- la comparación con una cohorte de control (recompra, ventas incrementales, margen y bajas);
- releer compra, baja, existencias de la variante y casos abiertos en el momento del envío.
