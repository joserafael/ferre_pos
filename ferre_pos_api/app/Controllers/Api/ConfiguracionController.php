<?php

namespace App\Controllers\Api;

use App\Libraries\Fiscal\FiscalFactory;
use App\Libraries\RedisService;
use App\Models\EmpresaConfigModel;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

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

        $modoFiscalActivo         = filter_var($payload['modo_fiscal_activo'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tipoEmisionDefault       = strtoupper(trim((string) ($payload['tipo_emision_default'] ?? 'NO_FISCAL')));
        $permitirElegirModoPos    = array_key_exists('permitir_elegir_modo_pos', $payload)
            ? filter_var($payload['permitir_elegir_modo_pos'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $fiscalSandbox            = array_key_exists('fiscal_sandbox', $payload)
            ? filter_var($payload['fiscal_sandbox'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $imprentaProveedor        = strtoupper(trim((string) ($payload['imprenta_proveedor'] ?? 'THE_FACTORY_HKA')));
        $imprentaApiUrl           = trim((string) ($payload['imprenta_api_url'] ?? ''));
        $imprentaApiToken         = trim((string) ($payload['imprenta_api_token'] ?? ''));
        $limpiarImprentaToken     = filter_var($payload['limpiar_imprenta_token'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $impresoraSpoolerUrl      = trim((string) ($payload['impresora_spooler_url'] ?? 'http://127.0.0.1:8123'));
        $impresoraSerial          = strtoupper(trim((string) ($payload['impresora_serial'] ?? '')));
        $igtfActivo               = array_key_exists('igtf_activo', $payload)
            ? filter_var($payload['igtf_activo'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $igtfPorcentaje           = round((float) ($payload['igtf_porcentaje'] ?? 3.00), 2);
        $limiteConsumidorFinalVes = max(0.00, round((float) ($payload['limite_consumidor_final_ves'] ?? 0.00), 2));

        if (!in_array($tipoEmisionDefault, ['NO_FISCAL', 'IMPRENTA_DIGITAL', 'IMPRESORA_FISCAL'], true)) {
            return $this->apiError('El tipo de emisión fiscal por defecto no es válido.', 422, 'VALIDATION_ERROR');
        }

        if ($imprentaApiUrl !== '' && !filter_var($imprentaApiUrl, FILTER_VALIDATE_URL)) {
            return $this->apiError('La URL de la API de Imprenta Digital no es válida.', 422, 'VALIDATION_ERROR');
        }

        if ($impresoraSpoolerUrl !== '' && !filter_var($impresoraSpoolerUrl, FILTER_VALIDATE_URL)) {
            return $this->apiError('La URL del Spooler de Impresora Fiscal no es válida.', 422, 'VALIDATION_ERROR');
        }

        if ($igtfPorcentaje < 0 || $igtfPorcentaje > 100) {
            return $this->apiError('El porcentaje de IGTF debe estar entre 0 y 100.', 422, 'VALIDATION_ERROR');
        }

        $datos = [
            'nombre_establecimiento'      => $nombreEstablecimiento,
            'razon_social'                => $razonSocial,
            'rif'                         => $rif,
            'direccion'                   => $direccion,
            'email'                       => $email !== '' ? $email : null,
            'whatsapp'                    => $whatsapp !== '' ? $whatsapp : null,
            'modo_fiscal_activo'          => $modoFiscalActivo ? 1 : 0,
            'tipo_emision_default'        => $tipoEmisionDefault,
            'permitir_elegir_modo_pos'    => $permitirElegirModoPos ? 1 : 0,
            'fiscal_sandbox'              => $fiscalSandbox ? 1 : 0,
            'imprenta_proveedor'          => $imprentaProveedor !== '' ? mb_substr($imprentaProveedor, 0, 60) : 'THE_FACTORY_HKA',
            'imprenta_api_url'            => $imprentaApiUrl !== '' ? $imprentaApiUrl : null,
            'impresora_spooler_url'       => $impresoraSpoolerUrl !== '' ? $impresoraSpoolerUrl : 'http://127.0.0.1:8123',
            'impresora_serial'            => $impresoraSerial !== '' ? mb_substr($impresoraSerial, 0, 50) : null,
            'igtf_activo'                 => $igtfActivo ? 1 : 0,
            'igtf_porcentaje'             => $igtfPorcentaje,
            'limite_consumidor_final_ves' => $limiteConsumidorFinalVes,
        ];

        if ($limpiarImprentaToken) {
            $datos['imprenta_api_token'] = null;
        } elseif ($imprentaApiToken !== '') {
            $datos['imprenta_api_token'] = $imprentaApiToken;
        }

        $model    = new EmpresaConfigModel();
        $existing = $model->orderBy('id', 'ASC')->first();

        if ($existing) {
            $model->update((int) $existing['id'], $datos);
        } else {
            $model->insert($datos);
        }

        RedisService::invalidateCatalog();
        $actualizada = $model->getConfiguracion(false);
        RedisService::setCached(self::CACHE_KEY, $actualizada, 3600);

        return $this->apiResponse($actualizada, 'Configuración del establecimiento y modo fiscal SENIAT actualizados exitosamente.');
    }

    public function probarFiscal(): ResponseInterface
    {
        $payload = $this->getRequestPayload();
        $model   = new EmpresaConfigModel();
        $config  = $model->getConfiguracion(true);

        $driver = strtoupper(trim((string) ($payload['tipo_emision'] ?? $config['tipo_emision_default'] ?? 'IMPRENTA_DIGITAL')));
        if ($driver === 'NO_FISCAL') {
            $driver = 'IMPRENTA_DIGITAL';
        }

        if (array_key_exists('fiscal_sandbox', $payload)) {
            $config['fiscal_sandbox'] = filter_var($payload['fiscal_sandbox'], FILTER_VALIDATE_BOOLEAN);
        }
        if (!empty($payload['imprenta_proveedor'])) {
            $config['imprenta_proveedor'] = strtoupper(trim((string) $payload['imprenta_proveedor']));
        }
        if (array_key_exists('imprenta_api_url', $payload) && trim((string) $payload['imprenta_api_url']) !== '') {
            $config['imprenta_api_url'] = trim((string) $payload['imprenta_api_url']);
        }
        if (!empty($payload['imprenta_api_token'])) {
            $config['imprenta_api_token'] = trim((string) $payload['imprenta_api_token']);
        }
        if (array_key_exists('impresora_spooler_url', $payload) && trim((string) $payload['impresora_spooler_url']) !== '') {
            $config['impresora_spooler_url'] = trim((string) $payload['impresora_spooler_url']);
        }
        if (!empty($payload['impresora_serial'])) {
            $config['impresora_serial'] = strtoupper(trim((string) $payload['impresora_serial']));
        }

        try {
            $provider = FiscalFactory::make($driver, $config);
            if (!$provider) {
                return $this->apiError('Seleccione un proveedor fiscal válido (Imprenta Digital o Impresora Fiscal).', 422, 'INVALID_FISCAL_DRIVER');
            }

            $resultado = $provider->probarConexion();
            return $this->apiResponse($resultado, $resultado['mensaje'] ?? 'Prueba fiscal completada.');
        } catch (Throwable $e) {
            return $this->apiError('Error al probar conexión fiscal: ' . $e->getMessage(), 500, 'FISCAL_TEST_ERROR');
        }
    }
}
