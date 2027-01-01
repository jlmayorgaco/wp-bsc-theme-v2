# OPS10 · Escalar por turno, espera y disponibilidad (#230)

Estado: **implementado, con regresiones pendientes**. Base `7c74ea58`. La sesión de implementación no tenía shell y no ejecutó nada.

## Resultados

Informados por el lanzador externo sobre el conjunto de los lotes 9 a 13, sin salida adjunta. Después cambió `Module.php` (estado de la visión en el diagnóstico).

| Control | Observado |
|---|---|
| `OPS10`, sintaxis, tablero, contratos | En verde |
| `QA07` con MySQL temporal | En verde: 112 rutas, sin hallazgos abiertos |
| `ADM11`, `F01`, `OPS07`, `SEC05`, `OPS12` | Pendiente: sin resultado |
| `bsc-chat-ops10.spec.js` | Sin resultado desglosado (el lanzador informa 64 pruebas de Playwright pasadas en total) |

## Criterios y pruebas

| Criterio | Dónde | Prueba prevista |
|---|---|---|
| Pertenencia explícita; sin asignación no hay equipo (QA07-H03) | `src/Admin/TeamMembership.php`, `Module::member` | `OPS10.php`, `QA07.php` |
| Equipos A y B no ven ni reciben hilos ajenos | `Module::member`, `Module::agents`, `TeamPolicy` | `OPS10.php` |
| Dos asignaciones concurrentes dejan un dueño | `AutoAssign` (versión del hilo) | `OPS10.php` |
| Viernes, festivo y primer turno: espera hábil y total | `src/Domain/Inbox/BusinessHours.php`, `AutoAssign::roster`, `Team.jsx` | `OPS10.php`, `bsc-chat-ops10.spec.js` |
| Sin equipo: pendiente, sin bot, sin avisos repetidos | `AutoAssign`, `Conversation::accepts_bot_reply` | `OPS10.php` |
| La baja retira el acceso aunque el alta usara la clave sin prefijo | `TeamMembership::assign` | `OPS10.php` |
| Siembra pendiente: aviso, salud crítica y dispositivos conservados | `TeamMembership::pending`, `InstallCommand`, `Module::forget_revoked_accounts` | `OPS10.php` |
| Tomar el caso cancela el aviso | `AutoAssign::warn` relee el hilo | `OPS10.php` |
| Sin supervisora, el aviso se reintenta | `NotifyTeam::reached_nobody`, `Module::alert_supervisors` | `OPS10.php` |

## Pasos para verificar

1. `bash tools/chat-test.sh OPS10`, y también `QA07`, `ADM11`, `F01`, `OPS03`, `OPS07`, `SEC05` y `OPS12` (este exige MySQL desechable).
2. Recompilar la app y ejecutar `npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops10.spec.js --workers=1 --retries=0`.

## Antes de activar en una instalación existente

- Ejecutar `wp bsc-chat install --yes` (en producción, con `--env` y `--prefix`) o usar el botón del aviso. Asigna una sola vez al equipo 1 a quien ya tiene `bsc_chat_read`. **Sin este paso nadie, tampoco quien administra, ve conversaciones.**
- Mientras falte, hay aviso en el administrador, estado crítico en la salud del sitio y no se borran dispositivos por falta de equipo. Perder el permiso de lectura sí los borra con el cambio de rol.
- La marca `bsc_chat_team_seeded` solo se guarda si al instalar alguien tiene el permiso. En una instalación sin permisos concedidos el aviso sigue hasta repetir la instalación con ellos.
- Las altas y bajas posteriores se hacen en el perfil de usuario (casilla «Pertenece al equipo de Chat BSC», solo `manage_options`). Por WP-CLI, con la clave prefijada: `wp user meta update <id> wp_bsc_chat_team_id 1` (`0` retira; `wp db prefix` muestra el prefijo real).

## Límites

- `Module::member` omite la comprobación de equipo si no existe `get_user_option`. WordPress siempre la define; la guarda evita cambiar dobles de suites de otros tickets. Quien revise puede exigir el cierre estricto, que obliga a añadir ese doble en ellas.
- Sigue activo un solo equipo.
- Cerrar en festivos está **apagado**. Falta decisión del negocio; se enciende con la opción `bsc_chat_holidays_closed` = `1`. La espera hábil excluye festivos siempre.
- El umbral de escalado sigue midiéndose sobre la espera total.
- La espera hábil usa los turnos actuales del equipo, no los vigentes cuando empezó la espera.
- `docs/chat-bsc/contratos/ADM11.yaml` suma la propiedad opcional `review.oldest_business_seconds`.

## Reversión

Revertir los archivos y recompilar la app. Las opciones pueden quedarse. Según la guía anterior y el caso de QA07-H03, el código base ya leía `bsc_chat_team_id` (no `bsc_chat_team_seeded`): **antes de revertir hay que comprobar cómo trata el `0` de una baja** y retirar los permisos del chat a quien no deba recuperar el acceso. Revertir devuelve el equipo implícito (QA07-H03).
