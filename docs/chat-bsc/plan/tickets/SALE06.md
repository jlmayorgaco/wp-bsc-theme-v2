# SALE06 · Identidad comprobada y perfil opcional

P2 · Compra · ola 6 · revisión especializada · trabajo local

## Resultado y alcance

Ofrecer verificación privada de un solo uso y respuesta indistinguible para cuentas existentes. Respetar inc/checkout-account.php. Vincular perfil solo tras prueba y decisión explícita. Mantener compra de invitado.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE01](SALE01.md) Carrito asociado y consultas de venta
- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `POST /threads/{thread_id}/verify` · `Identity_request` · `reply` · Version · 202 Command · `Sales/VerifyCustomer::request`

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/VerifyCustomer.php`
- `plugins/bsc-chat/src/Http/IdentityController.php`
- `plugins/bsc-chat/src/Http/VerificationPage.php`
- `plugins/bsc-chat/views/verify.php`
- `plugins/bsc-chat/tests/integration/SALE06.php`
- `plugins/bsc-chat/src/Ports/VerificationStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/VerificationStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Cliente verificado ve solo sus órdenes, puede continuar invitado y usar el alta prevista por Woo. Auditar el vínculo sin almacenar prueba en claro.
- [ ] Token caducado, segundo uso, cuenta distinta o simple coincidencia de teléfono no habilitan historial. GET de vista previa no confirma identidad.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE06` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [CRM01](CRM01.md), [CRM02](CRM02.md), [SALE07](SALE07.md), [OPS06](OPS06.md), [OUT06](OUT06.md), [OUT07](OUT07.md).
