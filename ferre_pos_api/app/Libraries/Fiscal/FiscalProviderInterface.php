<?php

namespace App\Libraries\Fiscal;

/**
 * Contrato Strategy para proveedores de facturación fiscal legal en Venezuela
 * (Imprenta Digital API SNAT/2024/000102 e Impresora Fiscal SNAT/2024/000121).
 */
interface FiscalProviderInterface
{
    /**
     * Emite una factura fiscal ante la Imprenta Digital o Máquina Fiscal.
     *
     * @param array $ventaData Payload estructurado con emisor, cliente, montos VES/USD, items y pagos.
     * @return array{
     *   exito: bool,
     *   estado_fiscal: string,
     *   numero_factura_fiscal: ?string,
     *   numero_control_fiscal: ?string,
     *   serial_maquina_fiscal: ?string,
     *   url_pdf_fiscal: ?string,
     *   mensaje: string,
     *   raw: array
     * }
     */
    public function emitirFactura(array $ventaData): array;

    /**
     * Emite una Nota de Crédito Fiscal referenciando la factura original antes de anular.
     *
     * @param array $anulacionData Datos de la factura original y motivo de anulación.
     * @return array{
     *   exito: bool,
     *   estado_fiscal: string,
     *   numero_nota_credito_fiscal: ?string,
     *   numero_control_fiscal: ?string,
     *   url_pdf_fiscal: ?string,
     *   mensaje: string,
     *   raw: array
     * }
     */
    public function emitirNotaCredito(array $anulacionData): array;

    /**
     * Verifica la conectividad/configuración del proveedor fiscal.
     */
    public function probarConexion(): array;
}
