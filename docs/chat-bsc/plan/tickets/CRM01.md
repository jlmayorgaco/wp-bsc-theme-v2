# CRM01 · Ficha de cliente verificado y rutina voluntaria

P3 · Fidelización · ola 7 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CRM01 acredita su alcance original. Para continuar «Ficha de cliente verificado y rutina voluntaria» revisar [VENTA08](VENTA08.md) (Recoger envío y perfil opcional en checkout), [CRM04](CRM04.md) (Ficha verificada, preferencias y notas internas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Invitada completa sin perfil. Al aceptar verificar correo antes de asociar, sin tomar una cuenta existente por coincidencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Mostrar perfil mínimo autorizado y preferencias declaradas con origen, edición y borrado. Separar rutina de mañana y noche. Mantener privado el acceso restringido al cuestionario actual.

Usar perfil verificado y finalidad permitida. No unir identidades por conjetura. Minimizar datos visibles y separar hechos de preferencias declaradas.

## Entradas

- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [CAT06](CAT06.md) Recomendación y combo dentro del presupuesto
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), rutinas, fidelización y showroom. [Consentimiento y privacidad](../../ANALITICA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Loyalty/CustomerSummary.php`
- `plugins/bsc-chat/src/Application/Loyalty/SaveRoutine.php`
- `plugins/bsc-chat/src/Infrastructure/Store/CustomerProfile.php`
- `plugins/bsc-chat/tests/integration/CRM01.php`
- `plugins/bsc-chat/migrations/004_preferences.php`
- `plugins/bsc-chat/src/Infrastructure/Db/Schema.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PrivacyStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

La instalación explícita del esquema v2 agrega las tablas de preferencias y reposición de la ola 7. La exportación incluye preferencias y el borrado elimina ambas clases de datos. La lectura requiere identidad, equipo, canal, cuenta y cliente verificados. No inferir vínculos entre canales.

## Criterios de aceptación

- [ ] Un cliente verificado guarda dos preferencias, corrige una y solicita olvido. Una cuenta invitada recibe asesoría sin perfil obligatorio.
- [ ] No importar fotos, cuestionarios privados, datos clínicos ni notas internas. Coincidencia de nombre o teléfono no une WA e IG.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CRM01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CRM03](CRM03.md), [BI12](BI12.md).
