# SALE02 · Enlace temporal y envío confirmado

P2 · Compra · ola 8 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE02 acredita su alcance original. Para continuar «Enlace temporal y envío confirmado» revisar [VENTA01](VENTA01.md) (Confirmación inequívoca ligada a una propuesta). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «¿Sí?», «Dale?», «Sí 👎» y «Sí ❌» piden aclaración, sin aprobación, enlace ni evento de venta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Preparar enlace opaco ligado a hilo, destinatario, versión y vencimiento. Guardar huella y proteger secreto de entrega. Separar vista previa y envío confirmado. Canal permitido al enviar.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE01](SALE01.md) Carrito asociado y consultas de venta
- [META07](META07.md) Entregar con protección de generación
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `POST /threads/{thread_id}/cart/link` · `Sales_link` · `sell` · LinkInput · 201 LinkPreview · `Sales/PrepareLink::handle`
- `POST /threads/{thread_id}/cart/share` · `Sales_share` · `sell` · Share · 202 Message · `Sales/ShareLink::handle`

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/PrepareLink.php`
- `plugins/bsc-chat/src/Application/Sales/ShareLink.php`
- `plugins/bsc-chat/src/Domain/Sales/SecureLink.php`
- `plugins/bsc-chat/src/Ports/Checkout.php`
- `plugins/bsc-chat/messages/es_CO/checkout.md`
- `plugins/bsc-chat/src/Http/LinkController.php`
- `plugins/bsc-chat/tests/integration/SALE02.php`
- `plugins/bsc-chat/src/Application/Sales/LinkRules.php`
- `plugins/bsc-chat/src/Application/Sales/ResolveLink.php`
- `plugins/bsc-chat/src/Domain/Sales/LinkContext.php`
- `plugins/bsc-chat/src/Domain/Sales/PreparedLink.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CheckoutStore.php`
- `plugins/bsc-chat/src/Application/Inbox/DeliverMessage.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CartStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 8

La preparación no comparte el enlace. Confirmar mediante Sales_share y pasar ResolveLink::for_delivery a DeliverMessage para resolverlo dentro de la reserva SQL. Un cambio de versión, titular, stock o caducidad invalida la entrega. El secreto no va al historial. SALE03 deberá validar el token, su digest y el estado shared para el canje en el dominio configurado. No habilitar envíos reales hasta entonces.

## Criterios de aceptación

- [ ] Preparar no transmite. Compartir una vez crea una salida. Reutilizar comando retorna el estado previo sin segunda entrega.
- [ ] Cambio de cantidad, expiración, cancelación o cambio de dueña bloquean envío. No registrar token ni exponerlo en la lista.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [SALE03](SALE03.md), [SALE07](SALE07.md).
