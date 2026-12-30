# ADM04 · Ficha de producto para el bot

P1 · Venta consultiva · ola 7 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM04 acredita su alcance original. Para continuar «Ficha de producto para el bot» revisar [IA27](IA27.md) (Fuentes aprobadas y guiones Markdown por intención). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Un cambio de tono deja precio y stock en herramientas de lectura. Comparar versión, fuentes y vista previa y poder revertir.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Campos nuevos en Editar Producto BSC: tipo de piel, ingredientes clave, paso de rutina, duración estimada en días, sustitutos y advertencias. Indicador de ficha completa por producto y filtro de fichas incompletas.

Se guardan como metadatos del producto mediante el CRUD de WooCommerce. Cambio mínimo en la pantalla existente. El bot no responde sobre un campo vacío.

## Entradas

- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [IA13](IA13.md) Base de conocimiento con fuente
- [Roadmap](../ROADMAP.md), hito H3. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/ProductFields.php`
- `plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php`
- `plugins/bsc-chat/assets/js/product-fields.js`
- `admin/bsc-product-edit-page.php`
- `admin/bsc-products-page.php`
- `plugins/bsc-chat/tests/integration/ADM04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Completar la ficha hace que el catálogo del asistente entregue esos datos. El indicador pasa a completo.
- [ ] Un producto sin duración no entra en recompra. Un sustituto despublicado se ignora.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM04`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [MKT02](MKT02.md), [NEG01](NEG01.md).
