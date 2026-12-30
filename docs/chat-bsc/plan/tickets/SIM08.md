# SIM08 · Generar una tienda ficticia coherente y reproducible

R1 · Venta y práctica · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Luna. Implementación y revisión independientes. [Contrato asociado](../SIMULACION.md) · [Reglas del tablero](../AGENTES.md) · [Calidad](../CALIDAD.md)

## Resultado y alcance

Preparar dos tamaños de datos, uno mínimo para regresiones y otro de exhibición con 50 perfiles ficticios y seis meses relativos al reloj de Bogotá. No copiar ni anonimizar registros de producción.

## Entradas

- [SIM01](SIM01.md) Aislar un mundo de ensayo por ejecución
- [F02](F02.md) Banco de pruebas aislado y reloj controlable
- [MVP01](MVP01.md) Cierre del MVP simulado en local

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Simulation/SeedShop.php`
- `plugins/bsc-chat/src/Infrastructure/Simulation/ScenarioData.php`
- `plugins/bsc-chat/tests/fixtures/simulation/seed-42.json`
- `plugins/bsc-chat/tests/integration/SIM08.php`
- `docs/chat-bsc/evidencia/aceptacion/SIM08.md`

Revisar los equivalentes existentes antes de crear archivos. Si cambia el alcance, coordinar la reserva primero. No editar los compilados a mano.

## Referencias de implementación y pruebas de base

Repetir estas pruebas antes y después con datos ficticios, desde la raíz del tema.

- `bash tools/chat-test.sh F02`
- `bash tools/chat-test.sh MVP01`

## Secuencia de trabajo

1. Crear IDs opacos por ejecución y referencias cruzadas de perfiles, canales, hilos, equipo, precios COP, variantes, stock, pedidos y devoluciones.
2. Generar conversaciones de Web, WhatsApp e Instagram, dos homónimas, notas, audios y pantallazos sintéticos locales. Incluir pausa, espera larga, pago pendiente, carrito, baja y entrega.
3. Derivar gasto, campañas, talleres, cohortes y ventas de esos mismos eventos. Entregar a SIM09 una proyección de cada sección y totales esperados de una compra y su devolución.

## Criterios de aceptación

- [ ] Semilla 42 y mismo reloj producen el mismo contenido comercial. Dos ejecuciones conservan identificadores de aislamiento distintos.
- [ ] El total por moneda, el neto y la cola se reconcilian con el detalle. Un período vacío y una métrica oculta se distinguen de cero.
- [ ] Reiniciar con un acuse pendiente no lo incorpora a la nueva generación. Cero lecturas de clientes, catálogo, imágenes remotas y pedidos reales.

## Verificación y entrega

Crear las pruebas de la ficha en el mismo cambio. Mantener el tráfico externo bloqueado. Usar una base desechable para las pruebas de persistencia.

- `bash tools/chat-test.sh SIM08`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Registrar en `docs/chat-bsc/evidencia/aceptacion/SIM08.md` la base, comandos, comparativa, resultados, límites y reversión. Entregar a [SIM09](SIM09.md). Solicitar revisión sin cerrar la propia ficha.
