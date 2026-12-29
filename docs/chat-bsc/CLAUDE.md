# Continuar Chat BSC con Claude Code

Empieza por el [estado de la práctica y las verificaciones pendientes](evidencia/aceptacion/CIERRE-PRACTICA.md). La integración real de IA10 ya consumió una consulta en local. Repite las pruebas ordinarias con dobles y conserva la clave en el archivo privado externo al tema.

[Venta integral P0–P4](plan/VENTA-INTEGRAL.md) · [Pruebas y pendientes de WhatsApp](evidencia/aceptacion/VENTA-INTEGRAL.md)

Leer primero [la verificación de salida](operacion/preflight-salida.md) y repetir `php plugins/bsc-chat/tests/mocks.php`. La [revisión operativa](evidencia/aceptacion/REVISION-OPERATIVA.md) distingue los ensayos locales de las validaciones externas.

Trabaja en la raíz del tema `wp-bsc-theme-v2`. Lee [AGENTS.md](../../AGENTS.md) y comprueba la rama. El trabajo habitual va en `MVP2`. `MVP1` es histórico y `main` sigue [DEPLOYMENT.md](../../DEPLOYMENT.md). No crear ramas auxiliares. El aislamiento en paralelo usa worktrees con HEAD separado, solo después de comprobar que la base contiene los cambios necesarios.

## Demo integrada en MVP2

Primero revisa [el estado operativo del chat web](operacion/chat-web.md). En LocalWP ya se aplicaron los descriptores 026 y 027 y hay una tarea local por minuto. Comprueba `wp bsc-chat status --check` antes de tocar tablas. Mantén la demo separada de la tienda. La práctica puede repetir una orden tras un error de pasarela solo con el mismo `event_id`, versión y cuerpo.

Antes de volver a implementar el selector, recorre [la práctica en WordPress](PROBAR-LOCAL.md). Ya existen la entrada visible y la práctica guiada de SIM03–06 en el árbol de trabajo. El tablero diferencia implementación de aceptación. Revisa los criterios que quedan, especialmente la paridad de la historia sintética con los procesos comerciales, y respeta las reservas ajenas. Las pruebas con WordPress mínimo y tienda simulada están en `tests/e2e/smoke/bsc-chat-sim03.spec.js`, `bsc-chat-sim04.spec.js` y `bsc-chat-sim09.spec.js`. La prueba PHP de los roles, versiones y reintentos se ejecuta con `php plugins/bsc-chat/tests/run.php SIM04`. Para Meta consulta [la activación supervisada](META-ACTIVACION.md).

## Primeros cinco minutos

```powershell
git branch --show-current
git rev-parse --short HEAD
git status --short --untracked-files=normal
$tablero = 'docs/chat-bsc/plan/tablero.cjs'
node $tablero check
node $tablero resumen
node $tablero next --objetivo=SIM05
node $tablero brief SIM05
```

1. **Protege la base.** La entrega de venta integral se verificó sobre `2e98cb7` con cambios de interfaz, código, planes, pruebas y archivos nuevos sin confirmar. Comprobar expresamente `plugins/bsc-chat/app/src/shell/InboxControls.jsx`, `sass/plugins/bsc-chat/assets/css/_workspace.scss`, el código que los importa, mapas, capturas y todas las fichas. `git diff` no incluye los archivos nuevos. No descartar el trabajo de otras personas. Una copia creada solo desde el último commit podría perderlo.
2. **Lee por orden.** [Entrega y decisiones sobre la auditoría](plan/ENTREGA.md) → [interfaz](plan/INTERFAZ.md) y [galería](DESIGN.md) → [reglas de agentes](plan/AGENTES.md) y [calidad](plan/CALIDAD.md). Usa el [plan completo](plan/ROADMAP-PRODUCCION.md) para el alcance y el [índice](plan/INDICE.md) para localizar fichas. Los textos en `historico/` son antecedentes.
3. **Reproduce la demo antes de planificar.** Lee [la evidencia integrada](evidencia/aceptacion/DEMO-INTEGRADA.md) y coteja con el tablero. Si no hay fichas locales libres, revisa los criterios pendientes de las que sigan en revisión sin apropiarte de reservas ajenas. Prioriza bloqueos de seguridad, atención y venta. No vuelvas a abrir las H por una captura antigua.
4. **Ejecuta de una en una o en tandas compatibles.** Reserva con alias único, reproduce primero, implementa, prueba el flujo real de entrada a efecto con dobles, documenta y pasa a revisión. Si ya funciona, completa la prueba ausente. No declares éxito por una clase aislada. Si se requieren archivos adicionales actualiza el alcance antes de repartir. Cierra solo con otra revisión y evidencia integrada.
5. **Sigue hasta FIN01.** Usa `node $tablero next --objetivo=FIN01 --limit=4` tras cada tanda. Ante un bloqueo avanza otra rama disponible. Al terminar los ensayos locales lista lo que falta para FIN02, separado por autorización, titular y riesgo. El plan por sí solo no autoriza usar secretos, gastar, enviar mensajes, alterar la tienda real, migrar números, publicar o desplegar.

## Decisiones que conservar

- PHP en el tema y WooCommerce como autoridad. WordPress aporta React y el cliente REST. Node se utiliza para desarrollo y pruebas. La interfaz conserva menú, barra y avisos nativos, banda rosa, Secciones a la derecha, navegación sin recarga, foco, controles accesibles y borradores por hilo. Revisar [APP](plan/APP.md) antes de tocar el montaje.
- La [demo integrada](plan/SIMULACION.md) debe cubrir las ocho áreas con una fuente aislada por sesión. El simulador HTML, el campo de pruebas y el script CLI cumplen funciones distintas. Ninguno prueba ese aislamiento.
- [Web, WhatsApp e Instagram](plan/CANALES.md) entran en el producto. Empezar supervisado por cuenta. Sin ventana o permiso verificables bloquear la salida dependiente. La prioridad es no perder, mezclar, borrar indebidamente ni duplicar mensajes.
- [DeepSeek, límites y adjuntos](plan/ASISTENTE.md) incluyen texto, notas de voz, reconocimiento de producto y OCR. Una imagen o el modelo nunca confirman pagos ni cambian permisos. Ante fallo, continuar con atención humana.
- Cubrir el ciclo comercial, privacidad, seguimiento, talleres, campañas y analítica. La lista de unas 35 fichas del informe se descartó porque dejaba fuera capacidades solicitadas. No convertir cifras históricas en evidencia actual.

## Entrega al siguiente turno

Informar del SHA y estado local, fichas reservadas y en revisión, pruebas y fallos reproducibles, archivos nuevos, decisiones pendientes de BSC, posible reversión y próxima ficha libre. Una reserva en `.git` no se comparte entre clones. No mover una reserva ajena ni editar `estado.json` para fingir avance.

## Encargo para pegar en Claude Code

> Lee AGENTS.md y docs/chat-bsc/CLAUDE.md. Coordina y ejecuta el plan completo en MVP2. Conserva los cambios locales y la interfaz integrada de Conversaciones en las ocho secciones. Reproduce la demo, comprueba el tablero y revisa los bloqueos críticos de atención y venta. Continúa por tandas hasta FIN01 con pruebas reales de integración en un entorno desechable, proveedores falsos, revisión independiente y evidencia por ficha. Incluye Web, WhatsApp, Instagram, demo, DeepSeek, fotos, OCR, voz, campañas y posventa. No recortes el alcance. Prepara FIN02 y separa los ensayos que necesitan autorización. No actives canales reales, uses credenciales, gastes, envíes, publiques ni despliegues sin autorización específica. Al cerrar cada tanda actualiza el estado revisado e indica el siguiente paso.
