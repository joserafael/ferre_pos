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
    ];

    /**
     * Obtiene el registro único de configuración de la empresa o valores por defecto.
     */
    public function getConfiguracion(): array
    {
        $row = $this->orderBy('id', 'ASC')->first();

        if ($row) {
            $row['id'] = (int) $row['id'];
            return $row;
        }

        return [
            'id'                     => null,
            'nombre_establecimiento' => 'FERRETERÍA POS VENEZUELA',
            'razon_social'           => '',
            'rif'                    => '',
            'direccion'              => '',
            'email'                  => '',
            'whatsapp'               => '',
            'updated_at'             => null,
        ];
    }
}
