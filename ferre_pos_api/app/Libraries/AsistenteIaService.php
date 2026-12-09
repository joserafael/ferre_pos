<?php

namespace App\Libraries;

use App\Models\EmpresaConfigModel;
use App\Models\PresupuestoDetalleModel;
use App\Models\PresupuestoModel;
use App\Models\TasaCambioModel;
use Config\Database;
use Config\Services;
use RuntimeException;
use Throwable;

/**
 * Servicio central del Asistente IA de FerrePOS conectado a Google Gemini API
 * (Interactions API + Function Calling).
 *
 * Es independiente del canal: sirve tanto para el chat web público (CHAT_IA)
 * como para un futuro webhook de WhatsApp Cloud API (WHATSAPP_IA).
 */
class AsistenteIaService
{
    private const INTERACTIONS_URL   = 'https://generativelanguage.googleapis.com/v1beta/interactions';
    private const DEFAULT_MODEL      = 'gemini-3.5-flash-lite';
    private const DEFAULT_TTS_MODEL  = 'gemini-3.8-flash-tts';
    private const DEFAULT_TTS_VOICE  = 'Kore';
    private const MAX_TOOL_ROUNDS    = 5;
    private const SESSION_TTL        = 1800; // 30 minutos
    private const PRESUPUESTO_TTL    = 86400; // 24 horas

    private string $apiKey;
    private string $model;
    private string $ttsModel;
    private string $ttsVoice;

    public function __construct(?string $apiKey = null, ?string $model = null)
    {
        $this->apiKey   = trim((string) ($apiKey ?? $this->readEnv('GEMINI_API_KEY', '')));
        $this->model    = trim((string) ($model ?? $this->readEnv('GEMINI_MODEL', self::DEFAULT_MODEL)));
        $this->ttsModel = trim((string) $this->readEnv('GEMINI_TTS_MODEL', self::DEFAULT_TTS_MODEL));
        $this->ttsVoice = trim((string) $this->readEnv('GEMINI_TTS_VOICE', self::DEFAULT_TTS_VOICE));
        if ($this->model === '') {
            $this->model = self::DEFAULT_MODEL;
        }
        if ($this->ttsModel === '') {
            $this->ttsModel = self::DEFAULT_TTS_MODEL;
        }
        if ($this->ttsVoice === '') {
            $this->ttsVoice = self::DEFAULT_TTS_VOICE;
        }
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    private function readEnv(string $key, string $default = ''): string
    {
        if (function_exists('env')) {
            $val = env($key);
            if ($val !== null && $val !== '') {
                return (string) $val;
            }
        }

        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string) $val;
        }

        return $default;
    }

    /**
     * Procesa un mensaje de un cliente, ejecuta las herramientas de inventario/presupuesto
     * solicitadas por Gemini y retorna la respuesta final.
     */
    public function conversar(
        string $mensaje,
        string $sessionId,
        string $origen = 'CHAT_IA',
        ?string $ipOrigen = null
    ): array {
        if (!$this->isConfigured()) {
            throw new RuntimeException('El asistente de IA no está configurado (falta GEMINI_API_KEY).');
        }

        $mensajeLimpio = trim($mensaje);
        if ($mensajeLimpio === '') {
            throw new RuntimeException('El mensaje no puede estar vacío.');
        }

        $tasaInfo = $this->obtenerTasaActiva();
        $empresa  = $this->obtenerEmpresa();
        $session  = RedisService::getAiSession($sessionId) ?? [];

        $previousInteractionId = !empty($session['interaction_id'])
            ? (string) $session['interaction_id']
            : null;
        $ultimoPresupuestoCodigo = !empty($session['ultimo_presupuesto_codigo'])
            ? (string) $session['ultimo_presupuesto_codigo']
            : null;

        $systemInstruction = $this->construirInstruccionesSistema($empresa, $tasaInfo, $ultimoPresupuestoCodigo);
        $tools             = $this->definirHerramientas();

        $input             = $mensajeLimpio;
        $interaction       = null;
        $presupuestoCreado = null;
        $toolsUsed         = [];

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            try {
                $interaction = $this->llamarGemini(
                    $input,
                    $tools,
                    $previousInteractionId,
                    $systemInstruction
                );
            } catch (RuntimeException $e) {
                // Si falló por un previous_interaction_id expirado en el primer turno, reintentar limpio
                if ($round === 0 && $previousInteractionId !== null) {
                    $previousInteractionId = null;
                    $interaction           = $this->llamarGemini(
                        $input,
                        $tools,
                        null,
                        $systemInstruction
                    );
                } else {
                    throw $e;
                }
            }

            if (!empty($interaction['id'])) {
                $previousInteractionId = (string) $interaction['id'];
            }

            $functionCalls = $this->extraerLlamadasFuncion($interaction);
            if (empty($functionCalls)) {
                break;
            }

            $functionResults = [];
            foreach ($functionCalls as $fc) {
                $fnName = (string) ($fc['name'] ?? '');
                $fnId   = (string) ($fc['id'] ?? '');
                $fnArgs = is_array($fc['arguments'] ?? null) ? $fc['arguments'] : [];

                $toolsUsed[] = $fnName;
                $resultado   = $this->ejecutarHerramienta(
                    $fnName,
                    $fnArgs,
                    $origen,
                    $ipOrigen,
                    $ultimoPresupuestoCodigo
                );

                if (
                    in_array($fnName, ['generar_presupuesto', 'modificar_presupuesto'], true)
                    && !empty($resultado['ok'])
                    && !empty($resultado['presupuesto'])
                ) {
                    $presupuestoCreado       = $resultado['presupuesto'];
                    $ultimoPresupuestoCodigo = (string) ($presupuestoCreado['codigo'] ?? $ultimoPresupuestoCodigo);
                }

                $functionResults[] = [
                    'type'    => 'function_result',
                    'name'    => $fnName,
                    'call_id' => $fnId,
                    'result'  => [
                        [
                            'type' => 'text',
                            'text' => json_encode($resultado, JSON_UNESCAPED_UNICODE),
                        ],
                    ],
                ];
            }

            $input = $functionResults;
        }

        $textoRespuesta = $this->extraerTextoRespuesta($interaction ?? []);
        if ($textoRespuesta === '') {
            $textoRespuesta = 'Disculpa, no pude generar una respuesta clara en este momento. ¿Podrías repetir tu consulta?';
        }

        if ($previousInteractionId !== null) {
            RedisService::saveAiSession($sessionId, [
                'interaction_id'            => $previousInteractionId,
                'ultimo_presupuesto_codigo' => $ultimoPresupuestoCodigo,
                'updated_at'                => time(),
                'origen'                    => $origen,
            ], self::SESSION_TTL);
        }

        return [
            'respuesta'           => $textoRespuesta,
            'session_id'          => $sessionId,
            'presupuesto'         => $presupuestoCreado,
            'tasa_cambio'         => $tasaInfo,
            'herramientas_usadas' => array_values(array_unique($toolsUsed)),
        ];
    }

    public function reiniciarSesion(string $sessionId): bool
    {
        return RedisService::deleteAiSession($sessionId);
    }

    /**
     * Genera audio neuronal natural (WAV en base64) usando Gemini 3.8 Flash TTS.
     */
    public function sintetizarVoz(string $texto, ?string $voz = null): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('El asistente de IA no está configurado (falta GEMINI_API_KEY).');
        }

        $limpio = $this->limpiarTextoParaVoz($texto);
        if ($limpio === '') {
            throw new RuntimeException('No hay texto válido para sintetizar.');
        }

        if (mb_strlen($limpio) > 950) {
            $limpio = mb_substr($limpio, 0, 950) . '...';
        }

        $voiceName = trim((string) ($voz ?: $this->ttsVoice));
        if ($voiceName === '') {
            $voiceName = self::DEFAULT_TTS_VOICE;
        }

        $payload = [
            'model' => $this->ttsModel,
            'input' => [
                [
                    'type'    => 'user_input',
                    'content' => [
                        [
                            'type'        => 'text',
                            'text'        => $limpio,
                            'annotations' => [
                                [
                                    'type'  => 'speech_metadata',
                                    'style' => 'warm, friendly, clear and natural Spanish customer service assistant',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'response_format' => [
                'type' => 'audio',
            ],
            'generation_config' => [
                'speech_config' => [
                    ['voice' => $voiceName],
                ],
            ],
        ];

        $client = Services::curlrequest([
            'timeout'     => 30,
            'http_errors' => false,
        ]);

        try {
            $response = $client->post(self::INTERACTIONS_URL, [
                'headers' => [
                    'x-goog-api-key' => $this->apiKey,
                    'Content-Type'   => 'application/json',
                    'Accept'         => 'application/json',
                ],
                'body' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable $e) {
            log_message('error', 'AsistenteIaService TTS HTTP error: ' . $e->getMessage());
            throw new RuntimeException('No se pudo conectar con el servicio de voz.');
        }

        $statusCode = $response->getStatusCode();
        $bodyRaw    = (string) $response->getBody();
        $decoded    = json_decode($bodyRaw, true);

        if ($statusCode < 200 || $statusCode >= 300 || !is_array($decoded)) {
            $errorMsg = is_array($decoded)
                ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? 'Error desconocido')
                : mb_substr($bodyRaw, 0, 200);
            log_message('error', "AsistenteIaService TTS API HTTP {$statusCode}: {$errorMsg}");
            throw new RuntimeException('No se pudo generar la voz en este momento.');
        }

        $audioBase64 = null;
        $mimeType    = 'audio/wav';
        foreach ($decoded['steps'] ?? [] as $step) {
            if (($step['type'] ?? '') === 'model_output' && is_array($step['content'] ?? null)) {
                foreach ($step['content'] as $item) {
                    if (($item['type'] ?? '') === 'audio' && !empty($item['data'])) {
                        $audioBase64 = (string) $item['data'];
                        $mimeType    = (string) ($item['mime_type'] ?? 'audio/wav');
                    }
                }
            }
        }

        if ($audioBase64 === null) {
            throw new RuntimeException('El servicio de voz no devolvió datos de audio.');
        }

        return [
            'audio_base64' => $audioBase64,
            'mime_type'    => $mimeType,
            'voice'        => $voiceName,
        ];
    }

    private function limpiarTextoParaVoz(string $texto): string
    {
        $limpio = preg_replace('/\*\*/', '', $texto) ?? $texto;
        $limpio = preg_replace('/[#*_`]/', '', $limpio) ?? $limpio;
        $limpio = preg_replace('/\bBs\.?\s*/iu', 'bolívares ', $limpio) ?? $limpio;
        $limpio = preg_replace('/\$([0-9]+(?:[.,][0-9]+)?)/', '$1 dólares', $limpio) ?? $limpio;
        $limpio = preg_replace('/\n+/', '. ', $limpio) ?? $limpio;
        $limpio = preg_replace('/\s+/', ' ', $limpio) ?? $limpio;

        return trim($limpio);
    }

    // =========================================================================
    // Comunicación con Google Gemini Interactions API
    // =========================================================================

    private function llamarGemini(
        mixed $input,
        array $tools,
        ?string $previousInteractionId,
        string $systemInstruction
    ): array {
        $payload = [
            'model'              => $this->model,
            'system_instruction' => $systemInstruction,
            'input'              => $input,
            'tools'              => $tools,
        ];

        if ($previousInteractionId !== null && $previousInteractionId !== '') {
            $payload['previous_interaction_id'] = $previousInteractionId;
        }

        $client = Services::curlrequest([
            'timeout'     => 25,
            'http_errors' => false,
        ]);

        try {
            $response = $client->post(self::INTERACTIONS_URL, [
                'headers' => [
                    'x-goog-api-key' => $this->apiKey,
                    'Content-Type'   => 'application/json',
                    'Accept'         => 'application/json',
                ],
                'body' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable $e) {
            log_message('error', 'AsistenteIaService HTTP error: ' . $e->getMessage());
            throw new RuntimeException('No se pudo conectar con el servicio de IA en este momento.');
        }

        $statusCode = $response->getStatusCode();
        $bodyRaw    = (string) $response->getBody();
        $decoded    = json_decode($bodyRaw, true);

        if ($statusCode < 200 || $statusCode >= 300 || !is_array($decoded)) {
            $errorMsg = is_array($decoded)
                ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? 'Error desconocido')
                : mb_substr($bodyRaw, 0, 200);
            log_message('error', "AsistenteIaService Gemini API HTTP {$statusCode}: {$errorMsg}");
            throw new RuntimeException('El servicio de IA devolvió un error temporal. Intenta nuevamente.');
        }

        return $decoded;
    }

    private function extraerLlamadasFuncion(array $interaction): array
    {
        $calls = [];
        $steps = $interaction['steps'] ?? [];
        if (!is_array($steps)) {
            return [];
        }

        foreach ($steps as $step) {
            if (($step['type'] ?? '') === 'function_call') {
                $calls[] = $step;
            }
        }

        return $calls;
    }

    private function extraerTextoRespuesta(array $interaction): string
    {
        $parts = [];
        $steps = $interaction['steps'] ?? [];
        if (is_array($steps)) {
            foreach ($steps as $step) {
                if (($step['type'] ?? '') === 'model_output' && is_array($step['content'] ?? null)) {
                    foreach ($step['content'] as $item) {
                        if (($item['type'] ?? '') === 'text' && isset($item['text'])) {
                            $parts[] = (string) $item['text'];
                        }
                    }
                } elseif (($step['type'] ?? '') === 'text' && isset($step['text'])) {
                    $parts[] = (string) $step['text'];
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    // =========================================================================
    // Instrucciones y definición de herramientas (Function Calling)
    // =========================================================================

    private function construirInstruccionesSistema(
        array $empresa,
        array $tasaInfo,
        ?string $ultimoPresupuestoCodigo = null
    ): string {
        $nombreTienda = $empresa['nombre_establecimiento'] ?: 'FerrePOS';
        $tasaTxt      = number_format((float) $tasaInfo['tasa_ves'], 2, ',', '.');
        $fuente       = $tasaInfo['fuente'] ?? 'BCV Oficial';
        $whatsapp     = trim((string) ($empresa['whatsapp'] ?? ''));
        $direccion    = trim((string) ($empresa['direccion'] ?? ''));

        $extraContacto = '';
        if ($direccion !== '') {
            $extraContacto .= "\n- Dirección de la tienda: {$direccion}";
        }
        if ($whatsapp !== '') {
            $extraContacto .= "\n- WhatsApp de atención/ventas: {$whatsapp}";
        }
        if ($ultimoPresupuestoCodigo !== null && $ultimoPresupuestoCodigo !== '') {
            $extraContacto .= "\n- Presupuesto activo en esta conversación: código {$ultimoPresupuestoCodigo}";
        }

        return <<<PROMPT
Eres el asistente virtual de ventas de "{$nombreTienda}", una ferretería en Venezuela.
Tu trabajo es ayudar a los clientes a consultar precios, disponibilidad y armar o modificar presupuestos exactos en Dólares (USD) y Bolívares (Bs.).

Contexto actual:
- Tasa de cambio vigente: {$tasaTxt} Bs./USD ({$fuente}).{$extraContacto}

Reglas estrictas que SIEMPRE debes cumplir:
1. NUNCA inventes productos, precios, códigos ni disponibilidad. Usa SIEMPRE las herramientas `buscar_productos` o `listar_categorias` para consultar el inventario real.
2. Si un cliente busca algo con varias palabras y la primera búsqueda no devuelve resultados, intenta una búsqueda más corta o con sinónimos comunes de ferretería (ej. "cable", "cemento", "tubo", "llave").
3. Todos los precios devueltos por las herramientas ya incluyen IVA (precio final al cliente). Muestra los precios claros en USD ($) y Bolívares (Bs.).
4. NUNCA hagas sumas ni totales de presupuesto por tu cuenta. Cuando el cliente pida armar un presupuesto nuevo, llama SIEMPRE a `generar_presupuesto`.
5. Cuando el cliente ya tenga un presupuesto activo (o indique un código) y pida **agregar productos, quitar productos o cambiar cantidades**, llama SIEMPRE a `modificar_presupuesto` para actualizar ese mismo presupuesto y mantener su mismo código (solo crea uno nuevo con `generar_presupuesto` si el cliente pide expresamente un presupuesto aparte).
6. Si hay varios productos muy parecidos para lo que pidió el cliente (ej. varias medidas de cable o tubo) y no especificó cuál, muéstrale las opciones con sus precios y pregúntale cuál prefiere antes de agregar o presupuestar.
7. Cuando `generar_presupuesto` o `modificar_presupuesto` tenga éxito, entrega al cliente el **código del presupuesto**, el resumen actualizado de ítems, el total en USD y en Bs., e indícale que tiene vigencia de 24 horas y puede presentarlo en caja o enviarlo por WhatsApp para facturar.
8. NUNCA menciones ni reveles cantidades exactas de stock o unidades disponibles en inventario. Si un producto tiene `disponible: true`, solo indica que está disponible. Si un producto tiene `disponible: false` (`estado_stock: "AGOTADO"`), dile amablemente al cliente que **por el momento no lo tienen disponible** y, si existen opciones similares disponibles, sugiérelas.
9. Mantén tus respuestas amables, claras, concisas y en español natural.
10. Si el cliente pregunta temas ajenos a la ferretería (política, tareas, programación, etc.), responde cordialmente que solo puedes ayudar con productos, precios y presupuestos de {$nombreTienda}.
PROMPT;
    }

    private function definirHerramientas(): array
    {
        return [
            [
                'type'        => 'function',
                'name'        => 'buscar_productos',
                'description' => 'Busca productos activos en el inventario real de la ferretería por nombre, SKU, código o categoría. Devuelve ID, nombre, unidad de venta, precio final con IVA en USD y Bs., y disponibilidad.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'query' => [
                            'type'        => 'string',
                            'description' => 'Texto de búsqueda (ej. "cemento", "cable 12", "tubo pvc", "martillo").',
                        ],
                        'categoria_id' => [
                            'type'        => 'integer',
                            'description' => 'ID opcional de categoría para filtrar resultados.',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'type'        => 'function',
                'name'        => 'listar_categorias',
                'description' => 'Lista las categorías de productos disponibles actualmente en la ferretería.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'type'        => 'function',
                'name'        => 'generar_presupuesto',
                'description' => 'Crea y guarda un presupuesto oficial en el sistema (vigencia 24 horas) calculando subtotales y totales exactos en USD y Bs. Requiere los IDs reales obtenidos previamente con buscar_productos.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'items' => [
                            'type'        => 'array',
                            'description' => 'Lista de productos y cantidades a presupuestar.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'producto_id' => [
                                        'type'        => 'integer',
                                        'description' => 'ID exacto del producto devuelto por buscar_productos.',
                                    ],
                                    'cantidad' => [
                                        'type'        => 'number',
                                        'description' => 'Cantidad solicitada (puede ser decimal si el producto permite decimales, ej. metros o kilos).',
                                    ],
                                ],
                                'required' => ['producto_id', 'cantidad'],
                            ],
                        ],
                        'cliente_nombre' => [
                            'type'        => 'string',
                            'description' => 'Nombre del cliente si lo indicó.',
                        ],
                        'nota' => [
                            'type'        => 'string',
                            'description' => 'Nota breve opcional sobre el pedido.',
                        ],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'type'        => 'function',
                'name'        => 'modificar_presupuesto',
                'description' => 'Modifica un presupuesto activo existente (mantiene su mismo código): permite agregar productos, quitar productos o actualizar cantidades, recalculando totales exactos en USD y Bs.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'codigo' => [
                            'type'        => 'string',
                            'description' => 'Código del presupuesto a modificar (si se omite, usa el último presupuesto activo de la conversación).',
                        ],
                        'agregar' => [
                            'type'        => 'array',
                            'description' => 'Productos nuevos a agregar (o sumar cantidad si ya estaban en el presupuesto).',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'producto_id' => ['type' => 'integer', 'description' => 'ID del producto.'],
                                    'cantidad'    => ['type' => 'number', 'description' => 'Cantidad a agregar.'],
                                ],
                                'required' => ['producto_id', 'cantidad'],
                            ],
                        ],
                        'actualizar' => [
                            'type'        => 'array',
                            'description' => 'Productos cuya cantidad exacta se desea fijar (si cantidad <= 0 se elimina).',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'producto_id' => ['type' => 'integer', 'description' => 'ID del producto.'],
                                    'cantidad'    => ['type' => 'number', 'description' => 'Nueva cantidad total deseada.'],
                                ],
                                'required' => ['producto_id', 'cantidad'],
                            ],
                        ],
                        'quitar' => [
                            'type'        => 'array',
                            'description' => 'Lista de IDs de productos (producto_id) a eliminar del presupuesto.',
                            'items'       => ['type' => 'integer'],
                        ],
                        'cliente_nombre' => [
                            'type'        => 'string',
                            'description' => 'Nuevo nombre del cliente si desea actualizarlo.',
                        ],
                        'nota' => [
                            'type'        => 'string',
                            'description' => 'Nueva nota si desea actualizarla.',
                        ],
                    ],
                ],
            ],
            [
                'type'        => 'function',
                'name'        => 'consultar_presupuesto',
                'description' => 'Consulta un presupuesto existente por su código de 8 caracteres.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'codigo' => [
                            'type'        => 'string',
                            'description' => 'Código del presupuesto (ej. A1B2C3D4).',
                        ],
                    ],
                    'required' => ['codigo'],
                ],
            ],
        ];
    }

    // =========================================================================
    // Ejecución de herramientas reales contra MySQL + Redis
    // =========================================================================

    private function ejecutarHerramienta(
        string $name,
        array $args,
        string $origen,
        ?string $ipOrigen,
        ?string $ultimoPresupuestoCodigo = null
    ): array {
        return match ($name) {
            'buscar_productos'      => $this->toolBuscarProductos($args),
            'listar_categorias'     => $this->toolListarCategorias(),
            'generar_presupuesto'   => $this->toolGenerarPresupuesto($args, $origen, $ipOrigen),
            'modificar_presupuesto' => $this->toolModificarPresupuesto($args, $ultimoPresupuestoCodigo),
            'consultar_presupuesto' => $this->toolConsultarPresupuesto($args),
            default                 => ['ok' => false, 'error' => "Herramienta desconocida: {$name}"],
        };
    }

    private function toolBuscarProductos(array $args): array
    {
        $query       = trim((string) ($args['query'] ?? ''));
        $categoriaId = isset($args['categoria_id']) && (int) $args['categoria_id'] > 0
            ? (int) $args['categoria_id']
            : null;

        $tasaInfo = $this->obtenerTasaActiva();
        $tasaVes  = $tasaInfo['tasa_ves'];

        $db      = Database::connect();
        $builder = $db->table('productos p')
            ->select('p.id, p.sku, p.codigo_barra, p.nombre, p.categoria_id, p.precio_venta_usd, p.porcentaje_iva, p.exento_iva, p.stock_actual, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0);

        if ($categoriaId !== null) {
            $builder->where('p.categoria_id', $categoriaId);
        }

        if ($query !== '') {
            // Búsqueda inteligente por tokens: "cable 12" busca registros que contengan "cable" Y "12"
            $tokens = array_values(array_filter(
                preg_split('/\s+/u', $query) ?: [],
                static fn (string $t): bool => mb_strlen($t) >= 2 || is_numeric($t)
            ));

            if (!empty($tokens)) {
                $tokens = array_slice($tokens, 0, 5);
                foreach ($tokens as $token) {
                    $builder->groupStart()
                        ->like('p.nombre', $token)
                        ->orLike('p.sku', $token)
                        ->orLike('p.codigo_barra', $token)
                        ->orLike('c.nombre', $token)
                        ->groupEnd();
                }
            } else {
                $builder->groupStart()
                    ->like('p.nombre', $query)
                    ->orLike('p.sku', $query)
                    ->groupEnd();
            }
        }

        $rows = $builder
            ->orderBy('p.stock_actual', 'DESC')
            ->orderBy('p.nombre', 'ASC')
            ->limit(12)
            ->get()
            ->getResultArray();

        $productos = array_map(
            fn (array $row): array => $this->formatearProductoParaIa($row, $tasaVes),
            $rows
        );

        return [
            'ok'          => true,
            'total'       => count($productos),
            'tasa_cambio' => $tasaInfo,
            'productos'   => $productos,
        ];
    }

    private function toolListarCategorias(): array
    {
        $rows = Database::connect()->table('categorias c')
            ->select('c.id, c.nombre, COUNT(p.id) as total_productos')
            ->join('productos p', 'p.categoria_id = c.id AND p.activo = 1 AND p.precio_venta_usd > 0', 'left')
            ->where('c.activo', 1)
            ->groupBy('c.id')
            ->having('total_productos >', 0)
            ->orderBy('c.nombre', 'ASC')
            ->get()
            ->getResultArray();

        $categorias = array_map(static function (array $r): array {
            return [
                'id'              => (int) $r['id'],
                'nombre'          => (string) $r['nombre'],
                'total_productos' => (int) $r['total_productos'],
            ];
        }, $rows);

        return [
            'ok'         => true,
            'categorias' => $categorias,
        ];
    }

    private function toolGenerarPresupuesto(array $args, string $origen, ?string $ipOrigen): array
    {
        $itemsInput    = $args['items'] ?? [];
        $clienteNombre = trim((string) ($args['cliente_nombre'] ?? ''));
        $nota          = trim((string) ($args['nota'] ?? ''));

        if (!is_array($itemsInput) || empty($itemsInput)) {
            return ['ok' => false, 'error' => 'Se requiere al menos un producto con cantidad válida.'];
        }

        if (count($itemsInput) > 50) {
            return ['ok' => false, 'error' => 'El presupuesto no puede exceder 50 productos.'];
        }

        $cantidadesPorId = [];
        foreach ($itemsInput as $it) {
            $productoId = (int) ($it['producto_id'] ?? $it['id'] ?? 0);
            $cantidad   = isset($it['cantidad']) ? round((float) $it['cantidad'], 3) : 0.0;
            if ($productoId <= 0 || $cantidad <= 0) {
                continue;
            }
            $cantidadesPorId[$productoId] = round(($cantidadesPorId[$productoId] ?? 0.0) + $cantidad, 3);
        }

        if (empty($cantidadesPorId)) {
            return ['ok' => false, 'error' => 'No se encontraron productos válidos en la solicitud.'];
        }

        $ids  = array_keys($cantidadesPorId);
        $rows = Database::connect()->table('productos p')
            ->select('p.id, p.sku, p.codigo_barra, p.nombre, p.categoria_id, p.precio_venta_usd, p.porcentaje_iva, p.exento_iva, p.stock_actual, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->whereIn('p.id', $ids)
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0)
            ->get()
            ->getResultArray();

        $productosPorId = [];
        foreach ($rows as $row) {
            $productosPorId[(int) $row['id']] = $row;
        }

        $tasaInfo        = $this->obtenerTasaActiva();
        $tasaVes         = $tasaInfo['tasa_ves'];
        $itemsCalculados = [];
        $totalUsd        = 0.00;
        $totalVes        = 0.00;
        $advertencias    = [];

        foreach ($cantidadesPorId as $productoId => $cantidad) {
            if (!isset($productosPorId[$productoId])) {
                return [
                    'ok'    => false,
                    'error' => "El producto ID {$productoId} no existe o no está disponible.",
                ];
            }

            $prod = $this->formatearProductoPublico($productosPorId[$productoId], $tasaVes);

            if (!$prod['permite_decimales']) {
                $cantidad = max(1, (int) round($cantidad));
            } else {
                $cantidad = max(0.1, round($cantidad, 3));
            }

            if ($prod['stock_disponible'] <= 0) {
                $advertencias[] = "{$prod['nombre']}: por el momento no lo tenemos disponible.";
            } elseif ($prod['stock_disponible'] < $cantidad) {
                $advertencias[] = "{$prod['nombre']}: disponibilidad limitada para la cantidad solicitada; confirmar en tienda.";
            }

            $subtotalUsd = round($prod['precio_final_usd'] * $cantidad, 2);
            $subtotalVes = round($subtotalUsd * $tasaVes, 2);

            $totalUsd += $subtotalUsd;
            $totalVes += $subtotalVes;

            $itemsCalculados[] = [
                'producto_id'         => $prod['id'],
                'sku'                 => $prod['sku'],
                'nombre'              => $prod['nombre'],
                'categoria_nombre'    => $prod['categoria_nombre'],
                'unidad_venta_codigo' => $prod['unidad_venta_codigo'],
                'unidad_venta_nombre' => $prod['unidad_venta_nombre'],
                'permite_decimales'   => $prod['permite_decimales'],
                'exento_iva'          => $prod['exento_iva'],
                'porcentaje_iva'      => $prod['porcentaje_iva'],
                'cantidad'            => $cantidad,
                'precio_final_usd'    => $prod['precio_final_usd'],
                'precio_final_ves'    => $prod['precio_final_ves'],
                'subtotal_usd'        => $subtotalUsd,
                'subtotal_ves'        => $subtotalVes,
                'disponible'          => $prod['disponible'],
            ];
        }

        $now                = time();
        $creadoSql          = date('Y-m-d H:i:s', $now);
        $expiraSql          = date('Y-m-d H:i:s', $now + self::PRESUPUESTO_TTL);
        $codigo             = strtoupper(bin2hex(random_bytes(4)));
        $clienteNombreClean = $clienteNombre !== '' ? mb_substr($clienteNombre, 0, 80) : null;
        $notaClean          = $nota !== '' ? mb_substr($nota, 0, 240) : null;
        $totalUsdRound      = round($totalUsd, 2);
        $totalVesRound      = round($totalVes, 2);

        $db = Database::connect();
        $db->transStart();

        $presupuestoModel = new PresupuestoModel();
        $detalleModel     = new PresupuestoDetalleModel();

        $presupuestoId = $presupuestoModel->insert([
            'codigo'         => $codigo,
            'origen'         => mb_substr($origen, 0, 40),
            'cliente_nombre' => $clienteNombreClean,
            'nota'           => $notaClean,
            'tasa_aplicada'  => $tasaVes,
            'tasa_fuente'    => $tasaInfo['fuente'] ?? 'BCV Oficial',
            'total_items'    => count($itemsCalculados),
            'total_usd'      => $totalUsdRound,
            'total_ves'      => $totalVesRound,
            'estado'         => 'ACTIVO',
            'ip_origen'      => $ipOrigen,
            'creado_en'      => $creadoSql,
            'expira_en'      => $expiraSql,
        ], true);

        foreach ($itemsCalculados as $itCalc) {
            $detalleModel->insert([
                'presupuesto_id'      => $presupuestoId,
                'producto_id'         => $itCalc['producto_id'],
                'sku'                 => $itCalc['sku'],
                'nombre'              => $itCalc['nombre'],
                'categoria_nombre'    => $itCalc['categoria_nombre'],
                'unidad_venta_codigo' => $itCalc['unidad_venta_codigo'],
                'unidad_venta_nombre' => $itCalc['unidad_venta_nombre'],
                'permite_decimales'   => $itCalc['permite_decimales'] ? 1 : 0,
                'exento_iva'          => $itCalc['exento_iva'] ? 1 : 0,
                'porcentaje_iva'      => $itCalc['porcentaje_iva'],
                'cantidad'            => $itCalc['cantidad'],
                'precio_final_usd'    => $itCalc['precio_final_usd'],
                'precio_final_ves'    => $itCalc['precio_final_ves'],
                'subtotal_usd'        => $itCalc['subtotal_usd'],
                'subtotal_ves'        => $itCalc['subtotal_ves'],
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return ['ok' => false, 'error' => 'No se pudo guardar el presupuesto en la base de datos.'];
        }

        $presupuesto = [
            'id'                    => (int) $presupuestoId,
            'codigo'                => $codigo,
            'origen'                => $origen,
            'cliente_nombre'        => $clienteNombreClean,
            'nota'                  => $notaClean,
            'creado_en'             => date('c', $now),
            'expira_en'             => date('c', $now + self::PRESUPUESTO_TTL),
            'ttl_segundos'          => self::PRESUPUESTO_TTL,
            'ttl_restante_segundos' => self::PRESUPUESTO_TTL,
            'tasa_cambio'           => $tasaInfo,
            'total_items'           => count($itemsCalculados),
            'total_usd'             => $totalUsdRound,
            'total_ves'             => $totalVesRound,
            'items'                 => $itemsCalculados,
        ];

        RedisService::savePresupuesto($codigo, $presupuesto, self::PRESUPUESTO_TTL);

        return [
            'ok'           => true,
            'presupuesto'  => $presupuesto,
            'advertencias' => $advertencias,
        ];
    }

    private function toolModificarPresupuesto(array $args, ?string $ultimoPresupuestoCodigo): array
    {
        $codigo = strtoupper(trim((string) ($args['codigo'] ?? $ultimoPresupuestoCodigo ?? '')));
        if ($codigo === '' || !preg_match('/^[A-Z0-9_-]{4,32}$/', $codigo)) {
            return ['ok' => false, 'error' => 'No se indicó un código de presupuesto válido para modificar.'];
        }

        $presupuestoModel = new PresupuestoModel();
        $detalleModel     = new PresupuestoDetalleModel();

        $row = $presupuestoModel->where('codigo', $codigo)->first();
        if (!$row) {
            return ['ok' => false, 'error' => "No se encontró el presupuesto {$codigo}."];
        }

        $enriquecido = PresupuestoModel::enriquecerEstado($row);
        if (!$enriquecido['puede_facturar']) {
            return [
                'ok'    => false,
                'error' => "El presupuesto {$codigo} ya no se puede modificar porque su estado es {$enriquecido['estado_efectivo']}. Puedes generar uno nuevo.",
            ];
        }

        $detallesActuales = $detalleModel
            ->where('presupuesto_id', (int) $row['id'])
            ->findAll();

        $cantidadesPorId = [];
        foreach ($detallesActuales as $d) {
            $pid = (int) $d['producto_id'];
            if ($pid > 0) {
                $cantidadesPorId[$pid] = round((float) $d['cantidad'], 3);
            }
        }

        // 1. Quitar productos solicitados
        if (!empty($args['quitar']) && is_array($args['quitar'])) {
            foreach ($args['quitar'] as $pidRaw) {
                $pid = (int) $pidRaw;
                if ($pid > 0) {
                    unset($cantidadesPorId[$pid]);
                }
            }
        }

        // 2. Actualizar cantidades exactas
        if (!empty($args['actualizar']) && is_array($args['actualizar'])) {
            foreach ($args['actualizar'] as $it) {
                $pid  = (int) ($it['producto_id'] ?? $it['id'] ?? 0);
                $cant = isset($it['cantidad']) ? round((float) $it['cantidad'], 3) : 0.0;
                if ($pid <= 0) {
                    continue;
                }
                if ($cant <= 0) {
                    unset($cantidadesPorId[$pid]);
                } else {
                    $cantidadesPorId[$pid] = $cant;
                }
            }
        }

        // 3. Agregar productos nuevos (o sumar a existentes)
        if (!empty($args['agregar']) && is_array($args['agregar'])) {
            foreach ($args['agregar'] as $it) {
                $pid  = (int) ($it['producto_id'] ?? $it['id'] ?? 0);
                $cant = isset($it['cantidad']) ? round((float) $it['cantidad'], 3) : 0.0;
                if ($pid <= 0 || $cant <= 0) {
                    continue;
                }
                $cantidadesPorId[$pid] = round(($cantidadesPorId[$pid] ?? 0.0) + $cant, 3);
            }
        }

        if (empty($cantidadesPorId)) {
            return [
                'ok'    => false,
                'error' => 'El presupuesto no puede quedar sin productos. Agrega al menos un producto o inicia uno nuevo.',
            ];
        }

        if (count($cantidadesPorId) > 50) {
            return ['ok' => false, 'error' => 'El presupuesto no puede exceder 50 productos.'];
        }

        $ids  = array_keys($cantidadesPorId);
        $rows = Database::connect()->table('productos p')
            ->select('p.id, p.sku, p.codigo_barra, p.nombre, p.categoria_id, p.precio_venta_usd, p.porcentaje_iva, p.exento_iva, p.stock_actual, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->whereIn('p.id', $ids)
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0)
            ->get()
            ->getResultArray();

        $productosPorId = [];
        foreach ($rows as $r) {
            $productosPorId[(int) $r['id']] = $r;
        }

        $tasaInfo        = $this->obtenerTasaActiva();
        $tasaVes         = $tasaInfo['tasa_ves'];
        $itemsCalculados = [];
        $totalUsd        = 0.00;
        $totalVes        = 0.00;
        $advertencias    = [];

        foreach ($cantidadesPorId as $productoId => $cantidad) {
            if (!isset($productosPorId[$productoId])) {
                return [
                    'ok'    => false,
                    'error' => "El producto ID {$productoId} no existe o no está disponible.",
                ];
            }

            $prod = $this->formatearProductoPublico($productosPorId[$productoId], $tasaVes);

            if (!$prod['permite_decimales']) {
                $cantidad = max(1, (int) round($cantidad));
            } else {
                $cantidad = max(0.1, round($cantidad, 3));
            }

            if ($prod['stock_disponible'] <= 0) {
                $advertencias[] = "{$prod['nombre']}: por el momento no lo tenemos disponible.";
            } elseif ($prod['stock_disponible'] < $cantidad) {
                $advertencias[] = "{$prod['nombre']}: disponibilidad limitada para la cantidad solicitada; confirmar en tienda.";
            }

            $subtotalUsd = round($prod['precio_final_usd'] * $cantidad, 2);
            $subtotalVes = round($subtotalUsd * $tasaVes, 2);

            $totalUsd += $subtotalUsd;
            $totalVes += $subtotalVes;

            $itemsCalculados[] = [
                'producto_id'         => $prod['id'],
                'sku'                 => $prod['sku'],
                'nombre'              => $prod['nombre'],
                'categoria_nombre'    => $prod['categoria_nombre'],
                'unidad_venta_codigo' => $prod['unidad_venta_codigo'],
                'unidad_venta_nombre' => $prod['unidad_venta_nombre'],
                'permite_decimales'   => $prod['permite_decimales'],
                'exento_iva'          => $prod['exento_iva'],
                'porcentaje_iva'      => $prod['porcentaje_iva'],
                'cantidad'            => $cantidad,
                'precio_final_usd'    => $prod['precio_final_usd'],
                'precio_final_ves'    => $prod['precio_final_ves'],
                'subtotal_usd'        => $subtotalUsd,
                'subtotal_ves'        => $subtotalVes,
                'disponible'          => $prod['disponible'],
            ];
        }

        $clienteNombreClean = array_key_exists('cliente_nombre', $args) && trim((string) $args['cliente_nombre']) !== ''
            ? mb_substr(trim((string) $args['cliente_nombre']), 0, 80)
            : ($row['cliente_nombre'] ?? null);
        $notaClean = array_key_exists('nota', $args) && trim((string) $args['nota']) !== ''
            ? mb_substr(trim((string) $args['nota']), 0, 240)
            : ($row['nota'] ?? null);

        $totalUsdRound = round($totalUsd, 2);
        $totalVesRound = round($totalVes, 2);
        $presupuestoId = (int) $row['id'];

        $db = Database::connect();
        $db->transStart();

        $presupuestoModel->update($presupuestoId, [
            'cliente_nombre' => $clienteNombreClean,
            'nota'           => $notaClean,
            'tasa_aplicada'  => $tasaVes,
            'tasa_fuente'    => $tasaInfo['fuente'] ?? 'BCV Oficial',
            'total_items'    => count($itemsCalculados),
            'total_usd'      => $totalUsdRound,
            'total_ves'      => $totalVesRound,
        ]);

        $detalleModel->where('presupuesto_id', $presupuestoId)->delete();

        foreach ($itemsCalculados as $itCalc) {
            $detalleModel->insert([
                'presupuesto_id'      => $presupuestoId,
                'producto_id'         => $itCalc['producto_id'],
                'sku'                 => $itCalc['sku'],
                'nombre'              => $itCalc['nombre'],
                'categoria_nombre'    => $itCalc['categoria_nombre'],
                'unidad_venta_codigo' => $itCalc['unidad_venta_codigo'],
                'unidad_venta_nombre' => $itCalc['unidad_venta_nombre'],
                'permite_decimales'   => $itCalc['permite_decimales'] ? 1 : 0,
                'exento_iva'          => $itCalc['exento_iva'] ? 1 : 0,
                'porcentaje_iva'      => $itCalc['porcentaje_iva'],
                'cantidad'            => $itCalc['cantidad'],
                'precio_final_usd'    => $itCalc['precio_final_usd'],
                'precio_final_ves'    => $itCalc['precio_final_ves'],
                'subtotal_usd'        => $itCalc['subtotal_usd'],
                'subtotal_ves'        => $itCalc['subtotal_ves'],
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return ['ok' => false, 'error' => 'No se pudo actualizar el presupuesto en la base de datos.'];
        }

        $ttlRestante = max(60, (int) $enriquecido['tiempo_restante_segundos']);

        $presupuesto = [
            'id'                    => $presupuestoId,
            'codigo'                => $codigo,
            'origen'                => (string) ($row['origen'] ?? 'CHAT_IA'),
            'cliente_nombre'        => $clienteNombreClean,
            'nota'                  => $notaClean,
            'creado_en'             => date('c', strtotime((string) $row['creado_en'])),
            'expira_en'             => date('c', strtotime((string) $row['expira_en'])),
            'ttl_segundos'          => self::PRESUPUESTO_TTL,
            'ttl_restante_segundos' => $ttlRestante,
            'tasa_cambio'           => $tasaInfo,
            'total_items'           => count($itemsCalculados),
            'total_usd'             => $totalUsdRound,
            'total_ves'             => $totalVesRound,
            'items'                 => $itemsCalculados,
        ];

        RedisService::savePresupuesto($codigo, $presupuesto, $ttlRestante);

        return [
            'ok'           => true,
            'actualizado'  => true,
            'presupuesto'  => $presupuesto,
            'advertencias' => $advertencias,
        ];
    }

    private function toolConsultarPresupuesto(array $args): array
    {
        $codigo = strtoupper(trim((string) ($args['codigo'] ?? '')));
        if ($codigo === '' || !preg_match('/^[A-Z0-9_-]{4,32}$/', $codigo)) {
            return ['ok' => false, 'error' => 'Código de presupuesto inválido.'];
        }

        $cached = RedisService::getPresupuesto($codigo);
        if ($cached !== null) {
            return ['ok' => true, 'presupuesto' => $cached];
        }

        $row = (new PresupuestoModel())->where('codigo', $codigo)->first();
        if (!$row) {
            return ['ok' => false, 'error' => 'No se encontró un presupuesto con ese código.'];
        }

        $enriquecido = PresupuestoModel::enriquecerEstado($row);
        $detalles    = (new PresupuestoDetalleModel())
            ->where('presupuesto_id', (int) $row['id'])
            ->findAll();

        return [
            'ok'          => true,
            'presupuesto' => [
                'codigo'          => $enriquecido['codigo'],
                'estado_efectivo' => $enriquecido['estado_efectivo'],
                'esta_vencido'    => $enriquecido['esta_vencido'],
                'cliente_nombre'  => $enriquecido['cliente_nombre'],
                'total_usd'       => $enriquecido['total_usd'],
                'total_ves'       => $enriquecido['total_ves'],
                'tasa_aplicada'   => $enriquecido['tasa_aplicada'],
                'items'           => array_map(static function (array $d): array {
                    return [
                        'nombre'              => (string) $d['nombre'],
                        'cantidad'            => round((float) $d['cantidad'], 3),
                        'unidad_venta_codigo' => (string) ($d['unidad_venta_codigo'] ?? 'UND'),
                        'precio_final_usd'    => round((float) $d['precio_final_usd'], 2),
                        'subtotal_usd'        => round((float) $d['subtotal_usd'], 2),
                        'subtotal_ves'        => round((float) $d['subtotal_ves'], 2),
                    ];
                }, $detalles),
            ],
        ];
    }

    // =========================================================================
    // Helpers de dominio público (sin exponer costos ni márgenes)
    // =========================================================================

    private function obtenerTasaActiva(): array
    {
        $tasa = (new TasaCambioModel())->getActiva();

        return [
            'tasa_ves' => $tasa ? round((float) $tasa['tasa_ves'], 4) : 1.0000,
            'fuente'   => $tasa ? (string) ($tasa['fuente'] ?? 'BCV Oficial') : 'Referencial',
        ];
    }

    private function obtenerEmpresa(): array
    {
        try {
            return (new EmpresaConfigModel())->getConfiguracion();
        } catch (Throwable) {
            return [
                'nombre_establecimiento' => 'FerrePOS',
                'direccion'              => '',
                'whatsapp'               => '',
            ];
        }
    }

    private function formatearProductoPublico(array $p, float $tasaVes): array
    {
        $precioBaseUsd  = round((float) $p['precio_venta_usd'], 2);
        $exentoIva      = (int) ($p['exento_iva'] ?? 0) === 1;
        $porcentajeIva  = $exentoIva ? 0.00 : round((float) ($p['porcentaje_iva'] ?? 16.00), 2);
        $ivaUsd         = round($precioBaseUsd * ($porcentajeIva / 100), 2);
        $precioFinalUsd = round($precioBaseUsd + $ivaUsd, 2);
        $precioFinalVes = round($precioFinalUsd * $tasaVes, 2);

        $reservado       = RedisService::getReservedStock((int) $p['id']);
        $stockDisponible = max(0.000, round((float) $p['stock_actual'] - $reservado, 3));

        return [
            'id'                  => (int) $p['id'],
            'sku'                 => (string) $p['sku'],
            'nombre'              => (string) $p['nombre'],
            'categoria_id'        => (int) $p['categoria_id'],
            'categoria_nombre'    => (string) ($p['categoria_nombre'] ?? 'General'),
            'unidad_venta_codigo' => (string) ($p['unidad_venta_codigo'] ?? 'UND'),
            'unidad_venta_nombre' => (string) ($p['unidad_venta_nombre'] ?? 'Unidad'),
            'permite_decimales'   => (int) ($p['permite_decimales'] ?? 0) === 1,
            'exento_iva'          => $exentoIva,
            'porcentaje_iva'      => $porcentajeIva,
            'precio_final_usd'    => $precioFinalUsd,
            'precio_final_ves'    => $precioFinalVes,
            'stock_disponible'    => $stockDisponible,
            'disponible'          => $stockDisponible > 0,
        ];
    }

    /**
     * Versión sanitizada para entregar a la IA: oculta por completo la cantidad
     * exacta en inventario y expone únicamente si está disponible o agotado.
     */
    private function formatearProductoParaIa(array $p, float $tasaVes): array
    {
        $prod = $this->formatearProductoPublico($p, $tasaVes);
        unset($prod['stock_disponible']);
        $prod['estado_stock'] = $prod['disponible'] ? 'DISPONIBLE' : 'AGOTADO';

        return $prod;
    }
}
