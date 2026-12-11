<?php

namespace App\Controllers\Api;

use App\Libraries\Fiscal\FiscalFactory;
use App\Libraries\RedisService;
use App\Models\CajaSesionModel;
use App\Models\ClienteModel;
use App\Models\EmpresaConfigModel;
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
    private const METODOS_IGTF = ['EFECTIVO_USD', 'ZELLE', 'BINANCE'];

    /**
     * Normaliza y formatea una Cédula o RIF venezolano para facturación fiscal SENIAT.
     * Acepta entradas como: "12345678", "V12345678", "V-12.345.678", "J401234567", "J-40123456-7".
     */
    private static function normalizarDocumentoFiscal(string $raw): string
    {
        $limpio = strtoupper(preg_replace('/[\s.]+/', '', trim($raw)));
        if ($limpio === '') {
            return '';
        }

        // Solo dígitos (6 a 9) -> asumir Cédula venezolana V-XXXXXXXX
        if (preg_match('/^[0-9]{6,9}$/', $limpio)) {
            return 'V-' . $limpio;
        }

        // Prefijo V/E/J/P/G con o sin guiones
        if (preg_match('/^([VEJPG])-?([0-9]{6,9})(?:-?([0-9]))?$/', $limpio, $m)) {
            $prefijo = $m[1];
            $digitos = $m[2];
            $dv      = $m[3] ?? '';

            if ($dv !== '') {
                return "{$prefijo}-{$digitos}-{$dv}";
            }

            // RIF jurídico/gubernamental de 9 dígitos sin último guión (ej. J401234567 -> J-40123456-7)
            if (in_array($prefijo, ['J', 'G'], true) && strlen($digitos) === 9) {
                return $prefijo . '-' . substr($digitos, 0, 8) . '-' . substr($digitos, 8, 1);
            }

            return "{$prefijo}-{$digitos}";
        }

        return $limpio;
    }

    private function formatearVentaFiscal(array &$v): void
    {
        $v['id']                 = (int) $v['id'];
        $v['tasa_aplicada']      = (float) $v['tasa_aplicada'];
        $v['subtotal_usd']       = (float) $v['subtotal_usd'];
        $v['impuesto_usd']       = (float) $v['impuesto_usd'];
        $v['descuento_usd']      = (float) $v['descuento_usd'];
        $v['total_usd']          = (float) $v['total_usd'];
        $v['subtotal_ves']       = (float) $v['subtotal_ves'];
        $v['impuesto_ves']       = (float) $v['impuesto_ves'];
        $v['descuento_ves']      = (float) $v['descuento_ves'];
        $v['total_ves']          = (float) $v['total_ves'];
        $v['vuelto_usd']         = (float) $v['vuelto_usd'];
        $v['vuelto_ves']         = (float) $v['vuelto_ves'];
        $v['tipo_emision']       = (string) ($v['tipo_emision'] ?? 'NO_FISCAL');
        $v['estado_fiscal']      = $v['estado_fiscal'] ?? null;
        $v['base_imponible_ves'] = (float) ($v['base_imponible_ves'] ?? 0.00);
        $v['monto_exento_ves']   = (float) ($v['monto_exento_ves'] ?? 0.00);
        $v['monto_iva_ves']      = (float) ($v['monto_iva_ves'] ?? 0.00);
        $v['base_igtf_ves']      = (float) ($v['base_igtf_ves'] ?? 0.00);
        $v['monto_igtf_ves']     = (float) ($v['monto_igtf_ves'] ?? 0.00);
        $v['monto_igtf_usd']     = (float) ($v['monto_igtf_usd'] ?? 0.00);

        if (isset($v['respuesta_fiscal_raw']) && is_string($v['respuesta_fiscal_raw']) && $v['respuesta_fiscal_raw'] !== '') {
            $decoded = json_decode($v['respuesta_fiscal_raw'], true);
            $v['respuesta_fiscal_raw'] = is_array($decoded) ? $decoded : $v['respuesta_fiscal_raw'];
        }
    }

    public function index(): ResponseInterface
    {
        $estado       = $this->request->getGet('estado');
        $tipoEmision  = $this->request->getGet('tipo_emision');
        $estadoFiscal = $this->request->getGet('estado_fiscal');
        $q            = $this->request->getGet('q');
        $usuarioId    = $this->request->getGet('usuario_id');
        $auth         = $this->getAuthUser();

        $db = \Config\Database::connect();
        $crearBuilder = static function () use ($db, $auth, $usuarioId, $estado, $tipoEmision, $estadoFiscal, $q) {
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

            if (!empty($tipoEmision)) {
                $b->where('v.tipo_emision', strtoupper($tipoEmision));
            }

            if (!empty($estadoFiscal)) {
                $b->where('v.estado_fiscal', strtoupper($estadoFiscal));
            }

            if (!empty($q)) {
                $b->groupStart()
                    ->like('v.numero_factura', $q)
                    ->orLike('v.numero_factura_fiscal', $q)
                    ->orLike('v.numero_control_fiscal', $q)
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
            $this->formatearVentaFiscal($v);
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

        $this->formatearVentaFiscal($venta);
        $venta['detalles'] = $detalles;
        $venta['pagos']    = $pagos;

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

        $empresaConfig   = (new EmpresaConfigModel())->getConfiguracion(true);
        $tipoSolicitado  = strtoupper(trim((string) ($payload['tipo_emision'] ?? '')));
        $modoFiscalOn    = (bool) ($empresaConfig['modo_fiscal_activo'] ?? false);
        $permitirPos     = (bool) ($empresaConfig['permitir_elegir_modo_pos'] ?? true);
        $tipoDefault     = (string) ($empresaConfig['tipo_emision_default'] ?? 'NO_FISCAL');

        if (!$modoFiscalOn) {
            if ($tipoSolicitado !== '' && $tipoSolicitado !== 'NO_FISCAL') {
                return $this->apiError(
                    'El modo de facturación fiscal SENIAT no está activado en Ajustes del Establecimiento.',
                    422,
                    'FISCAL_MODE_DISABLED'
                );
            }
            $tipoEmision = 'NO_FISCAL';
        } elseif ($permitirPos && in_array($tipoSolicitado, ['NO_FISCAL', 'IMPRENTA_DIGITAL', 'IMPRESORA_FISCAL'], true)) {
            $tipoEmision = $tipoSolicitado;
        } else {
            $tipoEmision = in_array($tipoDefault, ['NO_FISCAL', 'IMPRENTA_DIGITAL', 'IMPRESORA_FISCAL'], true)
                ? $tipoDefault
                : 'NO_FISCAL';
        }

        $esFiscal = $tipoEmision !== 'NO_FISCAL';

        if ($esFiscal) {
            if (empty($empresaConfig['rif']) || empty($empresaConfig['razon_social']) || empty($empresaConfig['direccion'])) {
                return $this->apiError(
                    'Para emitir facturas fiscales SENIAT debe completar primero el RIF, Razón Social y Dirección Fiscal del establecimiento en Ajustes.',
                    422,
                    'FISCAL_COMPANY_INCOMPLETE'
                );
            }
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

        $subtotalUsd      = 0.00;
        $impuestoUsd      = 0.00;
        $baseImponibleUsd = 0.00;
        $montoExentoUsd   = 0.00;
        $itemsValidados   = [];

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

            $exentoIva        = (int) $prod['exento_iva'] === 1;
            $ivaPorcentaje    = $exentoIva ? 0.00 : (float) $prod['porcentaje_iva'];
            $lineaImpuestoUsd = round($lineaSubtotalUsd * ($ivaPorcentaje / 100), 2);
            $lineaImpuestoVes = round($lineaSubtotalVes * ($ivaPorcentaje / 100), 2);

            $subtotalUsd += $lineaSubtotalUsd;
            $impuestoUsd += $lineaImpuestoUsd;
            if ($exentoIva || $ivaPorcentaje <= 0) {
                $montoExentoUsd += $lineaSubtotalUsd;
            } else {
                $baseImponibleUsd += $lineaSubtotalUsd;
            }

            $itemsValidados[] = [
                'producto'            => $prod,
                'unidad_venta_id'     => (int) $prod['unidad_venta_id'],
                'unidad_codigo'       => $unidadVenta['codigo'] ?? 'UND',
                'cantidad'            => $cantidad,
                'precio_unitario_usd' => $precioUnitarioUsd,
                'precio_unitario_ves' => $precioUnitarioVes,
                'subtotal_usd'        => $lineaSubtotalUsd,
                'subtotal_ves'        => $lineaSubtotalVes,
                'exento_iva'          => $exentoIva,
                'porcentaje_iva'      => $ivaPorcentaje,
                'impuesto_ves'        => $lineaImpuestoVes,
            ];
        }

        $subtotalUsd       = round($subtotalUsd, 2);
        $impuestoUsd       = round($impuestoUsd, 2);
        $baseImponibleUsd  = round($baseImponibleUsd, 2);
        $montoExentoUsd    = round($montoExentoUsd, 2);
        $totalAntesIgtfUsd = max(0.00, round(($subtotalUsd + $impuestoUsd) - $descuentoUsd, 2));

        $subtotalVes       = round($subtotalUsd * $tasaAplicada, 2);
        $baseImponibleVes  = round($baseImponibleUsd * $tasaAplicada, 2);
        $montoExentoVes    = round($montoExentoUsd * $tasaAplicada, 2);
        $impuestoVes       = round($impuestoUsd * $tasaAplicada, 2);
        $descuentoVes      = round($descuentoUsd * $tasaAplicada, 2);
        $totalAntesIgtfVes = max(0.00, round(($subtotalVes + $impuestoVes) - $descuentoVes, 2));

        // Validación de datos fiscales obligatorios del cliente para emisión SENIAT
        if ($esFiscal) {
            $clienteDocumentoFiscal = self::normalizarDocumentoFiscal($clienteDocumento);
            $clienteExistente = (new ClienteModel())->buscarPorDocumento($clienteDocumento);
            $nombreEfectivo    = $clienteNombre ?? ($clienteExistente['nombre'] ?? null);
            $direccionEfectiva = $clienteDireccion ?? ($clienteExistente['direccion'] ?? null);
            $telefonoEfectivo  = $clienteTelefono ?? ($clienteExistente['telefono'] ?? null);

            $limiteCfVes       = (float) ($empresaConfig['limite_consumidor_final_ves'] ?? 0.00);
            $esConsumidorFinal = $limiteCfVes > 0 && $totalAntesIgtfVes <= $limiteCfVes && $clienteDocumentoFiscal === 'V-00000000';

            if (!$esConsumidorFinal) {
                if (!preg_match('/^[VEJPG]-[0-9]{6,9}(-[0-9])?$/', $clienteDocumentoFiscal)) {
                    $releaseAllLocks();
                    return $this->apiError(
                        'Para factura fiscal SENIAT el RIF/Cédula debe cumplir el formato venezolano (ej. V-12345678, V12345678, 12345678 o J-12345678-9).',
                        422,
                        'INVALID_FISCAL_DOCUMENT'
                    );
                }
                $clienteDocumento = $clienteDocumentoFiscal;
                if (empty($nombreEfectivo) || empty($direccionEfectiva) || empty($telefonoEfectivo)) {
                    $releaseAllLocks();
                    return $this->apiError(
                        'Para emitir factura fiscal SENIAT son obligatorios: Razón Social/Nombre, Dirección Fiscal y Teléfono del cliente.',
                        422,
                        'FISCAL_CLIENT_INCOMPLETE'
                    );
                }
            }
        }

        // Validar pagos multipago (USD y VES combinados) y calcular IGTF (3% sobre divisas/cripto)
        $pagosValidados      = [];
        $pagosParaFiscal     = [];
        $totalPagadoEquivUsd = 0.00;
        $totalPagadoDivisasUsd = 0.00;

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
            $codigoMetodo = strtoupper((string) $metodo['codigo']);
            $montoEquivUsd = $monedaMetodo === 'USD'
                ? $montoOriginal
                : round($montoOriginal / $tasaAplicada, 2);

            $totalPagadoEquivUsd += $montoEquivUsd;
            if (in_array($codigoMetodo, self::METODOS_IGTF, true)) {
                $totalPagadoDivisasUsd += $montoEquivUsd;
            }

            $pagosValidados[] = [
                'metodo_pago_id'         => $metodoId,
                'moneda'                 => $monedaMetodo,
                'monto_original'         => $montoOriginal,
                'tasa_aplicada'          => $tasaAplicada,
                'monto_equivalente_usd'  => $montoEquivUsd,
                'referencia_transaccion' => $referencia !== '' ? $referencia : null,
            ];

            $pagosParaFiscal[] = [
                'codigo'     => $codigoMetodo,
                'nombre'     => $metodo['nombre'],
                'moneda'     => $monedaMetodo,
                'monto'      => $montoOriginal,
                'monto_ves'  => $monedaMetodo === 'VES' ? $montoOriginal : round($montoOriginal * $tasaAplicada, 2),
                'referencia' => $referencia !== '' ? $referencia : null,
            ];
        }

        // Cálculo de IGTF (3% sobre la fracción pagada en divisas/cripto en modo fiscal)
        $baseIgtfVes  = 0.00;
        $montoIgtfVes = 0.00;
        $montoIgtfUsd = 0.00;
        $igtfActivo   = (bool) ($empresaConfig['igtf_activo'] ?? true);
        $igtfRate     = (float) ($empresaConfig['igtf_porcentaje'] ?? 3.00);

        if ($esFiscal && $igtfActivo && $igtfRate > 0 && $totalPagadoDivisasUsd > 0) {
            $baseIgtfUsd  = round(min($totalPagadoDivisasUsd, $totalAntesIgtfUsd), 2);
            $montoIgtfUsd = round($baseIgtfUsd * ($igtfRate / 100), 2);
            $baseIgtfVes  = round($baseIgtfUsd * $tasaAplicada, 2);
            $montoIgtfVes = round($baseIgtfVes * ($igtfRate / 100), 2);
        }

        $totalUsd = round($totalAntesIgtfUsd + $montoIgtfUsd, 2);
        $totalVes = round($totalAntesIgtfVes + $montoIgtfVes, 2);

        if (round($totalPagadoEquivUsd, 2) + 0.02 < $totalUsd) {
            $releaseAllLocks();
            $faltanteUsd = round($totalUsd - $totalPagadoEquivUsd, 2);
            return $this->apiError(
                "El monto pagado ($" . number_format($totalPagadoEquivUsd, 2) . " USD equiv.) es menor al total de la factura" .
                ($montoIgtfUsd > 0 ? " (incluyendo IGTF $" . number_format($montoIgtfUsd, 2) . ")" : "") .
                " ($" . number_format($totalUsd, 2) . " USD). Faltan $" . number_format($faltanteUsd, 2) . " USD.",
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
            'numero_factura'     => $numeroFactura,
            'cliente_id'         => (int) $clienteGuardado['id'],
            'cliente_documento'  => $clienteGuardado['documento'],
            'cliente_nombre'     => $nombreParaVenta,
            'cliente_telefono'   => $clienteGuardado['telefono'] ?? $clienteTelefono,
            'cliente_email'      => $clienteGuardado['email'] ?? $clienteEmail,
            'cliente_direccion'  => $clienteGuardado['direccion'] ?? $clienteDireccion,
            'tasa_cambio_id'     => $tasaId,
            'tasa_aplicada'      => $tasaAplicada,
            'subtotal_usd'       => $subtotalUsd,
            'impuesto_usd'       => $impuestoUsd,
            'descuento_usd'      => $descuentoUsd,
            'total_usd'          => $totalUsd,
            'subtotal_ves'       => $subtotalVes,
            'impuesto_ves'       => $impuestoVes,
            'descuento_ves'      => $descuentoVes,
            'total_ves'          => $totalVes,
            'vuelto_usd'         => $vueltoUsd,
            'vuelto_ves'         => $vueltoVes,
            'estado'             => 'COMPLETADA',
            'tipo_emision'       => $tipoEmision,
            'estado_fiscal'      => $esFiscal ? 'PENDIENTE' : null,
            'base_imponible_ves' => $baseImponibleVes,
            'monto_exento_ves'   => $montoExentoVes,
            'monto_iva_ves'      => $impuestoVes,
            'base_igtf_ves'      => $baseIgtfVes,
            'monto_igtf_ves'     => $montoIgtfVes,
            'monto_igtf_usd'     => $montoIgtfUsd,
            'usuario_id'         => $auth['uid'] ?? 1,
            'caja_sesion_id'     => $cajaAbierta['id'],
            'created_at'         => $now,
        ], true);

        foreach ($itemsValidados as $item) {
            $prod       = $item['producto'];
            $prodLocked = $db->query('SELECT id, stock_actual, costo_usd FROM productos WHERE id = ? FOR UPDATE', [(int) $prod['id']])->getRowArray();
            $stockAnterior   = $prodLocked ? (float) $prodLocked['stock_actual'] : (float) $prod['stock_actual'];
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

        // Emisión fiscal SENIAT (Imprenta Digital o Impresora Fiscal) sin perder trazabilidad de inventario
        if ($esFiscal) {
            $provider = FiscalFactory::make($tipoEmision, $empresaConfig);
            if ($provider) {
                $ventaDataFiscal = [
                    'venta_id'           => $ventaId,
                    'numero_factura'     => $numeroFactura,
                    'fecha_emision'      => date('c'),
                    'tasa_aplicada'      => $tasaAplicada,
                    'base_imponible_ves' => $baseImponibleVes,
                    'monto_exento_ves'   => $montoExentoVes,
                    'monto_iva_ves'      => $impuestoVes,
                    'descuento_ves'      => $descuentoVes,
                    'base_igtf_ves'      => $baseIgtfVes,
                    'monto_igtf_ves'     => $montoIgtfVes,
                    'total_ves'          => $totalVes,
                    'total_usd'          => $totalUsd,
                    'emisor'             => [
                        'rif'          => $empresaConfig['rif'] ?? '',
                        'razon_social' => $empresaConfig['razon_social'] ?? '',
                        'nombre'       => $empresaConfig['nombre_establecimiento'] ?? '',
                        'direccion'    => $empresaConfig['direccion'] ?? '',
                    ],
                    'cliente' => [
                        'documento' => $clienteGuardado['documento'],
                        'nombre'    => $nombreParaVenta ?: 'CONSUMIDOR FINAL',
                        'direccion' => $clienteGuardado['direccion'] ?? $clienteDireccion ?? '',
                        'telefono'  => $clienteGuardado['telefono'] ?? $clienteTelefono ?? '',
                        'email'     => $clienteGuardado['email'] ?? $clienteEmail ?? '',
                    ],
                    'items' => array_map(static fn (array $it) => [
                        'sku'                 => $it['producto']['sku'],
                        'nombre'              => $it['producto']['nombre'],
                        'unidad'              => $it['unidad_codigo'],
                        'cantidad'            => $it['cantidad'],
                        'precio_unitario_ves' => $it['precio_unitario_ves'],
                        'subtotal_ves'        => $it['subtotal_ves'],
                        'exento_iva'          => $it['exento_iva'],
                        'porcentaje_iva'      => $it['porcentaje_iva'],
                        'impuesto_ves'        => $it['impuesto_ves'],
                    ], $itemsValidados),
                    'pagos' => $pagosParaFiscal,
                ];

                $resFiscal = $provider->emitirFactura($ventaDataFiscal);
                $ventaModel->update($ventaId, [
                    'estado_fiscal'         => $resFiscal['estado_fiscal'] ?? ($resFiscal['exito'] ? 'EMITIDA' : 'ERROR'),
                    'numero_factura_fiscal' => $resFiscal['numero_factura_fiscal'] ?? null,
                    'numero_control_fiscal' => $resFiscal['numero_control_fiscal'] ?? null,
                    'serial_maquina_fiscal' => $resFiscal['serial_maquina_fiscal'] ?? null,
                    'url_pdf_fiscal'        => $resFiscal['url_pdf_fiscal'] ?? null,
                    'respuesta_fiscal_raw'  => json_encode([
                        'mensaje' => $resFiscal['mensaje'] ?? '',
                        'emision' => $resFiscal['raw'] ?? [],
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            }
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

        // Si es una factura fiscal emitida, emitir obligatoriamente Nota de Crédito Fiscal antes de reversar Kardex
        $updateVenta = ['estado' => 'ANULADA'];
        $tipoEmision = (string) ($venta['tipo_emision'] ?? 'NO_FISCAL');
        if ($tipoEmision !== 'NO_FISCAL' && ($venta['estado_fiscal'] ?? null) === 'EMITIDA') {
            $empresaConfig = (new EmpresaConfigModel())->getConfiguracion(true);
            $provider      = FiscalFactory::make($tipoEmision, $empresaConfig);
            if ($provider) {
                $resNc = $provider->emitirNotaCredito([
                    'venta_id'              => (int) $venta['id'],
                    'numero_factura'        => $venta['numero_factura'],
                    'numero_factura_fiscal' => $venta['numero_factura_fiscal'] ?? null,
                    'numero_control_fiscal' => $venta['numero_control_fiscal'] ?? null,
                    'serial_maquina_fiscal' => $venta['serial_maquina_fiscal'] ?? null,
                    'tasa_aplicada'         => (float) $venta['tasa_aplicada'],
                    'total_ves'             => (float) $venta['total_ves'],
                    'motivo'                => $motivo,
                ]);

                if (empty($resNc['exito'])) {
                    return $this->apiError(
                        'No se pudo emitir la Nota de Crédito Fiscal ante el proveedor SENIAT: ' . ($resNc['mensaje'] ?? 'Error desconocido'),
                        502,
                        'FISCAL_CREDIT_NOTE_ERROR'
                    );
                }

                $rawPrev = is_string($venta['respuesta_fiscal_raw'] ?? null)
                    ? (json_decode($venta['respuesta_fiscal_raw'], true) ?: [])
                    : [];
                $rawPrev['nota_credito'] = $resNc['raw'] ?? [];
                $rawPrev['nota_credito_mensaje'] = $resNc['mensaje'] ?? '';

                $updateVenta['estado_fiscal']              = 'ANULADA';
                $updateVenta['numero_nota_credito_fiscal'] = $resNc['numero_nota_credito_fiscal'] ?? null;
                $updateVenta['respuesta_fiscal_raw']       = json_encode($rawPrev, JSON_UNESCAPED_UNICODE);
            }
        } elseif ($tipoEmision !== 'NO_FISCAL') {
            $updateVenta['estado_fiscal'] = 'ANULADA';
        }

        $detalleModel  = new VentaDetalleModel();
        $productoModel = new ProductoModel();
        $kardexModel   = new MovimientoInventarioModel();
        $detalles      = $detalleModel->where('venta_id', (int) $id)->findAll();
        $auth          = $this->getAuthUser();
        $now           = date('Y-m-d H:i:s');
        $tasaAplicada  = (float) $venta['tasa_aplicada'];

        $db = \Config\Database::connect();
        $db->transStart();

        $ventaModel->update($id, $updateVenta);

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

    public function reintentarFiscal($id = null): ResponseInterface
    {
        $auth = $this->getAuthUser();
        if (strtoupper((string) ($auth['rol'] ?? '')) !== 'ADMIN') {
            return $this->apiError('Solo un administrador puede reintentar emisiones fiscales.', 403, 'FORBIDDEN');
        }

        $ventaModel = new VentaModel();
        $venta      = $ventaModel->find($id);
        if (!$venta) {
            return $this->apiError('Factura no encontrada.', 404, 'NOT_FOUND');
        }

        $tipoEmision = (string) ($venta['tipo_emision'] ?? 'NO_FISCAL');
        if ($tipoEmision === 'NO_FISCAL') {
            return $this->apiError('Esta venta es No Fiscal y no requiere emisión SENIAT.', 422, 'NOT_FISCAL');
        }
        if ($venta['estado'] === 'ANULADA') {
            return $this->apiError('No se puede emitir fiscalmente una factura anulada.', 422, 'ALREADY_CANCELLED');
        }
        if (($venta['estado_fiscal'] ?? null) === 'EMITIDA') {
            return $this->apiError('Esta factura ya fue emitida fiscalmente.', 409, 'ALREADY_EMITTED');
        }

        $empresaConfig = (new EmpresaConfigModel())->getConfiguracion(true);
        $provider      = FiscalFactory::make($tipoEmision, $empresaConfig);
        if (!$provider) {
            return $this->apiError('Proveedor fiscal no disponible.', 422, 'INVALID_FISCAL_DRIVER');
        }

        $db       = \Config\Database::connect();
        $detalles = $db->table('venta_detalles d')
            ->select('d.*, p.sku, p.nombre as producto_nombre, p.exento_iva, p.porcentaje_iva, uv.codigo as unidad_codigo')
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

        $tasaAplicada = (float) $venta['tasa_aplicada'];
        $resFiscal    = $provider->emitirFactura([
            'venta_id'           => (int) $venta['id'],
            'numero_factura'     => $venta['numero_factura'],
            'fecha_emision'      => date('c'),
            'tasa_aplicada'      => $tasaAplicada,
            'base_imponible_ves' => (float) ($venta['base_imponible_ves'] ?? 0),
            'monto_exento_ves'   => (float) ($venta['monto_exento_ves'] ?? 0),
            'monto_iva_ves'      => (float) ($venta['monto_iva_ves'] ?? 0),
            'descuento_ves'      => (float) ($venta['descuento_ves'] ?? 0),
            'base_igtf_ves'      => (float) ($venta['base_igtf_ves'] ?? 0),
            'monto_igtf_ves'     => (float) ($venta['monto_igtf_ves'] ?? 0),
            'total_ves'          => (float) $venta['total_ves'],
            'total_usd'          => (float) $venta['total_usd'],
            'emisor'             => [
                'rif'          => $empresaConfig['rif'] ?? '',
                'razon_social' => $empresaConfig['razon_social'] ?? '',
                'nombre'       => $empresaConfig['nombre_establecimiento'] ?? '',
                'direccion'    => $empresaConfig['direccion'] ?? '',
            ],
            'cliente' => [
                'documento' => $venta['cliente_documento'],
                'nombre'    => $venta['cliente_nombre'] ?: 'CONSUMIDOR FINAL',
                'direccion' => $venta['cliente_direccion'] ?? '',
                'telefono'  => $venta['cliente_telefono'] ?? '',
                'email'     => $venta['cliente_email'] ?? '',
            ],
            'items' => array_map(static fn (array $d) => [
                'sku'                 => $d['sku'],
                'nombre'              => $d['producto_nombre'],
                'unidad'              => $d['unidad_codigo'] ?? 'UND',
                'cantidad'            => (float) $d['cantidad'],
                'precio_unitario_ves' => (float) $d['precio_unitario_ves'],
                'subtotal_ves'        => (float) $d['subtotal_ves'],
                'exento_iva'          => (int) ($d['exento_iva'] ?? 0) === 1,
                'porcentaje_iva'      => (int) ($d['exento_iva'] ?? 0) === 1 ? 0.00 : (float) ($d['porcentaje_iva'] ?? 16),
            ], $detalles),
            'pagos' => array_map(static fn (array $p) => [
                'codigo'     => $p['metodo_codigo'],
                'nombre'     => $p['metodo_nombre'],
                'moneda'     => $p['moneda'],
                'monto'      => (float) $p['monto_original'],
                'monto_ves'  => $p['moneda'] === 'VES' ? (float) $p['monto_original'] : round((float) $p['monto_original'] * $tasaAplicada, 2),
                'referencia' => $p['referencia_transaccion'] ?? null,
            ], $pagos),
        ]);

        $ventaModel->update((int) $id, [
            'estado_fiscal'         => $resFiscal['estado_fiscal'] ?? ($resFiscal['exito'] ? 'EMITIDA' : 'ERROR'),
            'numero_factura_fiscal' => $resFiscal['numero_factura_fiscal'] ?? null,
            'numero_control_fiscal' => $resFiscal['numero_control_fiscal'] ?? null,
            'serial_maquina_fiscal' => $resFiscal['serial_maquina_fiscal'] ?? null,
            'url_pdf_fiscal'        => $resFiscal['url_pdf_fiscal'] ?? null,
            'respuesta_fiscal_raw'  => json_encode([
                'mensaje' => $resFiscal['mensaje'] ?? '',
                'emision' => $resFiscal['raw'] ?? [],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        return $this->show($id);
    }
}
