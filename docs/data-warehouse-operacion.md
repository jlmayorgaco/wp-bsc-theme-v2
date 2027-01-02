# Almacén comercial · controles, recuperación y alertas

Complementa [data-warehouse.md](data-warehouse.md) para DW-06, DW-08, DW-09 y DW-10. Todo sigue desactivado por defecto. Nada de esto instala un programador, envía avisos ni usa datos reales.

Todos los comandos exigen las mismas condiciones que el resto de `bsc-dw`: `BSC_DW_ENABLED=1`, `BSC_DW_OPERATOR=1`, entorno del escritor y un usuario con `manage_options` y `manage_woocommerce`.

## Estado del corte

`wp bsc-dw status` imprime un JSON con `healthy`, `level`, `alerts` y `duration`, y termina con:

| Salida | `level` | Significado |
| --- | --- | --- |
| 0 | `ok` | Al día, sin avisos |
| 1 | `error` | Corte atrasado, incompleto, caído o con movimientos por conciliar |
| 3 | `aviso` | Corte al día, con costos desconocidos o un mes completo sin cerrar |

El monitor debe tratar como alerta cualquier salida distinta de cero. La salida 3 es nueva: se repite cada día hasta cerrar el mes o completar los costos.

La salida no lleva IDs de pedidos ni de devoluciones. Del cursor solo muestra `since_utc`, `until_utc`, `stamp`, `complete` y `run_id`; el `source_id` que usa la reanudación se queda en la base.

| Código | Nivel | Qué hacer |
| --- | --- | --- |
| `sin_corte` | error | Hacer la carga inicial y publicar |
| `corte_atrasado`, `stock_atrasado` | error | Revisar el programador. Traen `through`, `expected` y, el primero, `days` y `seconds` |
| `carga_en_curso`, `proceso_en_curso` | error | Esperar. Si `seconds` crece sin fin, revisar el proceso |
| `carga_interrumpida` | error | El siguiente `sync` o `rebuild` la termina solo |
| `proceso_interrumpido` | error | Un proceso murió sin cerrar su registro. Repetirlo (`job`) |
| `ultimo_lote_fallido` | error | Ver `reason` (por ejemplo `descuadre_de_lineas` o `movimiento_en_mes_cerrado`) |
| `importacion_sin_recalcular` | error | `rebuild --apply` y publicar |
| `pendientes_conciliacion` | error | Revisar pagos y abonos pendientes |
| `costos_faltantes` | aviso | Importar costos o ajustes. El margen queda sin valor, no en cero |
| `mes_sin_cerrar` | aviso | Conciliar con controles externos y `close`. Trae `month` y `days` |

## Recuperación tras un corte

- `sync` y `rebuild` terminan primero el lote que quedó a medias, con su mismo rango, y después hacen lo suyo. La respuesta incluye `recovered`. Esto vale también para un `load` manual interrumpido.
- El cron `sync` ejecuta además `publish --apply --if-stale`: publica solo si faltó un corte ya publicado antes. Nunca crea el primero.
- Un lote que falla por los datos (pedido ausente, cambio en mes cerrado) sigue fallando en cada ciclo hasta corregir el origen, y bloquea las cargas nuevas, igual que antes. Ahora `status` dice la causa. No editar el cursor.
- `resume --apply` sigue disponible.

## Periodos

`check --month=AAAA-MM` devuelve `period`. El panel usa las mismas palabras cuando el mes no tiene filas.

| `period` | Lectura |
| --- | --- |
| `sin_cobertura` | El mes no está cargado. No se sabe nada; no es venta cero |
| `cobertura_parcial` | Solo parte del mes está cargada |
| `sin_movimientos` | Mes completo dentro de la cobertura, sin registros |
| `con_movimientos` | Hay movimientos o exclusiones |

La cobertura se mide por fecha de **modificación** del pedido. Antes de dar un mes por vacío, sincronizar hasta el presente y contrastar con los soportes.

## Control de costos contra soportes

```sh
wp --user="$BSC_DW_WP_USER" bsc-dw cost-check --month=2026-01 < "$PRIVATE/soportes.csv"
```

Solo lee. Importes en pesos, totales por movimiento, tomados de las facturas y no del almacén:

```csv
event_key,goods_cop,expenses_cop,recovered_cop,contribution_cop
101:sale,50000,17500.01,0,62499.99
101:refund-201,0,7000,50000,-77000
```

- `goods` es el costo de la mercancía. `expenses` suma flete pagado, empaque, comisión, atención y taller. `recovered` es la mercancía vendible que volvió. `contribution` es venta neta más flete cobrado, menos `goods` y `expenses`, más `recovered`.
- Cada fila queda en `cuadra`, `difiere` (con la diferencia en centésimas: almacén menos soporte), `sin_costo`, `sin_movimiento` o `retirado`. Sin costo completo, `contribution` es `null`.
- `coverage` cuenta las filas con costo completo. Con `--month`, `month` da la cobertura de todos los movimientos del mes; la contribución es `null` si falta uno o no hay ninguno. Los pedidos retirados quedan fuera (`archived_detail_excluded`).
- Los importes de la respuesta van en centésimas de COP. Sale con 0 solo si todas las filas cuadran. Máximo 1.000 filas.

## Copia, restauración y verificación

1. Pausar el cron.
2. `wp bsc-dw fingerprint > huella.json`, hacer el respaldo y repetir `fingerprint`. Las dos huellas deben ser idénticas; si no, hubo una escritura y hay que repetir.
3. Comprobar que el archivo termina en `-- Dump completed`.
4. Restaurar en una base **vacía** y aislada. Medir aparte la copia y la restauración.
5. Apuntar `BSC_DW_DB` a la copia y ejecutar `wp bsc-dw verify-copy < huella.json`, **antes** de `restore-check`. Compara estructura, filas y contenido de cada tabla. Con diferencias, sale con 1: descartar la copia.
6. `wp bsc-dw restore-check --apply` con el registro de bajas **actual**. Después, publicar, `check` y abrir el lector.

`verify-copy` certifica el contenido de la base restaurada, no el archivo. La huella solo tiene conteos y resúmenes SHA-256; guardarla con el respaldo.

## Laboratorio

Con PowerShell 7 y Docker se mantiene el uso anterior. Sin Docker, con un MySQL 8 local (también en Windows PowerShell 5.1):

```powershell
$mysql = "$env:APPDATA\Local\lightning-services\mysql-8.0.35+4\bin\win64\bin"
powershell.exe -NoProfile -File tools/test-warehouse.ps1 -Php $env:BSC_PHP -LocalMySql $mysql -Port 39520
powershell.exe -NoProfile -File tools/test-warehouse.ps1 -Php $env:BSC_PHP -LocalMySql $mysql -Port 39520 -WithWoo -WpRoot $env:BSC_WP_ROOT
powershell.exe -NoProfile -File tools/test-warehouse.ps1 -Php $env:BSC_PHP -LocalMySql $mysql -Port 39520 -Hpos -WpRoot $env:BSC_WP_ROOT
```

El ejecutor crea su propio servidor en 127.0.0.1 con claves efímeras, comprueba `@@datadir` antes de escribir, lo apaga y borra sus dos carpetas temporales. `-WpRoot` solo se usa para leer las bibliotecas de WordPress y WooCommerce.

## Reversión

No hay cambio de esquema ni migración: sigue la versión 1. Revertir el código y el script de cron basta. Los códigos nuevos guardados en `dw_runs.reason` son texto compatible con la versión anterior.
