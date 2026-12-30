# BAJA01 · Prioridad del retiro de permiso

Base `1139530` (rama MVP2), alias `sonnet-baja01`. Datos inventados, sin red ni credenciales.

## Qué cambió
- `plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php`: `is_opt_out()` normaliza (minúsculas, tildes, caracteres invisibles, emoji, signos, letras repetidas, cortesías «porfa/por fa/xfa/por favor/gracias») y evalúa por cláusulas.
  - Frases de «no me escriban» (escribir, enviar, mandar, llamar, contactar, molestar…) solo cuentan con un cierre claro: «más», «nada», «nunca», un sustantivo de mensaje (promos, publicidad, mensajes…) o el fin de la frase. «No me manden el pedido…» o «No me llegó el mensaje» no son baja.
  - Frases explícitas (darme de baja, cancelar suscripción, desuscribirme, quiten/sáquenme de la lista, dejar de recibir) se anulan con una negación cercana («No quiero darme de baja», «No me quiten de la lista»). «No dejen de escribirme» no es baja.
  - `BAJA`, `STOP`, `🛑`, «baja 3000…» valen como mensaje completo; «¿Baja de precio?» no.
- `WithdrawConsent.php`: sin cambios. Ya es idempotente (una baja repetida devuelve la anterior y no reactiva) y se revisó con la prueba nueva.
- `plugins/bsc-chat/tests/integration/BAJA01.php`: nueva.

## Puntos de revisión
`ProcessEvent.php:175` y `ProcessTurn.php:197` (además de `LocalRules` y `MeteredClassifier`) llaman a `( new AssistantPolicy() )->is_opt_out(...)`: un único detector. La prueba lo comprueba en el código y por comportamiento. La transcripción de una nota de voz entra por `ProcessTurn::handle( ..., 'voice' )` y recibe el mismo trato; la prueba cubre ese origen. La cableada real de la transcripción no se verificó aquí.

## Resultado inicial (detector anterior, mismo corpus)
`20/62` frases de baja reconocidas y `3/55` falsas bajas. No reconocía, entre otras: «Porfa no me escriban más», «No me manden más promos», «Quiten mi número de la lista», «Baja por fa», «STOP 🙏», «deja de escribirme», «No me vuelvan a escribir», «desuscribirme». Falsas: «No quiero darme de baja», «No dejen de escribirme», «¿Pueden dar de baja el precio?».

## Resultado final
| Criterio | Esperado | Observado |
|---|---|---|
| Corpus positivo (62 frases, tildes, mayúsculas, emoji, notas de voz) | todas son baja | 62/62 |
| Corpus negativo (55 frases: «No me llegó el mensaje», «No quiero el aceite», control que sí quiere recibir) | ninguna es baja | 0/55 |
| `ProcessEvent` con cola de promoción (pendiente, en curso, en espera) | ambos permisos retirados, cola cancelada, sin turno, aun con asesora asignada | cumple |
| `ProcessTurn` (incluido origen `voice`, hilo tomado) | `withdrawn`, el clasificador no se llama | cumple |
| Despachador tras la baja | no sale ninguna promoción | 0 envíos (control sin baja: 2) |
| Duplicado y «No me manden más promos» tras «STOP 🙏» | sin nuevas filas ni reactivación | 2 filas en total |
| «No quiero ese serum» | turno normal, sin baja general | cumple |
| Interrupción a mitad del retiro y reintento | sin estado a medias; un solo efecto | cumple |
| Repetir desde estado limpio | mismo resultado | cumple |

## Comandos
- `bash tools/chat-test.sh BAJA01` → 1 de 1.
- `bash tools/chat-test.sh OUT01 IA02 IA09 CX08 META05 IA08 MKT01 MKT09 F02` → 9 de 9.
- `php -l` en `AssistantPolicy.php` y `BAJA01.php`; `git diff --check`; `tablero.cjs check` (ver informe).

## Límites sin verificar
- El `ConsentStore` real (SQL que cancela trabajos por hilo y finalidad) no se ejercitó con MySQL: la prueba usa un doble con la misma regla. La cancelación es por hilo; trabajos de otro hilo de la misma identidad dependen de que `ArbitrateSend` revalide el permiso al enviar.
- Una baja repetida no vuelve a cancelar trabajos creados después de la primera (el puerto no lo permite sin ampliar `ConsentStore`).
- Cobertura heurística: sarcasmo, otros idiomas y frases sin los verbos de la lista pueden escapar; «no me manden el mensaje de…» y «baja/stop» dentro de frases cortas ambiguas pueden dar falso positivo. Falla hacia retirar el permiso y pasar a una persona.
- `WithdrawConsent` retira `marketing` y `order_updates` (comportamiento de `Module::withdraw`, sin cambios).

## Reversión
Restaurar `AssistantPolicy.php` desde `1139530` (`git checkout 1139530 -- plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php`) y borrar `tests/integration/BAJA01.php`. Los permisos ya retirados y las claves de deduplicación no se tocan.

## Segunda vuelta (cambios del revisor independiente)
Base `57deea9`. Corpus ampliado a 99 positivas y 70 negativas más listas de baja parcial (3), privacidad (6) y preguntas (5). Scripts del revisor `t.php` (80 positivas, 90 negativas) y `t2.php`: 0 omisiones y 0 falsas bajas.

1. **Verbo suelto con cláusula posterior.** «no me escriban, ya compré», «…gracias por todo», «ya no me escriban, hasta luego», «porfa ya no me escriban hola», etc. son baja. Un verbo de contacto sin objeto cierra la frase aunque siga otra cláusula, salvo que lo posterior ofrezca otro canal u hora («no me llamen, escríbanme», «…mejor en la mañana»), que sigue sin ser baja. Saludos y despedidas se normalizan como cortesías.
2. **Frases nuevas** (salirse de la lista, «no quiero estar en su lista», «dar de baja mi número», «me dan de baja», «déjenme en paz», «dejen de joder», «ya no más», «ya no me interesa» como mensaje casi completo, bloquear, desactivar notificaciones, «no me agreguen a listas», etc.). `ya no me interesa` con más contenido y `no me interesa, gracias` no son baja. Supresión/revocación de datos (Ley 1581): son baja con `privacy=true`. En `ProcessEvent` piden revisión de una persona (`review`, mismo mecanismo que las urgencias, motivo genérico `needs_review`); en `ProcessTurn` (voz) dejan un aviso privado (`notify`). El motivo específico de privacidad y el trámite de supresión quedan para DAT01.
3. **Falsas bajas corregidas.** `stop` solo es baja si lo demás es otra orden de parar; «stop espera», «stop el pedido», «stop, no lo envíen todavía» no. «¿Qué es darse de baja?», «¿cómo me doy de baja?», «¿puedo darme de baja?» no retiran el permiso y `AssistantPolicy::local()` los deriva (`Intent::Human`).
4. **Baja parcial.** Nuevo `AssistantPolicy::opt_out_scope()` → `{scope: all|marketing, privacy: bool}`; `is_opt_out()` sigue igual (bool). «No quiero recibir promociones pero sí el pedido» y «no me manden promos, solo lo del pedido» retiran solo `marketing`; la promoción pendiente se cancela y el aviso del pedido sigue y se envía. Sin sustantivo promocional («no me escriban más, solo lo del pedido») se asume `all` por prudencia.
5. **Ancho completo sin intl.** Pliegue U+FF01–FF5E antes de minúsculas: «ＢＡＪＡ» y «ｎｏ ｍｅ ｅｓｃｒｉｂａｎ ｍáｓ» detectadas.

**Archivos compartidos tocados con ediciones mínimas:** `Application/Inbox/ProcessEvent.php` (usa `opt_out_scope`, pasa `scope` como tercer argumento de `withdraw` y pide revisión si `privacy`), `Application/Assistant/ProcessTurn.php` (igual; `notify` si `privacy`), `Module.php` (los dos cierres de `withdraw` y `Module::withdraw` aceptan `scope`; con `marketing` solo se retira esa finalidad). `WithdrawConsent` sin cambios.

**Pruebas:** `bash tools/chat-test.sh BAJA01 OUT01 IA02 IA09 MKT01 CX08 META05 IA08` → 8 de 8.
**Límites:** la baja parcial por heurística falla hacia retirar todo; no se ejercitó `Module::withdraw` contra MySQL; el motivo de revisión de privacidad es genérico.
**Reversión:** además de lo anterior, revertir las tres ediciones en `ProcessEvent`, `ProcessTurn` y `Module` (el argumento extra es opcional, así que el código anterior sigue funcionando).
