# CNX02 · Evidencia local

Issue #240. Base: MVP2, `7c74ea58`. Estado: **implementado en código**; sin registro de plantillas conectado.

## Pasos

1. `bash tools/chat-test.sh CNX02`, `QA07` y `MKT01` (QA07 y el tramo nuevo de MKT01 necesitan MySQL desechable).
2. Recompilar la aplicación y correr `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx02.spec.js --workers=1 --retries=0`
3. `node tools/check-chat-contracts.cjs --strict`

## Observado

La sesión de implementación no ejecuta comandos. Resultados del lanzador externo:

- Primera pasada: `CNX02.php` fallaba en «la prueba no crea envíos» (la fábrica del controlador era una función flecha y copiaba el depósito que la prueba miraba) y contratos marcaba dos divergencias `REGISTRO`. Se corrigieron ambas.
- Segunda pasada: `CNX02` OK y contratos OK.
- Después de esa pasada cambiaron código y pruebas (abajo). Sobre el conjunto de los lotes 9 a 13, el lanzador informa en verde `CNX02`, contratos y, con MySQL temporal, `QA07` (112 rutas) y `MKT01`, sin salida adjunta.
- Playwright: 64 pruebas pasadas en total, sin desglose por archivo.
- Después cambió el texto del paso 4 de «Nueva campaña» (`Builder.jsx`) para decir dónde se ven el costo y la prueba. Falta recompilar y repetir `bsc-chat-adm16.spec.js`.

## Correcciones de la revisión

- La pasada periódica (`ScheduleCampaign::sweep`, llamada por `Module`) concilia las campañas pausadas y **canceladas** que aún tienen personas en `scheduled`, sin recorte por antigüedad (`CampaignStore::unsettled`).
- Archivar responde `conflict` mientras quede algo por conciliar.
- Matriz de permisos: filas `Campaigns_update`, `Campaigns_lifecycle`, `Campaigns_preview` y `Campaigns_test`; tras integrar los lotes, QA07 exige 112 rutas y 142 filas.
- `MKT01.php` ejercita contra SQL real la edición con tildes, la versión obsoleta, la reprogramación y la consulta de pendientes.

## Esperado

- Editar exige la versión vigente, vuelve a borrador y pierde la audiencia. Programada, en pausa o cerrada no se edita.
- Programar se bloquea, sin efectos, por `budget_missing`, `limit_missing`, `limit_exceeded`, `budget_exceeded`, `template_missing`, `template_not_approved`, `template_changed` o `control_invalid`.
- Pausar o cancelar cancela lo pendiente y deja lo incierto por conciliar. En pausa nada despierta. Al llegar el resultado, la pasada lo registra sin crear trabajos.
- Duplicar no copia audiencia, envíos, aprobación ni control.
- La prueba de envío va al depósito local (opción `bsc_chat_campaign_test_sink`, diez últimos).
- En 1366×768 y 390×844: navegación de wp-admin visible, pausa por teclado, recuperación tras 503 y cero peticiones fuera del origen de prueba.

## Configuración que decide el negocio

Sin valor, programar queda bloqueado: `BSC_CHAT_CAMPAIGN_BUDGET_COP`, `BSC_CHAT_CAMPAIGN_UNIT_COST_COP`, `BSC_CHAT_CAMPAIGN_MAX_RECIPIENTS`. Opcional: `BSC_CHAT_CAMPAIGN_CONTROL_BP` (0 a 5000).

**Cambio de comportamiento:** nada escribe hoy `bsc_chat_template_registry` ni vincula campañas a plantillas (`TemplateRegistry::link_campaign` no tiene quien la llame). En una instalación real ninguna campaña se puede programar (`template_missing`).

## Sin verificar

- Concurrencia entre procesos sobre MySQL al editar o reprogramar.
- CNX01 (#233) como dependencia.
- La prueba de ADM17 titulada «pausar no existe y la pantalla lo dice» quedó con un título viejo: la pantalla ahora remite al detalle de la lista.

## Reversión

Revertir el cambio. **Antes**, pasar a `cancelled` las campañas en `paused` o `archived`: el código anterior no reconoce esos estados. Conservar las claves de deduplicación y las filas `control_group`.
