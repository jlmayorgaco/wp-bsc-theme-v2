# SALE04 · Vincular checkout y pedido con reservas existentes

P2 · Compra · ola 10 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE04 acredita su alcance original. Para continuar «Vincular checkout y pedido con reservas existentes» revisar [VENTA08](VENTA08.md) (Recoger envío y perfil opcional en checkout). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Invitada completa sin perfil. Al aceptar verificar correo antes de asociar, sin tomar una cuenta existente por coincidencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Aplicar la secuencia de hooks del apartado 5 de arquitectura al checkout clásico. Grabar marcas privadas por CRUD tras verificar sesión y versión. Respetar BSC_Order_Stock y separar Blocks no compatible.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE03](SALE03.md) Canje seguro en el navegador de la tienda
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/BindOrder.php`
- `plugins/bsc-chat/src/Domain/Sales/OrderLink.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooOrders.php`
- `plugins/bsc-chat/src/Ports/OrderStore.php`
- `plugins/bsc-chat/tests/integration/SALE04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una orden enlazada por versión, datos de envío y documento validados por el checkout antes del cobro. Reintentar no descuenta stock de nuevo.
- [ ] Excepción del checkout libera solo la intención propia. Una carrera con última unidad deja una compra válida. Bloquear ruta no probada sin tocar el checkout ordinario.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [SALE05](SALE05.md), [BI05](BI05.md).
