<?php

namespace App\Controllers\Api;

use App\Libraries\RedisService;
use App\Models\EmpresaConfigModel;
use CodeIgniter\HTTP\ResponseInterface;

class ConfiguracionController extends ApiController
{
    private const CACHE_KEY = 'empresa_config';

    public function empresa(): ResponseInterface
    {
        $cached = RedisService::getCached(self::CACHE_KEY);
        if (is_array($cached)) {
            return $this->apiResponse($cached, 'Configuración de empresa obtenida (caché).');
        }

        $model = new EmpresaConfigModel();
        $data  = $model->getConfiguracion();

        RedisService::setCached(self::CACHE_KEY, $data, 3600);

        return $this->apiResponse($data, 'Configuración de empresa obtenida.');
    }

    public function actualizarEmpresa(): ResponseInterface
    {
        $payload = $this->getRequestPayload();

        $nombreEstablecimiento = trim((string) ($payload['nombre_establecimiento'] ?? ''));
        $razonSocial           = trim((string) ($payload['razon_social'] ?? ''));
        $rif                   = strtoupper(trim((string) ($payload['rif'] ?? '')));
        $direccion             = trim((string) ($payload['direccion'] ?? ''));
        $email                 = trim((string) ($payload['email'] ?? ''));
        $whatsapp              = trim((string) ($payload['whatsapp'] ?? ''));

        if ($nombreEstablecimiento === '') {
            return $this->apiError('El nombre del establecimiento es obligatorio.', 422, 'VALIDATION_ERROR');
        }
        if (mb_strlen($nombreEstablecimiento) > 150) {
            return $this->apiError('El nombre del establecimiento no puede superar 150 caracteres.', 422, 'VALIDATION_ERROR');
        }

        if ($razonSocial === '') {
            return $this->apiError('La razón social es obligatoria.', 422, 'VALIDATION_ERROR');
        }
        if (mb_strlen($razonSocial) > 180) {
            return $this->apiError('La razón social no puede superar 180 caracteres.', 422, 'VALIDATION_ERROR');
        }

        if ($rif === '') {
            return $this->apiError('El RIF es obligatorio.', 422, 'VALIDATION_ERROR');
        }
        if (!preg_match('/^[VEJPG]-?\d{7,9}(-?\d)?$/i', $rif)) {
            return $this->apiError(
                'El RIF debe tener un formato válido (ej. J-12345678-9, V-12345678-0).',
                422,
                'VALIDATION_ERROR'
            );
        }

        if ($direccion === '') {
            return $this->apiError('La dirección fiscal es obligatoria.', 422, 'VALIDATION_ERROR');
        }
        if (mb_strlen($direccion) > 255) {
            return $this->apiError('La dirección no puede superar 255 caracteres.', 422, 'VALIDATION_ERROR');
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->apiError('El correo electrónico no tiene un formato válido.', 422, 'VALIDATION_ERROR');
        }
        if (mb_strlen($email) > 150) {
            return $this->apiError('El correo electrónico no puede superar 150 caracteres.', 422, 'VALIDATION_ERROR');
        }

        if (mb_strlen($whatsapp) > 30) {
            return $this->apiError('El número de WhatsApp no puede superar 30 caracteres.', 422, 'VALIDATION_ERROR');
        }

        $datos = [
            'nombre_establecimiento' => $nombreEstablecimiento,
            'razon_social'           => $razonSocial,
            'rif'                    => $rif,
            'direccion'              => $direccion,
            'email'                  => $email !== '' ? $email : null,
            'whatsapp'               => $whatsapp !== '' ? $whatsapp : null,
        ];

        $model    = new EmpresaConfigModel();
        $existing = $model->orderBy('id', 'ASC')->first();

        if ($existing) {
            $model->update((int) $existing['id'], $datos);
        } else {
            $model->insert($datos);
        }

        RedisService::invalidateCatalog();
        $actualizada = $model->getConfiguracion();
        RedisService::setCached(self::CACHE_KEY, $actualizada, 3600);

        return $this->apiResponse($actualizada, 'Configuración del establecimiento actualizada exitosamente.');
    }
}
