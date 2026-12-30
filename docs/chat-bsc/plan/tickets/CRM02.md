# CRM02 · Bubble Points y encargos del showroom

P3 · Fidelización · ola 7 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CRM02 acredita su alcance original. Para continuar «Bubble Points y encargos del showroom» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Consultar balance con bsc_bp_get_balance y saldo en BSC_Showroom_Deposits solo tras comprobar titularidad. Explicar cómo completar canje en la web. Datos de solo lectura.

Usar perfil verificado y finalidad permitida. No unir identidades por conjetura. Minimizar datos visibles y separar hechos de preferencias declaradas.

## Entradas

- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), rutinas, fidelización y showroom. [Consentimiento y privacidad](../../ANALITICA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Loyalty/GetBalance.php`
- `plugins/bsc-chat/src/Application/Sales/GetDepositStatus.php`
- `plugins/bsc-chat/src/Infrastructure/Store/LoyaltyReader.php`
- `plugins/bsc-chat/tests/integration/CRM02.php`
- `plugins/bsc-chat/src/Ports/LoyaltyReader.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

El acceso a abonos exige lectura y permiso de pedidos. La recogida solo se confirma con el verificador interno de tienda. Sin esa fuente se informa como pendiente. Los puntos se canjean desde Mi cuenta.

## Criterios de aceptación

- [ ] Cliente autorizado consulta puntos, abono y saldo. La disponibilidad de recogida llega de una confirmación de tienda.
- [ ] Una captura no acredita dinero. Saldo de otro titular queda oculto. La consulta no escribe libro de puntos ni dispara cobros.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CRM02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
