# Margen adicional y presupuesto (RET-03)

Antes de subir el presupuesto de un canal, una campaña de recompra o una automatización hay que demostrar que deja más margen neto que no hacer nada. Que se le atribuyan ventas no es suficiente: muchas de esas compras habrían ocurrido igual. Esta herramienta compara un grupo tratado con un grupo de control al que no se contacta y responde «positivo», «inconcluso» o «negativo».

Funciona sin conexión y siempre da el mismo resultado para los mismos datos. No usa WordPress, la base de datos ni la red, y no contacta a nadie. Recibe solo agregados por grupo.

- Código: [`plugins/bsc-business/incrementality.php`](../plugins/bsc-business/incrementality.php). El tema no lo carga.
- Línea de comandos: [`tools/bsc-incrementality.php`](../tools/bsc-incrementality.php).
- Pruebas: [`tests/business-incrementality.php`](../tests/business-incrementality.php), con 34 comprobaciones sobre datos sintéticos. Se ejecutan en CI.

## Antes de lanzar: el plan

El plan se fija antes de empezar y no se modifica después. Campos:

| Campo | Significado |
|---|---|
| `id` | Nombre corto en minúsculas, por ejemplo `reactivacion-enero`. |
| `registered_at`, `start` | Día en que se registra el plan y día de inicio. El registro no puede ser posterior al inicio. |
| `horizon_days` | Días de compra que se observan desde `start` (entre 7 y 365). |
| `return_maturity_days` | Días que deben pasar desde el final del horizonte para considerar maduras las devoluciones. |
| `unit` | Debe ser `eligible_person`. El control se asigna por persona elegible, no por mensaje ni por sesión. |
| `control_share_milli` | Proporción del control en milésimas (500 = mitad). |
| `min_eligible_per_arm` | Muestra mínima por grupo. Por debajo, el resultado es inconcluso. |
| `min_effect_cop` | Incremento mínimo que justifica el gasto, en COP por persona elegible. |
| `expected_sd_cop` | Opcional. Desviación esperada del margen por persona. Sirve para calcular la muestra necesaria. |
| `safety` | `max_unsubscribe_milli` y `max_complaint_milli`: límites de bajas y quejas en el grupo tratado. |

```sh
php tools/bsc-incrementality.php --plan plan.json
```

El comando valida el plan y devuelve su huella (`fingerprint`, SHA-256 del plan canónico). También calcula la muestra necesaria para detectar `min_effect_cop` con un 95 % de confianza y un 80 % de potencia. Hay que guardar la huella en el registro de decisiones antes de lanzar. Si al evaluar la huella no coincide o falta, el resultado es inconcluso.

## Después del horizonte: la evaluación

```sh
php tools/bsc-incrementality.php --input resultado.json
php tools/bsc-incrementality.php --example
```

`resultado.json` contiene `plan`, `plan_fingerprint`, `observed_until` (último día con datos) y `arms.treatment` y `arms.control`. Cada grupo lleva:

| Campo | Qué es |
|---|---|
| `eligible` | Personas elegibles asignadas al grupo, hayan comprado o no. |
| `buyers` | Elegibles que compraron dentro del horizonte, por cualquier canal. |
| `margin_cop` | Margen neto de esas compras en el horizonte, sumando todos los canales: venta menos costo de mercancía, descuentos, comisión de pago y envío asumido. |
| `returns_mature_cop` | Margen revertido por devoluciones, contracargos o reversos ya cerrados. Se resta. |
| `returns_pending_cop` | Devoluciones abiertas. Se informan y no se restan. |
| `value_sum_squares` | Suma, por persona elegible, del cuadrado de su margen neto de devoluciones maduras. Se usa para calcular el intervalo. |
| `channel_cost_cop` | Costo del canal para el grupo: mensajes, pauta, descuentos financiados y herramientas. En el control suele ser 0. |
| `cash_savings` | Lista de `{kind, cop, cash_avoided}`. Solo cuentan los ahorros con `cash_avoided: true`, es decir, la caja que efectivamente dejó de salir. Las horas estimadas o los costos imputados se informan como excluidos. |
| `unsubscribes`, `complaints` | Bajas y quejas, para los límites de seguridad. |
| `margin_by_channel` | Opcional. Margen por canal. Registra el desplazamiento entre canales y no entra en la decisión. |
| `opens`, `clicks`, `impressions`, `attributed_orders`, `attributed_sales_cop`, `gross_sales_cop` | Opcionales. Se muestran en `ignored` y nunca influyen en el resultado. |

Se rechaza cualquier otro campo, para que no se cuelen datos personales ni errores de escritura.

### Cálculo

El valor de cada grupo es `margin_cop − returns_mature_cop − channel_cost_cop + ahorro de caja evitado`. El incremento es la diferencia del valor por persona elegible entre tratamiento y control, con un intervalo del 95 % (aproximación normal, varianza de cada grupo a partir de `value_sum_squares`). Las devoluciones pendientes y los ahorros no monetarios no se cuentan. El margen es el total del negocio por persona elegible, así que una venta que solo cambia de canal no aparece como incremento. `displacement` muestra ese cambio por canal.

### Comprobaciones previas

Son bloqueantes: plan registrado sin cambios (`plan_recorded`), plan anterior al inicio (`plan_before_launch`), control por persona (`person_level_control`), reparto acorde con el plan (`sample_ratio`, ji cuadrado con p < 0,001), muestra mínima (`sample_size`), horizonte completo (`horizon_complete`) y devoluciones maduras (`returns_mature`). La potencia del plan (`plan_powered`) solo avisa.

### Decisión

| Resultado | Cuándo | Presupuesto |
|---|---|---|
| `negative` | Se superó un límite de seguridad, o el extremo superior del intervalo es menor que cero. | `stop` |
| `inconclusive` | Falla una comprobación bloqueante, el intervalo cruza cero o el extremo inferior no alcanza `min_effect_cop`. Pasa también con muchas ventas atribuidas. | `hold` |
| `positive` | Todas las comprobaciones pasan y el extremo inferior es mayor que cero y que `min_effect_cop`. | `increase_allowed` |

`automatic` siempre es `false`. Un resultado positivo solo permite que una persona suba el presupuesto dentro del límite acordado en el plan. Nunca se sube por aperturas, clics, ventas atribuidas ni ventas brutas.

El ejemplo (`--example`) reproduce el caso de aceptación: 240 pedidos atribuidos y 36 millones de COP en ventas atribuidas, pero el mismo margen por persona que el control. El resultado es inconcluso, el intervalo cruza cero y el presupuesto se mantiene. En las pruebas, el mismo caso con un canal caro sale negativo.

## Pendiente fuera del código

- Elegir la primera prueba real, su población elegible y el límite de gasto con dirección.
- Construir los agregados desde el almacén comercial (BI-03) y la recompra (RET-01). Hoy se preparan a mano a partir de datos seudonimizados.
- Registrar la huella del plan en el registro de decisiones antes de lanzar. Guardar el resultado privado fuera del repositorio.
