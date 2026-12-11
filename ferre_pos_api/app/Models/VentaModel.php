<?php

namespace App\Models;

use CodeIgniter\Model;

class VentaModel extends Model
{
    protected $table            = 'ventas';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'numero_factura',
        'cliente_id',
        'cliente_documento',
        'cliente_nombre',
        'cliente_telefono',
        'cliente_email',
        'cliente_direccion',
        'tasa_cambio_id',
        'tasa_aplicada',
        'subtotal_usd',
        'impuesto_usd',
        'descuento_usd',
        'total_usd',
        'subtotal_ves',
        'impuesto_ves',
        'descuento_ves',
        'total_ves',
        'vuelto_usd',
        'vuelto_ves',
        'estado',
        'tipo_emision',
        'estado_fiscal',
        'numero_factura_fiscal',
        'numero_control_fiscal',
        'serial_maquina_fiscal',
        'numero_nota_credito_fiscal',
        'base_imponible_ves',
        'monto_exento_ves',
        'monto_iva_ves',
        'base_igtf_ves',
        'monto_igtf_ves',
        'monto_igtf_usd',
        'url_pdf_fiscal',
        'respuesta_fiscal_raw',
        'usuario_id',
        'caja_sesion_id',
        'created_at',
    ];
}
