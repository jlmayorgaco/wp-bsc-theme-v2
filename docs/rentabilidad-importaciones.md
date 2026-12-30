# BSC · Rentabilidad e importaciones

Este es el procedimiento para la primera fase de [Análisis comercial](analisis-comercial.md). Los cálculos se ejecutan en PHP y SQL con los datos de la tienda. No requieren modelos de lenguaje, claves externas ni pagos por consultas. El proceso utiliza CPU, memoria y almacenamiento del servidor. Los importes están en pesos colombianos.

## Cómo empezar sin un archivo de costos

En **BSC → Informes → Análisis comercial**, hacer el primer cálculo con **Actualizar ahora**. El informe usa días completos de la zona de WordPress. Las tres secciones privadas exigen acceso financiero, administración de WordPress y permiso para editar pedidos de otros usuarios.

1. Abrir **Rentabilidad**. Empezar por las referencias con mayores ventas que carecen de costo. El enlace del nombre abre el registro para esa presentación. Identificar la factura o lote que respaldó las unidades vendidas.
2. En **Cargar costos → Costo por referencia**, registrar la primera fecha en que aplicaba el costo y el costo de una unidad ya en bodega. Usar el precio pagado convertido a COP más transporte de entrada, importación y demás costos de adquisición repartidos por unidad. Guardar una nueva fecha al cambiar el costo. Si se desconoce, dejar pendiente. Evitar aplicar retroactivamente el precio de la última cotización.
3. En **Gastos y conciliación por pedido** introducir el costo real de la guía, empaque, comisión y otros gastos variables. El valor 0 es válido cuando se verificó que el gasto no existió. Si solo se conocen promedios o tarifas, usar **Tarifa estimada por canal y medio de pago**. El informe distingue los pedidos estimados.
4. En **Cotización de importación**, registrar precios, condiciones y plazo para las referencias que se están evaluando, incluso si su costo de venta anterior está pendiente. En **Presupuesto de compra**, indicar el efectivo disponible. Es independiente del inventario que ya está pagado o comprometido.
5. Revisar el cambio de valores antes de confirmar. El proceso recalcula el panel. Una corrección con la misma fecha sustituye la versión vigente de ese día y deja el movimiento anterior en el registro. Para cambiar la vigencia, crear una fecha nueva. Si quedó una fecha incorrecta, corregir también el costo aplicable a la fecha original.
6. Abrir **Importaciones** y comparar el presupuesto central con los dos escenarios de sensibilidad. Descargar el plan y validar cotizaciones, fechas de pago, vencimientos y condiciones globales con compras. El sistema no coloca pedidos, ajusta existencias, publica precios ni contacta proveedores.

### Calcular costos desde una factura

En **Cargar costos → Costo por referencia**, abrir **Calcular costos desde una factura de importación**. No es necesario reconstruir todos los meses para empezar. Buscar una factura completa y los gastos reales de entrada de ese embarque.

1. Indicar código de factura o lote, fecha desde la que aplica ese costo, moneda de tres letras, tasa efectiva pagada y subtotal de la mercancía después de descuentos. En COP usar tasa 1.
2. Sumar en pesos los gastos de entrada comunes que todavía no estén incluidos. Repartir por **valor de compra** si dependen del valor de la mercancía o por **unidades** cuando cada unidad tiene un costo logístico parecido. Si los gastos dependen del peso y los tamaños varían mucho, calcular el reparto por separado y usar la carga de costos unitarios.
3. Pegar tres columnas sin encabezados desde una hoja de cálculo. La primera es la referencia de BSC, la segunda es la cantidad y la tercera es el importe de toda la línea en moneda de origen. También sirve el punto y coma como separador. Agrupar líneas repetidas de una misma referencia. No pegar datos personales ni bancarios.
4. Revisar que el total puesto en bodega sea el subtotal convertido más los gastos comunes. El sistema exige que los importes de línea sumen el subtotal y muestra la diferencia por redondeo de los costos unitarios. El borrador permite corregir los datos durante 15 minutos.
5. Confirmar solo si corresponde usar esos costos desde la fecha indicada. La factura queda identificada en el historial de las referencias. Si todavía se venden dos lotes a costos diferentes, decidir qué costo aplicar antes de confirmar. El sistema usa una sola vigencia por referencia y día, sin gestionar saldos por lote. No se registra una recepción de inventario.

**Ejemplo ficticio.** Una compra de 30 USD a 4.000 COP por dólar, con 9.000 COP en gastos adicionales, cuesta 129.000 COP en bodega. Si dos unidades de A suman 10 USD y una de B cuesta 20 USD, el reparto por valor asigna 3.000 COP de gastos a A y 6.000 COP a B. El costo unitario es 21.500 COP para A y 86.000 COP para B.

### Primeras dos semanas de uso

- **Día 1.** Registrar los datos que se puedan demostrar, empezando por diez referencias. Contrastar una venta web, una de showroom, un pedido con descuento y otro con devolución parcial. Tomar nota del porcentaje de cobros con costos registrados.
- **Días 2 a 7.** Cargar los importes de la transportadora y los cobros de pasarela. Reconciliar la suma diaria con su reporte bruto, con devoluciones y antes de descontar comisiones. Revisar pagos sin coincidencia y diferencias de fecha. Registrar el costo de las referencias que aún concentran ventas pendientes.
- **Días 8 a 14.** Comparar el costo de recompra con el costo de unidades anteriores. Aún puede faltar historial de stock. Para una decisión urgente, compras puede registrar una demanda manual con fundamento externo. Mantener vacía esa columna si no hay fundamento.
- **En adelante.** Revisar cada semana el presupuesto asignado, productos fuera de cobertura, desviación de demanda, entregas atrasadas y capital sin rotación. Por cada decisión de compra, guardar el CSV aprobado fuera de la web y contrastarlo con las ventas observadas al terminar el horizonte.

## Qué mide Rentabilidad

Se comparan dos grupos consecutivos de 28 días por fecha de pago. Se usa la verificación compartida de WooCommerce y la moneda COP. Los pedidos exclusivos de talleres y los mixtos quedan fuera porque requieren una estructura de costos específica. El detalle y los archivos de gastos abarcan los últimos 56 días. Una devolución posterior al cierre modifica el grupo de pago mientras permanezca en esta ventana. El resumen de caja de Análisis comercial, en cambio, resta el reembolso el día que ocurre.

El ingreso neto para gestión parte del importe cobrado al cliente. Ya incluye los descuentos, el envío cobrado y los cargos registrados. Se restan reembolsos e impuestos del pedido y se suman los impuestos que se devolvieron. Para obtener la contribución se restan costo de mercancía, guía, empaque, comisión y otros gastos variables y se suma el costo recuperado por mercancía que volvió a ser vendible. Los datos de impuestos deben reflejar la configuración real de la tienda. Si WooCommerce no desglosa impuestos que sí corresponden a la venta, hay que conciliar esa diferencia antes de interpretar el margen.

- **Con costos registrados.** Se conoce el costo histórico de cada línea y cada gasto variable. Es una contribución antes de pauta, gastos fijos y otros gastos empresariales. La verificación del cobro aparece por separado.
- **Estimado.** Al menos un gasto procede de una tarifa. Cada importe real registrado tiene prioridad, incluido el cero. La comisión estimada aplica el porcentaje al cobro original y añade la parte fija. Un 2,5 % se introduce como `2,5`.
- **Pendiente.** Falta algún dato. El panel muestra el importe cobrado pendiente de completar. El margen permanece vacío. La cobertura divide el total cobrado de los pedidos cubiertos por el total cobrado antes de devoluciones.
- **Costo por producto.** Se aplica la última vigencia anterior o igual a la fecha de pago para esa variante. Si no existe y WooCommerce tiene habilitado el costo de bienes, se admite su costo histórico positivo de la línea. El margen bruto por referencia descuenta ese costo del total de línea tras descuentos, sin impuestos. No reparte gastos del pedido ni devoluciones manuales entre referencias.
- **Devoluciones.** Indicar el impuesto devuelto y el costo recuperado en el pedido. Si solo se devolvió dinero y no regresó mercancía aprovechable, el costo recuperado es 0. No se deduce una entrada de inventario por el hecho de reembolsar. Si el reembolso acumulado cambia, la valoración se suspende hasta verificar los ajustes.
- **Conciliación.** Introducir como cobro externo el valor confirmado por pasarela o caja, incluyendo impuestos y envío, menos las devoluciones acumuladas y antes de comisiones. La diferencia es el cobro externo menos el importe neto cobrado en WooCommerce. Para el total de discrepancias se suman valores absolutos para que dos errores no se cancelen. El módulo no accede a cuentas bancarias.
- **Inventario.** Su valor de gestión multiplica unidades actuales por el último costo vigente registrado. Se muestra la cobertura en unidades. Se señala capital sin rotación solo con costo, stock positivo, al menos 28 observaciones diarias positivas y ninguna unidad pagada en los últimos 56 días. No equivale a una valoración contable por lotes.

## Cómo construir la cotización

| Campo | Criterio |
|---|---|
| Referencia | Copiar la clave de la plantilla. P identifica el producto, B la variante de la matriz de BSC y V la variación nativa de WooCommerce. El nombre es orientativo. |
| Desde, vigente hasta | Fechas inclusivas. La cotización expirada queda fuera del plan. |
| Proveedor | Nombre interno o código que reconozca el equipo de compras. |
| Precio de origen, tasa, importación | Precio unitario en moneda de origen multiplicado por COP por unidad de esa moneda, más los gastos de importación por unidad en COP. Incluir transporte y demás cargos de entrada sin duplicarlos. Si ya se conoce el costo completo en COP, usar ese costo, tasa 1 e importación 0. |
| Venta unitaria neta | Precio estimado por unidad tras descuentos, excluidos impuestos. Considerar el precio habitual efectivamente cobrado. |
| Gastos de venta unitarios | Costo variable esperado por unidad, incluyendo la parte de comisión, empaque, subsidio neto de envío y devoluciones que corresponda. No repetir el costo de entrada. |
| Días de entrega, revisión y seguridad | Días hasta que la mercancía pueda venderse, frecuencia de revisión del pedido y reserva adicional elegida por compras. Seguridad puede ser 0. |
| Mínimo y múltiplo | Restricciones de unidades por referencia. Si se compra por unidad sin mínimo especial, usar 1 y 1. |
| En tránsito y llegada | Cantidad ya confirmada para esa referencia y su fecha esperada. Si no hay envío, registrar 0 y dejar la fecha vacía. Una llegada vencida bloquea la sugerencia hasta revisar lo recibido. Tras recibir, actualizar el registro de tránsito y comprobar el stock. |
| Demanda manual 30 días | Unidades esperadas en 30 días. Vacío activa la estimación histórica. Cero explícito equivale a no prever demanda. La cifra manual sustituye la velocidad observada mientras esté vigente la cotización. |

### Método de asignación

El proceso guarda la primera observación de cada día por referencia y ubicación cuando las existencias son conocidas. Se calcula la velocidad dividiendo las unidades pagadas en días observados con stock positivo por el número de esos días. Exige 14 días positivos en un máximo de 56 días completos. Durante la puesta en marcha, los días no observados quedan sin dato. Esta lectura diaria no identifica todas las roturas intradía ni corrige estacionalidad o promociones.

El horizonte es de 90 días desde el cálculo. Se simula el consumo de existencias, una recepción confirmada y la llegada de la compra propuesta. La demanda perdida antes de la entrega no se acumula como reserva. La propuesta cubre la revisión siguiente más la reserva de seguridad dentro del horizonte. Se ajusta al mínimo y al múltiplo por referencia sin superar la demanda incremental entera de los 90 días. Se excluyen artículos sin datos suficientes, sin margen positivo, con recepción pendiente vencida o sin demanda suficiente para el lote mínimo.

La asignación busca maximizar la suma de unidades propuestas por su contribución unitaria, sujeta al efectivo y los lotes admisibles. Compara el 50 %, 100 % y 150 % del presupuesto. El algoritmo exacto conserva las mejores alternativas por costo y elimina las dominadas. Si supera los límites de cálculo, usa una aproximación por contribución por peso y lo indica. El aporte potencial supone la venta de todas las unidades elegidas. No estima probabilidades de venta ni incorpora mínimos por proveedor completo, múltiples embarques, reservas no reflejadas, vencimientos, sustitución entre artículos o fluctuaciones posteriores de divisa. Se valida antes de comprar.

## Archivos y automatización

Los CSV usan UTF-8, encabezados de la plantilla, fechas AAAA-MM-DD y cantidades sin separador de miles. Se admite coma decimal o punto decimal. Si se usa coma como delimitador, las comas decimales deben ir dentro de comillas. El navegador admite archivos de 4 MB y hasta 10.000 filas. No añadir columnas de clientes. Las filas sin valores se omiten. En una fila editada, los campos vacíos de gastos quedan pendientes o pasan a tarifa. Se rechazan claves duplicadas, referencias desconocidas, fechas incorrectas y valores inválidos antes de guardar. La vista previa dura 15 minutos y muestra los primeros 20 cambios. Verificar el archivo completo antes de confirmar.

Cuando exista una fuente externa estable, WP-CLI permite validar un archivo privado desde entrada estándar. Los tipos son `cost`, `rule`, `order`, `quote` y `budget`. El encabezado de presupuesto es `referencia;descripcion;desde;presupuesto_cop` con referencia `COP`. Sin `--apply` solo se valida. La segunda orden sí escribe y recalcula.

```sh
wp bsc-business ingest cost < "$HOME/bsc-privado/costos.csv"
wp bsc-business ingest cost --apply < "$HOME/bsc-privado/costos.csv"
```

El evento diario `bsc_business_daily_v1` comparte el bloqueo con las escrituras manuales. Antes de usar el importador se requiere un informe vigente. La integración directa con archivos de proveedores, extractos o bancos queda pendiente de identificar y validar esas fuentes. No se necesitan cargas diarias de precios si la vigencia sigue siendo correcta.

## Instalación y control

La primera ejecución en COP crea dos tablas InnoDB con el prefijo de WordPress. `bsc_bi_inputs` conserva versiones por tipo, referencia y fecha, con actor y hora UTC. `bsc_bi_stock` guarda una observación por día, con existencias totales y por ubicación. Las inserciones se hacen bajo bloqueo y transacción. Las descargas generales de negocio no contienen el detalle privado de costos. El panel operativo depende de WordPress y MySQL. No se ha instalado un almacén externo ni un servicio de visualización.

Comprobar permisos de creación de tablas, zona horaria, cuota de memoria, copias de seguridad y ejecución de WP-Cron antes del paso a producción. Comprobar también que las referencias y variantes coinciden entre los archivos y el entorno de destino. Los costos de un entorno local no se copian con el despliegue del código.

Para verificar los cálculos ejecutar desde el tema `php tests/business-finance.php` y `php tests/business-analytics.php`. Tras desplegar según [DEPLOYMENT.md](../DEPLOYMENT.md), revisar el primer corte, la cobertura, el segundo registro diario y la conciliación. No hacer cambios de precio, pedidos ni pagos con datos de prueba.
