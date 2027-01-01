# OPS-03 · Siguiente escalón de ventas (#197)

**Estado:** parcial. Hoja de cálculo preparada. Bloqueado por la decisión de Dirección y por BI-04, CAP-05, RET-02 y OPS-01.

## Uso

```sh
php plugins/bsc-business/growth-review.php --template > /ruta/privada/revision.json
php plugins/bsc-business/growth-review.php --input /ruta/privada/revision.json [--json]
```

Importes en pesos enteros. Un dato ausente o `null` sale como «Sin dato». Los totales exigen `channels_complete: true` y todas las cifras de los canales declarados. Semanal y mensual usan el acumulado desde el día 1, sin prorratear. No se exige canal de chat.

## Criterios

| Criterio | Prueba en `tests/lote-15-local.php` | Estado |
| --- | --- | --- |
| Datos faltantes sin cifra inventada ni recomendación | Entrada vacía, parcial y sin cobertura | superado en local |
| Brecha, devoluciones, aforo, rotación, capital, equipo y canales | Fixture sintético | superado en local |
| Acta con decisión, cifra, propietario y fecha en blanco | Salida de texto y JSON | superado en local |
| Autonomía completa y FIN02 aparte | Líneas en blanco separadas | superado en local |
| Plantilla, JSON inválido y códigos de salida de la línea de comandos | `bsc_growth_cli()`, en subproceso si hay `proc_open` y en el mismo proceso si no | pendiente de ejecución |
| Arranque del archivo como programa y código de salida del proceso | Solo con `proc_open` | sin verificar |

«Superado en local» se refiere a lo informado por el lanzador en revisiones anteriores, con `php tests/lote-15-local.php`.

El PHP del lanzador no tiene `proc_open` y `tempnam()` le devolvió `false`. Sin temporal, la prueba usa un archivo en memoria con las mismas aserciones; la lectura desde disco queda sin comprobar. La prueba indica ambos límites con `SIN VERIFICAR`. Para cubrir el arranque desde una terminal:

```sh
php plugins/bsc-business/growth-review.php --template   # JSON, código 0
php plugins/bsc-business/growth-review.php              # línea «Uso:», código 1
```

## Por confirmar con Dirección

- Definición de cada entrada: venta neta, contribución, aforo (hoy cupos de taller vendidos sobre ofrecidos), rotación (costo vendido sobre inventario promedio del periodo), capital de trabajo y costo de equipo.
- Fuente y responsable de cada cifra. La hoja no lee el almacén ni la tienda.
- Acta firmada: continuar, repetir o frenar.

## Reversión

Borrar `plugins/bsc-business/growth-review.php` y sus pruebas. No lo carga el sitio ni guarda datos.
