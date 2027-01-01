# MKT14 · Evidencia local

Issue #239. Base: MVP2, `7c74ea58`. Estado: **parcial**. El código está implementado; SEG01 (#237) sigue abierta.

## Pasos

1. `bash tools/chat-test.sh MKT14` o `php plugins/bsc-chat/tests/integration/MKT14.php`.
2. Dobles en memoria (`tests/support/Lote12Doubles.php`), reloj fijo, 60 personas sintéticas, sin red ni base de datos.

## Esperado y observado

Observado, según el lanzador externo sobre el conjunto de los lotes 9 a 13: `MKT14`, `MKT05` y contratos en verde, sin salida adjunta (la sesión de implementación no ejecuta comandos). `MKT13` no tiene resultado. La tabla describe lo que la prueba exige.

| Caso | Esperado |
|---|---|
| Control del 20 % | Sin trabajo en la agenda; sigue fuera tras reconstruir los casos de uso con otra proporción |
| Ningún canal | `ChooseChannel` responde `control_group` también cuando WhatsApp no admite envío; no reserva nada |
| WhatsApp incierto | Queda en conciliación; no sale correo, ni tras reiniciar |
| Fallo claro | Correo solo con su propio permiso |
| Interrupción | Una reserva abierta no se repite |
| Antes de cada paso | Baja posterior y tope compartido bloquean; avanzar dos veces no duplica |
| Compuerta caída | `error`, nada sale |

## Sin verificar

- MySQL real: concurrencia entre dos procesos al programar.
- La campaña **lee** el tope compartido pero **no reserva** el contacto: entre la lectura y la salida, otro canal puede contactar a la misma persona. Antes de conectar un transporte hace falta una reserva atómica en el libro compartido.
- `ChooseChannel` no se construye en `Module`: falta el adaptador del libro (`claim`, `current`, `settle`, `rejected`, `reject`). Conexión prevista: `gate = fn( string $campaign, string $person ): string => $planner->held_out( $scope, $campaign, $customer ) ? 'control_group' : ''`.
- El tope compartido (`Module::campaign_contact_cap`) lee funciones del tema; no se probó contra ellas. Sin ellas responde `cap_unknown` y no sale nada.
- SEG01: el registro compartido de recuperaciones no está integrado.

## Reversión

Revertir el cambio. Los miembros con motivo `control_group` son filas `skipped` de la tabla existente y no requieren migración inversa. Con `BSC_CHAT_CAMPAIGN_CONTROL_BP` sin definir no se aparta a nadie.
