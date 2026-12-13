# Política de Seguridad

## Versiones soportadas

Las actualizaciones y correcciones de seguridad se aplican activamente sobre la rama principal (`main`). Se recomienda utilizar siempre la versión más reciente del repositorio.

| Versión | Soportada |
| :--- | :--- |
| `main` (última) | :white_check_mark: |
| Versiones anteriores | :x: |

---

## Reportar una vulnerabilidad

La seguridad de **FerrePOS** es una prioridad, especialmente al manejar autenticación JWT, inventarios, caja y facturación fiscal.

**Por favor, NO reportes vulnerabilidades de seguridad a través de *issues* públicos de GitHub.**

Si descubres una posible vulnerabilidad de seguridad, repórtala de forma privada a través de alguno de estos canales:

1. **GitHub Security Advisories:** Utiliza la pestaña **Security → Advisories → Report a vulnerability** en este repositorio (si está habilitada).
2. **Contacto directo:** Envía los detalles a través de [https://josecamejo.com.br/#contact](https://josecamejo.com.br/#contact).

### Qué incluir en tu reporte
Para ayudarnos a reproducir y resolver el problema rápidamente, incluye en lo posible:
- Descripción clara de la vulnerabilidad y su impacto potencial.
- Pasos detallados para reproducirla (o prueba de concepto).
- Endpoints, archivos o componentes afectados (`ferre_pos_api`, `ferre_pos_web`, Docker, etc.).
- Posible mitigación o sugerencia de solución, si la tienes.

Nos comprometemos a acusar recibo de tu reporte lo antes posible, investigar el problema y mantenerte informado sobre el progreso hasta su resolución.

---

## Recomendaciones de seguridad en producción

Al desplegar FerrePOS en producción:
- Cambia de inmediato las contraseñas por defecto del seeder (`admin` / `cajero`).
- Genera un `JWT_SECRET` criptográficamente aleatorio de al menos 32 caracteres.
- Usa contraseñas fuertes y únicas para `MYSQL_PASSWORD` y `MYSQL_ROOT_PASSWORD`.
- Mantén `FISCAL_SANDBOX=true` durante pruebas y configúralo en `false` únicamente con credenciales reales de Imprenta Digital o Impresora Fiscal homologada.
