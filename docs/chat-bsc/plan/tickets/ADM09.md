# ADM09 · Pestaña de chat en Clientes BSC

P3 · Fidelización · ola 11 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM09 acredita su alcance original. Para continuar «Pestaña de chat en Clientes BSC» revisar [UX13](UX13.md) (Buscar pedidos, productos y clientas con teclado), [CRM04](CRM04.md) (Ficha verificada, preferencias y notas internas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Abrir un pedido verificado y volver al mismo borrador. Esc devuelve foco al disparador.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

En la ficha existente de Clientes BSC, una pestaña con conversaciones, perfil de piel, autorizaciones por finalidad y canal, puntos y próxima recompra estimada.

Solo para clienta verificada y según permisos del equipo. Cambio mínimo en la pantalla existente. Las notas privadas siguen sus reglas de visibilidad.

## Entradas

- [CRM01](CRM01.md) Ficha de cliente verificado y rutina voluntaria
- [IA18](IA18.md) Perfil de piel persistente
- [IN03](IN03.md) Listas, historial, agentes y lecturas
- [Roadmap](../ROADMAP.md), hito H6. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/CustomerTab.php`
- `plugins/bsc-chat/assets/js/customer-tab.js`
- `admin/bsc-customers-page.php`
- `plugins/bsc-chat/tests/integration/ADM09.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Abrir la ficha de una clienta verificada muestra sus hilos y lleva a la conversación.
- [ ] Un usuario sin permiso de lectura del chat no ve la pestaña. Una clienta sin verificar no muestra hilos.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM09`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
