# SIM07 · Evidencia de aceptación

Ciclo de vida de una población sintética con y sin automatizaciones, comparado con grupo de control. Base `f289cc1` (rama `MVP2`). Modelo `LifecycleScenario::VERSION = 1`. Todo es ficticio: 800 claves seudónimas (`p0001`…), sin nombres, teléfonos ni correos; catálogo «Lab Ficticio» de SIM08.

## Qué cambió

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Infrastructure/Simulation/LifecycleScenario.php` (nuevo) | Recorre día a día, con reloj virtual, primera compra → aviso de reposición → carrito abandonado y recuperación → reactivación → cumpleaños → entrega con guía (mensaje de servicio) → reembolso → baja o pérdida. Dos mundos con los mismos números aleatorios: `experiment` (automatizaciones encendidas salvo para el control) y `counterfactual` (sin automatizaciones). Compara recompra, ingreso neto, mensajes por persona, bajas y pérdidas con intervalo del 95 % y efecto verdadero. |
| `plugins/bsc-chat/tests/integration/SIM07.php` (nuevo) | 8 442 comprobaciones: reproducibilidad, cuadre, control, árbitro, primer mes, intervalos, privacidad y cero efectos externos. |
| `tools/bsc-lifecycle-simulation.php` (nuevo) | Genera el informe Markdown o el JSON canónico desde estado limpio. Sin WordPress, base, red ni proveedores. |

Piezas reutilizadas sin copiarlas: `Run::draw()` (azar con semilla, SIM01/SIM08), `World` (reloj, libro de pedidos, pasarela ficticia y red denegada de SIM01), `SeedShop::practice_offers()` (catálogo y precios de SIM08), `ScenarioData` (envío gratis y tarifa), `ReplenishmentClock::runout()` y `lead_days()` (cuándo se acaba lo comprado y cuándo avisar), `ArbitrateSend` + `FrequencyCap` (exclusión, prioridad entre orígenes, tope 1 por 7 días y horas de silencio) y `ControlGroup` (reparto estable por persona de MKT10). No se tocaron métricas de BI-01, BI-05 (PR #421), VT17 ni RET-03.

## Cómo se reproduce

```
php tools/bsc-lifecycle-simulation.php                  # semilla 20270104, 800 personas, 6 meses, control 20 %
php tools/bsc-lifecycle-simulation.php --seed 7 --people 1200 --months 9 --control-bp 2500
php tools/bsc-lifecycle-simulation.php --json           # resultado completo; huella en content_hash
bash tools/chat-test.sh SIM07
```

Dos ejecuciones con la misma semilla dan los mismos bytes (`content_hash` `6fee3619a993f8df…` dos veces) y la misma bitácora de eventos en el mismo orden. Una ejecución con otra semilla entre ambas no cambia nada: cada mundo tiene sus propios adaptadores y no hay estado compartido.

## Resultado con la semilla 20270104

> **Simulación.** Población sintética, supuestos inventados y reloj virtual. No describe la tienda real.

Semilla 20270104 · 800 personas seudónimas · 6 meses (180 días) desde 2027-01-04T15:00:00Z · control 20,0 % · huella `6fee3619a993f8df`

| Métrica | Tratado | Control | Diferencia | IC 95 % | Efecto verdadero | ¿Lo cubre? |
|---|---:|---:|---:|---|---:|---|
| Recompra (2+ pedidos) | 62,4 % | 49,7 % | 12,7 % | 4,1 % a 21,4 % | 14,0 % | sí |
| Ingreso neto por persona | $186.125 | $155.525 | $30.600 | $12.422 a $48.777 | $25.917 | sí |
| Mensajes promocionales por persona | 2,50 | 0,00 | 2,50 | 2,40 a 2,61 | 2,50 | sí |
| Bajas | 4,4 % | 0,0 % | 4,4 % | 2,8 % a 6,0 % | 4,4 % | sí |
| Perdidas al cierre | 21,8 % | 25,2 % | -3,3 % | -10,8 % a 4,2 % | -5,5 % | sí |

| Grupo | Personas | Pedidos | Con recompra | Ingreso neto | Mensajes | Retenidos (control o apagadas) | Bajas | Perdidas |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Tratado | 641 | 1240 | 400 | $119.306.000 | 1605 | 0 | 28 | 140 |
| Control | 159 | 268 | 79 | $24.728.500 | 0 | 390 | 0 | 40 |
| Tratado sin automatizaciones | 641 | 1058 | 310 | $102.692.900 | 0 | 1614 | 0 | 175 |
| Control sin automatizaciones | 159 | 268 | 79 | $24.728.500 | 0 | 390 | 0 | 40 |

| Mes | Pedidos T | Pedidos C | Neto T | Neto C | Mensajes T | Bajas T | Reembolsos T+C |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 660 | 161 | $64.438.000 | $14.984.400 | 47 | 1 | 25 |
| 2 | 83 | 21 | $6.698.200 | $1.695.400 | 273 | 1 | 8 |
| 3 | 155 | 28 | $14.904.900 | $2.706.600 | 427 | 10 | 11 |
| 4 | 131 | 21 | $12.623.900 | $1.735.800 | 287 | 3 | 9 |
| 5 | 109 | 18 | $10.002.300 | $1.649.000 | 322 | 10 | 7 |
| 6 | 102 | 19 | $10.638.700 | $1.957.300 | 249 | 3 | 2 |

| Origen | Decisión del árbitro | Veces |
|---|---|---:|
| campaign | held:grupo_control | 64 |
| campaign | send:allowed | 231 |
| campaign | skip:excluded:baja | 6 |
| campaign | skip:excluded:compra_reciente | 7 |
| campaign | skip:excluded:sin_permiso | 31 |
| campaign | skip:outranked | 3 |
| campaign | skip:weekly_limit | 25 |
| cart | held:grupo_control | 45 |
| cart | send:allowed | 225 |
| cart | skip:excluded:baja | 10 |
| cart | skip:excluded:sin_permiso | 36 |
| cart | skip:weekly_limit | 49 |
| inactive | held:grupo_control | 99 |
| inactive | send:allowed | 325 |
| inactive | skip:excluded:baja | 10 |
| inactive | skip:excluded:sin_permiso | 60 |
| inactive | skip:outranked | 1 |
| inactive | skip:weekly_limit | 19 |
| replenish | held:grupo_control | 182 |
| replenish | send:allowed | 824 |
| replenish | skip:excluded:baja | 5 |
| replenish | skip:excluded:sin_permiso | 110 |
| replenish | skip:outranked | 5 |
| replenish | skip:weekly_limit | 36 |

Primer mes: 46 personas recibirían al menos un mensaje, 14 quedan retenidas por el grupo de control.
- Excluidas por `excluded:baja`: 1 decisiones
- Excluidas por `excluded:compra_reciente`: 5 decisiones
- Excluidas por `excluded:sin_permiso`: 2 decisiones
- Excluidas por `weekly_limit`: 3 decisiones
- Pedido de muestra 1001 de p0009: total $126.500, guía `SIM-GUIA-1-2c4a56d7`, neto en pasarela $126.500

Cuadre (experimento): cobrado $150.222.000 − reembolsado $6.187.500 = $144.034.500; pasarela ficticia $144.034.500; suma por persona $144.034.500.
Efectos fuera del libro: red 0, Meta 0, IA 0, correo 0, analítica 0.

Advertencias:
- Simulación con población sintética y supuestos inventados: no estima el efecto en la tienda real.
- Intervalos del 95 % por aproximación normal (Welch); con proporciones pequeñas o grupos chicos son poco fiables.
- El efecto verdadero solo existe aquí, porque se conoce el mundo sin automatizaciones. En la tienda no se observa.
- Los ingresos son cobros menos reembolsos de la pasarela ficticia, con envío; no son margen.

Con las semillas 7 y 42 el patrón se repite (recompra +12,1 y +11,2 puntos; ingreso neto +$29.418 y +$23.890 por persona; bajas 4,1 % y 3,1 % en el tratado) y en las tres semillas los cinco intervalos cubren el efecto verdadero.

Lectura: con estos supuestos, las automatizaciones suben la recompra y el ingreso neto a costa de unos 2,5 mensajes promocionales por persona y un 3-4 % de bajas. El intervalo de «perdidas» cruza el cero con esta semilla: con 159 personas en control no alcanza para afirmar ese efecto, aunque exista en el mundo sin automatizaciones. La diferencia tratado − control es lo único que la tienda podría medir; el efecto verdadero solo existe en simulación.

## Criterios

| Criterio | Resultado |
|---|---|
| 1. Recorrer un mes, verificar una plaza, una guía, un pago neto y destinatarios elegibles, con el motivo de cada exclusión | **Parcial.** `month_one` da destinatarios elegibles, retenidos por control y cada exclusión con su motivo (`sin_permiso`, `baja`, `compra_reciente`, `weekly_limit`, `outranked`). Un pedido de muestra trae guía ficticia y pago neto leído de la pasarela. **Pendiente:** recorrerlo sin CLI (vista `Lifecycle.jsx`) y la plaza de taller (TAL05 no se integró). |
| 2. Misma semilla reproduce orden y métricas; reiniciar no altera tienda ni otro ensayo | **Cumplido en PHP.** Bytes, bitácora y huella idénticos; otra semilla da otro mundo; sin WordPress cargado; nada fuera de los adaptadores en memoria. |
| 3. 1366 × 768 y 390 × 844, teclado, recuperación tras error; cero solicitudes a proveedores reales | **Cero solicitudes cumplido** (red 0, Meta 0, IA 0, correo 0, analítica 0 en ambos mundos; el libro y la pasarela ficticios cuadran con los pedidos y reembolsos). **Pendiente:** la parte de interfaz y Playwright, porque no hay vista. |

## Comandos y resultados

```
php -l (LifecycleScenario.php, SIM07.php, bsc-lifecycle-simulation.php)   -> sin errores
bash tools/chat-test.sh SIM07 SIM08 SIM01 SIM02 CON04                      -> Pasaron 5 de 5
bash tools/chat-test.sh F03 ADM20 CAN02 CON01 OPS03 OPS12 SEC02 TAL05 MKT10 OPS05 -> Pasaron 10 de 10
bash tools/chat-test.sh  (suite completa)                                  -> Pasaron 239 de 243; BI09 F01 MKT02 NEG03 fallan igual en origin/MVP2 (f289cc1)
node docs/chat-bsc/plan/tablero.cjs check                                  -> Validación correcta
node tools/check-mojibake.js ; git diff --check                            -> sin hallazgos
```

Prueba de mutación manual: dejar que el control reciba mensajes hace fallar «control retenido sin mensajes ni bajas»; quitar el registro del envío en la historia hace fallar el tope semanal.

## Límites sin verificar

- Los supuestos de comportamiento (probabilidades diarias de compra, efecto de cada mensaje, bajas, reembolsos, duraciones por familia) son inventados y van publicados en `assumptions`. No se calibraron con datos de la tienda y no deben usarse para decidir presupuesto.
- Los ingresos son cobros menos reembolsos, con envío, sin costo de producto ni de canal: no son margen. Conectar con RET-03 exige margen y costo por mensaje.
- Intervalos normales (Welch). Con grupos de menos de 30 personas se advierte y no son interpretables.
- No hay vista en la app (`Lifecycle.jsx`), ni spec de Playwright, ni integración con talleres, ni totales por rol en pantalla.
- La simulación no envía mensajes ni arma textos: cuenta decisiones del árbitro. Consentimiento y bajas se modelan como banderas, no con `ContactPolicy` ni la tabla de consentimientos.

## Reversión

Borrar los tres archivos nuevos. No hay migraciones, opciones, rutas, interruptores ni cambios en módulos existentes.
