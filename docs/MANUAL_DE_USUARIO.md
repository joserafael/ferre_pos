# FerrePOS - Manual de Usuario y Operaciones

Sistema Integral de Punto de Venta (POS), Inventario Fraccionado y Facturación Bimonetaria (USD / VES) diseñado para ferreterías y comercios afines en Venezuela.

---

## Tabla de Contenidos

1. [Introducción y Conceptos Fundamentales](#1-introducción-y-conceptos-fundamentales)
2. [Acceso al Sistema y Roles](#2-acceso-al-sistema-y-roles)
3. [Ajustes del Establecimiento y Facturación Fiscal SENIAT](#3-ajustes-del-establecimiento-y-facturación-fiscal-seniat)
4. [Gestión de la Tasa de Cambio Oficial (USD / VES)](#4-gestión-de-la-tasa-de-cambio-oficial-usd--ves)
5. [Apertura, Arqueo y Cierre de Caja](#5-apertura-arqueo-y-cierre-de-caja)
6. [Punto de Venta (POS) y Venta Fraccionada](#6-punto-de-venta-pos-y-venta-fraccionada)
7. [Cobro, Multipago Mixto (USD / VES) e IGTF 3%](#7-cobro-multipago-mixto-usd--ves-e-igtf-3)
8. [Gestión de Inventario, Compras y Kardex](#8-gestión-de-inventario-compras-y-kardex)
9. [Dashboard Operativo y Paginación del Catálogo](#9-dashboard-operativo-y-paginación-del-catálogo)
10. [Historial de Facturas, Reintento Fiscal y Anulaciones](#10-historial-de-facturas-reintento-fiscal-y-anulaciones)
11. [Preguntas Frecuentes y Solución de Problemas](#11-preguntas-frecuentes-y-solución-de-problemas)

---

## 1. Introducción y Conceptos Fundamentales

FerrePOS está diseñado para responder a las dinámicas del comercio ferretero venezolano:

- **Moneda Ancla (USD)**: Todos los costos, márgenes de ganancia y precios base de venta se estructuran en Dólares Estadounidenses (USD) para proteger el valor de reposición del inventario ante fluctuaciones cambiarias.
- **Facturación Bimonetaria Transparente**: Los precios en Bolívares (VES) se calculan en vivo mediante la Tasa Oficial del Banco Central de Venezuela (BCV). Al momento de emitir una factura, la tasa queda **congelada e inmutable** en el registro fiscal.
- **Inventario Fraccionado de Alta Precisión (`DECIMAL 12,3`)**: Soporte nativo para vender y controlar existencias de productos por metros (cables, mangueras), kilogramos (clavos, alambres, tornillos a granel) o litros (thinner, pinturas, solventes) con 3 decimales de exactitud (ej. `0.250 KG`, `1.500 M`).
- **Kardex Inmutable**: Cada entrada, venta o ajuste genera un registro auditable e irreversible que garantiza la trazabilidad física y contable del almacén.

---

## 2. Acceso al Sistema y Roles

### 2.1. Inicio de Sesión
Ingrese a la dirección web local del sistema (por defecto `http://localhost:5173` o la dirección IP de su servidor de red local) e introduzca sus credenciales de usuario.

### 2.2. Perfiles y Permisos

| Rol | Módulos Accesibles | Responsabilidades Principales |
| :--- | :--- | :--- |
| **ADMIN** (Administrador) | Acceso total: Dashboard, POS, Apertura/Cierre de Caja, Facturación, Presupuestos Web, Catálogo de Productos, Compras/Kardex, Tasas de Cambio, Categorías, Gestión de Cajeros y Ajustes del Establecimiento/SENIAT. | Fijar la tasa oficial diaria, configurar los datos fiscales y el modo SENIAT, registrar compras a proveedores, dar de alta productos, realizar ajustes de inventario, auditar arqueos de caja, reintentar emisiones fiscales y anular facturas. |
| **CAJERO** (Operador de Caja) | Apertura/Cierre de Caja, Punto de Venta (POS), Búsqueda Autocomplete de Productos, Emisión de Tickets y Consulta de Facturas Realizadas en su turno. | Abrir su turno con el fondo inicial, atender al cliente en mostrador, despachar artículos fraccionados, registrar pagos mixtos y realizar su arqueo al cierre. |

---

## 3. Ajustes del Establecimiento y Facturación Fiscal SENIAT

Antes de emitir facturas fiscales legales en Venezuela, el **Administrador** debe configurar los datos del comercio en el módulo **Ajustes del Establecimiento** (`/configuracion`).

![Configuración de Facturación Fiscal SENIAT](../imagenes/6_config_seniat.png)

### 3.1. Datos Obligatorios del Comercio
- **Nombre del Establecimiento**, **Razón Social**, **RIF** (ej. `J-12345678-9`) y **Dirección Fiscal** (obligatorios para facturación SENIAT).
- **Email** y **WhatsApp** (opcionales, se muestran en el encabezado del comprobante).

### 3.2. Configuración del Modo Fiscal SENIAT
En la sección **🏛️ Facturación Fiscal SENIAT (Venezuela)** se puede activar el módulo fiscal cumpliendo las providencias **SNAT/2024/000102** (Imprenta Digital) y **SNAT/2024/000121** (Impresora Fiscal):
1. **Activar Modo Fiscal SENIAT**: Enciende las funciones fiscales en el POS.
2. **Modo de Emisión por Defecto**:
   - `Nota de Entrega / No Fiscal`
   - `Imprenta Digital API (SNAT/2024/000102)`: Configure el proveedor homologado (`The Factory HKA`, `Unidigital`, `CG Imprenta` o REST genérica), la URL base y el Bearer Token.
   - `Impresora Fiscal Local (SNAT/2024/000121)`: Configure la URL del Spooler local (ej. `http://127.0.0.1:8123`) y el serial de la máquina fiscal.
3. **Permitir elegir modo por venta en el POS**: Si está activo, el cajero podrá alternar en cada venta entre `Nota / No Fiscal`, `Imprenta Digital` e `Impresora Fiscal`. Si se desactiva, todas las ventas salen bajo el modo fijo configurado.
4. **Modo Sandbox / Simulador**: Permite probar la emisión completa (número de factura fiscal, número de control SENIAT, serial de máquina y notas de crédito) sin credenciales de producción.
5. **IGTF en Divisas / Cripto**: Activa el cálculo automático del **3%** (configurable) sobre pagos en `Efectivo USD`, `Zelle` y `Binance`.
6. **Límite Consumidor Final (Bs.)**: Opcional. Si se deja en `0.00`, siempre exigirá los datos fiscales completos del cliente.
7. **Probar Conexión Fiscal**: Permite verificar en vivo que el proveedor o simulador responde correctamente antes de facturar.

---

## 4. Gestión de la Tasa de Cambio Oficial (USD / VES)

La tasa de cambio oficial rige la conversión automática de todos los precios visibles en el mostrador y en los tickets.

![Gestión de Tasa de Cambio](../imagenes/1.png)

### 4.1. Consulta de la Tasa Activa
En la barra superior de la aplicación siempre se visualiza la tasa activa en formato:
`TASA ACTIVA (BCV Oficial): Bs. [TASA] / $1`.

### 4.2. Actualizar la Tasa de Cambio Diaria (Rol Administrador)
1. En la barra superior, haga clic en el botón amarillo **Cambiar** o navegue al módulo **Tasas de Cambio**.
2. En la ventana modal:
   - **Tasa Oficial (Bs. por 1 USD)**: Ingrese el valor publicado por el Banco Central de Venezuela (con hasta 4 decimales, ej. `889.5754`).
   - **Fuente / Referencia**: Por defecto "BCV Oficial" o la especificación correspondiente a la fecha.
3. Haga clic en **Guardar y Activar**.
4. Inmediatamente todos los terminales y pantallas del POS actualizarán los precios en Bolívares en tiempo real.
5. El sistema conserva un historial inmutable con fecha, hora exacta y el usuario que realizó la actualización.

> **Importante**: Actualizar la tasa **no altera** las facturas previamente emitidas. Cada factura conserva para siempre la tasa con la que fue procesada.

---

## 5. Apertura, Arqueo y Cierre de Caja

Para garantizar el control financiero de cada turno, **es obligatorio abrir caja antes de emitir facturas** en el Punto de Venta.

### 5.1. Apertura de Caja (Inicio de Turno)
Puede abrir caja desde el menú **🔐 Apertura & Cierre de Caja** (`/caja`) o directamente desde el banner **Apertura Rápida** en la parte superior del POS (`/pos`):
1. Ingrese el **Fondo Inicial Efectivo USD ($)** y el **Fondo Inicial Efectivo Bolívares (Bs.)** disponibles en gaveta para dar vueltos.
2. Opcionalmente agregue una observación (ej. `"Turno mañana - Caja 1"`).
3. Pulse **🔓 Abrir Caja**. El sistema registrará la hora exacta y la tasa de cambio vigente.

### 5.2. Monitoreo en Vivo y Cierre de Caja (Arqueo Bimonetario)
Durante el turno, en `/caja` podrá consultar en tiempo real:
- Cantidad de facturas emitidas y anuladas en el turno.
- Total vendido en USD y Bolívares, más el **desglose por método de pago** (`Efectivo USD`, `Efectivo VES`, `Punto`, `Pago Móvil`, `Zelle`, `Binance`).
- **Efectivo esperado en gaveta**: `Fondo Inicial + Ventas en Efectivo - Vueltos entregados`.

Al finalizar la jornada:
1. Haga clic en **🔒 Realizar Arqueo y Cerrar Caja**.
2. Cuente el dinero físico en gaveta e ingrese **Efectivo Contado USD ($)** y **Efectivo Contado Bolívares (Bs.)**.
3. El sistema calculará en vivo si el arqueo cuadra o si existe diferencia (sobrante/faltante).
4. Confirme el cierre para emitir el **Comprobante de Arqueo** y dejar registro en el historial paginado.

---

## 6. Punto de Venta (POS) y Venta Fraccionada

La interfaz del POS está optimizada para trabajo continuo y ágil en mostrador, permitiendo operaciones con teclado y lector de código de barras sin recargar miles de tarjetas en pantalla.

![Punto de Venta Bimonetario](../imagenes/2.png)

### 6.1. Buscador Autocomplete y Lector de Código de Barras
- **Búsqueda en tiempo real**: Al escribir el nombre del producto, SKU o código de barras en el buscador superior, se despliegan instantáneamente las coincidencias activas con su **SKU, categoría, stock disponible y precios en USD / Bs.**
- **Atajos de teclado**:
  - `↑` / `↓`: Navegar entre las sugerencias.
  - `Enter`: Agrega inmediatamente el producto resaltado (o el de coincidencia exacta de código de barras/SKU) y limpia el buscador para el siguiente escaneo.
  - `Esc`: Limpia la búsqueda actual.
- **Agregados Recientemente**: Cuando el buscador está vacío, el POS muestra los últimos `6` productos vendidos en la sesión para re-agregarlos con un solo clic.

### 6.2. Venta de Productos Fraccionados
Los productos fraccionables se identifican con la etiqueta de su unidad (`M`, `KG`, `L`):
1. **Atajos Rápidos**: En cada sugerencia del autocomplete dispone de botones rápidos (`+0.25`, `+0.50`, `+2.50`).
2. **Cantidad Personalizada**: Agregue el producto al ticket e introduzca la cantidad exacta con hasta 3 decimales (ejemplo: `1.350 M` de cable o `0.750 KG` de clavos).

### 6.3. Selector Fiscal SENIAT y Datos del Cliente en el Ticket

![POS con Selector de Emisión Fiscal SENIAT](../imagenes/7_pos_seniat.png)

1. Si el modo fiscal SENIAT está activo en Ajustes, en la parte superior del **Ticket de Venta Bimonetario** verá el selector de emisión (`Nota / No Fiscal`, `Imprenta Digital`, `Impresora Fiscal`) junto con la etiqueta `SANDBOX` si está en modo pruebas.
2. Introduzca la **Cédula o RIF** del cliente en el campo obligatorio y pulse **Buscar** (o `Enter`).
   - El sistema normaliza automáticamente formatos venezolanos comunes (ej. `12345678` → `V-12345678`, `V12345678` → `V-12345678`, `J401234567` → `J-40123456-7`).
3. Cuando la venta es **Fiscal SENIAT**, son obligatorios **Razón Social / Nombre**, **Teléfono** y **Dirección Fiscal** del cliente.
4. El ticket desglosará automáticamente **Subtotal**, **IVA 16%** y **TOTAL en USD y Bolívares**.

---

## 7. Cobro, Multipago Mixto (USD / VES) e IGTF 3%

Para adaptarse a la realidad financiera y tributaria de Venezuela, FerrePOS permite cancelar una misma factura combinando diversos métodos de pago en divisas y moneda nacional.

![Cobro Multipago Mixto](../imagenes/3.png)

### 7.1. Flujo de Cobro Paso a Paso
1. En el Ticket de Venta, haga clic en el botón **Cobrar / Multipago Mixto (USD + Bs.)**.
2. Se desplegará la ventana de liquidación con la **tasa congelada** de la transacción.
3. Seleccione el **Método de Pago**:
   - `Efectivo USD`: Pagos en dólares en billete (no requiere referencia; sujeto a IGTF 3% en modo fiscal).
   - `Efectivo VES`: Pagos en bolívares en efectivo (no requiere referencia; exento de IGTF).
   - `Punto Débito (VES)`: Tarjetas de débito bancarias (requiere número de aprobación/lote; exento de IGTF).
   - `Punto Crédito (VES)`: Tarjetas de crédito bancarias (requiere número de aprobación/lote; exento de IGTF).
   - `Pago Móvil (VES)`: Transferencia interbancaria móvil (requiere referencia; exento de IGTF).
   - `Zelle (USD)`: Transferencia en divisas (requiere referencia; sujeto a IGTF 3% en modo fiscal).
   - `Binance Pay (USD)`: Criptoactivos USDT (requiere Order ID; sujeto a IGTF 3% en modo fiscal).
4. Ingrese el **Monto** en la moneda correspondiente y la **Referencia** (si aplica).
5. Haga clic en **+ Añadir**. El abono se sumará a la lista inferior calculando su equivalente exacto en dólares.
6. **Cálculo automático de IGTF (3%)**: En facturas fiscales SENIAT, cada vez que agregue o elimine un abono en divisas/cripto (`Efectivo USD`, `Zelle`, `Binance`), el modal recalcula en tiempo real la base imponible de IGTF, el monto del 3% (en USD y Bs.) y el total final a cubrir.
7. **Repita el paso anterior** para abonar otros métodos hasta cubrir el total.

### 7.2. Control de Vueltos, Impresión y PDF Fiscal
- Si el cliente entrega un monto superior al total, el sistema calculará en tiempo real el **Excedente / Vuelto** tanto en USD como en Bolívares.
- Pulse **✓ Emitir Factura y Descontar Kardex**.
- En el comprobante emitido se mostrará la **fecha y hora en español** (`DD/MM/AAAA hh:mm:ss AM/PM`, hora local de Venezuela), los datos fiscales (Factura Fiscal, Nro. Control SENIAT o Serial de Máquina Fiscal), el desglose tributario en **Bolívares (VES)** (`Exento`, `Base Imponible`, `IVA`, `IGTF 3%`) y el equivalente en USD.
- Puede pulsar **🖨️ Imprimir Comprobante** (imprime solo el recibo limpio, sin botones ni encabezados de ventana) o **📄 Descargar PDF Fiscal** cuando la Imprenta Digital devuelva el enlace del documento.

---

## 8. Gestión de Inventario, Compras y Kardex

El inventario de FerrePOS opera bajo el principio de **Kardex Inmutable**: ninguna existencia se modifica sin dejar rastro auditable.

![Kardex de Inventario](../imagenes/4.png)

### 8.1. Tipos de Movimiento en el Kardex
- `ENTRADA_COMPRA`: Incremento por recepción de mercancía de proveedores.
- `SALIDA_VENTA`: Descuento automático generado inmediatamente al facturar en el POS.
- `ANULACION_VENTA`: Devolución atómica de stock por anulación de factura autorizada.
- `AJUSTE_POSITIVO` / `AJUSTE_NEGATIVO`: Correcciones justificadas por inventario físico o mermas.

### 8.2. Factor de Conversión y Autocompletado en Compras / Ajustes
Muchos productos ferreteros se compran en empaques mayoristas y se venden al detal:
- **Ejemplo**: Se compra un rollo de cable (`ROLLO`) que contiene `100.000` metros.
- Al registrar la compra de `2 ROLLOS`, FerrePOS utiliza el **factor de conversión** (`100.000`) para ingresar automáticamente `200.000 M` al inventario de venta.
- Tanto en el filtro de Kardex como en los modales de **Registrar Compra** y **Ajuste Manual de Stock**, la selección de productos utiliza un buscador **Autocomplete en vivo** por SKU, código de barras o nombre.

### 8.3. Auditoría de Existencias (Paginación)
La tabla de **Kardex** y la de **Entradas de Compra** cuentan con búsqueda en tiempo real y **paginación** (`10 / 25 / 50 / 100` registros por página) para consultar miles de movimientos de forma instantánea.

---

## 9. Dashboard Operativo y Paginación del Catálogo

El Dashboard permite a los administradores y encargados monitorear en tiempo real la salud operativa y financiera del negocio.

![Dashboard Operativo](../imagenes/5.png)

### 9.1. Indicadores Principales
1. **Ventas de Hoy**: Total facturado en la jornada expresado en USD y VES, y cantidad de comprobantes emitidos.
2. **Facturación Acumulada**: Histórico de facturación del período.
3. **Valorización del Inventario**: Costo total del inventario disponible y proyección de venta estimada.
4. **Tasa BCV Aplicada**: Tasa que está rigiendo las transacciones actuales (cacheada en **Redis** para respuestas en `< 1 ms`).

### 9.2. Paginación y Caché en Tiempo Real (Redis)
Todos los listados principales (**Productos, Categorías, Kardex, Entradas, Ventas, Cajeros y Cierres de Caja**) utilizan paginación en servidor con selector de registros por página (`10 / 25 / 50 / 100`) y búsqueda instantánea en vivo.
Además, el catálogo de productos, categorías, unidades, métodos de pago y la tasa activa se cachean en **Redis**, invalidándose automáticamente ante cualquier venta, compra o edición.

### 9.3. Monitor de Stock Crítico
Muestra alertas automáticas de productos cuyo stock actual sea igual o menor a su `stock_minimo`, indicando la necesidad de emitir órdenes de compra a proveedores.

---

## 10. Historial de Facturas, Reintento Fiscal y Anulaciones

### 10.1. Consulta de Ventas y Filtro Fiscal
En el módulo **Facturas & Multipago** (`/ventas`) se pueden consultar todas las ventas emitidas con paginación, filtro por estado (`COMPLETADA` / `ANULADA`), filtro por **modo de emisión** (`No Fiscal`, `Imprenta Digital`, `Impresora Fiscal`) y búsqueda en vivo por número de factura interna, número fiscal, número de control o cliente.

Al abrir el detalle de una factura fiscal se muestra el bloque **🏛️ Datos Fiscales SENIAT** con:
- Estado fiscal (`EMITIDA`, `ERROR`, `ANULADA`) y distintivo `SANDBOX` si fue simulada.
- Nro. de Factura Fiscal, Nro. de Control SENIAT o Serial de Máquina Fiscal, y Nro. de Nota de Crédito (si fue anulada).
- Desglose tributario en Bolívares (`Base Imponible`, `Exento`, `IVA`, `Base IGTF` e `IGTF 3%`).

![Detalle de Factura Fiscal SENIAT](../imagenes/8_detalle_fiscal_seniat.png)

### 10.2. Reintento de Emisión Fiscal (Solo Administrador)
Si una factura fiscal quedó en estado `ERROR` por una falla temporal de conexión con la Imprenta Digital o el Spooler local, la venta y su Kardex permanecen intactos. El administrador puede abrir su detalle en `/ventas` y pulsar **↻ Reintentar Emisión Fiscal** sin duplicar la venta ni volver a descontar stock.

### 10.3. Procedimiento de Anulación y Nota de Crédito Fiscal (Solo Administrador)
1. Localice la factura en el historial.
2. Haga clic en **Anular**.
3. Indique el motivo de la anulación (devolución del cliente, error de carga, etc.).
4. Al confirmar:
   - Si la venta es una **Factura Fiscal SENIAT emitida**, el sistema emite obligatoriamente una **Nota de Crédito Fiscal** referenciando la factura original ante la Imprenta Digital o Máquina Fiscal antes de tocar el inventario.
   - Marca la factura como `ANULADA` (y `estado_fiscal = ANULADA` guardando el número de Nota de Crédito).
   - Genera automáticamente un movimiento `ANULACION_VENTA` en el Kardex devolviendo cada artículo y fracción al inventario disponible.
   - Ajusta los reportes de recaudación, ventas netas y arqueo de caja.

---

## 11. Preguntas Frecuentes y Solución de Problemas

### ¿Por qué el POS indica "Caja Cerrada" al intentar facturar?
Por control de arqueo, cada cajero debe abrir su turno antes de emitir facturas. Puede hacerlo ingresando su fondo inicial en USD/Bs. directamente en el banner superior de `/pos` o en el módulo **🔐 Apertura & Cierre de Caja** (`/caja`).

### ¿Qué sucede si la tasa del BCV cambia a mitad de la tarde?
El administrador debe actualizar la tasa en el módulo de Tasas. A partir de ese segundo, todas las nuevas cotizaciones y tickets del POS adoptarán la nueva tasa. Las facturas ya emitidas en la mañana no sufrirán ninguna modificación, protegiendo la integridad contable.

### ¿Cómo registrar la venta de 1/2 kilo de clavos o 3/4 de metro de manguera?
En el catálogo del POS, pulse el producto y en el campo de cantidad ingrese `0.500` (para 1/2 kilo) o `0.750` (para 3/4 de metro). El sistema calculará el precio exacto proporcional a la fracción.

### ¿Un cliente puede pagar una parte con tarjeta de débito y otra con un billete de $20?
Sí. En el modal de Cobro Multipago, ingrese primero el abono en Dólares (`$20.00` en `Efectivo USD`) y luego ingrese el monto restante por `Punto Débito` con su respectivo número de referencia. Si la factura es fiscal SENIAT con IGTF activo, el sistema calculará automáticamente el 3% de IGTF únicamente sobre los `$20.00` en divisas y no sobre el monto pagado por punto de venta en Bolívares.

### ¿Puedo probar la facturación SENIAT sin tener aún contrato con una Imprenta Digital o Impresora Fiscal?
Sí. En **Ajustes del Establecimiento** (`/configuracion`), active **Modo Fiscal SENIAT** y deje marcada la casilla **Modo Sandbox / Simulador**. Esto genera números de factura fiscal, números de control SENIAT, seriales de máquina fiscal y notas de crédito de prueba para validar todo el flujo en mostrador antes de pasar a producción.

### ¿Qué pasa si falla el internet o la impresora fiscal al emitir una factura SENIAT?
La venta y el descuento de inventario en el Kardex se guardan de forma segura con `estado_fiscal = ERROR` y el detalle del error queda registrado para auditoría. Una vez restablecida la conexión, un Administrador puede ir a **Historial de Facturas** (`/ventas`), abrir el detalle y pulsar **↻ Reintentar Emisión Fiscal**.

### ¿Dónde verificar el inventario de un producto con dudas de existencia?
Consulte el módulo **Kardex** filtrando por el producto deseado. Podrá ver línea por línea cada factura donde salió mercancía y cada compra donde ingresó, con la fecha y el usuario responsable.

---

*FerrePOS — Sistema Ferretero Bimonetario de Venezuela.*

