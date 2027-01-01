# Almacén comercial de BSC · Fase 1

**Estado del 22 de diciembre de 2026.** Implementación local desactivada por defecto en `MVP2`. Las pruebas usan datos sintéticos y un contenedor temporal. La instalación en el servidor de ensayo, los controles externos y el despliegue siguen pendientes. El [plan](../ROADMAP_BSC.md) conserva las decisiones y las fichas DW-01 a DW-10. Desde la raíz del tema, `node tools/bsc-plan.cjs progress` resume los avances y `node tools/bsc-plan.cjs next` muestra las dependencias resueltas.

## Dónde alojarlo

Empezar con **una segunda base MySQL 8 en el servidor actual** si permite bases y credenciales independientes, proceso CLI, control de recursos y restauración aislada. WordPress conserva la tienda y sigue siendo autoridad de pedidos y stock. El [módulo](../plugins/bsc-business/warehouse/) lee WooCommerce en páginas de 100 desde PHP CLI. El panel financiero solo abre el lector de dos tablas agregadas. El checkout no necesita conexión al almacén.

1. Medir primero CPU, memoria disponible, E/S, tamaño de la copia y duración del checkout en ensayo. Repetir con una carga inicial, sincronización y publicación, incluyendo diez conversaciones concurrentes cuando esté el canal. Registrar p95 con y sin carga, bloqueos SQL y hora de fin.
2. Mantener un solo proceso de carga. Si el p95 sube más del 10 %, se incumplen dos cortes de las 06:00 o se atascan trabajos, revisar consultas y horarios, después aislar el proceso o la base en red privada. Si el alojamiento no permite separación, usar MySQL externo con TLS o seguir en ensayo. No reutilizar la base de Woo.
3. Preparar PHP CLI de 64 bits 8.1+ con `pdo_mysql`, WP-CLI, el tema activo, WooCommerce en COP, zona `America/Bogota`, cron del sistema y un destino privado de alertas. El laboratorio se ejecutó con PHP 8.2.29, MySQL 8.0, WordPress 7.1.2 y WooCommerce 11.1.2. Confirmar versiones del servidor antes de activar.

## Laboratorio reproducible

El 22 de diciembre se verificaron 69 comprobaciones distintas por modalidad de WooCommerce, 27 pruebas de analítica, 39 de finanzas y 7 del plan y resumen de conversaciones. Las dos últimas copias y restauraciones sintéticas tardaron 433 ms y 409 ms. Se comprobó el orden de ejecución del cron con un sustituto de WP-CLI y su interrupción al fallar la carga. Queda por verificar la ejecución con el binario WP-CLI y el programador del servidor de ensayo.

Con PowerShell 7, Docker y PHP, desde el tema. En Windows, si PHP está en Local, agregar `-Php "ruta\a\php.exe"`. La prueba base funciona sin instalar WordPress. Las variantes de integración requieren las bibliotecas locales de WordPress y WooCommerce en el árbol habitual del tema.

```powershell
./tools/test-warehouse.ps1
./tools/test-warehouse.ps1 -WithWoo
./tools/test-warehouse.ps1 -Hpos
node --test tests/bsc-plan.test.cjs
node tools/bsc-plan.cjs check
```

El [ejecutor](../tools/test-warehouse.ps1) usa puerto aleatorio en 127.0.0.1, datos temporales, credenciales nuevas y limpieza al salir. Prueba una migración interrumpida, permisos, reconstrucción, devoluciones, cierres, recuperación de una copia previa a una baja y una carrera web/showroom. La integración inicia las bibliotecas locales con una base de WordPress desechable sin leer `wp-config.php`. Desactiva correo y HTTP de WordPress. Ejecuta el manejador de los comandos PHP, sin conectarse a una cuenta de Wompi. Los tiempos de la copia pequeña no dimensionan producción.

## Preparar el servidor de ensayo

Crear un esquema nuevo `bsc_dw_stage` en MySQL 8, con InnoDB y UTF-8. Crear cuentas separadas y restringidas al origen de conexión. Sustituir host y nombres en este ejemplo. Inyectar contraseñas desde el gestor de secretos bajo cada identidad. Omitir permisos globales y revocar el instalador tras migrar.

```sql
CREATE DATABASE bsc_dw_stage CHARACTER SET utf8mb4;
GRANT SELECT, INSERT, CREATE, REFERENCES ON bsc_dw_stage.* TO 'dw_install'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON bsc_dw_stage.* TO 'dw_run'@'localhost';
-- Una vez creadas las tablas
GRANT SELECT ON bsc_dw_stage.dw_daily TO 'dw_read'@'localhost';
GRANT SELECT ON bsc_dw_stage.dw_publication TO 'dw_read'@'localhost';
```

| Entorno | Variables y límites |
| --- | --- |
| Común | `BSC_DW_ENABLED=1`, `BSC_DW_DB=bsc_dw_stage`, `BSC_DW_HOST=127.0.0.1`, `BSC_DW_PORT=3306`. Para host remoto, definir `BSC_DW_CA` con la CA de confianza y comprobar TLS. No usar root ni credenciales de WordPress. |
| Instalador CLI | `BSC_DW_OPERATOR=1` y solo `BSC_DW_MIGRATOR_USER`, `BSC_DW_MIGRATOR_PASS`. |
| Carga CLI | `BSC_DW_OPERATOR=1`, `BSC_DW_WRITER_USER`, `BSC_DW_WRITER_PASS` y `BSC_DW_PRIVACY_KEY` aleatoria de al menos 32 caracteres. Respaldar la clave por separado. |
| Web | Solo `BSC_DW_READER_USER` y `BSC_DW_READER_PASS` además de las variables comunes. Restringir a Finanzas. Sin claves del escritor, instalador u operador. |
| Derechos y bajas | Entorno CLI restringido con `BSC_DW_PRIVACY=1` adicional y `edit_others_shop_orders`. Configurar `BSC_DW_RETENTION_DAYS` únicamente con plazo aprobado. |

Los comandos requieren `--user` con `manage_woocommerce` y `manage_options`. La cuenta MySQL usada por el sitio conserva sus permisos normales sobre WordPress. El proceso guarda en WordPress un registro de bajas con tokens, sin nombres. El libro previo de Finanzas se lee si ya existe. Mantener secretos, CSV, respaldos y registros privados fuera del repositorio y de la raíz pública.

## Primer corte y operación

Ejemplo en un clon sintético. Ejecutar desde WordPress. El operador se indica con la variable de entorno `BSC_DW_WP_USER`. Usar el instalador solo en la primera línea y el entorno del escritor a partir de la segunda. Los comandos de escritura exigen `--apply`. Las simulaciones de CSV validan dentro de una transacción revertida.

```sh
wp --user="$BSC_DW_WP_USER" bsc-dw migrate --apply
wp --user="$BSC_DW_WP_USER" bsc-dw restore-check --apply
wp --user="$BSC_DW_WP_USER" bsc-dw import --kind=bank < "$PRIVATE/banco.csv"
wp --user="$BSC_DW_WP_USER" bsc-dw import --kind=bank --apply < "$PRIVATE/banco.csv"
wp --user="$BSC_DW_WP_USER" bsc-dw load --from=2026-01-01 --to=2026-01-31
wp --user="$BSC_DW_WP_USER" bsc-dw load --from=2026-01-01 --to=2026-01-31 --apply
wp --user="$BSC_DW_WP_USER" bsc-dw sync --apply
wp --user="$BSC_DW_WP_USER" bsc-dw publish --apply
wp --user="$BSC_DW_WP_USER" bsc-dw check --month=2026-01 --control=transferencia=210000
```

- `load` filtra por **modificación**, con días inclusivos de Bogotá hasta ayer. Un pago de enero modificado en febrero aparece al procesar febrero. Usar `sync` hasta el presente antes de contrastar un mes. El intervalo incremental retrocede 72 horas y deja fuera el último minuto. Ampliar hacia atrás por rangos contiguos hasta los 12–24 meses disponibles. Verificar todas las ventas externas con el libro de caja. Cada venta debe tener un pedido identificable en Woo. Una transferencia huérfana queda pendiente.
- `check` devuelve importes en centésimas de COP. Los argumentos `--control` reciben **pesos** según cada medio, por ejemplo `--control=wompi=120000,transferencia=210000`. Comparar recaudo bruto menos devoluciones por medio antes de comisión, abonos incluidos. Los controles deben venir de los soportes independientes. Registrar diferencias y responsable fuera de la tienda. La publicación del panel es provisional y distinta del cierre formal.
- Solo después de conciliar, cambiar `check` por `close` y añadir `--apply`. Comprobar `canClose` primero. El cierre congela movimientos y costos. Los costos faltantes impiden calcular margen incluso si se concilió caja. Los cambios monetarios de meses cerrados bloquean la carga hasta revisión de Finanzas. No editar tablas ni cambiar el cursor para resolverlos.
- `resume --apply` retoma una carga interrumpida. `rebuild --apply` reprocesa toda la cobertura ya cargada. Tras cambiar CSV se exige recalcular y publicar de nuevo. Si se modifica el libro previo de Finanzas, ejecutar también `rebuild`. Si cambia la fuente de pedidos o desaparecen pedidos del origen, comparar el histórico en otro esquema antes de sustituir un corte. Un borrado físico de Woo no genera necesariamente una fila incremental.
- Consultar [Análisis comercial](analisis-comercial.md) con permisos financieros. Muestra el último mes con día completo, fecha del corte, productos, entradas, caja, plazas y cobertura de costo. Un periodo sin movimientos no se infiere como venta cero. Un fallo del DW deja disponible el panel habitual.

## Fuentes y contrato v1

[Contrato](../plugins/bsc-business/warehouse/Contract.php) y [proyección](../plugins/bsc-business/warehouse/Projector.php). La meta de 20 millones compara **productos netos + entradas netas**. Se toma el total de cada línea tras descuentos. Caja = venta comercial + fletes + impuestos + cargos + variación de anticipos + importes pendientes de asignación.

| Caso en COP | Resultado |
| --- | --- |
| Producto de 150.000 con 30.000 de descuento, dos cupos de 40.000 y flete de 10.000 | 200.000 netos, 210.000 de caja, un pedido, una cesta y dos plazas |
| Devolución parcial de 20.000 al mes siguiente | Resta 20.000 en ese mes. Si falta el desglose, queda por asignar y bloquea cierre |
| Devolución de una plaza | Resta una plaza y su neto. La asistencia no se registra como otra venta |
| Anticipo de 50.000 y saldo de 160.000 | Caja en cada fecha. Se reconoce la venta una vez al completar el pago |
| IVA de 19.000, producto de 120.000 | 139.000 de caja y 120.000 de venta comercial |
| Gratuito, moneda distinta, interno o sin acreditar | Exclusión explícita. Marcar pruebas con `_bsc_dw_internal`. Wompi requiere aprobación que coincida con la transacción |

En pedidos manuales se registra origen, cierre y asistencia. Para showroom, el cierre es presencial. El enlace creado por el módulo de WhatsApp marca chat. Una etiqueta de Instagram no acredita asistencia. `assisted` usa 1 para asistencia, 0 para ausencia declarada y −1 para desconocida. Un pago manual sin origen declarado no se atribuye a WhatsApp.

CSV UTF-8 sin BOM, coma, punto decimal, sin separadores de miles ni datos del pagador. Hasta 10.000 filas. Usar `import --kind=cost` o `--kind=adjustment` igual que para `bank`. Los encabezados exactos y ejemplos sintéticos son los siguientes.

```csv
reference,order_id,part,amount_cop,paid_utc
REF333,88,sale,210000,2026-01-23 12:00:00
```

```csv
sku,valid_from,batch,unit_cost_cop
P1,2026-01-01,L1,50000
```

```csv
event_key,freight_cop,packing_cop,commission_cop,service_cop,workshop_cost_cop,recovered_cop
88:sale,11000,2000,3500.01,1000,15000,0
```

- Propuesta por confirmar con Finanzas para transferencias. Exigir crédito de extracto bancario autorizado, referencia única, fecha UTC e importe coincidente. `part` admite `sale`, `regular`, `item-ID_DE_LINEA` y `final`. Se conserva la referencia resumida con SHA-256. Nunca adjuntar capturas. Una corrección requiere `--correct` y revisión. Una referencia no se reasigna a otro pedido.
- `P1` identifica producto 1, `P1-V2` una variación de Woo y `P1-Bclave` una variante BSC. Se aplica la última vigencia cargada para esa referencia al día de venta, con respaldo del libro anterior si falta. Una vigencia admite un lote por SKU y fecha. Contrastar diez operaciones, incluidos kits, antes de aceptar el criterio. El flete cobrado se suma para calcular contribución y el pagado se resta. Los gastos comunes se reparten por línea, residuo por ID ascendente. El costo de taller se reparte entre líneas de entrada. El recuperado solo se reconoce por dato explícito en `88:refund-ID`. Sin costos suficientes la contribución queda pendiente. La pauta corresponde a otra fase.
- `stock` toma la primera observación diaria. El stock ya descuenta las reservas. Guarda disponibilidad por sede, encargos y vistas. El filtro `bsc_dw_inventory_signals` acepta agregados por referencia con `unavailable_requests`, `views`, `batch` y `expiry`. Sin fuente los valores quedan nulos. `unavailable_requests` sale del registro de intentos web rechazados por falta de stock de AUT-02 (`bsc_stock_failed_log_v1`), que guarda solo referencia, día y conteo. Antes del primer día registrado queda nulo; desde ese día, una referencia sin intentos vale cero. Cuenta intentos, no personas, y no incluye faltantes de showroom. No se reconstruyen días pasados ni se copian chats.

## Programación y alertas

Instalar una copia de [bsc-dw-cron.sh](../tools/bsc-dw-cron.sh) fuera de la raíz pública, bajo la cuenta de carga, con `wp`, GNU date y `flock` en el PATH. Configurar `BSC_DW_WP_PATH` y `BSC_DW_WP_USER` mediante el servicio, junto con el entorno de carga. Este ejemplo supone cron en hora de Bogotá y directorios privados existentes. Verificar la zona del programador, la zona del script solo afecta al cálculo de fechas. Evitar cruces con el informe anterior de las 03:15.

```cron
5,20,35,50 0-1,4-22 * * * flock -n /var/lock/bsc-dw.job sh /opt/bsc/bsc-dw-cron.sh sync
55 23 * * * flock -n /var/lock/bsc-dw.job sh /opt/bsc/bsc-dw-cron.sh stock
10 2 2-31 * * flock -n /var/lock/bsc-dw.job sh /opt/bsc/bsc-dw-cron.sh nightly
10 2 1 * * flock -n /var/lock/bsc-dw.job sh /opt/bsc/bsc-dw-cron.sh monthly
10 6 * * * sh /opt/bsc/bsc-dw-cron.sh status
```

El trabajo nocturno relee 90 días y el mensual toda la cobertura. Ambos publican solo después de cargar. El control consulta fecha de publicación, stock, último lote y cola de correcciones. Configurar el monitor del servidor para alertar por código distinto de cero o ausencia del control diario. Revisar también `pub.issues` y los costos faltantes. No enviar el resultado de `export` al monitor. Ensayar un fallo, comprobar que persiste el último corte válido, ejecutar `resume` si hay cursor inconcluso y repetir sincronización, publicación y control.

## Privacidad, respaldo y recuperación

| Fuente y finalidad | Información mínima | Acceso y conservación a aprobar |
| --- | --- | --- |
| Woo, Wompi y transferencias para conciliar | ID de pedido, línea, pago por parte, fecha, canal y montos. Sin nombre, teléfono, correo o comprobante | Operador CLI. Aprobar plazo antes de usar datos reales |
| Costos y existencias para margen y compras | Referencia, vigencia, importe, sede, reserva, conteos y lote | Finanzas y operación. Revisar vigencias y retención de respaldos |
| Panel comercial | Solo cierres diarios y cobertura | Lector financiero con permisos de administrador de informes |
| Derechos y supresión | Tokens por pedido, sin contenido de chat | Responsable de privacidad. Conservar registro independiente mientras se pueda restaurar o releer el origen |

1. Registrar aprobación por fuente y validar permisos de servidor. El chat permanece fuera de este flujo. Para exportar, resolver pedidos en Woo tras validar al solicitante. Usar `wp --user="$BSC_DW_WP_USER" bsc-dw export --order=88` solo hacia un destino privado. Los IDs de prueba deben sustituirse por pedidos autorizados. No se exponen rutas REST.
2. Para una baja autorizada, ejecutar `forget --order=88 --apply`. Se elimina detalle del DW, se conservan totales por día y medio y se evita la recarga desde Woo. No elimina el pedido de origen. `retention` simula lotes de hasta 500 pedidos cuyos movimientos son antiguos y pertenecen a meses cerrados. `retention --apply` los procesa. Revisar aparte exclusiones, soportes y órdenes sin movimientos. La supresión impide procesar eventos posteriores de ese pedido. Resolver excepciones financieras antes de ejecutar.
3. Hacer respaldo cifrado externo del DW, verificar su integridad y guardar por separado la clave y el registro vigente `bsc_dw_erasure_v1` de WordPress. La copia de la opción y la clave deben mantenerse al día tras las bajas. No restaurar una versión antigua de ambos registros a la vez. Si falta el registro actualizado, mantener aislada la copia. No rotar la clave sin migrar también los tokens.
4. Restaurar mensualmente en una **base vacía y aislada** con cuenta de restauración dedicada, con cron y lector apagados. Para ensayar sin archivos planos se puede usar una canalización con dos perfiles privados de cliente MySQL. El siguiente ejemplo requiere Bash y que el destino ya exista vacío.

```bash
set -o pipefail
mysqldump --defaults-extra-file="$PRIVATE/backup.cnf" --single-transaction --no-tablespaces bsc_dw_stage |
  mysql --defaults-extra-file="$PRIVATE/restore.cnf" bsc_dw_restore
```

5. Apuntar el proceso aislado a `bsc_dw_restore` con su propio escritor y copia actual del registro de bajas. Comparar conteos, fechas, movimientos por medio y totales publicados con el origen. Ejecutar `restore-check --apply`, comprobar que el detalle retirado sigue ausente y repetir `check` antes de abrir el lector. Documentar tiempo, discrepancias y responsable de la prueba. Si hay una divergencia, mantener el último corte verificado y la copia aislada.
6. Para apagar, pausar el cron y retirar `BSC_DW_ENABLED` de web y CLI. Conservar datos hasta resolver la incidencia y aplicar la política de retención. Desplegar por el flujo de [DEPLOYMENT.md](../DEPLOYMENT.md) solo después de revisión.

## Medio declarado y lista de pendientes (DW-05)

En pedidos manuales también se puede declarar el medio (efectivo, transferencia o tarjeta) si WooCommerce no tiene pasarela, es decir, vacía u «Otro». Una pasarela registrada prevalece y la transferencia declarada sigue exigiendo el extracto.

```sh
wp --user="$BSC_DW_WP_USER" bsc-dw pending
wp --user="$BSC_DW_WP_USER" bsc-dw pending --month=2026-01
```

El comando solo lee. Devuelve `orders` (pedidos sin pago conciliado) y `credits` (abonos sin movimiento), con importes en centésimas de COP y sin referencias. **Una lista vacía solo indica que no hay pendientes si `covered` es `true`.** `coverage` da el primer y último día completo cargados. Sin `--month`, la respuesta se limita a ese rango.

| `reason` cuando `covered` es `false` | Qué hacer |
| --- | --- |
| `carga_incompleta` | Ejecutar la carga inicial o `resume --apply`. `coverage` queda nulo |
| `reconstruir_tras_importacion` | Ejecutar `rebuild --apply` tras importar un CSV. `coverage` queda nulo |
| `cobertura_incompleta` | El mes pedido no está entero en `coverage`. Ampliar la carga o esperar a que el mes termine |

Con una carga o publicación en curso responde `lote_en_curso`. En una copia restaurada, ejecutar antes `restore-check --apply`: este comando no comprueba las bajas reaplicadas.
