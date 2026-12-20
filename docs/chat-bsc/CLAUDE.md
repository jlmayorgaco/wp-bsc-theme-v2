# Continuar Chat BSC con Claude Code

Trabaja en la raíz del tema `wp-bsc-theme-v2`. Lee [AGENTS.md](../../AGENTS.md) y comprueba la rama. El trabajo habitual va en `MVP2`. `MVP1` es histórico y `main` sigue [DEPLOYMENT.md](../../DEPLOYMENT.md). No crear ramas auxiliares. El aislamiento en paralelo usa worktrees con HEAD separado, solo después de comprobar que la base contiene los cambios necesarios.

## Primeros cinco minutos

```powershell
git branch --show-current
git rev-parse --short HEAD
git status --short --untracked-files=normal
$tablero = 'docs/chat-bsc/plan/tablero.cjs'
node $tablero check
node $tablero resumen
node $tablero next --objetivo=SIM03
node $tablero brief SIM01
```

1. **Protege la base.** En este corte había cambios de interfaz, código, planes, pruebas y archivos nuevos sin confirmar sobre `85139b1`. Comprobar expresamente `plugins/bsc-chat/app/src/shell/InboxControls.jsx`, `sass/plugins/bsc-chat/assets/css/_workspace.scss`, el código que los importa, mapas, capturas y todas las fichas. `git diff` no incluye los archivos nuevos. No descartar el trabajo de otras personas. Una copia creada solo desde el último commit podría perderlo.
2. **Lee por orden.** [Entrega y decisiones sobre la auditoría](plan/ENTREGA.md) → [interfaz](plan/INTERFAZ.md) y [galería](DESIGN.md) → [reglas de agentes](plan/AGENTES.md) y [calidad](plan/CALIDAD.md). Usa el [plan completo](plan/ROADMAP-PRODUCCION.md) para el alcance y el [índice](plan/INDICE.md) para localizar fichas. Los textos en `historico/` son antecedentes.
3. **Empieza por SIM01 si aparece libre.** Define el aislamiento de la demo antes del selector visual. Sigue con las ramas del grafo que desbloquean SIM03. Para avanzar en paralelo, el filtro `--objetivo=SIM03` devuelve predecesores compatibles. Atiende también los bloqueos de seguridad y venta que indique `next`. Si ya está en marcha una ficha, respeta a su titular. No vuelvas a abrir las H por una captura antigua.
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

> Lee AGENTS.md y docs/chat-bsc/CLAUDE.md. Coordina y ejecuta el plan completo en MVP2. Conserva los cambios locales y la interfaz integrada de Conversaciones en las ocho secciones. Comprueba el tablero, empieza por SIM01 si está libre y avanza las dependencias de SIM03 y los bloqueos críticos de atención y venta. Continúa por tandas hasta FIN01 con pruebas reales de integración en un entorno desechable, proveedores falsos, revisión independiente y evidencia por ficha. Incluye Web, WhatsApp, Instagram, demo, DeepSeek, fotos, OCR, voz, campañas y posventa. No recortes el alcance. Prepara FIN02 y separa los ensayos que necesitan autorización. No actives canales reales, uses credenciales, gastes, envíes, publiques ni despliegues sin autorización específica. Al cerrar cada tanda actualiza el estado revisado e indica el siguiente paso.
