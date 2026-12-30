# Repartir una ficha a Luna, Haiku o Sonnet

El coordinador usa `MVP2`. `MVP1` es histórico y `main` sigue [el proceso de publicación](../../../DEPLOYMENT.md). Solo se admite paralelismo sobre una base íntegra. Para aislar cambios usar `git worktree add --detach ../bsc-chat-ID SHA` en ruta nueva, sin crear ramas. Los cambios locales no viajan en un worktree nuevo. Confirmar que contiene la ficha y sus dependencias antes de delegar. Usar base y cola desechables por trabajador o serializar la prueba. No modificar el sitio con pedidos reales.

## Reparto

La recomendación de modelo orienta coste y riesgo. Haiku puede abordar controles visuales y verificaciones pequeñas. Luna cubre estados, componentes y casos de uso delimitados. Sonnet se recomienda al cruzar permisos, dinero, persistencia o red. Un agente económico puede preparar una regresión de riesgo con revisión especializada. La reserva identifica a una persona o ejecución concreta, no a un modelo.

```powershell
$tablero = 'docs/chat-bsc/plan/tablero.cjs'
node $tablero check
node $tablero resumen
node $tablero hitos
node $tablero next --objetivo=SIM03
node $tablero next --limit=4
node $tablero json --agent=Luna --limit=2
node $tablero show MSG01
node $tablero brief MSG01
```

Usar `--objetivo=ID` con `next` o `json` para limitar el reparto a la ficha elegida y sus predecesoras. Conserva las reservas, bloqueos y exclusiones externas. Es un filtro de consulta. Si la meta ya se cerró, verificar con `status` y elegir la siguiente.

Con `brief ID` se obtiene un encargo JSON listo para el ejecutor con alias, estado, dependencias, archivos existentes, rutas previstas, pruebas de regresión y especificación completa. Completar el SHA de la base. El comando es de lectura y no reserva la tarea.

El coordinador elige **una sola tanda compatible**. Las selecciones por modelo son alternativas, pueden competir por el mismo archivo. Volver a consultar tras cada reserva. Ejemplo de ciclo, ejecutar cada paso solo cuando corresponda.

```powershell
node $tablero claim MSG01 luna-01
node $tablero review MSG01 luna-01 docs/chat-bsc/evidencia/aceptacion/MSG01.md
node $tablero done MSG01 revisor-02 referencia-integrada
```

- `claim` verifica dependencias, exclusividad de archivos y directorios y reserva compartida en el directorio común de Git. `release ID alias` libera la tarea propia si hay bloqueo. No simular cierres ni editar el registro a mano.
- `review` mantiene la reserva. Un revisor distinto verifica la evidencia, repite pruebas y, después de integrar, usa `done` con una referencia real. El comando registra una decisión humana. No verifica por sí solo la calidad de la evidencia.
- `status` muestra bloqueo o propietario. `export` devuelve únicamente cierres para actualizar `estado.json` después de revisión en UTF-8. Una copia nueva arranca desde esa instantánea. No compartir reservas efímeras ni sobrescribir otros cierres.
- `--external` solo sirve para listar o reservar ensayos previamente autorizados. No concede permisos de proveedor ni autorización para enviar mensajes, gastar, publicar o despachar. Por defecto el grafo termina en FIN01 sin cuentas externas.
- `wave` indica profundidad mínima. Una colisión de rutas divide la ola en tandas. Si se descubre un contrato o archivo compartido adicional, detener ese cambio, acordar nueva reserva y actualizar ficha, índice y JSON antes de continuar. El coordinador entrega y comprueba los compilados, hashes, mapas y textos generados del lote una vez. Los ejecutores pueden reconstruir en su copia aislada para probar.

## Mensaje para quien implementa

> Toma únicamente {ID} en la base {SHA} con alias {ALIAS}. Lee docs/chat-bsc/CLAUDE.md, la ficha completa, sus entradas y el código vigente. Sigue el contrato de CANALES.md, ASISTENTE.md o SIMULACION.md que aplique. Contrasta primero el fallo con un ejemplo reproducible. Si ya funciona, añade la cobertura ausente y evita reescribirlo. Limita el diff a las rutas propias. Conserva los contratos existentes, PHP como autoridad y wp-admin con su menú. Usa datos inventados y dobles de red. No publiques, no borres cambios ajenos ni cambies ramas. Ejecuta los criterios positivos, adversos y de recuperación. Entrega evidencia mínima saneada, comandos y resultados, riesgos y reversión. Informa qué no pudiste comprobar. Pasa a revisión sin cerrar.

## Mensaje para quien revisa

> Reproduce {ID} sin depender de la descripción del ejecutor. Verifica el diff y el caso límite opuesto. Para UI prueba menú nativo, móvil, teclado, errores, cambios de hilo y rol. Para negocio repite el evento, invierte el orden y revoca autorización. Para proveedores sustituye la red y comprueba cero efectos indebidos. Revisa que la ruta registrada invoque el proceso correcto y que ningún precio, permiso o pago provenga de la IA. Registra aceptado o cambios concretos con su reproducción. No cierres si falta una dependencia o una prueba obligatoria.

Consultar [calidad](CALIDAD.md), [simulación](SIMULACION.md) y [resultados por rol](PRUEBAS-ADVERSARIALES.md). El trabajo es por ficha, sin encargar a un agente económico la fase completa.
