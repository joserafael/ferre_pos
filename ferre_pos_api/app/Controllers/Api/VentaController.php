<?php

namespace App\Controllers\Api;

use App\Libraries\RedisService;
use App\Models\CajaSesionModel;
use App\Models\ClienteModel;
use App\Models\MetodoPagoModel;
use App\Models\MovimientoInventarioModel;
use App\Models\PresupuestoModel;
use App\Models\ProductoModel;
use App\Models\TasaCambioModel;
use App\Models\UnidadMedidaModel;
use App\Models\VentaDetalleModel;
use App\Models\VentaModel;
use App\Models\VentaPagoModel;
use CodeIgniter\HTTP\ResponseInterface;

class VentaController extends ApiController
{
    public function index(): ResponseInterface
    {
        $estado    = $this->request->getGet('estado');
        $q         = $this->request->getGet('q');
        $usuarioId = $this->request->getGet('usuario_id');
        $auth      = $this->getAuthUser();

        $db = \Config\Database::connect();
        $crearBuilder = static function () use ($db, $auth, $usuarioId, $estado, $q) {
            $b = $db->table('ventas v')
                ->select('v.*, u.nombre as usuario_nombre')
                ->join('usuarios u', 'u.id = v.usuario_id', 'left');

            if (strtoupper((string) ($auth['rol'] ?? '')) === 'CAJERO') {
                $b->where('v.usuario_id', (int) ($auth['uid'] ?? 0));
            } elseif (!empty($usuarioId)) {
                $b->where('v.usuario_id', (int) $usuarioId);
            }

            if (!empty($estado)) {
                $b->where('v.estado', strtoupper($estado));
            }

            if (!empty($q)) {
                $b->groupStart()
                    ->like('v.numero_factura', $q)
                    ->orLike('v.cliente_documento', $q)
                    ->orLike('v.cliente_nombre', $q)
                    ->groupEnd();
            }

            return $b;
        };

        $paginar = $this->wantsPagination();
        if ($paginar) {
            [$page, $perPage] = $this->getPaginationParams(25);
            $total            = (int) $crearBuilder()->countAllResults();
            $meta             = $this->buildPaginationMeta($total, $page, $perPage);
            $offset           = ($meta['current_page'] - 1) * $perPage;
            $ventas           = $crearBuilder()
                ->orderBy('v.id', 'DESC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();
        } else {
            $ventas = $crearBuilder()
                ->orderBy('v.id', 'DESC')
                ->limit(100)
                ->get()
                ->getResultArray();
        }

        foreach ($ventas as &$v) {
            $v['id']            = (int) $v['id'];
            $v['tasa_aplicada'] = (float) $v['tasa_aplicada'];
            $v['subtotal_usd']  = (float) $v['subtotal_usd'];
            $v['impuesto_usd']  = (float) $v['impuesto_usd'];
            $v['descuento_usd'] = (float) $v['descuento_usd'];
            $v['total_usd']     = (float) $v['total_usd'];
            $v['subtotal_ves']  = (float) $v['subtotal_ves'];
            $v['impuesto_ves']  = (float) $v['impuesto_ves'];
            $v['descuento_ves'] = (float) $v['descuento_ves'];
            $v['total_ves']     = (float) $v['total_ves'];
            $v['vuelto_usd']    = (float) $v['vuelto_usd'];
            $v['vuelto_ves']    = (float) $v['vuelto_ves'];
        }

        if ($paginar) {
            return $this->apiResponse([
                'items'      => $ventas,
                'pagination' => $meta,
            ], 'Listado paginado de ventas obtenido.');
        }

        return $this->apiResponse($ventas, 'Listado de ventas obtenido.');
    }

    public function show($id = null): ResponseInterface
    {
        $db    = \Config\Database::connect();
        $venta = $db->table('ventas v')
            ->select('v.*, u.nombre as usuario_nombre')
            ->join('usuarios u', 'u.id = v.usuario_id', 'left')
            ->where('v.id', (int) $id)
            ->get()
            ->getRowArray();

        if (!$venta) {
            return $this->apiError('Factura no encontrada.', 404, 'NOT_FOUND');
        }

        $auth = $this->getAuthUser();
        if (strtoupper((string) ($auth['rol'] ?? '')) === 'CAJERO' && (int) $venta['usuario_id'] !== (int) ($auth['uid'] ?? 0)) {
            return $this->apiError('No tiene permiso para visualizar ventas de otro usuario.', 403, 'FORBIDDEN');
        }

        $detalles = $db->table('venta_detalles d')
            ->select('d.*, p.sku, p.codigo_barra, p.nombre as producto_nombre, uv.codigo as unidad_codigo, uv.nombre as unidad_nombre')
            ->join('productos p', 'p.id = d.producto_id', 'left')
            ->join('unidades_medida uv', 'uv.id = d.unidad_venta_id', 'left')
            ->where('d.venta_id', (int) $id)
            ->get()
            ->getResultArray();

        $pagos = $db->table('venta_pagos vp')
            ->select('vp.*, mp.codigo as metodo_codigo, mp.nombre as metodo_nombre')
            ->join('metodos_pago mp', 'mp.id = vp.metodo_pago_id', 'left')
            ->where('vp.venta_id', (int) $id)
            ->get()
            ->getResultArray();

        $venta['id']            = (int) $venta['id'];
        $venta['tasa_aplicada'] = (float) $venta['tasa_aplicada'];
        $venta['subtotal_usd']  = (float) $venta['subtotal_usd'];
        $venta['impuesto_usd']  = (float) $venta['impuesto_usd'];
        $venta['descuento_usd'] = (float) $venta['descuento_usd'];
        $venta['total_usd']     = (float) $venta['total_usd'];
        $venta['subtotal_ves']  = (float) $venta['subtotal_ves'];
        $venta['impuesto_ves']  = (float) $venta['impuesto_ves'];
        $venta['descuento_ves'] = (float) $venta['descuento_ves'];
        $venta['total_ves']     = (float) $venta['total_ves'];
        $venta['vuelto_usd']    = (float) $venta['vuelto_usd'];
        $venta['vuelto_ves']    = (float) $venta['vuelto_ves'];
        $venta['detalles']      = $detalles;
        $venta['pagos']         = $pagos;

        return $this->apiResponse($venta, 'Detalle de factura obtenido.');
    }

    public function create(): ResponseInterface
    {
        $payload          = $this->getRequestPayload();
        $clienteDocumento = ClienteModel::normalizarDocumento((string) ($payload['cliente_documento'] ?? ''));
        $clienteNombre    = isset($payload['cliente_nombre']) && trim((string) $payload['cliente_nombre']) !== ''
            ? trim((string) $payload['cliente_nombre'])
            : null;
        $clienteTelefono  = isset($payload['cliente_telefono']) && trim((string) $payload['cliente_telefono']) !== ''
            ? trim((string) $payload['cliente_telefono'])
            : null;
        $clienteEmail     = isset($payload['cliente_email']) && trim((string) $payload['cliente_email']) !== ''
            ? trim((string) $payload['cliente_email'])
            : null;
        $clienteDireccion = isset($payload['cliente_direccion']) && trim((string) $payload['cliente_direccion']) !== ''
            ? trim((string) $payload['cliente_direccion'])
            : null;
        $descuentoUsd     = max(0.00, round((float) ($payload['descuento_usd'] ?? 0.00), 2));
        $vueltoUsd        = max(0.00, round((float) ($payload['vuelto_usd'] ?? 0.00), 2));
        $vueltoVes        = max(0.00, round((float) ($payload['vuelto_ves'] ?? 0.00), 2));
        $carritoId        = trim((string) ($payload['carrito_id'] ?? $payload['reserva_id'] ?? ''));
        $presupuestoId    = !empty($payload['presupuesto_id']) ? (int) $payload['presupuesto_id'] : null;
        $presupuestoCod   = !empty($payload['presupuesto_codigo']) ? strtoupper(trim((string) $payload['presupuesto_codigo'])) : null;
        $items            = $payload['items'] ?? [];
        $pagos            = $payload['pagos'] ?? [];

        if ($clienteDocumento === '') {
            return $this->apiError('La Cédula o RIF del cliente es obligatoria para registrar la venta.', 422, 'DOCUMENT_REQUIRED');
        }

        if (!is_array($items) || empty($items)) {
            return $this->apiError('El carrito de venta no puede estar vacío.', 422, 'EMPTY_CART');
        }

        if (!is_array($pagos) || empty($pagos)) {
            return $this->apiError('Debe registrar al menos un método de pago.', 422, 'EMPTY_PAYMENTS');
        }

        $tasaActiva = (new TasaCambioModel())->getActiva();
        if (!$tasaActiva) {
            return $this->apiError('No existe una tasa de cambio activa para facturar.', 422, 'NO_ACTIVE_RATE');
        }

        $auth        = $this->getAuthUser();
        $cajaAbierta = (new CajaSesionModel())->getSesionAbierta((int) ($auth['uid'] ?? 0));
        if (!$cajaAbierta) {
            return $this->apiError(
                'Debe abrir su caja antes de emitir facturas en el Punto de Venta.',
                409,
                'CASH_REGISTER_CLOSED'
            );
        }

        // Si la venta proviene de un presupuesto web, verificar rol ADMIN, vigencia de 24h y estado ACTIVO
        $presupuestoVinculado = null;
        if ($presupuestoId !== null || $presupuestoCod !== null) {
            if (strtoupper((string) ($auth['rol'] ?? '')) !== 'ADMIN') {
                return $this->apiError(
                    'Solo un administrador puede facturar presupuestos web.',
                    403,
                    'FORBIDDEN'
                );
            }

            $presupuestoModel = new PresupuestoModel();
            $presRow = $presupuestoId !== null
                ? $presupuestoModel->find($presupuestoId)
                : $presupuestoModel->where('codigo', $presupuestoCod)->first();

            if (!$presRow) {
                return $this->apiError('El presupuesto indicado no existe.', 404, 'PRESUPUESTO_NOT_FOUND');
            }

            $presInfo = PresupuestoModel::enriquecerEstado($presRow);
            if ($presInfo['estado_efectivo'] === 'FACTURADO') {
                return $this->apiError('Este presupuesto ya fue facturado anteriormente.', 409, 'PRESUPUESTO_ALREADY_BILLED');
            }
            if ($presInfo['esta_vencido'] || !$presInfo['puede_facturar']) {
                return $this->apiError(
                    'El presupuesto superó el plazo de 24 horas y está vencido. No puede facturarse.',
                    422,
                    'PRESUPUESTO_EXPIRED'
                );
            }

            $presupuestoVinculado = $presInfo;
        }

        // Adquirir cerrojos atómicos distribuidos (Mutex) en Redis para cada producto a vender
        $acquiredLocks = [];
        $releaseAllLocks = static function () use (&$acquiredLocks) {
            foreach ($acquiredLocks as $res => $tok) {
                RedisService::releaseLock($res, $tok);
            }
            $acquiredLocks = [];
        };

        foreach ($items as $it) {
            $pId = (int) ($it['producto_id'] ?? 0);
            if ($pId > 0 && !isset($acquiredLocks["prod:{$pId}"])) {
                $token = RedisService::acquireLock("prod:{$pId}", 10);
                if (!$token) {
                    $releaseAllLocks();
                    return $this->apiError(
                        "El producto ID {$pId} se encuentra bloqueado por otra transacción simultánea en POS. Reintente en unos segundos.",
                        409,
                        'CONCURRENT_LOCK_CONFLICT'
                    );
                }
                $acquiredLocks["prod:{$pId}"] = $token;
            }
        }

        $tasaId       = (int) $tasaActiva['id'];
        $tasaAplicada = round((float) $tasaActiva['tasa_ves'], 4);

        $productoModel = new ProductoModel();
        $unidadModel   = new UnidadMedidaModel();
        $metodoModel   = new MetodoPagoModel();

        $subtotalUsd     = 0.00;
        $impuestoUsd     = 0.00;
        $itemsValidados  = [];

        foreach ($items as $idx => $item) {
            $productoId = (int) ($item['producto_id'] ?? 0);
            $cantidad   = isset($item['cantidad']) ? round((float) $item['cantidad'], 3) : 0.000;

            if ($productoId <= 0 || $cantidad <= 0) {
                $releaseAllLocks();
                return $this->apiError("Ítem #" . ($idx + 1) . ": producto y cantidad deben ser válidos y mayores a cero.", 422, 'VALIDATION_ERROR');
            }

            $prod = $productoModel->find($productoId);
            if (!$prod || (int) $prod['activo'] !== 1) {
                $releaseAllLocks();
                return $this->apiError("El producto ID {$productoId} no existe o está inactivo.", 404, 'PRODUCT_NOT_FOUND');
            }

            $unidadVenta = $unidadModel->find((int) $prod['unidad_venta_id']);
            if ($unidadVenta && (int) $unidadVenta['permite_decimales'] === 0 && fmod($cantidad, 1.0) !== 0.0) {
                $releaseAllLocks();
                return $this->apiError(
                    "El producto '{$prod['nombre']}' se vende por {$unidadVenta['nombre']} ({$unidadVenta['codigo']}) y no permite cantidades fraccionadas/decimales.",
                    422,
                    'DECIMALS_NOT_ALLOWED'
                );
            }

            $stockActual         = (float) $prod['stock_actual'];
            $stockReservadoOtros = RedisService::getReservedStockExcludingCart($productoId, $carritoId);
            $stockDisponible     = max(0.000, round($stockActual - $stockReservadoOtros, 3));

            if ($cantidad > $stockDisponible) {
                $releaseAllLocks();
                return $this->apiError(
                    "Stock insuficiente para '{$prod['nombre']}'. Disponible en tienda: {$stockDisponible} (Stock físico: {$stockActual}, Reservado en otras cajas: {$stockReservadoOtros}), Solicitado: {$cantidad}.",
                    422,
                    'INSUFFICIENT_STOCK'
                );
            }

            $precioUnitarioUsd = round((float) $prod['precio_venta_usd'], 2);
            $precioUnitarioVes = round($precioUnitarioUsd * $tasaAplicada, 2);
            $lineaSubtotalUsd  = round($cantidad * $precioUnitarioUsd, 2);
            $lineaSubtotalVes  = round($lineaSubtotalUsd * $tasaAplicada, 2);

            $ivaPorcentaje    = (int) $prod['exento_iva'] === 1 ? 0.00 : (float) $prod['porcentaje_iva'];
            $lineaImpuestoUsd = round($lineaSubtotalUsd * ($ivaPorcentaje / 100), 2);

            $subtotalUsd += $lineaSubtotalUsd;
            $impuestoUsd += $lineaImpuestoUsd;

            $itemsValidados[] = [
                'producto'            => $prod,
                'unidad_venta_id'     => (int) $prod['unidad_venta_id'],
                'cantidad'            => $cantidad,
                'precio_unitario_usd' => $precioUnitarioUsd,
                'precio_unitario_ves' => $precioUnitarioVes,
                'subtotal_usd'        => $lineaSubtotalUsd,
                'subtotal_ves'        => $lineaSubtotalVes,
            ];
        }

        $subtotalUsd = round($subtotalUsd, 2);
        $impuestoUsd = round($impuestoUsd, 2);
        $totalUsd    = max(0.00, round(($subtotalUsd + $impuestoUsd) - $descuentoUsd, 2));

        $subtotalVes  = round($subtotalUsd * $tasaAplicada, 2);
        $impuestoVes  = round($impuestoUsd * $tasaAplicada, 2);
        $descuentoVes = round($descuentoUsd * $tasaAplicada, 2);
        $totalVes     = round($totalUsd * $tasaAplicada, 2);

        // Validar pagos multipago (USD y VES combinados)
        $pagosValidados    = [];
        $totalPagadoEquivUsd = 0.00;

        foreach ($pagos as $idx => $pago) {
            $metodoId      = (int) ($pago['metodo_pago_id'] ?? 0);
            $montoOriginal = isset($pago['monto_original']) ? round((float) $pago['monto_original'], 2) : 0.00;
            $referencia    = trim((string) ($pago['referencia_transaccion'] ?? ''));

            if ($metodoId <= 0 || $montoOriginal <= 0) {
                $releaseAllLocks();
                return $this->apiError("Pago #" . ($idx + 1) . ": método de pago y monto mayor a cero son obligatorios.", 422, 'INVALID_PAYMENT');
            }

            $metodo = $metodoModel->find($metodoId);
            if (!$metodo || (int) $metodo['activo'] !== 1) {
                $releaseAllLocks();
                return $this->apiError("El método de pago ID {$metodoId} no es válido.", 422, 'INVALID_PAYMENT_METHOD');
            }

            if ((int) $metodo['requiere_referencia'] === 1 && $referencia === '') {
                $releaseAllLocks();
                return $this->apiError(
                    "El método de pago '{$metodo['nombre']}' ({$metodo['codigo']}) requiere obligatoriamente número de referencia o lote.",
                    422,
                    'REFERENCE_REQUIRED'
                );
            }

            $monedaMetodo = $metodo['moneda'];
            $montoEquivUsd = $monedaMetodo === 'USD'
                ? $montoOriginal
                : round($montoOriginal / $tasaAplicada, 2);

            $totalPagadoEquivUsd += $montoEquivUsd;

            $pagosValidados[] = [
                'metodo_pago_id'         => $metodoId,
                'moneda'                 => $monedaMetodo,
                'monto_original'         => $montoOriginal,
                'tasa_aplicada'          => $tasaAplicada,
                'monto_equivalente_usd'  => $montoEquivUsd,
                'referencia_transaccion' => $referencia !== '' ? $referencia : null,
            ];
        }

        if (round($totalPagadoEquivUsd, 2) + 0.02 < $totalUsd) {
            $releaseAllLocks();
            $faltanteUsd = round($totalUsd - $totalPagadoEquivUsd, 2);
            return $this->apiError(
                "El monto pagado ($" . number_format($totalPagadoEquivUsd, 2) . " USD equiv.) es menor al total de la factura ($" . number_format($totalUsd, 2) . " USD). Faltan $" . number_format($faltanteUsd, 2) . " USD.",
                422,
                'INSUFFICIENT_PAYMENT'
            );
        }

        // Si no enviaron vuelto explícito pero pagaron de más, calculamos vuelto automático
        $excedenteUsd = max(0.00, round($totalPagadoEquivUsd - $totalUsd, 2));
        if ($vueltoUsd == 0.00 && $vueltoVes == 0.00 && $excedenteUsd > 0) {
            $vueltoUsd = $excedenteUsd;
        }

        $auth = $this->getAuthUser();
        $now  = date('Y-m-d H:i:s');
        $db   = \Config\Database::connect();

        $db->transStart();

        // Registrar o actualizar cliente automáticamente por Cédula/RIF (solo documento es obligatorio)
        $clienteModel    = new ClienteModel();
        $clienteGuardado = $clienteModel->guardarPorDocumento([
            'documento' => $clienteDocumento,
            'nombre'    => $clienteNombre,
            'telefono'  => $clienteTelefono,
            'email'     => $clienteEmail,
            'direccion' => $clienteDireccion,
        ]);

        // Generar correlativo de factura
        $ultimoId      = (int) ($db->table('ventas')->selectMax('id')->get()->getRowArray()['id'] ?? 0);
        $numeroFactura = sprintf('FAC-%06d', $ultimoId + 1);

        $ventaModel   = new VentaModel();
        $detalleModel = new VentaDetalleModel();
        $pagoModel    = new VentaPagoModel();
        $kardexModel  = new MovimientoInventarioModel();

        $nombreParaVenta = $clienteGuardado['nombre'] ?? $clienteNombre;

        $ventaId = $ventaModel->insert([
            'numero_factura'    => $numeroFactura,
            'cliente_id'        => (int) $clienteGuardado['id'],
            'cliente_documento' => $clienteGuardado['documento'],
            'cliente_nombre'    => $nombreParaVenta,
            'cliente_telefono'  => $clienteGuardado['telefono'] ?? $clienteTelefono,
            'cliente_email'     => $clienteGuardado['email'] ?? $clienteEmail,
            'cliente_direccion' => $clienteGuardado['direccion'] ?? $clienteDireccion,
            'tasa_cambio_id'    => $tasaId,
            'tasa_aplicada'     => $tasaAplicada,
            'subtotal_usd'      => $subtotalUsd,
            'impuesto_usd'      => $impuestoUsd,
            'descuento_usd'     => $descuentoUsd,
            'total_usd'         => $totalUsd,
            'subtotal_ves'      => $subtotalVes,
            'impuesto_ves'      => $impuestoVes,
            'descuento_ves'     => $descuentoVes,
            'total_ves'         => $totalVes,
            'vuelto_usd'        => $vueltoUsd,
            'vuelto_ves'        => $vueltoVes,
            'estado'            => 'COMPLETADA',
            'usuario_id'        => $auth['uid'] ?? 1,
            'caja_sesion_id'    => $cajaAbierta['id'],
            'created_at'        => $now,
        ], true);

        foreach ($itemsValidados as $item) {
            $prod            = $item['producto'];
            $stockAnterior   = (float) $prod['stock_actual'];
            $stockResultante = round($stockAnterior - $item['cantidad'], 3);

            $detalleModel->insert([
                'venta_id'            => $ventaId,
                'producto_id'         => (int) $prod['id'],
                'unidad_venta_id'     => $item['unidad_venta_id'],
                'cantidad'            => $item['cantidad'],
                'precio_unitario_usd' => $item['precio_unitario_usd'],
                'precio_unitario_ves' => $item['precio_unitario_ves'],
                'subtotal_usd'        => $item['subtotal_usd'],
                'subtotal_ves'        => $item['subtotal_ves'],
            ]);

            $productoModel->update((int) $prod['id'], [
                'stock_actual' => $stockResultante,
            ]);

            $kardexModel->insert([
                'producto_id'        => (int) $prod['id'],
                'tipo_movimiento'    => 'SALIDA_VENTA',
                'referencia_id'      => $ventaId,
                'cantidad'           => $item['cantidad'],
                'stock_anterior'     => $stockAnterior,
                'stock_resultante'   => $stockResultante,
                'costo_unitario_usd' => (float) $prod['costo_usd'],
                'costo_unitario_ves' => round((float) $prod['costo_usd'] * $tasaAplicada, 2),
                'tasa_aplicada'      => $tasaAplicada,
                'observacion'        => "Venta POS Factura {$numeroFactura} (" . ($nombreParaVenta ?: $clienteGuardado['documento']) . ")",
                'usuario_id'         => $auth['uid'] ?? 1,
                'created_at'         => $now,
            ]);
        }

        foreach ($pagosValidados as $pago) {
            $pago['venta_id']   = $ventaId;
            $pago['created_at'] = $now;
            $pagoModel->insert($pago);
        }

        if ($presupuestoVinculado !== null) {
            (new PresupuestoModel())->update((int) $presupuestoVinculado['id'], [
                'estado'        => 'FACTURADO',
                'venta_id'      => $ventaId,
                'facturado_por' => $auth['uid'] ?? 1,
                'facturado_at'  => $now,
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            $releaseAllLocks();
            return $this->apiError('Error crítico de base de datos al procesar la venta.', 500, 'DB_TRANSACTION_ERROR');
        }

        // 1. Confirmar/liberar reserva de carrito en Redis
        if ($carritoId !== '') {
            RedisService::confirmCartStock($carritoId);
        }

        // 1b. Limpiar presupuesto de Redis si fue facturado
        if ($presupuestoVinculado !== null && !empty($presupuestoVinculado['codigo'])) {
            RedisService::deletePresupuesto((string) $presupuestoVinculado['codigo']);
        }

        // 2. Liberar cerrojos atómicos
        $releaseAllLocks();

        // 3. Invalidar catálogo de productos en Redis para reflejar el nuevo stock inmediatamente
        RedisService::invalidateProducts();

        return $this->show($ventaId)->setStatusCode(201);
    }

    public function anular($id = null): ResponseInterface
    {
        $auth = $this->getAuthUser();
        if (strtoupper((string) ($auth['rol'] ?? '')) !== 'ADMIN') {
            return $this->apiError('Solo un administrador puede anular facturas.', 403, 'FORBIDDEN');
        }

        $ventaModel = new VentaModel();
        $venta      = $ventaModel->find($id);

        if (!$venta) {
            return $this->apiError('Factura no encontrada.', 404, 'NOT_FOUND');
        }

        $auth = $this->getAuthUser();
        if (strtoupper((string) ($auth['rol'] ?? '')) === 'CAJERO' && (int) $venta['usuario_id'] !== (int) ($auth['uid'] ?? 0)) {
            return $this->apiError('No tiene permiso para visualizar ventas de otro usuario.', 403, 'FORBIDDEN');
        }

        if ($venta['estado'] === 'ANULADA') {
            return $this->apiError('Esta factura ya fue anulada previamente.', 422, 'ALREADY_CANCELLED');
        }

        $payload = $this->getRequestPayload();
        $motivo  = trim((string) ($payload['motivo'] ?? 'Anulación de factura en POS'));

        $detalleModel  = new VentaDetalleModel();
        $productoModel = new ProductoModel();
        $kardexModel   = new MovimientoInventarioModel();
        $detalles      = $detalleModel->where('venta_id', (int) $id)->findAll();
        $auth          = $this->getAuthUser();
        $now           = date('Y-m-d H:i:s');
        $tasaAplicada  = (float) $venta['tasa_aplicada'];

        $db = \Config\Database::connect();
        $db->transStart();

        $ventaModel->update($id, ['estado' => 'ANULADA']);

        foreach ($detalles as $det) {
            $prod = $productoModel->find((int) $det['producto_id']);
            if (!$prod) {
                continue;
            }

            $cantidad        = (float) $det['cantidad'];
            $stockAnterior   = (float) $prod['stock_actual'];
            $stockResultante = round($stockAnterior + $cantidad, 3);

            $productoModel->update((int) $prod['id'], [
                'stock_actual' => $stockResultante,
            ]);

            $kardexModel->insert([
                'producto_id'        => (int) $prod['id'],
                'tipo_movimiento'    => 'ANULACION_VENTA',
                'referencia_id'      => (int) $id,
                'cantidad'           => $cantidad,
                'stock_anterior'     => $stockAnterior,
                'stock_resultante'   => $stockResultante,
                'costo_unitario_usd' => (float) $prod['costo_usd'],
                'costo_unitario_ves' => round((float) $prod['costo_usd'] * $tasaAplicada, 2),
                'tasa_aplicada'      => $tasaAplicada,
                'observacion'        => "Anulación {$venta['numero_factura']}: {$motivo}",
                'usuario_id'         => $auth['uid'] ?? 1,
                'created_at'         => $now,
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->apiError('Error al anular la factura y revertir el inventario.', 500, 'DB_TRANSACTION_ERROR');
        }

        RedisService::invalidateProducts();

        return $this->show($id);
    }
}
