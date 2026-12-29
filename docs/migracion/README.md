# Migración de BSC desde WordPress y WooCommerce

**Empezaría por una ficha de producto de solo lectura en Laravel, alimentada por el catálogo actual.** Después migraría las lecturas de tienda y cuenta. El cambio de pedidos, inventario y pagos vendría una vez probada la equivalencia con Woo, incluyendo showroom, talleres, Bubble Points y ventas por chat. El [plan por fases](plan.md) detalla el primer entregable, cómo comprobar cada paso y cómo volver atrás.

Interpreto Laravel, Rust y Next.js como opciones combinables. La propuesta es una API REST y una aplicación modular. Laravel puede hacerse cargo del comercio y los procesos diferidos, Next.js del cliente web si se quiere separar la interfaz, y Rust de un servicio específico si su carga lo justifica. También se describe cómo sustituir el backend completo por Rust o TypeScript manteniendo los contratos. No hay una decisión de stack cerrada ni una migración ejecutada.

## Guía de lectura

| Para resolver | Documento |
|---|---|
| Qué hace la aplicación, quién decide los precios y cómo se reparten Domain, Application, Ports e Infrastructure | [Dominios, servicios y reglas](dominio.md) |
| Qué persistir y cómo unir WordPress, HPOS, metadatos, pedidos y fuentes externas | [Modelo y diagrama](datos.md) · [Diccionario de relaciones](relaciones.md) · [SQL propuesto](modelo.sql) |
| Qué API construir, qué permisos usar y qué compatibilidad mantener | [Contratos y equivalencias](api.md) · [Acciones actuales](origen/acciones.md) · [REST de Chat](origen/chat.md) |
| Qué pantallas, componentes, URLs y estados reproducir | [Tienda, cuenta y panel](vistas.md) |
| Cómo trasladar ventas asistidas, bandeja, WhatsApp, Instagram, chat web, IA y campañas | [Conversaciones y automatización](chat.md) |
| Qué ocurre con autenticación, roles, correos, cron, privacidad, analítica, informes, DW y restauración | [Operación e infraestructura](operacion.md) |
| En qué orden implementar, importar, conciliar, probar y cambiar la autoridad de escritura | [Plan de ejecución y reversión](plan.md) |

## Alcance comprobado

Corte de trabajo local en `MVP2`, base Git `2e98cb7` con cambios locales existentes, incluidos archivos aún sin seguimiento de Chat y Business. El commit por sí solo no reconstruye esta foto. Se revisaron [functions.php](../../functions.php), las plantillas, módulos de negocio, componentes y scripts del tema, documentación y pruebas existentes, metadatos MySQL y configuración funcional seleccionada de la instalación local. La documentación es independiente del runtime.

| Evidencia | Resultado | Cómo interpretarlo |
|---|---|---|
| [Directorio de código](origen/codigo.md) y [eventos PHP](origen/eventos.md) | Tema y ocho módulos internos por `plugins/*/index.php`. 324 nombres distintos de hooks reconocidos | Índice estático para localizar implementación y consumidores. No todos los registros se ejecutan en una misma petición |
| [Base MySQL local](origen/mysql.md) y [claves de aplicación](origen/claves.md) | 121 tablas y 1.003 columnas. 376 claves o prefijos candidatos identificados en PHP | Esquema e índices sin filas de clientes. Los nombres dinámicos y datos serializados requieren cotejo en ensayo |
| [Acciones de tienda y administración](origen/acciones.md) | 48 acciones AJAX y 17 admin-post únicas, agrupando registro para sesión e invitado | Incluye callback, campos de entrada detectables y archivo. Formularios de página, shortcodes y rutas nativas se documentan aparte |
| [Operaciones de Chat](origen/chat.md) | 35 base, 98 de descriptores aceptados y cuatro combinaciones de método/ruta de webhooks | 137 operaciones HTTP declaradas. Su conexión y disponibilidad dependen de módulo, permisos y canal |
| [Destino lógico](modelo.sql) | 76 tablas y 110 relaciones por FK en el núcleo propuesto | Ejemplo verificable en SQLite en memoria. Chat, atribución y DW mantienen esquema separado al principio |

### Conciliación pendiente antes de importar

Ejecuté [siete controles de lectura sobre HPOS local](origen/controles-hpos.sql) y comprobaciones agregadas adicionales. Los resultados son candidatos a revisión. Pueden incluir residuos de ensayo, datos históricos o bajas intencionadas. No implican una pérdida demostrada de ventas.

| Resultado de la copia local | Decisión previa al corte |
|---|---|
| 25 filas line_item de 25 IDs distintos sin cabecera en wc_orders ni fila en posts | Separar de la carga normal y contrastar con copias y registro de pruebas. Nunca fabricar un pedido a partir de una línea |
| Dos vínculos chat_orders con referencia de pago verificada almacenada y sin pedido en HPOS o posts. Sus IDs no coinciden con los 25 anteriores | Comprobar entorno, simulación, bajas, respaldo y proveedor autorizado. Una referencia almacenada no demuestra que hubo un cobro real. Bloquear cualquier reenvío automático |
| Dos saldos guardados de Bubble Points sin filas en points_ledger | Verificar origen y corte del saldo. Si se confirma un saldo previo, importar una entrada de apertura identificable e idempotente. Evitar recalcular a cero |
| Una página canónica y 51.129 variantes numeradas de Bubble Points | Conservar un destino y las redirecciones comprobadas, revisar contenido excepcional antes de consolidar |

### Otras dependencias que cambian la migración

- En la instalación local están activos WooCommerce, el portal Wompi, departamentos y ciudades de Colombia, wp-bsc-plugin-v1 y UpdraftPlus. Hay complementos obligatorios locales para chat, correo, QA de pago y protección del entorno. La presencia en disco de otro plugin de pago no prueba su activación. Verificar cada entorno y proveedor antes del relevo.
- Woo usa HPOS y COP. Se admiten invitados. Las opciones nativas de alta en cuenta y checkout figuran deshabilitadas, pero el tema tiene registro propio y fuerza la posibilidad de alta en checkout. Migrar el comportamiento efectivo.
- El Skin Quiz tiene inscripciones AJAX para invitados, pero su guardia exige privilegios de administración e inclusión en una lista cerrada. Conservar el acceso restringido y probar también la denegación a un administrador fuera del piloto.
- La cuenta Woo local apunta a `my-account` y también existe `mi-cuenta`. De 51.145 páginas publicadas locales, 51.130 son `bubble-points` o variantes numeradas bajo `mi-cuenta`. El tema ya redirige las numeradas a `/mi-cuenta/bubble-points/`. Revisar diferencias y conservar alias verificados. No replicar automáticamente cada duplicado ni borrar el histórico. Estas cifras no se extrapolan a producción.
- El plugin externo wp-bsc-plugin-v1 tiene widgets, código de filtros, shortcodes y scripts que coinciden en parte con [bsc-catalog](../../plugins/bsc-catalog) y el importador del tema. Verificar qué implementación resuelve `bsc_menu`, `bsc_simple_carousel` y `bsc_tabs_carousel` en cada página. No trasladar dos veces el mismo comportamiento.
- Hay datos fuera de las tablas de negocio. Incluyen medios de uploads, fotos privadas, plantillas, configuración, logs de entrega, claves externas y trabajo pendiente en WP-Cron/Action Scheduler. El [almacén de análisis](../data-warehouse.md) está documentado como opcional en el trabajo local.
- Los archivos de planificación y los adaptadores opcionales describen capacidades en diferentes etapas. No se comprobaron producción, configuración real de canales, credenciales, tráfico, volumen productivo, despliegue ni recepción de correos. El inventario de endpoints propios se complementa con las dependencias nativas utilizadas. No enumera toda la API instalada de WordPress, Woo y terceros.

## Mantener y verificar la documentación

Desde la raíz del tema, con PHP CLI 8.2 o superior y mbstring, y Node con `node:sqlite` disponible. El inventario usa el validador de descriptores PHP del repositorio, así que debe ejecutarse solo con código de confianza.

```sh
php docs/migracion/inventario.php --check
node docs/migracion/verificar.mjs
```

Para actualizar después de cambios deliberados, ejecutar `php docs/migracion/inventario.php` y `node docs/migracion/verificar.mjs --generar`. Después repetir los controles. El primer generador produce índices de archivos, claves, hooks, acciones y rutas. El segundo produce el catálogo de relaciones desde el modelo SQL. Revisar manualmente los totales y las explicaciones de negocio cuando cambie el inventario.

El verificador ejecuta el DDL solo en memoria, comprueba la integridad referencial, casos de unicidad y saldo, la correspondencia de acciones, la documentación de tablas Chat y los enlaces locales. El diccionario de MySQL es una instantánea independiente. Para renovarla, obtener [columnas e índices](origen/estructura.sql) en el entorno autorizado, comparar por tabla, actualizar el diccionario y revisar el mapa de datos. Ninguno de los dos programas conecta a la tienda, cambia el esquema de WordPress o realiza envíos.

Las verificaciones de diseño no sustituyen las [pruebas de paridad](plan.md) contra un clon de ensayo. El siguiente paso de implementación incluye congelar la revisión completa, capturar ejemplos reales anonimizados y validar la ficha piloto con ambos lectores.
