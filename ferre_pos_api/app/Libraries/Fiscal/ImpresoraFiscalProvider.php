<?php

namespace App\Libraries\Fiscal;

use Config\Services;
use Throwable;

/**
 * Proveedor de Impresora Fiscal Homologada vía Spooler HTTP local (SNAT/2024/000121).
 * Interactúa con un puente local (ej. TFHKA, Bixolon, Hasar por Serial/USB) o en modo Sandbox/Simulador.
 */
class ImpresoraFiscalProvider implements FiscalProviderInterface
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

    private function getSpoolerUrl(): string
    {
        return rtrim((string) ($this->config['impresora_spooler_url'] ?? env('FISCAL_SPOOLER_URL', 'http://127.0.0.1:8123')), '/');
    }

    private function getSerialConfigurado(): string
    {
        $serial = strtoupper(trim((string) ($this->config['impresora_serial'] ?? env('FISCAL_IMPRESORA_SERIAL', ''))));
        return $serial !== '' ? $serial : 'Z1B-SIM0001';
    }

    public function emitirFactura(array $ventaData): array
    {
        $payload = [
            'comando'     => 'FACTURA_FISCAL',
            'providencia' => 'SNAT/2024/000121',
            'serial'      => $this->getSerialConfigurado(),
            'cliente'     => $ventaData['cliente'] ?? [],
            'totales'     => [
                'tasa_bcv'           => (float) ($ventaData['tasa_aplicada'] ?? 0),
                'base_imponible_ves' => (float) ($ventaData['base_imponible_ves'] ?? 0),
                'monto_exento_ves'   => (float) ($ventaData['monto_exento_ves'] ?? 0),
                'monto_iva_ves'      => (float) ($ventaData['monto_iva_ves'] ?? 0),
                'base_igtf_ves'      => (float) ($ventaData['base_igtf_ves'] ?? 0),
                'monto_igtf_ves'     => (float) ($ventaData['monto_igtf_ves'] ?? 0),
                'total_ves'          => (float) ($ventaData['total_ves'] ?? 0),
            ],
            'items' => $ventaData['items'] ?? [],
            'pagos' => $ventaData['pagos'] ?? [],
        ];

        if ($this->isSandbox()) {
            $ventaId   = (int) ($ventaData['venta_id'] ?? random_int(1, 999999));
            $numTicket = sprintf('%08d', $ventaId);
            $serial    = $this->getSerialConfigurado();

            return [
                'exito'                 => true,
                'estado_fiscal'         => 'EMITIDA',
                'numero_factura_fiscal' => $numTicket,
                'numero_control_fiscal' => null,
                'serial_maquina_fiscal' => $serial,
                'url_pdf_fiscal'        => null,
                'mensaje'               => "Ticket fiscal #{$numTicket} impreso en modo SANDBOX (Máquina {$serial}).",
                'raw'                   => [
                    'sandbox'               => true,
                    'providencia'           => 'SNAT/2024/000121',
                    'serial_maquina_fiscal' => $serial,
                    'numero_factura_fiscal' => $numTicket,
                    'ticket_impreso'        => true,
                    'emitido_en'            => date('c'),
                    'request_payload'       => $payload,
                ],
            ];
        }

        $spoolerUrl = $this->getSpoolerUrl();
        if ($spoolerUrl === '') {
            return [
                'exito'                 => false,
                'estado_fiscal'         => 'ERROR',
                'numero_factura_fiscal' => null,
                'numero_control_fiscal' => null,
                'serial_maquina_fiscal' => null,
                'url_pdf_fiscal'        => null,
                'mensaje'               => 'URL del Spooler local de Impresora Fiscal no configurada.',
                'raw'                   => ['error' => 'MISSING_SPOOLER_URL'],
            ];
        }

        try {
            $client     = Services::curlrequest(['timeout' => 20, 'http_errors' => false]);
            $response   = $client->post($spoolerUrl . '/api/fiscal/factura', [
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'json'    => $payload,
            ]);
            $statusCode = $response->getStatusCode();
            $bodyText   = (string) $response->getBody();
            $decoded    = json_decode($bodyText, true);

            if ($statusCode >= 200 && $statusCode < 300 && is_array($decoded)) {
                $numFiscal = $decoded['numero_factura_fiscal'] ?? $decoded['numero_factura'] ?? null;
                $serial    = $decoded['serial_maquina_fiscal'] ?? $decoded['serial'] ?? $this->getSerialConfigurado();

                return [
                    'exito'                 => true,
                    'estado_fiscal'         => 'EMITIDA',
                    'numero_factura_fiscal' => $numFiscal ? (string) $numFiscal : null,
                    'numero_control_fiscal' => null,
                    'serial_maquina_fiscal' => (string) $serial,
                    'url_pdf_fiscal'        => null,
                    'mensaje'               => 'Ticket fiscal impreso correctamente por la máquina fiscal.',
                    'raw'                   => [
                        'sandbox'     => false,
                        'providencia' => 'SNAT/2024/000121',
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
                'mensaje'               => "El Spooler de Impresora Fiscal respondió con HTTP {$statusCode}.",
                'raw'                   => [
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
                'mensaje'               => 'Error de conexión con el Spooler local de Impresora Fiscal: ' . $e->getMessage(),
                'raw'                   => ['exception' => $e->getMessage()],
            ];
        }
    }

    public function emitirNotaCredito(array $anulacionData): array
    {
        $payload = [
            'comando'               => 'NOTA_CREDITO_FISCAL',
            'providencia'           => 'SNAT/2024/000121',
            'serial_maquina_fiscal' => $anulacionData['serial_maquina_fiscal'] ?? $this->getSerialConfigurado(),
            'factura_afectada'      => $anulacionData['numero_factura_fiscal'] ?? $anulacionData['numero_factura'] ?? '',
            'motivo'                => $anulacionData['motivo'] ?? 'Anulación de factura',
            'total_ves'             => (float) ($anulacionData['total_ves'] ?? 0),
        ];

        if ($this->isSandbox()) {
            $ventaId = (int) ($anulacionData['venta_id'] ?? random_int(1, 999999));
            $numNc   = sprintf('NC-%08d', $ventaId);

            return [
                'exito'                      => true,
                'estado_fiscal'              => 'ANULADA',
                'numero_nota_credito_fiscal' => $numNc,
                'numero_control_fiscal'      => null,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => "Nota de Crédito fiscal {$numNc} impresa en modo SANDBOX.",
                'raw'                        => [
                    'sandbox'                    => true,
                    'providencia'                => 'SNAT/2024/000121',
                    'numero_nota_credito_fiscal' => $numNc,
                    'serial_maquina_fiscal'      => $payload['serial_maquina_fiscal'],
                    'emitido_en'                 => date('c'),
                ],
            ];
        }

        $spoolerUrl = $this->getSpoolerUrl();
        try {
            $client     = Services::curlrequest(['timeout' => 20, 'http_errors' => false]);
            $response   = $client->post($spoolerUrl . '/api/fiscal/nota-credito', [
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'json'    => $payload,
            ]);
            $statusCode = $response->getStatusCode();
            $bodyText   = (string) $response->getBody();
            $decoded    = json_decode($bodyText, true);

            if ($statusCode >= 200 && $statusCode < 300 && is_array($decoded)) {
                $numNc = $decoded['numero_nota_credito_fiscal'] ?? $decoded['numero_nota_credito'] ?? null;
                return [
                    'exito'                      => true,
                    'estado_fiscal'              => 'ANULADA',
                    'numero_nota_credito_fiscal' => $numNc ? (string) $numNc : null,
                    'numero_control_fiscal'      => null,
                    'url_pdf_fiscal'             => null,
                    'mensaje'                    => 'Nota de Crédito impresa en Máquina Fiscal.',
                    'raw'                        => [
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
                'mensaje'                    => "Error del Spooler al emitir Nota de Crédito (HTTP {$statusCode}).",
                'raw'                        => ['http_status' => $statusCode, 'body' => $decoded ?? $bodyText],
            ];
        } catch (Throwable $e) {
            return [
                'exito'                      => false,
                'estado_fiscal'              => 'ERROR',
                'numero_nota_credito_fiscal' => null,
                'numero_control_fiscal'      => null,
                'url_pdf_fiscal'             => null,
                'mensaje'                    => 'Error de conexión con el Spooler: ' . $e->getMessage(),
                'raw'                        => ['exception' => $e->getMessage()],
            ];
        }
    }

    public function probarConexion(): array
    {
        if ($this->isSandbox()) {
            return [
                'ok'      => true,
                'sandbox' => true,
                'driver'  => 'IMPRESORA_FISCAL',
                'serial'  => $this->getSerialConfigurado(),
                'mensaje' => "Impresora Fiscal ({$this->getSerialConfigurado()}) operativa en modo SANDBOX/Simulador (SNAT/2024/000121).",
            ];
        }

        $spoolerUrl = $this->getSpoolerUrl();
        try {
            $client = Services::curlrequest(['timeout' => 8, 'http_errors' => false]);
            $res    = $client->get($spoolerUrl . '/api/fiscal/status', ['headers' => ['Accept' => 'application/json']]);
            $code   = $res->getStatusCode();

            return [
                'ok'          => $code >= 200 && $code < 400,
                'sandbox'     => false,
                'driver'      => 'IMPRESORA_FISCAL',
                'serial'      => $this->getSerialConfigurado(),
                'http_status' => $code,
                'mensaje'     => $code >= 200 && $code < 400
                    ? "Spooler de Impresora Fiscal conectado ({$spoolerUrl}, HTTP {$code})."
                    : "El Spooler local respondió con HTTP {$code}.",
            ];
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'sandbox' => false,
                'driver'  => 'IMPRESORA_FISCAL',
                'serial'  => $this->getSerialConfigurado(),
                'mensaje' => 'No se pudo conectar con el Spooler local: ' . $e->getMessage(),
            ];
        }
    }
}
