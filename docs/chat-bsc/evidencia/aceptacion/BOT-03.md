# BOT-03 · Validar operación supervisada por canal

Issue #185. **Estado: parcial. Ejecutado en local con dobles; el ensayo da `bloqueado`.** Bloqueado por BOT-02, FIN01, STG01, QA06, QA05, VT19, LAN01 y LAN02. No autoriza piloto ni salida real.

## Criterios y comprobaciones

El acta por canal es el bloque `actas` que imprime `tests/lote-14-ensayo.php`.

| Criterio | Caso por canal | Estado |
|---|---|---|
| Ensayar sin salida real | Transporte en memoria, entorno cerrado, cuentas y variables reales rechazadas | `ok` en la prueba local (rechazos) |
| No enviar sin permiso ni fuera de ventana | `sin_permiso_no_sale` (tres canales) y `ventana_cerrada_no_sale` (WhatsApp e Instagram, con la `ChannelPolicy` de Meta: 86399 s sale, 86400 s no) | `ok` con dobles |
| La asesora toma el hilo y el bot se detiene | `toma_detiene_bot`, `asesora_responde`, `toma_ajena_y_doble`, con `envio_base` como control | `ok` con dobles |
| Restaurar ante caída | `caida_sin_reenvio`, `reintento_seguro`, `pausa_detiene_y_vuelve` | `ok` con dobles. No restaura respaldos (OPS08) |
| Conciliar estados inciertos | WhatsApp e Instagram: `reanudar_exige_conciliar`, `acuse_no_retrocede`. Web reanuda por versión, sin trabajos de proveedor | `ok` con dobles |
| Acta por canal sin credenciales | `actas` y preflight por canal | Actas emitidas; preflight `sin_dato` en los tres canales |
| Preflight de tienda, correo, Meta y pagos | Solo el de Chat (`wp bsc-chat preflight`). Tienda, correo y pagos van por QA05, QA06 y VT19 | Pendiente: `preflight` quedó `omitido` |

## Acta observada

Semilla 14. Las actas sin DB y con DB desechable coinciden. Versión y huella en [FIN01](FIN01.md#resultados-observados).

| Comprobación | Web | WhatsApp | Instagram |
|---|---|---|---|
| `preflight` | `sin_dato` | `sin_dato` | `sin_dato` |
| `envio_base` | `ok` | `ok` | `ok` |
| `sin_permiso_no_sale` | `ok` | `ok` | `ok` |
| `toma_detiene_bot` | `ok` | `ok` | `ok` |
| `asesora_responde` | `ok` | `ok` | `ok` |
| `toma_ajena_y_doble` | `ok` | `ok` | `ok` |
| `reintento_seguro` | `ok` | `ok` | `ok` |
| `caida_sin_reenvio` | `ok` | `ok` | `ok` |
| `pausa_detiene_y_vuelve` | `ok` | `ok` | `ok` |
| `ventana_cerrada_no_sale` | No aplica | `ok` | `ok` |
| `reanudar_exige_conciliar` | No aplica | `ok` | `ok` |
| `acuse_no_retrocede` | No aplica | `ok` | `ok` |
| `defecto_sugerencia` | `ok` | `ok` | `ok` |
| `intencion_bloqueada` | `ok` | `ok` | `ok` |
| `sin_muestra_no_sube` | `ok` | `ok` | `ok` |
| `apagar_solo_una` | `ok` | `ok` | `ok` |
| `bajada_por_descartes` | `ok` | `ok` | `ok` |

Estos `ok` no acreditan los canales: no hubo acceso externo ni cuentas.

## Qué es real y qué es doble

Reales: `Transfer`, `Conversation`, `TeamPolicy`, `DeliverMessage`, `Delivery::apply_receipt`, `PauseChannel`, `Reconcile` y, en WhatsApp e Instagram, `Infrastructure\Meta\ChannelPolicy`.

Dobles:

- Almacenes en memoria, que también aportan los hechos de permiso, evento entrante y pausa.
- Sesión, pertenencia al equipo y unidad de trabajo.
- Transporte.
- Las tres tareas de conciliación.
- Política de salida de la web, que solo respeta `granted`.
- **Autorización de entrega del módulo, que aquí siempre permite.** No se ensayan el consentimiento comercial, la consulta en PDF ni el permiso y la pertenencia de la asesora en el momento de enviar.

La web no tiene política de Meta, así que su acta no incluye ventana ni conciliación de proveedor.

## Decisiones que faltan (negocio)

Cada una necesita un documento en `docs/` con su línea de requisito: `turnos`, `tiempo_objetivo`, `alertas_cola`, `tope_ia`, `numero_familia` (confirmar cuál se usa **sin escribir el número**) y `plan_retorno`. También la evidencia de `BOT-02`.

Forma del manifiesto, con rutas de ejemplo que hoy no existen:

```json
{
  "cuentas": { "web": "sintetica-web", "whatsapp": "sintetica-wa", "instagram": "sintetica-ig" },
  "evidencias": { "turnos": "docs/chat-bsc/operacion/turnos.md" }
}
```

## Preflight de una copia de ensayo

En la copia autorizada, `wp bsc-chat preflight` produce el JSON. Se pasa con `--preflight=<archivo>`. Exige modo supervisado y los tres canales verificados, así que en simulación queda pendiente. El archivo no se guarda en el repositorio.

## Riesgos y reversión

- Los casos usan las clases reales con almacenes en memoria. No sustituyen CAN03 (carrera SQL), CAN01 (acuses) ni un ensayo humano en la bandeja. CAN01 y CAN03 quedaron en `ok` con la DB desechable y `omitido` sin DB; el ensayo humano no se hizo.
- La conciliación de reservas y pagos se sustituye por un resultado fijo. Aquí solo se prueba que la reanudación la exige para los trabajos inciertos.
- Reversión: ver [FIN01](FIN01.md#reversión).
