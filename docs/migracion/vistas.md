# Vistas, navegación y clientes de la API

[Índice](README.md) · [Contratos](api.md) · [Directorio de plantillas, componentes, JS y métodos](origen/codigo.md)

## Mapa del escaparate

La columna de origen distingue rutas confirmadas por código de plantillas que solo aparecen si el CMS las asigna. Las rutas relativas a Woo dependen de la configuración de enlaces permanentes y endpoints de cuenta. Los nombres de vista y las rutas internas de destino son propuestas. Mantener las URL públicas probadas y sus códigos HTTP.

| Entrada o plantilla | Vista propuesta y datos | Estados y pruebas de paridad |
|---|---|---|
| `/` · [front-page.php](../../front-page.php), `/product-category/` · [landing K-Beauty](../../template-bsc-shop-landing.php) | HomePage / ShopLanding con slides, productos elegidos, marcas, categorías, carruseles y CTA según plantilla | Orden, móvil y escritorio, falta de imagen móvil, enlaces de campaña, carga progresiva, precios y disponibilidad |
| [Cabecera y pie](../../components), `header.php`, `footer.php` | StoreLayout con navegación configurada, menú móvil, búsqueda, cuenta, mini carrito, newsletter, WhatsApp, widget de conversación y consentimiento | Teclado, foco al cerrar panel, contador actualizado, usuario/invitado, chat apagado y caché por contexto |
| `/shop/`, archivos de producto/categoría, búsqueda y facetas · [catálogo](../../plugins/bsc-catalog) | ProductListing, Filters, ProductCard, SearchOverlay con categorías, portadas, precios y paginación | Carga, URL compartible, atrás, limpiar, agotado, sin coincidencia, error recuperable. `uncategorized` redirige 301 al catálogo |
| Ficha de producto · [single-product](../../woocommerce/single-product.php) | ProductPage con galería, imágenes extra, descripción, uso, ingredientes, atributos, variaciones, disponibilidad y relacionados | Selección incompleta, combinación agotada, oferta, límite de unidades, añadir y actualizar contador. Producto de taller vuelve a agenda |
| `/skin-quiz/` · [Skin Quiz](../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) | QuizPage y ResultPage restringidas a la lista autorizada, con respuestas, modo, foto, resultado, rutina, coste y tarjetas | 403 fuera del piloto, alternativa sin proveedor, foto inválida o vencida, compartir por correo, añadir selección y conservar progreso autorizado |
| `/cart/`, mini carrito y enlace `?bsc_recover_cart=…` | CartSheet y WorkshopCart con artículos, descuentos y subtotal | Woo fuerza normalmente checkout y 302 desde carrito. Con taller permite carrito y obliga a aceptar términos. Revalidar enlaces antiguos y restaurar solo productos comprables |
| `/checkout/` · [router](../../components/checkout/class-bsc-checkout-view-router.php) y [formularios](../../woocommerce/checkout) | CheckoutPage con carrito editable, contacto, alta opcional, cédula, barrio, dirección alternativa, ciudad, tarifas, cupón, resumen, método y condiciones | Prioridad order-received, order-pay, cancelled, vacío, principal. Probar fragmentos HTML actuales, cambio de ciudad, doble envío, retiro de cupón, validación y reintento |
| Pago y retorno · [vistas](../../components/checkout/views), [Wompi](../../inc/payments/wompi-compat.php) | PayOrder, OrderReceived, Cancelled y detalle autorizado | Cargando, pendiente, aprobado, fallido, pago en revisión, intento posterior y browser cerrado. Requerir prueba de titularidad. Nunca anunciar pago por parámetros de URL |
| `/login/`, `/register/`, `/registro-familia-bubbles/` | SignIn, Register, Welcome con recordar sesión, contraseña visible, recuperación, destino de retorno y CTA de tienda | Sesión existente, errores, frecuencia, email existente y confirmación de compras invitadas |
| Cuenta Woo, `/my-account/` y [mi-cuenta](../../page-mi-cuenta.php) | AccountLayout, Dashboard, Orders, ViewOrder, EditProfile, Addresses, PasswordReset, Repurchase | Probar acceso ajeno, vacío, paginación, progreso, guía, historial y enlace de verificación. Revisar descargas, alta de método y métodos guardados si el proveedor los habilita |
| `/mi-cuenta/bubble-points/` y [página](../../page-bubble-points.php) | WalletPage con puntos, niveles, modal, canje, código copiable y cupones | Saldo insuficiente, sesión caducada, concurrencia y reenvío. Las variantes numeradas reciben 301 al canónico por [SEO](../../inc/seo/meta.php) |
| `/talleres/` · [agenda](../../page-talleres.php) | WorkshopsPage con cabecera, galería, videos, tarjetas, turnos, aforo, precio individual/grupo, espera y FAQ | Abierto, último cupo, agotado, cerrado, lista de aviso, error, agenda sin caché y regreso con resultado |
| [Contacto](../../page-contact-us.php), [Creators](../../page-bubble-creators.php), newsletter del pie | ContactPage, CreatorApplication, NewsletterForm | Validación, consentimiento, honeypot si aplica, acuse, duplicado y fallo de transporte tras guardar |
| `page-faq`, `page-claims`, `page-cookies`, `page-copyrights`, `page-policies`, `page-privacy`, `page-shipping-returns` | ContentPage con secciones, enlaces, FAQ y valores comerciales compartidos | Confirmar qué slugs están publicados, texto y fecha de revisión por separado. Conservar tipografía, enlaces de ayuda y umbral actualizado |
| `/bsc-compra/{token}`, `/bsc-taller/`, `/verificar-chat/`, `/verificar-whatsapp/`, `/crear-perfil-compra/` | CartReview, WorkshopLink, VerifyIdentity, GuestOptIn | Revisar o confirmar con la prueba del flujo. Inspeccionar GET sin efecto de compra, POST explícito, expiración, consumo previo y modo deshabilitado. Sin caché ni exposición de token |
| `/feed/bsc-google-merchant/` o query de feed, sitemaps, página de espera, 404 | ProductFeed, Sitemap, ComingSoon, NotFound | Probar XML, enlaces absolutos, imágenes, precio, disponibilidad, canonical, indexabilidad y mantenimiento con excepción de autenticación. El feed está sujeto a configuración |

[Protecciones de frontend](../../inc/security/security-hooks.php) bloquean para visitantes rutas de blog no usadas, autor, archivos de fecha, categorías y etiquetas de blog, feeds no autorizados, muestra y sitemap de usuarios. `archive.php`, `single.php`, `comments.php`, `sidebar.php`, `page.php`, `index.php` y `template-parts` forman la jerarquía WP, no una promesa de publicar blog. Los overrides de [Woo](../../woocommerce) son un inventario de plantillas. Identificar la realmente renderizada para cada caso.

## Panel de operaciones

Hoy es `wp-admin/admin.php?page=…` más formularios, CPT y pantallas de Woo. Propuesta de cliente bajo `/equipo` con permisos de servidor y navegación derivada del actor. Cada formulario debe mantener valores tras error, detectar conflictos de edición y mostrar efectos pendientes.

| Pantalla actual | Ruta de vista propuesta | Acciones y datos que migrar |
|---|---|---|
| bsc-dashboard | /equipo | Hoy, 7 días, 30 días o periodo personalizado, contadores, accesos rápidos, alertas y datos financieros según rol |
| bsc-products, bsc-product-edit | /equipo/productos y /{id} | Búsqueda, filtros, alta/edición, precios y descuentos masivos, variantes, categorías, portada, galería, SKU, ubicación, visibilidad, papelera y stock por sede con historial |
| bsc-plugin | /equipo/importaciones | Semillas y descarga de categorías, resumen, importación de catálogo, procesamiento y limpieza de fotos. Separar utilidades destructivas de laboratorio |
| bsc-orders, bsc_abono_order y etiqueta | /equipo/pedidos, /{id}, /{id}/saldo | Estados y filtros, selección masiva, preparación por línea, guía, notas, dirección bloqueada, impresión PDF, archivo/desarchivo, detalle de abono y saldo |
| bsc-showroom | /equipo/caja | Buscar productos, variantes, cantidad y sede, encargo, datos del comprador, entrega, origen, cupón, cobro ordinario o inicial y resultado reanudable |
| bsc-coupons, bsc-bubble-points, bsc-bp-settings y ficha de usuario | /equipo/cupones y /equipo/puntos | Alta y reglas de cupón, vigencia, usos, saldos, historial, ajustes en línea y manuales. Verificar ajustes heredados antes de habilitar edición |
| bsc-talleres | /equipo/talleres | Horarios, cupos, medios, poster, galería, listado y estado de reservas, avisos, recordatorios, asistencia y kit cuando Chat lo habilita |
| bsc-home-favorites, home_slide, bsc-header-menus | /equipo/contenido | Orden de seleccionados, editor responsive, menús, columnas, categorías y portadas. Migrar también ajustes del personalizador usados en tienda |
| bsc-customers, bsc-crm | /equipo/clientes y /{id} | Directorio, filtro, perfil, historial, notas, abandono y recompra. Separar datos nominales de estadísticas compartidas |
| bsc-contact, bsc-newsletter, bsc-creators | /equipo/contactos, /suscripciones, /creadores | Bandeja, estado, notas y gestión de datos de cada formulario. Preservar identificadores y retención |
| bsc-skin-quiz, bsc_routine_bundle, bsc-conversion | /equipo/rutinas, /paquetes, /conversion | Constructor de paquetes, ejecuciones, análisis y acceso privado, embudo, variante, productos y búsquedas sin resultados |
| bsc-reports y pestaña negocio | /equipo/informes y /negocio | Ventas, stock, desglose por fechas, pedidos, productos, canal, comportamiento, previsión, compras, costos e importación financiera, comparación y exportación restringidas |
| bsc-followup-emails, vista previa | /equipo/correos | SMTP, remitente, interruptores, inactividad y recompra, estado de procesamiento, diagnóstico y previsualización con datos ficticios |
| bsc-monitoring, bsc-settings, bsc-access | /equipo/salud, /ajustes, /permisos | Salud de pedidos y correo, bloqueos, recursos, responsables, configuración comercial, visibilidad, SEO, analítica, proveedor y acceso por rol |
| bsc-sale-recovery | /equipo/recuperacion | Configurar destinatario, estado de copias, descarga, reintento, previsualización y decisión de ajustar stock. Acceso reforzado |
| bsc-chat y subpantallas, demo separada | /equipo/chat | Inicio, conversaciones, campañas, automatizaciones, asistente, informes, equipo y ajustes. Simulación aislada. [Rutas de la aplicación](../../plugins/bsc-chat/src/Admin/App.php) |

En Chat conservar lista, búsqueda, hilo, contexto del cliente, carrito lateral, notas, adjuntos, comandos rápidos, avisos y recuperación de conexión. Las subsecciones incluyen seguimiento y acciones, personalidad, conocimiento, guías, autonomía, pruebas, horarios, canales, proveedores y privacidad. La [UI existente](../../plugins/bsc-chat/app/src) usa componentes React acoplados en parte a WordPress. Sustituir arranque, enrutador, autenticación y transporte por interfaces antes de valorar portabilidad.

## Entrega de interfaz

1. Fijar ejemplos de cada vista con los datos sintéticos de [pruebas E2E](../../tests/e2e). Registrar URL, rol, flags, estado vacío/cargado/error, DOM accesible, navegación por teclado, capturas móvil y escritorio, y llamadas observadas.
2. Extraer tokens visuales de [Sass](../../sass), imágenes y fuentes con sus rutas, tamaños, pesos y derechos. Reutilizar fuentes editables. Evitar tratar bundles, CSS compilado y mapas como código de negocio. Replicar [imágenes adaptativas](../../inc/responsive-images.php).
3. Para Blade separar layout, vistas y componentes. Para Next, rutas servidor para contenido indexable y componentes cliente para carrito, checkout, filtros, caja y bandeja. Para Rust usar el mismo modelo de lectura por página. Invalidar caché pública por cambios de producto, tarifa, portada y navegación. No compartir caché de cuenta, checkout, talleres dinámicos, quiz privado, enlaces ni panel.
4. Comparar HTML público, status, canonical, datos estructurados, sitemap y feed con una lista de URLs reales. Verificar que etiquetas PDF, correo HTML/texto, CSV y JSON también conserven sus contratos. No activar nuevos destinos de analítica durante la comparación.
