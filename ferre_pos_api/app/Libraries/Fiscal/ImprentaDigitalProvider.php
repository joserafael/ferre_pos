<?php

namespace App\Libraries\Fiscal;

use Config\Services;
use Throwable;

/**
 * Proveedor de Imprenta Digital Autorizada (SNAT/2024/000102).
 * Soporta comunicación HTTP REST con proveedores homologados (The Factory HKA, Unidigital, CG Imprenta, etc.)
 * y un modo Sandbox/Simulador integrado para pruebas sin credenciales reales.
 */
class ImprentaDigitalProvider implements FiscalProviderInterface
{
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    private function isSandbox(): bool
    {
        if (array_key_exists('fiscal_sandbox', $this->config)) {
            return (bool) $this->config['fiscal_sandbox'];
        }

        return strtolower((string) env('FISCAL_SANDBOX', 'true')) !== 'false';
    }

    private function getApiUrl(): string
    {
        return rtrim((string) ($this->config['imprenta_api_url'] ?? env('FISCAL_IMPRENTA_URL', '')), '/');
    }

    private function getApiToken(): string
    {
        return trim((string) ($this->config['imprenta_api_token'] ?? env('FISCAL_IMPRENTA_TOKEN', '')));
    }

    private function getProveedor(): string
    {
        return strtoupper(trim((string) ($this->config['imprenta_proveedor'] ?? env('FISCAL_IMPRENTA_PROVEEDOR', 'THE_FACTORY_HKA'))));
    }

    public function emitirFactura(array $ventaData): array
    {
        $payload = $this->construirPayloadFactura($ventaData);

        if ($this->isSandbox()) {
            $ventaId     = (int) ($ventaData['venta_id'] ?? random_int(1, 999999));
            $numFiscal   = sprintf('00-%08d', $ventaId);
            $numControl  = sprintf('00-%08d', 10000000 + $ventaId);
            $hashSim     = strtoupper(substr(hash('sha256', $numFiscal . '|' . $numControl . '|' . microtime(true)), 0, 16));

            return [
                'exito'                 => true,
                'estado_fiscal'         => 'EMITIDA',
                'numero_factura_fiscal' => $numFiscal,
                'numero_control_fiscal' => $numControl,
                'serial_maquina_fiscal' => null,
                'url_pdf_fiscal'        => null,
                'mensaje'               => "Factura digital emitida en modo SANDBOX ({$this->getProveedor()}). Nro. Control: {$numControl}.",
                'raw'                   => [
                    'sandbox'               => true,
                    'providencia'           => 'SNAT/2024/000102',
                    'proveedor'             => $this->getProveedor(),
                    'numero_factura_fiscal' => $numFiscal,
                    'numero_control_fiscal' => $numControl,
                    'codigo_verificacion'   => $hashSim,
                    'emitido_en'            => date('c'),
                    'request_payload'       => $payload,
                ],
            ];
        }

        $apiUrl = $this->getApiUrl();
        $token  = $this->getApiToken();

        if ($apiUrl === '') {
            return [
                'exito'                 => false,
                'estado_fiscal'         => 'ERROR',
                'numero_factura_fiscal' => null,
                'numero_control_fiscal' => null,
                'serial_maquina_fiscal' => null,
                'url_pdf_fiscal'        => null,
                'mensaje'               => 'URL de API de Imprenta Digital no configurada.',
                'raw'                   => [
                    'error'       => 'MISSING_API_URL',
                    'providencia' => 'SNAT/2024/000102',
                    'timestamp'   => date('c'),
                ],
            ];
        }

        try {
            $client  = Services::curlrequest(['timeout' => 20, 'http_errors' => false]);
            $headers = [
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ];
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer ' . $token;
            }

            $response   = $client->post($apiUrl . '/facturas', [
                'headers' => $headers,
                'json'    => $payload,
            ]);
            $statusCode = $response->getStatusCode();
            $bodyText   = (string) $response->getBody();
            $decoded    = json_decode($bodyText, true);

            if ($statusCode >= 200 && $statusCode < 300 && is_array($decoded)) {
                $numFiscal  = $decoded['numero_factura_fiscal'] ?? $decoded['numeroFactura'] ?? $decoded['numero_documento'] ?? null;
                $numControl = $decoded['numero_control_fiscal'] ?? $decoded['numeroControl'] ?? $decoded['numero_control'] ?? null;
                $urlPdf     = $decoded['url_pdf_fiscal'] ?? $decoded['urlPdf'] ?? $decoded['pdf_url'] ?? null;

                return [
                    'exito'                 => true,
                    'estado_fiscal'         => 'EMITIDA',
                    'numero_factura_fiscal' => $numFiscal ? (string) $numFiscal : null,
                    'numero_control_fiscal' => $numControl ? (string) $numControl : null,
                    'serial_maquina_fiscal' => null,
                    'url_pdf_fiscal'        => $urlPdf ? (string) $urlPdf : null,
                    'mensaje'               => 'Factura fiscal digital emitida exitosamente.',
                    'raw'                   => [
                        'sandbox'     => false,
                        'providencia' => 'SNAT/2024/000102',
                        'proveedor'   => $this->getProveedor(),
                        'http_status' => $statusCode,
                        'response'    => $decoded,
                    ],
                ];
            }

            return [
                'exito'                 => false,
                'estado_fiscal'         => 'ERROR',
                'numero_factura_fiscal' => null,
                'numero_control_fiscal' => null,
                'serial_maquina_fiscal' => null,
                'url_pdf_fiscal'        => null,
                'mensaje'               => "La Imprenta Digital respondió con HTTP {$statusCode}.",
                'raw'                   => [
                    'sandbox'     => false,
                    'providencia' => 'SNAT/2024/000102',
                    'proveedor'   => $this->getProveedor(),
                    'http_status' => $statusCode,
                    'body'        => $decoded ?? $bodyText,
                ],
            ];
        } catch (Throwable $e) {
            return [
                'exito'                 => false,
                'estado_fiscal'         => 'ERROR',
                'numero_factura_fiscal' => null,
                'numero_control_fiscal' => null,
                'serial_maquina_fiscal' => null,
                'url_pdf_fiscal'        => null,
                'mensaje'               => 'Error de conexión con la Imprenta Digital: ' . $e->getMessage(),
                'raw'                   => [
                    'sandbox'   => false,
                    'exception' => $e->getMessage(),
                    'timestamp' => date('c'),
                ],
            ];
        }
    }

    public function emitirNotaCredito(array $anulacionData): array
    {
        $payload = [
            'tipo_documento'                => 'NOTA_CREDITO',
            'providencia'                   => 'SNAT/2024/000102',
            'proveedor'                     => $this->getProveedor(),
            'factura_afectada_numero'       => $anulacionData['numero_factura_fiscal'] ?? $anulacionData['numero_factura'] ?? '',
            'factura_afectada_control'      => $anulacionData['numero_control_fiscal'] ?? null,
            'motivo'                        => $anulacionData['motivo'] ?? 'Anulación de factura',
            'moneda'                        => 'VES',
            'tasa_bcv'                      => (float) ($anulacionData['tasa_aplicada'] ?? 0),
            'total_ves'                     => (float) ($anulacionData['total_ves'] ?? 0),
            'fecha_emision'                 => date('c'),
        ];

        if ($this->isSandbox()) {
            $ventaId = (int) ($anulacionData['venta_id'] ?? random_int(1, 999999));
            $numNc   = sprintf('NC-%08d', $ventaId);
            $ctrlNc  = sprintf('00-%08d', 50000000 + $ventaId);

            return [
                'exito'                      => true,
                'estado_fiscal'              => 'ANULADA',
                'numero_nota_credito_fiscal' => $numNc,
                'numero_control_fiscal'      => $ctrlNc,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => "Nota de Crédito {$numNc} emitida en modo SANDBOX.",
                'raw'                        => [
                    'sandbox'                    => true,
                    'providencia'                => 'SNAT/2024/000102',
                    'numero_nota_credito_fiscal' => $numNc,
                    'numero_control_nc'          => $ctrlNc,
                    'emitido_en'                 => date('c'),
                    'request_payload'            => $payload,
                ],
            ];
        }

        $apiUrl = $this->getApiUrl();
        $token  = $this->getApiToken();

        if ($apiUrl === '') {
            return [
                'exito'                      => false,
                'estado_fiscal'              => 'ERROR',
                'numero_nota_credito_fiscal' => null,
                'numero_control_fiscal'      => null,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => 'URL de API de Imprenta Digital no configurada para emitir Nota de Crédito.',
                'raw'                        => ['error' => 'MISSING_API_URL'],
            ];
        }

        try {
            $client  = Services::curlrequest(['timeout' => 20, 'http_errors' => false]);
            $headers = [
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ];
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer ' . $token;
            }

            $response   = $client->post($apiUrl . '/notas-credito', [
                'headers' => $headers,
                'json'    => $payload,
            ]);
            $statusCode = $response->getStatusCode();
            $bodyText   = (string) $response->getBody();
            $decoded    = json_decode($bodyText, true);

            if ($statusCode >= 200 && $statusCode < 300 && is_array($decoded)) {
                $numNc  = $decoded['numero_nota_credito_fiscal'] ?? $decoded['numeroNotaCredito'] ?? $decoded['numero_documento'] ?? null;
                $ctrlNc = $decoded['numero_control_fiscal'] ?? $decoded['numeroControl'] ?? null;
                $urlPdf = $decoded['url_pdf_fiscal'] ?? $decoded['urlPdf'] ?? null;

                return [
                    'exito'                      => true,
                    'estado_fiscal'              => 'ANULADA',
                    'numero_nota_credito_fiscal' => $numNc ? (string) $numNc : null,
                    'numero_control_fiscal'      => $ctrlNc ? (string) $ctrlNc : null,
                    'url_pdf_fiscal'             => $urlPdf ? (string) $urlPdf : null,
                    'mensaje'                    => 'Nota de Crédito fiscal emitida exitosamente.',
                    'raw'                        => [
                        'sandbox'     => false,
                        'http_status' => $statusCode,
                        'response'    => $decoded,
                    ],
                ];
            }

            return [
                'exito'                      => false,
                'estado_fiscal'              => 'ERROR',
                'numero_nota_credito_fiscal' => null,
                'numero_control_fiscal'      => null,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => "Error al emitir Nota de Crédito (HTTP {$statusCode}).",
                'raw'                        => [
                    'http_status' => $statusCode,
                    'body'        => $decoded ?? $bodyText,
                ],
            ];
        } catch (Throwable $e) {
            return [
                'exito'                      => false,
                'estado_fiscal'              => 'ERROR',
                'numero_nota_credito_fiscal' => null,
                'numero_control_fiscal'      => null,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => 'Error de conexión al emitir Nota de Crédito: ' . $e->getMessage(),
                'raw'                        => ['exception' => $e->getMessage()],
            ];
        }
    }

    public function probarConexion(): array
    {
        if ($this->isSandbox()) {
            return [
                'ok'        => true,
                'sandbox'   => true,
                'driver'    => 'IMPRENTA_DIGITAL',
                'proveedor' => $this->getProveedor(),
                'mensaje'   => "Imprenta Digital ({$this->getProveedor()}) operativa en modo SANDBOX/Simulador (SNAT/2024/000102).",
            ];
        }

        $apiUrl = $this->getApiUrl();
        if ($apiUrl === '') {
            return [
                'ok'        => false,
                'sandbox'   => false,
                'driver'    => 'IMPRENTA_DIGITAL',
                'proveedor' => $this->getProveedor(),
                'mensaje'   => 'Debe configurar la URL de API de la Imprenta Digital antes de probar en producción.',
            ];
        }

        try {
            $client  = Services::curlrequest(['timeout' => 8, 'http_errors' => false]);
            $headers = ['Accept' => 'application/json'];
            $token   = $this->getApiToken();
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer ' . $token;
            }
            $res  = $client->get($apiUrl . '/health', ['headers' => $headers]);
            $code = $res->getStatusCode();

            return [
                'ok'          => $code >= 200 && $code < 400,
                'sandbox'     => false,
                'driver'      => 'IMPRENTA_DIGITAL',
                'proveedor'   => $this->getProveedor(),
                'http_status' => $code,
                'mensaje'     => $code >= 200 && $code < 400
                    ? "Conexión exitosa con Imprenta Digital ({$apiUrl}, HTTP {$code})."
                    : "La Imprenta Digital respondió con HTTP {$code} en {$apiUrl}/health.",
            ];
        } catch (Throwable $e) {
            return [
                'ok'        => false,
                'sandbox'   => false,
                'driver'    => 'IMPRENTA_DIGITAL',
                'proveedor' => $this->getProveedor(),
                'mensaje'   => 'No se pudo conectar con la Imprenta Digital: ' . $e->getMessage(),
            ];
        }
    }

    private function construirPayloadFactura(array $ventaData): array
    {
        return [
            'providencia' => 'SNAT/2024/000102',
            'proveedor'   => $this->getProveedor(),
            'emisor'      => $ventaData['emisor'] ?? [],
            'receptor'    => $ventaData['cliente'] ?? [],
            'documento'   => [
                'tipo'                  => 'FACTURA',
                'numero_interno'        => $ventaData['numero_factura'] ?? '',
                'fecha_emision'         => $ventaData['fecha_emision'] ?? date('c'),
                'moneda_expresion'      => 'VES',
                'moneda_referencia'     => 'USD',
                'tasa_cambio_bcv'       => (float) ($ventaData['tasa_aplicada'] ?? 0),
                'base_imponible_ves'    => (float) ($ventaData['base_imponible_ves'] ?? 0),
                'monto_exento_ves'      => (float) ($ventaData['monto_exento_ves'] ?? 0),
                'monto_iva_ves'         => (float) ($ventaData['monto_iva_ves'] ?? 0),
                'descuento_ves'         => (float) ($ventaData['descuento_ves'] ?? 0),
                'base_igtf_ves'         => (float) ($ventaData['base_igtf_ves'] ?? 0),
                'monto_igtf_ves'        => (float) ($ventaData['monto_igtf_ves'] ?? 0),
                'total_ves'             => (float) ($ventaData['total_ves'] ?? 0),
                'equivalente_total_usd' => (float) ($ventaData['total_usd'] ?? 0),
            ],
            'items' => $ventaData['items'] ?? [],
            'pagos' => $ventaData['pagos'] ?? [],
        ];
    }
}
