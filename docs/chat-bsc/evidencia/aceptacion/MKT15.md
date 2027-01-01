# MKT15 · Evidencia local

Issue #241. Base: MVP2, `7c74ea58`. Estado: **parcial**. Campaña y secuencia están probadas por separado; la secuencia de dos pasos no está conectada a las campañas.

## Pasos

1. `php plugins/bsc-chat/tests/integration/MKT15.php`
2. Tras recompilar: `npx --no-install playwright test tests/e2e/smoke/bsc-chat-mkt15.spec.js --workers=1 --retries=0`

## Esperado y observado

Observado, según el lanzador externo sobre el conjunto de los lotes 9 a 13: `MKT15` y contratos en verde, sin salida adjunta (la sesión de implementación no ejecuta comandos). Informa además 64 pruebas de Playwright pasadas, sin desglose por archivo, así que no se atribuye a este spec.

Esperado:

- Primer paso simulado y respuesta: el segundo se cancela y no despierta.
- Un fallo claro reintenta el mismo trabajo; baja, compra o tope global posteriores lo detienen.
- Una salida nocturna pasa a las 9:00 de Bogotá; fuera de horario queda `deferred_hours`.
- En campaña, quien respondió queda `replied` antes de vencer.
- Reprogramar deja un trabajo vigente por persona.
- Un trabajo atrasado más de 72 horas (`expired_window`), una fecha pasada (`send_at_past`) y una campaña archivada no despiertan.

## Integración pendiente

- `AdvanceSequence` no se construye en `Module`: falta persistir su estado (`load( $scope, $id )`, `save( $scope, $row )`) y quien llame `before_send`, `finished` y `stop`.
- `ScheduleFollowup` (lote 11) no tiene finalidad de campaña; se agenda como `replenish`. En producción esos trabajos terminan en `blocked` por evidencia incompleta: nada sale.
- El avance sigue apagado salvo con `BSC_CHAT_CAMPAIGNS`.

## Reversión

Revertir el cambio. Los trabajos ya cancelados no se reactivan.
