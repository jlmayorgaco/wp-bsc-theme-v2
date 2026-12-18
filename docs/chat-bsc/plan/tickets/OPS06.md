# OPS06 · Acciones y pantallas adicionales con contrato explícito

P3 · Operación · ola 11 · revisión especializada · trabajo local

## Resultado y alcance

Diseñar acciones internas extensibles para talleres, rutinas, saldos, alertas y casos de entrega. Reusar proyección y confirmación por recurso. Añadir rutas tipadas solo cuando las actuales no basten. Registro por lista cerrada con servicios inyectados.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [IA07](IA07.md) Configuración versionada y simulación sin efectos
- [UI06](UI06.md) Recorrido móvil y tableta
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [TAL01](TAL01.md) Consultar horario y cotizar grupo
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md). [Especificación de interfaz](../INTERFAZ.md).

## Archivos propios

- `docs/chat-bsc/extensiones.openapi.yaml`
- `plugins/bsc-chat/src/Http/ExtensionsController.php`
- `plugins/bsc-chat/assets/js/extensions.js`
- `plugins/bsc-chat/views/extensions.php`
- `tests/e2e/smoke/bsc-chat-ops06.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una acción habilitada muestra vista previa, permiso, confirmación y resultado verificable. Cuando no existe adaptador mostrar atención manual. Publicar mapa de operaciones adicionales separado del contrato v0.1.
- [ ] Ni URL, ni ID enviado por la IA seleccionan clases. Un actor sin capacidad no accede por ruta directa. No exponer un ejecutor genérico arbitrario.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops06.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [OPS04](OPS04.md).
