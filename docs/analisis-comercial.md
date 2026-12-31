# Análisis comercial de BSC

El [almacén comercial de fase 1](data-warehouse.md) añade el corte de pedidos cobrados, productos, entradas, anticipos y devoluciones. Requiere configuración independiente. El informe habitual y la exportación histórica siguen disponibles con el almacén apagado.

Para iniciar las fases de [rentabilidad y planificación de importaciones](rentabilidad-importaciones.md), consultar la guía de costos, conciliación, presupuesto y validación.

En **BSC → Informes → Análisis comercial** se consulta el último cálculo. Requiere acceso a Informes y la capacidad de gestionar WooCommerce u opciones de WordPress. La pestaña conserva Ventas y Stock. La ruta de la pestaña es `/wp-admin/admin.php?page=bsc-reports&tab=negocio`.

## Dónde encontrar cada respuesta

| Pregunta | Vista | Decisión que permite preparar |
| --- | --- | --- |
| ¿Qué explica el cambio de ingresos? | Resumen | Separar pedidos, ticket y reembolsos. Contrastar con inventario y fallos de pago. Para el desglose por canal fuera de línea, ver el [puente de ventas](puente-ventas.md). |
| ¿Qué aporta más dinero y qué rota más? | Productos, Categorías, Marcas | Ordenar por importe, unidades o pedidos, luego por caída y aumento en pesos. Abrir el nombre para ver franjas horarias. |
| ¿Cuándo se compra? | Días y horas | Filtrar por canal. Comparar frecuencia, cobros y ticket. Revisar la zona horaria antes de programar una prueba. |
| ¿Qué se compra junto? | Combinaciones | Revisar pedidos, afinidad y disponibilidad. Probar venta cruzada antes de conceder descuentos. |
| ¿Quién compra más y quién tarda en volver? | Clientes | Comparar frecuencia, valor, días sin comprar y recompra por cohorte. En el detalle, filtrar las cuentas fuera de plazo y ordenar por mayor valor. |
| ¿Cuáles fueron las ventas de mayor valor? | Pedidos de mayor valor | Abrir el pedido de WooCommerce para comprobar productos, devolución y descuentos. |
| ¿Cómo evoluciona el negocio? | Tendencia mensual | Comparar meses completos y neto diario. Descargar movimientos para análisis adicionales. |

## Rutina comercial

1. Revisar el corte y los movimientos excluidos. Comparar cobros y devoluciones con la pasarela. Las diferencias con Ventas pueden deberse a que ese informe agrupa por creación y estado.
2. Leer la variación en pesos. Si bajó el volumen, revisar pagos fallidos, búsquedas vacías e inventario. Si cayó el ticket, comprobar descuentos y compras conjuntas. Si aumentaron las devoluciones, revisar los motivos en WooCommerce.
3. Revisar el primer grupo de agotados. Verificar en bodega las variantes, el formato, la función y el margen de cada alternativa. Para medir el efecto de un cambio, comparar cobros netos y margen por visitante expuesto con un grupo contemporáneo sin el cambio. El módulo no modifica fichas, compra inventario ni envía mensajes.
4. Al evaluar una venta cruzada cerca del umbral de envío gratuito, restar del margen del artículo el flete adicional que asume BSC, comisiones y descuentos. Vigilar si cambia el porcentaje de pedidos pagados.

## Cómo interpretar las señales

**Productos, categorías y marcas.** La ventana completa incluye los últimos 84 días. Las tablas comparan los 28 más recientes con los 28 anteriores. Los gráficos muestran doce semanas consecutivas de unidades. Cada gráfico tiene su propia escala. Al buscar un producto se admiten nombre, identificador, marca o categoría. La participación se calcula sobre las ventas de todas las líneas de mercancía, incluso al filtrar. Un pedido con varias líneas del mismo grupo cuenta una vez para ese grupo. No sumar los pedidos de grupos diferentes para calcular pedidos únicos.

Se usa una sola categoría de rutina por referencia. Si tiene varias, se da prioridad a la subcategoría y luego al orden alfabético del slug. Si hay varias marcas se usa la primera por slug. Se muestran los nombres actuales. Las referencias históricas sin ficha publicada quedan sin clasificar. El grupo puede cambiar al reclasificar el catálogo. Se señalan subidas y bajadas desde el 20 % cuando hay al menos cinco pedidos en uno de los dos periodos. Sin ventas previas no se calcula porcentaje. Estas reglas sirven para priorizar revisiones y no son pruebas de significación estadística.

La previsión de unidades para cada producto, categoría o marca exige 24 pedidos y ocho semanas con ventas dentro de las doce últimas. Usa los mismos dos métodos y la misma evaluación que la previsión de cobros. Si la previsión supera las existencias conocidas se indica revisar stock. Antes de comprar mercancía revisar plazos, variantes y pedidos en tránsito. Un producto agotado puede vender poco a pesar de tener demanda.

**Días y horas.** Para cada pedido pagado en los últimos 84 días se usa la hora de creación en la zona de WordPress. Los pedidos con fecha de creación ausente se excluyen del mapa. En el JSON, los índices 0 a 167 van del lunes a las 00 al domingo a las 23. La intensidad se normaliza dentro de la selección. Al abrir una referencia, marca o categoría se ven pedidos que la contienen, en todos los canales. Al filtrar por canal se ven los pedidos completos y el dinero cobrado antes de devoluciones. El mapa incluye devoluciones posteriores. Se advierte si hay menos de 50 pedidos o el máximo es menor que cinco. Un pico de pedidos puede corresponder a una promoción o una carga manual de ventas presenciales. Elegir la hora de envío de una campaña exige una prueba con grupos comparables.

**Combinaciones.** El análisis detallado usa hasta 100 parejas repetidas en 84 días. El resumen conserva las de 28 días. En la vista detallada el denominador N incluye carritos web pagados con entre 1 y 20 productos distintos sin entradas de taller. Se consolidan variantes y se cuenta cada referencia una vez por pedido. Si A y B coinciden en J pedidos, y aparecen en A y B pedidos respectivamente, el soporte es J/N, la probabilidad observada de B dado A es J/A y la afinidad o *lift* es J × N / (A × B). Con 50 pedidos válidos, 10 por producto, 5 juntos y afinidad desde 1,2 se sugiere evaluar una prueba si ambos están disponibles. Revisar margen y stock antes de actuar. Las parejas se ordenan por frecuencia.

**Clientes y pedidos.** La ventana móvil abarca 365 días hasta ayer. El valor de un pedido resta sus reembolsos registrados hasta el corte. El valor por cliente suma esos importes positivos y el ranking de pedidos conserva los 25 mayores. El neto de caja mensual resta devoluciones por fecha de devolución, incluso de pedidos de antes de la ventana. Ambos totales pueden diferir. Los meses de los extremos pueden estar incompletos. Las compras como invitado se cuantifican por separado sin enlazarlas por correo o teléfono. Los resultados miden valor observado en la ventana. No estiman valor de vida ni margen.

Para cada cuenta se calculan días desde el último pago con valor positivo, frecuencia de pedidos, días distintos de compra e importe. La mediana de los intervalos entre fechas de compra determina el ciclo individual si hay al menos tres fechas. Con menos historial se usa la mediana de los ciclos de las cuentas que repitieron en fechas distintas, si hay al menos 20. La señal de enfriamiento aparece al alcanzar 1,5 veces el ciclo, redondeado hacia arriba. Si no hay base individual ni general, se usa directamente el umbral de recompra de BSC o 90 días en ausencia del módulo de seguimiento. En todos los casos el mínimo es de 30 días. Se marca inactividad al llegar al doble del umbral. Son reglas operativas. No disparan correos ni cambian la configuración de campañas.

Las cohortes agrupan cuentas por mes de primera compra **observada dentro del año móvil**. Para 30, 60 y 90 días solo se incluyen cuentas con el plazo ya cumplido. Se considera recompra otra fecha de compra dentro del plazo. Dos pedidos en el mismo día cuentan como dos pedidos y un único día de compra. Al moverse la ventana anual, una misma cuenta puede cambiar de cohorte. La tasa de cada cohorte y ventana se muestra solo con al menos 10 cuentas que ya cumplieron el plazo (`BSC_Business_Retention::MIN_COHORT`). Con menos se indica «Muestra insuficiente» con su denominador y la cohorte no se compara.

**Cuadre con el puente de ventas (BI-05).** En los últimos 28 días y en los 28 previos, los pedidos pagados se reparten en pedidos de cuentas, pedidos sin cuenta y pedidos devueltos por completo. La suma, por canal, de pedidos y cobros debe coincidir con las filas del [puente de ventas](puente-ventas.md) de la misma ventana (`BSC_Business_Retention::bridge_check`). Si no coincide, el cálculo falla y se conserva el corte anterior. El panel de Clientes muestra el reparto y el resultado del cuadre.

**Rotación y servicio perdido (BI-05).** La vista privada *Rotación y servicio* usa las observaciones diarias de stock de 56 días. Por referencia muestra las unidades, el stock actual y los días de inventario (stock actual dividido por la demanda diaria medida en días con stock). Si el stock actual es desconocido aparece «Desconocido», nunca cero. Un día agotado cuenta con demanda si la referencia vendió con stock o si hubo un intento de compra rechazado por falta de stock ese día. Esos intentos vienen del registro de DW-07. Antes del primer día registrado, el dato es desconocido. Las ventas perdidas son una **estimación** que aplica el método de demanda censurada de reposición (OPS-02): cada día agotado vale la demanda diaria medida en días con stock y se valora al precio medio cobrado en 28 días. La vista muestra el mismo estado de demanda que reposición. Si hay menos de 14 días con stock, no se estima ni se ordena la referencia. Las descargas **Rotación CSV** y **Recompra por cohorte CSV** solo contienen agregados por referencia, cohorte y ventana, sin datos de clientas.

## Datos y cálculos

- El corte utiliza días completos en la zona configurada en WordPress. Compara 28 días con los 28 previos. Conserva el último cálculo, con 84 días de detalle diario y 365 de historial para meses, clientes y pedidos de mayor valor. El stock se lee al ejecutar el proceso y no describe el inventario pasado.
- Cada cobro usa la fecha de pago y la regla compartida `bsc_analytics_order_is_paid`. Wompi requiere coincidencia entre aprobación y transacción. Contraentrega requiere transacción. Un pedido antiguo sin prueba suficiente queda fuera. La cifra de excluidos por falta de verificación solo revisa pedidos con fecha de pago.
- El neto resta reembolsos por fecha de devolución. Incluye impuestos, envío y cargos. El ticket divide el total cobrado antes de reembolsos por pedidos pagados. Para explicar la diferencia entre periodos se valora el cambio de volumen al ticket anterior y el cambio del ticket al volumen actual. Se suma la reducción de reembolsos. Solo se desglosa cuando hay pagos en ambos periodos.
- Talleres, pedidos mixtos, showroom, checkout web y otros son grupos excluyentes, en ese orden. Solo se suma la moneda activa, sin aplicar conversiones. La tabla de pago web clasifica por fecha de creación y estado al calcular, excluye pedidos gratuitos y borradores. No confundir pedidos con compradores ni con intentos individuales en una pasarela.
- Las unidades y ventas de productos proceden de líneas cobradas, tras descuentos y antes de impuestos, envío y devoluciones. Excluyen entradas de talleres. Los datos por producto consolidan variantes. Las compras conjuntas son las primeras 50 parejas repetidas por frecuencia en pedidos web con hasta 20 productos distintos. Las cuentas repetidas compraron al menos dos veces en la ventana, excluyendo invitados. No representan una cohorte de retención.
- La actividad procede de `bsc_ecommerce_metrics`. Se indica cuántos días tienen registros. Un día sin registro queda sin dato, no prueba falta de tráfico. El agregado por ficha suma los registros disponibles. El panel enlaza a los términos sin resultados con los mismos filtros. La retención configurada limita cuánto se puede reconstruir. No se suman los antiguos contadores de compra o conversión del carrito.
- La reposición prioriza las unidades pagadas de los 28 días y después las vistas. Se alerta con una o dos unidades o hasta siete días de cobertura a ritmo reciente. La cobertura divide el stock actual entre las unidades diarias medias. Si hubo agotados, puede sobrestimar la duración del stock. La alternativa debe compartir una categoría de rutina, estar a ±15 % del precio, tener más de dos unidades conocidas y superar siete días de cobertura si hubo ventas. Se eligen hasta dos por precio cercano.
- La estimación cubre siete días de cobros netos de todos los canales. Se requieren 24 pedidos y al menos ocho semanas con pagos entre las doce anteriores. Para cada una de las últimas cuatro semanas, se pronostica con la semana previa y con el promedio de las cuatro anteriores. Se usa el método con menor error absoluto medio, con preferencia por la media en empate. El error se calcula en las semanas usadas para elegir el método, sin validación independiente. No modela Navidad, cambios en pauta ni roturas de stock.
- El análisis usa PHP y datos del sitio. Funciona sin un LLM, GA4 ni credenciales nuevas. Para calcular margen por referencia se necesitan costo unitario histórico, costo logístico, comisión y gasto comercial. Para medir rentabilidad por campaña se necesitan inversión, atribución y pagos vinculados. Para conversión por sesión hace falta un registro de sesiones y pedidos con cobertura conocida.

## Actualización y verificación en servidor

El tema carga `plugins/bsc-business/index.php`. La primera programación apunta a las 03:15 de la zona del sitio y se repite cada 24 horas. WP-Cron ejecuta el evento al tener oportunidad. Si el sitio deshabilita el cron de visitas, el servidor debe ejecutar los eventos pendientes. El botón **Actualizar ahora** permite recalcular con permiso y nonce. El proceso lee pedidos y productos en páginas de 100 y mantiene los agregados en memoria. Un bloqueo evita ejecuciones simultáneas. Ante un error, comprobar la fecha del último cálculo agregado y la advertencia del panel.

Antes de guardar se comprueba que los pedidos por hora más los de hora desconocida cuadren con los pedidos pagados de 84 días. También se exige que las unidades e importes de 28 días coincidan en el catálogo y las tres clasificaciones. Si una comparación falla se conserva el corte anterior.

El agregado y el detalle privado se guardan en dos opciones sin carga automática. El detalle privado conserva identificadores internos de cuentas y pedidos, sin copiar nombres o direcciones. El panel solo lo muestra si ambos cortes coinciden y el usuario tiene permisos de administración de clientes. El nombre se consulta al abrir el detalle. Para los enlaces a pedidos se comprueba además el permiso sobre cada pedido. El CSV y el JSON general se generan solo desde el agregado.

Antes de integrar en producción revisar las dependencias del tema, entre ellas `BSC_DB_Lock`, `bsc_metrics_order_records`, la confirmación de pagos de `inc/analytics/orders.php`, inventario dual y permisos del panel. Confirmar la zona de WordPress frente a la hora comercial de Colombia. Probar la duración y memoria con el volumen real de pedidos y verificar que el corte termina dentro de los límites del servidor.

Después de publicar según [DEPLOYMENT.md](../DEPLOYMENT.md), comprobar el horario y que avance el corte del panel al día siguiente. Desde la raíz de WordPress y con el usuario del sitio se puede verificar la cola.

```sh
wp cron event list --fields=hook,next_run_gmt,recurrence | grep bsc_business_daily_v1
```

Antes de usar el panel para decidir inversión, conciliar un día con pagos web, una venta presencial, un pedido sin confirmar y una devolución. En el tema se ejecutan las pruebas aisladas con `php tests/business-analytics.php`.

## Exportaciones privadas

**Productos CSV** entrega la tabla completa de productos y los identificadores de alternativas. **Informe JSON** entrega el mismo corte del panel con las 12 semanas, días desglosados, comparaciones, previsión y reglas de inventario. Los archivos se envían al administrador al solicitarlos. El proceso diario no crea descargas públicas.

Para un histórico completo de los pedidos conservados, WP-CLI emite una línea JSON por mes desde el mes del primer pedido hasta ayer. Los límites opcionales son inclusivos. El destino debe quedar fuera del directorio público y del repositorio. Los nombres de productos históricos se sustituyen por sus identificadores y el histórico no reconstruye inventario antiguo. Las compras repetidas y pares se calculan dentro de cada bloque y no se deben sumar entre meses para inferir clientes únicos.

```sh
umask 077
mkdir -p "$HOME/bsc-privado"
wp bsc-business export > "$HOME/bsc-privado/negocio-$(date +%Y%m%d-%H%M%S).jsonl"
```

Para acotar el histórico se admiten, por ejemplo, `wp bsc-business export --from=2026-10-01 --to=2026-11-30`. Comprobar salida correcta y continuidad de los periodos antes de utilizar el archivo.

Las exportaciones comerciales omiten identidades de clientes, correos, direcciones, identificadores de transacción, notas y búsquedas textuales. Un respaldo completo con usuarios, secretos y configuración se gestiona por separado con los scripts de respaldo del servidor. No adjuntar ese respaldo a informes comerciales.

## Minería por pedido y por línea

En **Tendencia mensual → Datos para minería de compras** un administrador con acceso a clientes y pedidos propios y ajenos puede descargar hasta 90 días completos de movimientos consultados al momento. Cada línea JSONL es un pago verificado o una devolución de un pedido verificado, en la moneda de la tienda. Para trabajar con todo el historial en una sola ejecución y poder enlazar compras de distintos meses se usa el comando siguiente. Admite las mismas fechas opcionales que `export`.

```sh
umask 077
mkdir -p "$HOME/bsc-privado"
wp bsc-business mine > "$HOME/bsc-privado/movimientos-$(date +%Y%m%d-%H%M%S).jsonl"
```

- `order_key` enlaza pago y devoluciones. `account_key` agrupa compras de una cuenta y queda vacío para invitados. Son seudónimos calculados con una clave aleatoria por ejecución. No se pueden concatenar descargas distintas para rastrear a la misma persona.
- `event_hour` es la hora local del pago o la devolución. `order_created` corresponde a la creación del pedido original. Los movimientos pueden llegar agrupados por tipo, sin orden cronológico. Un reembolso puede referirse a un pedido fuera del intervalo.
- `amount` es el total cobrado con signo positivo o devuelto con signo negativo. Para conciliar con caja sumar una vez por movimiento. Al desglosar `items`, evitar duplicar el total. Las líneas incluyen producto, variante, cantidad, subtotal, importe, impuesto e indicador de taller. Los reembolsos manuales pueden carecer de líneas. El descuento ya está aplicado. El archivo omite códigos de cupón, notas, direcciones y datos de tarjeta.
- Comprobar que la suma coincide con el neto de ese mismo periodo antes de usar el archivo. Las compras seudonimizadas siguen siendo privadas. Guardar fuera de la web y eliminar copias cuando ya no sean necesarias.
