<?php

namespace App\Models;

use CodeIgniter\Model;

class PresupuestoDetalleModel extends Model
{
    protected $table         = 'presupuesto_detalles';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = false;
    protected $allowedFields = [
        'presupuesto_id',
        'producto_id',
        'sku',
        'nombre',
        'categoria_nombre',
        'unidad_venta_codigo',
        'unidad_venta_nombre',
        'permite_decimales',
        'exento_iva',
        'porcentaje_iva',
        'cantidad',
        'precio_final_usd',
        'precio_final_ves',
        'subtotal_usd',
        'subtotal_ves',
    ];
}
