# WEB03 · Contexto de página, carrito y sesión

P2 · Compra · ola 8 · revisión especializada · trabajo local · hito H2

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de WEB03 acredita su alcance original. Para continuar «Contexto de página, carrito y sesión» revisar [VENTA06](VENTA06.md) (Enlace accionable seguro en el widget Web). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** En 390×570 y 1366×768 se activa por teclado y toque. Enlace revocado explica cómo pedir otro.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

El hilo web conoce el producto que se está viendo, el carrito actual y si hay una clienta con sesión. Agregar un producto desde el chat actúa sobre el carrito real de WooCommerce, con confirmación explícita.

El identificador de producto que envía el navegador se valida contra el catálogo publicado. El precio y el stock salen siempre del servidor. Nada se agrega sin una acción de la clienta.

## Entradas

- [WEB02](WEB02.md) Widget de chat en la tienda
- [SALE01](SALE01.md) Carrito asociado y consultas de venta
- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [Roadmap](../ROADMAP.md), hito H2. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Web/PageContext.php`
- `plugins/bsc-chat/src/Application/Web/AddToCart.php`
- `plugins/bsc-chat/src/Infrastructure/Web/WooSessionCart.php`
- `plugins/bsc-chat/routes/web-cart.php`
- `plugins/bsc-chat/src/Http/WebCartController.php`
- `plugins/bsc-chat/tests/integration/F09.php`
- `plugins/bsc-chat/tests/integration/WEB03.php`
- `docs/chat-bsc/contratos/WEB03.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`.

## Criterios de aceptación

- [ ] Preguntar desde una ficha muestra a la asesora producto y carrito. Aceptar una sugerencia agrega una unidad y el contador de la tienda se actualiza.
- [ ] Producto oculto, agotado o con variante inexistente se rechaza. Un precio que cambió pide aceptación nueva.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php WEB03`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CX03](CX03.md).
