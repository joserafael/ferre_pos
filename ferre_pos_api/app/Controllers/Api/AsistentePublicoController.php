<?php

namespace App\Controllers\Api;

use App\Libraries\AsistenteIaService;
use App\Libraries\RedisService;
use App\Models\EmpresaConfigModel;
use App\Models\TasaCambioModel;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Endpoints públicos para el Asistente Virtual de Ventas (Google Gemini API).
 * Permite a los clientes consultar precios en tiempo real (USD/VES) y generar
 * presupuestos oficiales válidos por 24 horas directamente en FerrePOS.
 */
class AsistentePublicoController extends ApiController
{
    private const MAX_MENSAJES_POR_HORA = 30;
    private const VENTANA_SEGUNDOS      = 3600;
    private const MAX_LONGITUD_MENSAJE  = 600;

    private function obtenerIpCliente(): string
    {
        $forwarded = $this->request->getHeaderLine('X-Forwarded-For');
        if ($forwarded !== '') {
            $parts = explode(',', $forwarded);
            $first = trim($parts[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }

        $realIp = trim($this->request->getHeaderLine('X-Real-IP'));
        if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP)) {
            return $realIp;
        }

        return (string) $this->request->getIPAddress();
    }

    /**
     * GET /api/publico/asistente/info
     * Devuelve metadatos públicos para inicializar el chat (nombre tienda, tasa, WhatsApp, estado).
     */
    public function info(): ResponseInterface
    {
        $servicio = new AsistenteIaService();
        $tasa     = (new TasaCambioModel())->getActiva();
        try {
            $empresa = (new EmpresaConfigModel())->getConfiguracion();
        } catch (Throwable) {
            $empresa = [
                'nombre_establecimiento' => 'FerrePOS',
                'direccion'              => '',
                'whatsapp'               => '',
            ];
        }

        return $this->apiResponse([
            'habilitado'  => $servicio->isConfigured(),
            'empresa'     => [
                'nombre'    => (string) ($empresa['nombre_establecimiento'] ?? 'FerrePOS'),
                'direccion' => (string) ($empresa['direccion'] ?? ''),
                'whatsapp'  => (string) ($empresa['whatsapp'] ?? ''),
            ],
            'tasa_cambio' => [
                'tasa_ves' => $tasa ? round((float) $tasa['tasa_ves'], 4) : 1.0000,
                'fuente'   => $tasa ? (string) ($tasa['fuente'] ?? 'BCV Oficial') : 'Referencial',
            ],
        ], 'Información pública del asistente obtenida.');
    }

    /**
     * POST /api/publico/asistente/chat
     * Body JSON: { "mensaje": "Hola, precio del cemento?", "session_id": "opcional" }
     */
    public function chat(): ResponseInterface
    {
        $ip        = $this->obtenerIpCliente();
        $rateLimit = RedisService::checkRateLimit(
            'ai_chat:' . hash('sha256', $ip),
            self::MAX_MENSAJES_POR_HORA,
            self::VENTANA_SEGUNDOS
        );

        if (!$rateLimit['allowed']) {
            $minutos = max(1, (int) ceil(($rateLimit['retry_after'] ?? 60) / 60));
            return $this->apiError(
                "Has alcanzado el límite temporal de consultas al asistente. Intenta nuevamente en {$minutos} minuto(s).",
                429,
                'RATE_LIMIT_EXCEEDED',
                ['retry_after' => $rateLimit['retry_after']]
            );
        }

        $payload = $this->getRequestPayload();
        $mensaje = trim((string) ($payload['mensaje'] ?? ''));

        if ($mensaje === '') {
            return $this->apiError('Escribe un mensaje para consultar al asistente.', 422, 'EMPTY_MESSAGE');
        }

        if (mb_strlen($mensaje) > self::MAX_LONGITUD_MENSAJE) {
            return $this->apiError(
                'El mensaje es demasiado largo (máximo ' . self::MAX_LONGITUD_MENSAJE . ' caracteres).',
                422,
                'MESSAGE_TOO_LONG'
            );
        }

        $sessionIdRaw = trim((string) ($payload['session_id'] ?? ''));
        $sessionId    = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionIdRaw);
        if ($sessionId === '' || strlen($sessionId) < 8 || strlen($sessionId) > 64) {
            $sessionId = 'web_' . bin2hex(random_bytes(12));
        }

        $servicio = new AsistenteIaService();
        if (!$servicio->isConfigured()) {
            return $this->apiError(
                'El asistente virtual no está habilitado en este momento.',
                503,
                'AI_NOT_CONFIGURED'
            );
        }

        try {
            $resultado = $servicio->conversar($mensaje, $sessionId, 'CHAT_IA', $ip);

            return $this->apiResponse($resultado, 'Respuesta del asistente generada.');
        } catch (RuntimeException $e) {
            return $this->apiError($e->getMessage(), 502, 'AI_SERVICE_ERROR');
        } catch (Throwable $e) {
            log_message('error', 'AsistentePublicoController::chat error: ' . $e->getMessage());
            return $this->apiError(
                'Ocurrió un error inesperado al procesar tu consulta.',
                500,
                'INTERNAL_ERROR'
            );
        }
    }

    /**
     * POST /api/publico/asistente/voz
     * Body JSON: { "texto": "..." }
     * Genera audio neuronal natural (WAV base64) usando Gemini TTS.
     */
    public function voz(): ResponseInterface
    {
        $ip        = $this->obtenerIpCliente();
        $rateLimit = RedisService::checkRateLimit(
            'ai_tts:' . hash('sha256', $ip),
            40,
            self::VENTANA_SEGUNDOS
        );

        if (!$rateLimit['allowed']) {
            return $this->apiError(
                'Has alcanzado el límite temporal de generación de voz.',
                429,
                'RATE_LIMIT_EXCEEDED',
                ['retry_after' => $rateLimit['retry_after']]
            );
        }

        $payload = $this->getRequestPayload();
        $texto   = trim((string) ($payload['texto'] ?? ''));

        if ($texto === '') {
            return $this->apiError('El texto es obligatorio para generar la voz.', 422, 'EMPTY_TEXT');
        }

        if (mb_strlen($texto) > 1200) {
            $texto = mb_substr($texto, 0, 1200);
        }

        $servicio = new AsistenteIaService();
        if (!$servicio->isConfigured()) {
            return $this->apiError('El asistente de voz no está habilitado.', 503, 'AI_NOT_CONFIGURED');
        }

        try {
            $audio = $servicio->sintetizarVoz($texto);
            return $this->apiResponse($audio, 'Audio generado correctamente.');
        } catch (RuntimeException $e) {
            return $this->apiError($e->getMessage(), 502, 'TTS_SERVICE_ERROR');
        } catch (Throwable $e) {
            log_message('error', 'AsistentePublicoController::voz error: ' . $e->getMessage());
            return $this->apiError('Error interno al generar la voz.', 500, 'INTERNAL_ERROR');
        }
    }

    /**
     * POST /api/publico/asistente/reiniciar
     * Body JSON: { "session_id": "..." }
     */
    public function reiniciar(): ResponseInterface
    {
        $payload      = $this->getRequestPayload();
        $sessionIdRaw = trim((string) ($payload['session_id'] ?? ''));
        $sessionId    = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionIdRaw);

        if ($sessionId !== '') {
            (new AsistenteIaService())->reiniciarSesion($sessionId);
        }

        $nuevoSessionId = 'web_' . bin2hex(random_bytes(12));

        return $this->apiResponse([
            'session_id' => $nuevoSessionId,
        ], 'Conversación reiniciada.');
    }
}
