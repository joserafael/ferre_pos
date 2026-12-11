<?php

namespace App\Models;

use CodeIgniter\Model;

class EmpresaConfigModel extends Model
{
    protected $table            = 'configuracion_empresa';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useTimestamps    = true;
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';
    protected $allowedFields    = [
        'nombre_establecimiento',
        'razon_social',
        'rif',
        'direccion',
        'email',
        'whatsapp',
        'modo_fiscal_activo',
        'tipo_emision_default',
        'permitir_elegir_modo_pos',
        'fiscal_sandbox',
        'imprenta_proveedor',
        'imprenta_api_url',
        'imprenta_api_token',
        'impresora_spooler_url',
        'impresora_serial',
        'igtf_activo',
        'igtf_porcentaje',
        'limite_consumidor_final_ves',
    ];

    /**
     * Obtiene el registro único de configuración de la empresa o valores por defecto.
     */
    public function getConfiguracion(bool $incluirSecretos = false): array
    {
        $row = $this->orderBy('id', 'ASC')->first();

        if ($row) {
            $row['id']                          = (int) $row['id'];
            $row['modo_fiscal_activo']          = (int) ($row['modo_fiscal_activo'] ?? 0) === 1;
            $row['tipo_emision_default']        = (string) ($row['tipo_emision_default'] ?? 'NO_FISCAL');
            $row['permitir_elegir_modo_pos']    = (int) ($row['permitir_elegir_modo_pos'] ?? 1) === 1;
            $row['fiscal_sandbox']              = (int) ($row['fiscal_sandbox'] ?? 1) === 1;
            $row['imprenta_proveedor']          = (string) ($row['imprenta_proveedor'] ?? 'THE_FACTORY_HKA');
            $row['imprenta_api_url']            = $row['imprenta_api_url'] ?? '';
            $row['imprenta_api_token_configurado'] = !empty($row['imprenta_api_token']);
            if (!$incluirSecretos) {
                $row['imprenta_api_token'] = '';
            }
            $row['impresora_spooler_url']       = (string) ($row['impresora_spooler_url'] ?? 'http://127.0.0.1:8123');
            $row['impresora_serial']            = $row['impresora_serial'] ?? '';
            $row['igtf_activo']                 = (int) ($row['igtf_activo'] ?? 1) === 1;
            $row['igtf_porcentaje']             = (float) ($row['igtf_porcentaje'] ?? 3.00);
            $row['limite_consumidor_final_ves'] = (float) ($row['limite_consumidor_final_ves'] ?? 0.00);
            return $row;
        }

        return [
            'id'                             => null,
            'nombre_establecimiento'         => 'FERRETERÍA POS VENEZUELA',
            'razon_social'                   => '',
            'rif'                            => '',
            'direccion'                      => '',
            'email'                          => '',
            'whatsapp'                       => '',
            'modo_fiscal_activo'             => false,
            'tipo_emision_default'           => 'NO_FISCAL',
            'permitir_elegir_modo_pos'       => true,
            'fiscal_sandbox'                 => true,
            'imprenta_proveedor'             => 'THE_FACTORY_HKA',
            'imprenta_api_url'               => '',
            'imprenta_api_token'             => '',
            'imprenta_api_token_configurado' => false,
            'impresora_spooler_url'          => 'http://127.0.0.1:8123',
            'impresora_serial'               => '',
            'igtf_activo'                    => true,
            'igtf_porcentaje'                => 3.00,
            'limite_consumidor_final_ves'    => 0.00,
            'updated_at'                     => null,
        ];
    }
}
