# SALE03 · Canje seguro en el navegador de la tienda

P2 · Compra · ola 9 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE03 acredita su alcance original. Para continuar «Canje seguro en el navegador de la tienda» revisar [VENTA05](VENTA05.md) (Validar y canjear la bolsa en WooCommerce). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Precio distinto o última unidad vendida obliga a nueva cotización y aprobación. Ningún cambio silencioso.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

GET muestra revisión sin mutar. POST protegido y ligado a sesión Woo revalida stock, precio y variante. Si hay un carrito previo ofrecer combinar o conservar. Redirigir a URL limpia y evitar caché y referer con token.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE02](SALE02.md) Enlace temporal y envío confirmado
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/RedeemCart.php`
- `plugins/bsc-chat/src/Http/CartPage.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php`
- `plugins/bsc-chat/views/cart-review.php`
- `plugins/bsc-chat/assets/css/customer.css`
- `plugins/bsc-chat/tests/integration/SALE03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un previsualizador y una recarga no consumen el enlace. Un doble POST en la sesión ganadora aplica una sola vez. Se muestran diferencias antes de aceptar.
- [ ] Sesión distinta tras canje, enlace vencido, fallo parcial y carrera simultánea dejan carrito previo íntegro o revisión explícita.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [SALE04](SALE04.md).
