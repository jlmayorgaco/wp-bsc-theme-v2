# NEG04 · Confirmación de contraentrega

P2 · Posventa · ola 11 · revisión especializada · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG04 acredita su alcance original. Para continuar «Confirmación de contraentrega» revisar [VENTA08](VENTA08.md) (Recoger envío y perfil opcional en checkout), [PAGO02](PAGO02.md) (Contraentrega, cancelación y pago tardío). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Invitada completa sin perfil. Al aceptar verificar correo antes de asociar, sin tomar una cuenta existente por coincidencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Antes de despachar un pedido contraentrega, pedir confirmación por el canal permitido. Sin respuesta en el plazo, el pedido queda marcado para revisión.

Es un mensaje de servicio, sin promoción. No cancela pedidos automáticamente.

## Entradas

- [SALE04](SALE04.md) Vincular checkout y pedido con reservas existentes
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [META06](META06.md) Política de salida y vencimiento del canal
- [Roadmap](../ROADMAP.md), hito H5.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Sales/CodConfirmation.php`
- `plugins/bsc-chat/src/Application/Sales/ConfirmCod.php`
- `plugins/bsc-chat/messages/es_CO/cod-confirm.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/NEG04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Confirmar marca el pedido como listo para despacho.
- [ ] Sin respuesta en el plazo queda para revisión con aviso al equipo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG04`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
