<?php

namespace App\Libraries\Fiscal;

use InvalidArgumentException;

/**
 * Factory para instanciar el proveedor fiscal SENIAT según la configuración activa
 * en `configuracion_empresa` o la variable de entorno `FISCAL_DRIVER`.
 */
class FiscalFactory
{
    /**
     * Instancia el proveedor correspondiente (`IMPRENTA_DIGITAL`, `IMPRESORA_FISCAL`) o `null` si es `NO_FISCAL`/`none`.
     */
    public static function make(?string $driver = null, array $config = []): ?FiscalProviderInterface
    {
        $resolved = $driver;
        if ($resolved === null || trim($resolved) === '') {
            $resolved = (string) ($config['tipo_emision_default'] ?? env('FISCAL_DRIVER', 'none'));
        }

        $normalized = strtolower(trim($resolved));

        return match ($normalized) {
            'imprenta_digital' => new ImprentaDigitalProvider($config),
            'impresora_fiscal' => new ImpresoraFiscalProvider($config),
            'no_fiscal', 'none', '' => null,
            default => throw new InvalidArgumentException("Driver fiscal no soportado: {$resolved}"),
        };
    }
}
