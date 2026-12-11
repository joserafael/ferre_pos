# FerrePOS — Sistema POS, Inventario Fraccionado y Facturación Bimonetaria (USD / VES)

Sistema completo de Punto de Venta (POS), control de inventario con soporte para unidades fraccionadas, facturación bimonetaria (Dólares **USD** y Bolívares **VES**) y emisión fiscal legal **SENIAT** desarrollado para ferreterías y comercios de materiales de construcción en Venezuela. El proyecto adopta una arquitectura desacoplada compuesta por una API RESTful en **CodeIgniter 4 (PHP 8.6)**, base de datos relacional **MySQL 8.0**, caché y control de concurrencia en **Redis** y un Frontend SPA en **Vue 3**, totalmente orquestados con **Docker Compose** (desarrollo y producción vía Coolify).

> Para consultar la guía operativa paso a paso (cobro bimonetario, inventario fraccionado, cierre de caja y kardex), accede al [Manual de Usuario](./docs/MANUAL_DE_USUARIO.md).

---

## Arquitectura y Stack Tecnológico

1. **Separación Estricta (Desacoplada)**:
   - Backend y Frontend operan de forma independiente, comunicándose exclusivamente vía JSON sobre HTTP REST (`/api`).
2. **Backend (`ferre_pos_api` — CodeIgniter 4.7 / PHP 8.6-FPM)**:
   - Controladores RESTful basados en `ResourceController` y `ResponseTrait`.
   - Autenticación stateless mediante tokens **JWT (HS256)** con filtro dedicado (`JwtAuthFilter`) y soporte CORS (`CorsFilter`).
   - Respuestas JSON estandarizadas en formato `{"status": 200, "error": null, "messages": "...", "data": {...}}`.
   - Versionado de esquema y carga inicial mediante Migrations y Seeders de CodeIgniter 4.
3. **Base de Datos (MySQL 8.0 / InnoDB)**:
   - Uso estricto de precisión exacta (prohibido `FLOAT` o `DOUBLE`) para evitar errores de redondeo:
     - Montos monetarios (`costo_usd`, `precio_venta_usd`, subtotales, impuestos e IGTF): `DECIMAL(14,2)`.
     - Tasas de cambio (`tasa_ves`, `tasa_aplicada`): `DECIMAL(12,4)`.
     - Cantidades e inventario (`stock_actual`, `stock_minimo`, `factor_conversion`, `cantidad`): `DECIMAL(12,3)` para ventas fraccionadas (metros, kilos, litros).
   - Transacciones ACID (`$db->transStart()` / `$db->transComplete()`) con bloqueo pesimista (`FOR UPDATE`) en compras, ajustes y ventas.
4. **Caché en Memoria, Concurrencia y Seguridad (Redis + Predis)**:
   - Cliente Redis dual centralizado en `RedisService`: utiliza `phpredis` cuando está disponible y cambia automáticamente a **`predis/predis`** (PHP puro, 100% compatible con PHP 8.6 en producción).
   - Caché de baja latencia para tasa de cambio activa, categorías, unidades, métodos de pago y páginas del catálogo de productos, con invalidación automática al modificar stock o tasas.
   - Reservas temporales de inventario multi-caja y cerrojos atómicos distribuidos (Mutex `SET NX EX` + scripts Lua) durante el cobro.
   - Control de tráfico con `RateLimitFilter` (15 req/min en login, 180 req/min en la API) y lista negra (*Blacklist*) de tokens JWT para cierre de sesión y revocación inmediata.
5. **Frontend (`ferre_pos_web` — Vue 3 + Vite + Pinia)**:
   - Vue 3 con Composition API (`<script setup>`), Pinia (`auth`, `tasa`, `pos`, `caja`, `config`), Vue Router y Axios.
   - Buscador **Autocomplete** en tiempo real en el POS (con soporte para teclado y lector de código de barras), paginación en servidor (`PaginationBar`) y selector inteligente de productos (`ProductAutocomplete`).
   - Visualización simultánea de precios, subtotales, IVA, IGTF, pagos mixtos y vueltos en USD y VES calculados en tiempo real según la tasa BCV activa.

---

## Principales Reglas de Negocio

### 1. Gestión Bimonetaria (USD / VES)
- **Moneda ancla:** Dólar estadounidense (USD).
- Las entradas de inventario / compras pueden registrarse en USD o VES, convirtiendo siempre el costo a USD y congelando la tasa aplicada en el documento.
- El precio en Bolívares se calcula dinámicamente (`precio_venta_usd * tasa_activa`) en el POS, y cada venta emitida congela los montos en ambas monedas junto con `tasa_cambio_id` y `tasa_aplicada` del momento de la transacción.

### 2. Categorías, Unidades de Medida y Factor de Conversión
- Catálogo de categorías de ferretería (Electricidad, Plomería, Tornillería y Fijación, Construcción, Herramientas, Pinturas y Químicos).
- Unidades de medida (`UND`, `M`, `KG`, `L`, `CAJA`, `ROLLO`) con indicador booleano `permite_decimales`.
- Soporte de `factor_conversion` en los productos para convertir automáticamente unidades de compra en unidades de venta al registrar facturas de proveedores (ej.: compra de `1 ROLLO` equivalente a `100.000 M` para venta fraccionada al detal por metro).

### 3. Kardex Inmutable
- Ninguna modificación en `productos.stock_actual` ocurre sin generar un registro auditable en `movimientos_inventario`.
- Tipos de movimiento soportados:
  - `ENTRADA_COMPRA`
  - `SALIDA_VENTA`
  - `ANULACION_VENTA`
  - `AJUSTE_POSITIVO`
  - `AJUSTE_NEGATIVO`

### 4. Facturación y Multipago Mixto (`venta_pagos`)
- Métodos de pago preconfigurados:
  - `EFECTIVO_VES` (VES — sin referencia obligatoria)
  - `EFECTIVO_USD` (USD — sin referencia obligatoria)
  - `PUNTO_DEBITO` (VES — requiere referencia/lote)
  - `PUNTO_CREDITO` (VES — requiere referencia/lote)
  - `BINANCE` (USD — requiere referencia/Order ID)
  - `ZELLE` (USD — requiere referencia)
  - `PAGO_MOVIL` (VES — requiere referencia)
- Una misma factura acepta múltiples abonos combinando USD y VES, calculando el equivalente en USD de cada fracción y registrando el vuelto entregado en USD y/o VES.

### 5. Apertura, Arqueo y Cierre de Caja Bimonetario (`caja_sesiones`)
- Todo cajero u operador debe abrir su turno de caja (indicando fondo de vuelto inicial en USD y VES) antes de facturar en el POS.
- Durante el turno, el sistema calcula en tiempo real el efectivo esperado en gaveta (`Fondo Inicial + Ventas en Efectivo - Vueltos`) y el resumen por método de pago.
- Al cerrar el turno, el operador ingresa el conteo físico en USD y VES para generar el comprobante de cierre y auditar sobrantes o faltantes.

### 6. Facturación Fiscal Legal SENIAT (Venezuela — SNAT/2024/000102 y SNAT/2024/000121)
- **Arquitectura Strategy (`app/Libraries/Fiscal/`):** Delega la emisión fiscal a una **Imprenta Digital Autorizada** vía API REST (The Factory HKA, Unidigital, CG Imprenta o REST genérica) o a una **Impresora Fiscal homologada** mediante Spooler HTTP local (TFHKA, Bixolon, Hasar), sin conexión directa a los servidores del SENIAT.
- **Modo Sandbox / Simulador integrado:** Permite probar todo el flujo fiscal (número de factura fiscal, número de control SENIAT, serial de máquina fiscal y nota de crédito) sin credenciales de producción.
- **Control flexible:** Configurable desde **Ajustes del Establecimiento** (`configuracion_empresa`) con opción de permitir al cajero elegir por venta en el POS entre `Nota / No Fiscal`, `Imprenta Digital` e `Impresora Fiscal`.
- **Tributación en VES e IGTF (3%):** Calcula `base_imponible_ves`, `monto_exento_ves`, `monto_iva_ves` e **IGTF (3%)** en tiempo real exclusivamente sobre la fracción pagada en divisas/cripto (`EFECTIVO_USD`, `ZELLE`, `BINANCE`), sin aplicarlo sobre pagos en Bolívares.
- **Validación fiscal y anulación:** Normaliza y valida RIF/Cédula en formato venezolano (`V-`, `E-`, `J-`, `P-`, `G-`), Razón Social, Dirección Fiscal y Teléfono del cliente (con límite opcional para Consumidor Final). Al anular una factura fiscal emitida, genera obligatoriamente una **Nota de Crédito Fiscal** antes de revertir el inventario en el Kardex, y permite reintentar emisiones con `estado_fiscal = ERROR`.

---

## Capturas de Pantalla

### 1. Punto de Venta (POS) Bimonetario
Interfaz ágil de mostrador con visualización simultánea de precios en USD y VES según la tasa BCV activa, atajos de fraccionamiento rápido (`+0.25`, `+0.50`, `+2.50`), buscador inteligente y ticket interactivo.

![Punto de Venta (POS) Bimonetario](./imagenes/2.png)

---

### 2. Cobro con Multipago Mixto (USD / VES) y Vuelto
Modal de cobro que congela la tasa de cambio de la factura y permite combinar distintos métodos de pago en la misma operación, calculando equivalencias, IGTF 3% y vuelto en tiempo real.

![Cobro con Multipago Mixto](./imagenes/3.png)

---

### 3. Dashboard Operacional Bimonetario
Panel con indicadores en tiempo real: ventas del día en USD y VES, facturación acumulada, valoración del inventario a costo, tasa BCV vigente, ingresos por método de pago y alertas de stock mínimo.

![Dashboard Operacional Bimonetario](./imagenes/5.png)

---

### 4. Actualización e Histórico de Tasa de Cambio (BCV)
Control de la tasa oficial BCV activa en todo el sistema, manteniendo historial auditable con fecha, hora exacta y usuario responsable de cada actualización.

![Actualización de la Tasa de Cambio](./imagenes/1.png)

---

### 5. Kardex Inmutable y Trazabilidad de Inventario
Consulta completa de todos los movimientos de inventario con precisión de 3 decimales, stock anterior vs. resultante, costos unitarios bimonetarios y vínculo con facturas y entradas de compra.

![Kardex de Inventario](./imagenes/4.png)

---

### 6. Ajustes del Establecimiento y Modo Fiscal SENIAT
Panel de configuración para activar la facturación legal SENIAT (Imprenta Digital SNAT/2024/000102 e Impresora Fiscal SNAT/2024/000121), modo Sandbox, alícuota IGTF 3% y prueba de conexión.

![Configuración Fiscal SENIAT](./imagenes/6_config_seniat.png)

---

### 7. POS con Selector de Emisión Fiscal SENIAT
Selector en vivo por venta para alternar entre `Nota / No Fiscal`, `Imprenta Digital` e `Impresora Fiscal`, con validación automática de RIF/Cédula venezolano.

![POS con Selector Fiscal SENIAT](./imagenes/7_pos_seniat.png)

---

### 8. Detalle de Factura Fiscal SENIAT (VES / USD)
Desglose tributario en Bolívares (Base Imponible, Exento, IVA, Base IGTF e IGTF 3%), fecha en español (`DD/MM/AAAA AM/PM`), serial de máquina o número de control SENIAT.

![Detalle de Factura Fiscal SENIAT](./imagenes/8_detalle_fiscal_seniat.png)

---

## Estructura del Proyecto

```text
ferre_pos/
├── docs/                                    # Documentación operativa, manuales y colección Postman
│   ├── FerrePOS_API.postman_collection.json # Colección oficial Postman v2.1
│   └── MANUAL_DE_USUARIO.md
├── docker/
│   └── nginx/
│       ├── default.conf                     # Nginx para entorno de desarrollo
│       └── prod.conf                        # Nginx de producción (Vue SPA en / + FastCGI /api)
├── ferre_pos_api/                           # Backend RESTful API en CodeIgniter 4
│   ├── app/
│   │   ├── Controllers/Api/                 # Auth, Caja, Cajero, Catalogo, Categoria, Cliente, Configuracion, Dashboard, Inventario, Pos, Presupuesto, Producto, TasaCambio, Venta
│   │   ├── Database/
│   │   │   ├── Migrations/                  # Esquema completo MySQL 8 InnoDB (incluye soporte fiscal SENIAT)
│   │   │   └── Seeds/                       # Carga inicial (InitialFerrePosSeeder)
│   │   ├── Filters/                         # JwtAuthFilter (blacklist Redis), CorsFilter y RateLimitFilter
│   │   ├── Libraries/                       # JwtLib (HS256), RedisService, AsistenteIaService y Fiscal/ (Strategy SENIAT)
│   │   └── Models/                          # Modelos de datos y paginación
│   └── composer.json                        # Dependencias PHP (CodeIgniter 4 + predis/predis)
├── ferre_pos_web/                           # Frontend SPA en Vue 3 + Vite + Pinia
│   ├── src/
│   │   ├── components/                      # Componentes reutilizables (EmpresaFacturaHeader, PaginationBar, ProductAutocomplete)
│   │   ├── layouts/                         # Layout principal con barra superior de tasa BCV activa
│   │   ├── router/                          # Rutas protegidas de la aplicación
│   │   ├── services/                        # Cliente HTTP Axios con interceptores JWT
│   │   ├── stores/                          # Stores Pinia (auth, tasa, pos, caja, config)
│   │   ├── utils/                           # Utilidades (formateo de fecha/hora en español AM/PM)
│   │   └── views/                           # Login, Pos, Caja, Productos, Categorias, Inventario, Ventas, Presupuestos, Configuracion, Cajeros, Dashboard
│   └── vite.config.js                       # Configuración de Vite y proxy de desarrollo
├── Dockerfile.php                           # Imagen PHP-FPM para desarrollo
├── Dockerfile.php.prod                      # Imagen PHP 8.6-FPM optimizada para producción (Composer --no-dev + migración automática)
├── Dockerfile.web                           # Imagen Node 20 Alpine para desarrollo (Vite dev server)
├── Dockerfile.web.prod                      # Build multi-stage (Node 20 build + Nginx Alpine estático)
├── docker-compose.yml                       # Orquestación de desarrollo local
└── docker-compose.prod.yml                  # Orquestación de producción (lista para Coolify)
```

---

## Esquema de Base de Datos

La base de datos relacional `ferre_pos_db` está compuesta por las siguientes tablas:

- `usuarios`: Operadores del sistema con roles `ADMIN` y `CAJERO`.
- `tasas_cambio`: Histórico de tasas USD/VES con indicador de tasa `activa`.
- `categorias`: Clasificación del catálogo de productos.
- `unidades_medida`: Unidades enteras y fraccionadas (`permite_decimales`).
- `metodos_pago`: Métodos de pago en `USD` y `VES` y exigencia de número de referencia/lote.
- `productos`: Catálogo con `unidad_compra_id`, `unidad_venta_id`, `factor_conversion`, costos/precios en USD, alícuota de IVA y stock fraccionado.
- `clientes`: Registro de clientes por documento (Cédula/RIF) y datos fiscales/contacto.
- `caja_sesiones`: Turnos de apertura y cierre de caja, fondos iniciales, efectivo esperado, conteo físico y diferencias.
- `entradas_inventario` y `entrada_detalles`: Encabezado y detalles de compras a proveedores en USD o VES.
- `movimientos_inventario`: Kardex inmutable con stock anterior, cantidad, stock resultante y costos unitarios en ambas monedas.
- `ventas`, `venta_detalles` y `venta_pagos`: Facturas/ventas emitidas (vinculadas a `caja_sesion_id`), columnas fiscales SENIAT (`tipo_emision`, `estado_fiscal`, `numero_factura_fiscal`, `numero_control_fiscal`, `serial_maquina_fiscal`, `numero_nota_credito_fiscal`, bases/impuestos en VES, IGTF 3% y auditoría JSON), detalles vendidos y desglose de pagos mixtos.
- `presupuestos` y `presupuesto_detalles`: Presupuestos web con vigencia de 24 horas y envío directo a facturación en el POS.
- `configuracion_empresa`: Datos fiscales del establecimiento (Razón Social, RIF, dirección) y parámetros del módulo fiscal SENIAT (modo activo, Imprenta Digital, Impresora Fiscal, Sandbox e IGTF).

---

## Ejecución Local (Desarrollo con Docker)

### Prerrequisitos
- Docker
- Docker Compose

### 1. Levantar los contenedores
En la raíz del proyecto, ejecuta:

```bash
docker compose up -d --build
```

### 2. Ejecutar migraciones y seeder inicial (primera vez)
```bash
docker exec ferre_pos_app php spark migrate --all
docker exec ferre_pos_app php spark db:seed InitialFerrePosSeeder
```

### 3. Servicios y Puertos (Desarrollo)

| Servicio | Contenedor | URL / Puerto en el Host | Descripción |
| :--- | :--- | :--- | :--- |
| Frontend SPA (Vue 3) | `ferre_pos_web` | `http://localhost:5173` | Interfaz web (POS y Administración) |
| Backend API (Nginx + PHP) | `ferre_pos_nginx` / `ferre_pos_app` | `http://localhost:8080/api` | API RESTful en CodeIgniter 4 |
| MySQL 8.0 | `ferre_pos_mysql` | `127.0.0.1:33061` | Base de datos `ferre_pos_db` (usuario: `user` / clave: `password`) |
| Redis | `ferre_pos_redis` | `127.0.0.1:63791` | Caché en memoria, locks y blacklist JWT |
| Redis Commander | `ferre_pos_redis_commander` | `http://localhost:8081` | Interfaz web para inspeccionar Redis |
| MailHog | `ferre_pos_mailhog` | `http://localhost:8025` | Interfaz web de pruebas de correo (SMTP en puerto `1025`) |

### Credenciales Iniciales del Seeder (Entorno Local)
Tras ejecutar `InitialFerrePosSeeder`:
- **Administrador:** `admin` / `admin123`
- **Cajero:** `cajero` / `cajero123`

> **Atención:** En producción, cambia inmediatamente las contraseñas por defecto luego del primer ingreso.

---

## Despliegue en Producción (Docker Compose + Coolify)

El proyecto cuenta con una configuración dedicada de producción ([docker-compose.prod.yml](./docker-compose.prod.yml)) diseñada para despliegue automático desde GitHub mediante **Coolify** (con HTTPS automático vía Traefik / Let's Encrypt):

- **Arquitectura de dominio único (sin CORS):** el servicio `web` ([Dockerfile.web.prod](./Dockerfile.web.prod) + [docker/nginx/prod.conf](./docker/nginx/prod.conf)) sirve el build estático de Vue 3 en `/` y reenvía `/api` directamente vía FastCGI al contenedor `app` (PHP 8.6-FPM).
- **Migraciones automáticas:** el contenedor `app` ([Dockerfile.php.prod](./Dockerfile.php.prod)) espera el healthcheck de MySQL y Redis y ejecuta `php spark migrate --all` al iniciar.
- **Persistencia:** volúmenes dedicados para MySQL (`mysql_data`), Redis (`redis_data`), archivos subidos (`api_uploads`) y logs (`api_logs`).

### Variables de Entorno Necesarias (Coolify)

```env
APP_BASE_URL=https://pos.tudominio.com/
MYSQL_DATABASE=ferre_pos_db
MYSQL_USER=ferre_user
MYSQL_PASSWORD=tu_clave_segura_mysql
MYSQL_ROOT_PASSWORD=tu_clave_segura_root
JWT_SECRET=tu_clave_jwt_aleatoria_de_al_menos_32_caracteres
JWT_TTL=86400
# Opcional — valores por defecto fiscales SENIAT (también configurables desde Ajustes en la UI)
FISCAL_DRIVER=none
FISCAL_SANDBOX=true
```

### Paso a paso resumido en Coolify
1. Crea un nuevo recurso **Docker Compose** apuntando a este repositorio (rama `main`) y define **Docker Compose Location** como `/docker-compose.prod.yml`.
2. Asocia el dominio público (ej.: `https://pos.tudominio.com`) únicamente al servicio **`web`**.
3. Completa las variables de entorno anteriores en la pestaña **Environment Variables** y haz clic en **Deploy**.
4. *(Opcional)* Para despliegue continuo en cada `git push`, configura el Webhook de GitHub (o conecta una GitHub App en Coolify).

---

## Principales Endpoints de la API (`/api`)

> Una colección completa lista para importar está disponible en [docs/FerrePOS_API.postman_collection.json](./docs/FerrePOS_API.postman_collection.json), organizada por carpetas y con captura automática del token JWT al iniciar sesión.

- `POST /api/auth/login` | `GET /api/auth/me` | `POST /api/auth/logout`: Autenticación JWT, consulta de sesión y revocación inmediata en la blacklist de Redis.
- `GET /api/caja/actual` | `POST /api/caja/abrir` | `POST /api/caja/cerrar` | `GET /api/caja/historial` | `GET /api/caja/{id}`: Gestión completa de apertura, arqueo bimonetario y cierre de caja.
- `POST /api/pos/reservar-stock` | `POST /api/pos/liberar-stock` | `GET /api/pos/stock-disponible/{id}`: Reservas temporales y disponibilidad en tiempo real multi-caja en Redis.
- `GET /api/dashboard`: Resumen de indicadores (ventas del día en USD/VES, alertas de stock bajo, tasa BCV vigente y últimas ventas).
- `GET /api/tasas/activa`: Consulta pública de la tasa de cambio vigente (en caché Redis).
- `GET /api/tasas` | `POST /api/tasas`: Histórico y registro de nueva tasa de cambio USD/VES.
- `GET /api/categorias` | `POST /api/categorias` | `PUT /api/categorias/{id}` | `DELETE /api/categorias/{id}`: CRUD de categorías (`?page=&per_page=&q=`).
- `GET /api/unidades-medida` | `POST /api/unidades-medida`: Catálogo de unidades de medida.
- `GET /api/metodos-pago`: Catálogo de métodos de pago activos.
- `GET /api/productos` | `GET /api/productos/{id}` | `POST /api/productos` | `PUT /api/productos/{id}` | `DELETE /api/productos/{id}`: Gestión de productos con paginación y caché por página en Redis (`?page=&per_page=&q=&categoria_id=`).
- `GET /api/inventario/entradas` | `GET /api/inventario/entradas/{id}` | `POST /api/inventario/entradas`: Registro y consulta paginada de compras a proveedores con conversión de unidades.
- `POST /api/inventario/ajustes`: Ajustes positivos y negativos de inventario.
- `GET /api/inventario/kardex`: Consulta paginada del Kardex inmutable con filtros por producto, tipo y búsqueda (`?page=&per_page=&q=`).
- `GET /api/ventas` | `GET /api/ventas/{id}` | `POST /api/ventas` | `POST /api/ventas/{id}/anular` | `POST /api/ventas/{id}/reintentar-fiscal`: Emisión de ventas bimonetarias (No Fiscal o Fiscal SENIAT con IGTF 3%), bloqueo distribuido en Redis, Nota de Crédito Fiscal en anulaciones con reversión en Kardex y reintento fiscal en caso de error.
- `GET /api/presupuestos` | `GET /api/presupuestos/{id_o_codigo}` | `PUT /api/presupuestos/{id_o_codigo}` | `POST /api/presupuestos/{id_o_codigo}/preparar-facturacion`: Gestión de presupuestos web (listado, detalle, edición de ítems, actualización de tasa con renovación de 24h y envío al POS).
- `GET /api/configuracion/empresa` | `PUT /api/configuracion/empresa` | `POST /api/configuracion/fiscal/probar`: Consulta y actualización de los datos del establecimiento, configuración del modo fiscal SENIAT y prueba de conectividad con el proveedor fiscal.
- `GET /api/cajeros` | `POST /api/cajeros` | `PUT /api/cajeros/{id}` | `GET /api/cajeros/{id}/ventas` | `POST /api/cajeros/{id}/revocar-sesiones`: Gestión de cajeros, histórico y revocación masiva de sesiones JWT.
- `GET /api/publico/productos` | `GET /api/publico/productos/{id}` | `GET /api/publico/categorias` | `GET /api/publico/captcha` | `POST /api/publico/presupuestos` | `GET /api/publico/presupuestos/{codigo}`: Catálogo público de solo lectura y generación de presupuestos web con vigencia de 24h.
- `GET /api/publico/asistente/info` | `POST /api/publico/asistente/chat` | `POST /api/publico/asistente/voz` | `POST /api/publico/asistente/reiniciar`: Asistente virtual IA público (Google Gemini) integrado al inventario y presupuestos.

---

## Comandos Útiles de Mantenimiento

```bash
# Ver el estado de todos los contenedores
docker compose ps

# Seguir logs en tiempo real
docker compose logs -f

# Ejecutar comandos Spark de CodeIgniter dentro del contenedor PHP
docker exec ferre_pos_app php spark routes

# Detener los contenedores conservando los datos de MySQL y Redis
docker compose down

# Detener los contenedores y eliminar los volúmenes de datos
docker compose down -v
```

---

## Pruebas Automatizadas

### Backend (PHPUnit 10)
```bash
# En Docker:
docker exec -t ferre_pos_app ./vendor/bin/phpunit

# O localmente:
cd ferre_pos_api && ./vendor/bin/phpunit
```

### Frontend (Vitest y Vue Test Utils)
```bash
# En Docker:
docker exec -t ferre_pos_web npm run test

# O localmente:
cd ferre_pos_web && npm run test
```

---

## Contribuciones

Las contribuciones son bienvenidas. Para colaborar con mejoras, correcciones o nuevas funcionalidades:

1. Haz un **Fork** del repositorio.
2. Crea una rama para tu cambio (`git checkout -b feature/nueva-funcionalidad`).
3. Implementa tus cambios y verifica que las pruebas pasen (`phpunit` y `npm run test`).
4. Haz commit de los cambios (`git commit -m 'feat: agregar nueva funcionalidad'`).
5. Sube tu rama (`git push origin feature/nueva-funcionalidad`).
6. Abre un **Pull Request**.

Para cambios mayores o propuestas de arquitectura, abre primero un *issue* para conversarlo.

---

## Licencia

Este proyecto está bajo la Licencia MIT. Consulta el archivo [LICENSE](./LICENSE) para más detalles.
