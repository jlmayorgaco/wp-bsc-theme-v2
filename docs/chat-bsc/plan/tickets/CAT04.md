# CAT04 · Políticas comerciales, envío y devoluciones

P1 · Venta consultiva · ola 4 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CAT04 acredita su alcance original. Para continuar «Políticas comerciales, envío y devoluciones» revisar [VENTA08](VENTA08.md) (Recoger envío y perfil opcional en checkout). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Invitada completa sin perfil. Al aceptar verificar correo antes de asociar, sin tomar una cuenta existente por coincidencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Extraer texto aprobado de páginas vigentes con revisión de negocio y fecha de vigencia. Diferenciar costo por destino, plazo estimado, consulta general y caso particular.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [IA06](IA06.md) Mensajes aprobados y límites de tema
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Actions/ExplainShipping.php`
- `plugins/bsc-chat/src/Application/Actions/ExplainReturns.php`
- `plugins/bsc-chat/messages/es_CO/shipping.md`
- `plugins/bsc-chat/messages/es_CO/returns.md`
- `plugins/bsc-chat/tests/unit/CAT04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Consulta general conserva el alcance. Si falta ciudad y cambia la respuesta, pedirla. Una devolución de pedido concreto abre ayuda privada.
- [ ] No inventar transportadora, tarifa, fecha de llegada, devolución aprobada o compensación. Política vencida deriva al equipo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS03](OPS03.md).
