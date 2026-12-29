# Presión local en memoria

Desde la raíz del tema, ejecutar con PHP 8.2

```powershell
php plugins/bsc-chat/tests/performance/concurrency-memory.php
```

El ensayo usa IngestBatch y Worker reales con almacenes en memoria y fibras cooperativas. El perfil de 30 representa 30 clientes diarios con seis trabajadores activos como escenario concentrado. El perfil de ráfaga simula 120 clientes con doce trabajadores. Cada cliente produce un evento y un trabajo sintético. Se repite el lote de entrada y se intenta reclamar trabajos activos desde un competidor. Se inyectan fallos antes del transporte, rechazos inequívocos por tasa y tiempos agotados ambiguos después de iniciar transporte.

La prueba exige un evento único por cliente, una aceptación como máximo por trabajo, reintentos finitos y estado incierto sin reenvío para el timeout ambiguo. Si falla una comprobación, el proceso termina con error.

Una ejecución local observó los siguientes resultados

| Clientes | Trabajadores | Aceptados | Inciertos | Reintentos | Tiempo total | p95 primer intento |
|---|---|---|---|---|---|---|
| 30 | 6 | 28 | 2 | 8 | 0,885 ms | 0,043 ms |
| 120 | 12 | 112 | 8 | 33 | 3,420 ms | 0,374 ms |

Memoria máxima asignada 2 MiB en ambos perfiles. Los tiempos cambian entre ejecuciones. Las fibras intercalan operaciones en un proceso y el proveedor no espera tiempo real. Las cifras describen únicamente el coste del doble en memoria. No miden capacidad de producción, latencia de Meta, contención SQL, procesamiento de conversaciones, persistencia ni recuperación tras caída de proceso. Para medir esos aspectos está el piloto QA04 con MySQL desechable descrito en protocol.md.
