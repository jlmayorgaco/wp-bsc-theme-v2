# Plan de ejecución de Chat BSC

[Retomar en Claude](../CLAUDE.md) · [Qué cambió tras la auditoría](ENTREGA.md) · [Producto y criterios de salida](ROADMAP-PRODUCCION.md) · [Índice de fichas](INDICE.md)

## Cómo elegir trabajo

Desde la raíz del tema en `MVP2`. Estos comandos solo consultan el tablero.

```powershell
$tablero = 'docs/chat-bsc/plan/tablero.cjs'
node $tablero check
node $tablero resumen
node $tablero hitos
node $tablero next --objetivo=SIM03
node $tablero brief SIM01
node $tablero next --objetivo=FIN01 --limit=4
```

La [primera entrega visible](SIMULACION.md) es poder alternar Tienda y Datos demo sin mezclar datos. Desarrollar primero el aislamiento. Al corte se pueden iniciar SIM01, SEC01, SUP01 y MSG01 sin solapar sus rutas. Confirmarlo con el tablero en cada sesión. **La reserva no se hace con `brief`**. Ver [instrucciones para repartir y revisar](AGENTES.md).

| Hito | Resultado | Control |
|---|---|---|
| R0 | Atención, permisos, coherencia de mensajes, instalación e interfaz | [Contrato de interacción](INTERFAZ.md) |
| R1 | Datos ficticios, venta verificable, cobro y recuperación | [Simulación](SIMULACION.md) |
| R2 | Canales, IA, soporte humano y operación | [Canales](CANALES.md) · [Asistente](ASISTENTE.md) |
| R3 | Despacho, talleres, perfil, fidelización, campañas y analítica | [Recorridos y decisiones](ROADMAP-PRODUCCION.md) |
| R4 | [FIN01](tickets/FIN01.md) acredita el producto local. Staging y ensayos con proveedores requieren autorización aparte | [Pruebas por rol](PRUEBAS-ADVERSARIALES.md) · [Calidad](CALIDAD.md) |
| R5 | Piloto progresivo y [FIN02](tickets/FIN02.md) con aceptación de los canales y funciones | [Condiciones de entrega](ENTREGA.md) |

## Fuentes y mantenimiento

- [backlog.json](backlog.json) describe dependencias, ámbito, agente, pruebas y riesgos. Las [fichas individuales](tickets/) son las instrucciones ejecutables. Mantener sincronizados índice, fila del roadmap, archivos propios y entradas de cada ficha. El orden R organiza el trabajo. `wave` indica la profundidad del grafo.
- [estado.json](estado.json) conserva cierres revisados. El tablero suma el registro del Git común de la copia. `resumen` presenta recuentos actuales. H0–H8 son antecedentes. Las cifras de un ensayo anterior no cierran R.
- [Panel](PANEL.md) y [arquitectura de la aplicación](APP.md) distinguen la base de los cambios pendientes. [Evidencia](../evidencia/README.md) registra resultados. [Histórico](../historico/README.md) conserva propuestas y diagnósticos previos sin gobernar las entregas.
