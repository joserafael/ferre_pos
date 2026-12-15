# Declaración de Accesibilidad

## Nuestro compromiso

En **FerrePOS** nos comprometemos a construir un sistema de Punto de Venta (POS), inventario y facturación bimonetaria que sea usable, claro e inclusivo para todas las personas, independientemente de sus capacidades físicas, sensoriales o cognitivas.

Tomamos como referencia las **Pautas de Accesibilidad para el Contenido Web (WCAG) 2.1 nivel AA** como objetivo progresivo para la interfaz web (`ferre_pos_web`). Reconocemos que la accesibilidad es un esfuerzo continuo y trabajamos para incorporar mejoras de forma incremental en cada versión.

### Prácticas implementadas actualmente
- **Idioma declarado:** El documento HTML declara explícitamente el idioma español (`<html lang="es">`) para facilitar la pronunciación correcta en lectores de pantalla.
- **Tipografía y legibilidad numérica:** Uso de `Inter` para texto general y `JetBrains Mono` para cifras monetarias (USD / VES), códigos y referencias, reduciendo ambigüedad visual al leer montos y cantidades fraccionadas.
- **Operación ágil por teclado en flujos clave:** El buscador de productos en el POS (`PosView` y `ProductAutocomplete`) soporta navegación por teclado y entrada directa mediante lectores de código de barras USB/HID, así como búsqueda con `Enter` en vistas principales (`VentasView`, `ProductosView`, `PresupuestosView`).
- **Diseño adaptable e impresión limpia:** Cuadrículas adaptables para pantallas medianas y pequeñas (`@media (max-width: 900px)`) y estilos dedicados de impresión (`@media print`) para comprobantes y facturas.

---

## Entornos soportados

La interfaz web de FerrePOS (`ferre_pos_web`, Vue 3 + Vite) está diseñada y probada principalmente para:

| Categoría | Entornos recomendados |
| :--- | :--- |
| **Navegadores de escritorio** | Últimas versiones estables de **Google Chrome**, **Mozilla Firefox**, **Microsoft Edge** y **Safari** |
| **Dispositivos de entrada** | Teclado, ratón/trackpad y lectores de código de barras USB/HID (en modo emulación de teclado) |
| **Resoluciones de pantalla** | Optimizado para pantallas de escritorio y tabletas (≥ 900 px); soporte básico en pantallas más pequeñas |
| **Tecnologías de asistencia** | Compatibilidad parcial con lectores de pantalla (**NVDA**, **VoiceOver**, **JAWS**) y zoom del navegador hasta 200 % |
| **Impresión** | Impresión estándar desde el navegador (`@media print`) e impresoras fiscales vía *spooler* HTTP local |

> Nota: Para la operación diaria de caja y facturación de alto volumen se recomienda un navegador de escritorio actualizado.

---

## Limitaciones conocidas

A pesar de nuestros esfuerzos, el proyecto presenta actualmente las siguientes limitaciones de accesibilidad conocidas que buscamos resolver en futuras iteraciones:

1. **Roles y atributos ARIA incompletos:** Varios componentes interactivos —incluyendo modales, tablas de datos, alertas dinámicas y el autocompletado de productos (`ProductAutocomplete`)— aún no cuentan con marcado ARIA completo (`role="dialog"`, `aria-modal`, `aria-live`, `role="combobox"`, `aria-expanded`), lo que puede dificultar el anuncio de cambios dinámicos (totales del carrito, errores o resultados de búsqueda) en lectores de pantalla.
2. **Gestión de foco y navegación exclusiva por teclado:**
   - No existe actualmente un enlace de salto (*Skip to main content*) para omitir la barra lateral de navegación.
   - Los modales no implementan atrapado de foco (*focus trap*) ni restauración automática del foco al cerrarse.
   - Los indicadores visuales de foco (`:focus-visible`) no están estandarizados en todos los botones y enlaces.
3. **Contraste de color y preferencias del sistema:**
   - La aplicación ofrece actualmente un único tema claro y no soporta todavía modo oscuro (`prefers-color-scheme`) ni modo de alto contraste (`forced-colors`).
   - Algunos textos secundarios (`--text-muted`) y etiquetas de estado requieren una auditoría formal para garantizar relaciones de contraste WCAG 2.1 AA (4.5:1 en texto normal y 3:1 en texto grande/componentes).
4. **Movimiento reducido:** Las transiciones CSS aún no respetan la preferencia del sistema `@media (prefers-reduced-motion: reduce)`.
5. **Densidad visual en pantallas pequeñas:** Vistas con gran volumen de información como el Punto de Venta (`PosView`), Presupuestos (`PresupuestosView`) y tablas con múltiples columnas pueden requerir desplazamiento horizontal en teléfonos móviles.

---

## Cómo reportar barreras de accesibilidad

Si encuentras una barrera de accesibilidad o tienes sugerencias para mejorar la usabilidad de FerrePOS con tecnologías de asistencia o navegación por teclado, por favor infórmanos a través de cualquiera de estos canales:

1. **GitHub Issues (recomendado):** Abre un *issue* en el repositorio indicando `[Accesibilidad]` en el título (puedes usar la plantilla de [Reporte de Error](./.github/ISSUE_TEMPLATE/bug_report.md) o [Solicitud de Funcionalidad](./.github/ISSUE_TEMPLATE/feature_request.md)).
2. **Contacto directo:** Si prefieres enviar el reporte de forma privada, puedes escribirnos a través de [https://josecamejo.com.br/#contact](https://josecamejo.com.br/#contact).

### Qué incluir en tu reporte
Para ayudarnos a reproducir y corregir la barrera más rápido, incluye en lo posible:
- **Vista o componente afectado** (por ejemplo: `PosView`, `CajaView`, `LoginView`, `ProductAutocomplete`, menú lateral).
- **Descripción de la barrera** y qué comportamiento esperabas.
- **Entorno utilizado:** sistema operativo, navegador y versión, nivel de zoom y, si aplica, tecnología de asistencia (NVDA, VoiceOver, JAWS, solo teclado, etc.).
- **Pasos para reproducir** el problema (y capturas de pantalla si son útiles).

### Compromiso de respuesta
Revisaremos cada reporte lo antes posible y priorizaremos aquellas barreras que impidan completar flujos críticos de operación (inicio de sesión, apertura/cierre de caja, búsqueda de productos, cobro y emisión fiscal).

---

*También puedes consultar nuestra [Guía de Contribución](./CONTRIBUTING.md) si deseas enviar directamente un Pull Request con mejoras de accesibilidad.*
