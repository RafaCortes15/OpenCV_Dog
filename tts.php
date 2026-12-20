<?php
/* =============================================================================
   tts.php — voz neuronal del tótem del Albergue Vía Láctea
   -----------------------------------------------------------------------------
   Va junto a index.html. El navegador le manda {text, lang, rate} por POST
   y este archivo devuelve el audio en MP3. La clave de la API se queda aquí.

   1. Elige proveedor en PROVIDER.
   2. Pega su clave.
   3. Cada frase se sintetiza una vez y se guarda en tts-cache/: a partir de
      ahí sale del disco, instantánea y sin gastar cuota.
   ============================================================================= */

// ---------- 1. PROVEEDOR: 'azure' | 'elevenlabs' | 'openai' ----------
const PROVIDER = 'azure';

// ---------- 2. CLAVES ----------
// AZURE SPEECH — 500.000 caracteres/mes gratis (plan F0). Recomendado: tiene voz gallega.
const AZURE_KEY    = 'PON_AQUI_TU_CLAVE_DE_AZURE';
const AZURE_REGION = 'westeurope';
const AZURE_VOICES = [
    'es' => 'es-ES-ElviraNeural',
    'gl' => 'gl-ES-SabelaNeural',
    'en' => 'en-GB-SoniaNeural',
    'de' => 'de-DE-KatjaNeural',
    'fr' => 'fr-FR-DeniseNeural',
    'it' => 'it-IT-ElsaNeural',
    'ko' => 'ko-KR-SunHiNeural',
    'zh' => 'zh-CN-XiaoxiaoNeural',
];

// ELEVENLABS — la mejor calidad; el modelo multilingüe habla todos los idiomas con la misma voz.
const ELEVEN_KEY      = 'PON_AQUI_TU_CLAVE_DE_ELEVENLABS';
const ELEVEN_VOICE_ID = 'PON_AQUI_EL_ID_DE_LA_VOZ';
const ELEVEN_MODEL    = 'eleven_multilingual_v2';

// OPENAI — barato; una sola voz para todos los idiomas.
const OPENAI_KEY   = 'PON_AQUI_TU_CLAVE_DE_OPENAI';
const OPENAI_MODEL = 'gpt-4o-mini-tts';
const OPENAI_VOICE = 'nova';

// ---------- 3. AJUSTES ----------
const CACHE_ENABLE = true;
const CACHE_DIR    = __DIR__ . '/tts-cache';
const MAX_CHARS    = 900;
// Dominios desde los que se acepta la petición ('' = cualquiera). Ej.: 'https://totem.alberguevialactea.com'
const ALLOWED_ORIGIN = '';

/* ============================================================================ */

function fail(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function http_post(string $url, array $headers, string $body): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $out = curl_exec($ch);
    if ($out === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException($e); }
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $out];
}

if (ALLOWED_ORIGIN !== '') {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== ALLOWED_ORIGIN) fail(403, 'Origen no permitido');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Usa POST');

$in   = json_decode(file_get_contents('php://input'), true) ?: [];
$text = trim((string)($in['text'] ?? ''));
$lang = strtolower(substr((string)($in['lang'] ?? 'es'), 0, 2));
$rate = (float)($in['rate'] ?? 1);
if ($text === '') fail(400, 'Falta el texto');
if (mb_strlen($text) > MAX_CHARS) $text = mb_substr($text, 0, MAX_CHARS);
if (!isset(AZURE_VOICES[$lang])) $lang = 'es';
$rate = max(0.7, min(1.3, $rate ?: 1));

$voiceTag = PROVIDER === 'azure' ? AZURE_VOICES[$lang] : (PROVIDER === 'elevenlabs' ? ELEVEN_VOICE_ID : OPENAI_VOICE);
$key  = sha1(PROVIDER . '|' . $voiceTag . '|' . $lang . '|' . $rate . '|' . $text);
$file = CACHE_DIR . '/' . $key . '.mp3';

if (CACHE_ENABLE && is_file($file) && filesize($file) > 512) {
    header('Content-Type: audio/mpeg');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: public, max-age=2592000');
    header('X-TTS-Cache: hit');
    readfile($file);
    exit;
}

try {
    switch (PROVIDER) {
        case 'azure': {
            if (str_starts_with(AZURE_KEY, 'PON_AQUI')) fail(500, 'Falta la clave de Azure en tts.php');
            $voice = AZURE_VOICES[$lang];
            $loc   = substr($voice, 0, 5);
            $pct   = (int)round(($rate - 1) * 100);
            $ssml  = '<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="' . $loc . '">'
                   . '<voice name="' . $voice . '"><prosody rate="' . ($pct >= 0 ? '+' : '') . $pct . '%">'
                   . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                   . '</prosody></voice></speak>';
            [$code, $out] = http_post(
                'https://' . AZURE_REGION . '.tts.speech.microsoft.com/cognitiveservices/v1',
                ['Ocp-Apim-Subscription-Key: ' . AZURE_KEY, 'Content-Type: application/ssml+xml',
                 'X-Microsoft-OutputFormat: audio-24khz-96kbitrate-mono-mp3', 'User-Agent: totem-vialactea'],
                $ssml
            );
            break;
        }
        case 'elevenlabs': {
            if (str_starts_with(ELEVEN_KEY, 'PON_AQUI')) fail(500, 'Falta la clave de ElevenLabs en tts.php');
            [$code, $out] = http_post(
                'https://api.elevenlabs.io/v1/text-to-speech/' . ELEVEN_VOICE_ID . '?output_format=mp3_44100_128',
                ['xi-api-key: ' . ELEVEN_KEY, 'Content-Type: application/json'],
                json_encode(['text' => $text, 'model_id' => ELEVEN_MODEL,
                    'voice_settings' => ['stability' => 0.45, 'similarity_boost' => 0.8, 'style' => 0.2, 'speed' => $rate]],
                    JSON_UNESCAPED_UNICODE)
            );
            break;
        }
        case 'openai': {
            if (str_starts_with(OPENAI_KEY, 'PON_AQUI')) fail(500, 'Falta la clave de OpenAI en tts.php');
            [$code, $out] = http_post(
                'https://api.openai.com/v1/audio/speech',
                ['Authorization: Bearer ' . OPENAI_KEY, 'Content-Type: application/json'],
                json_encode(['model' => OPENAI_MODEL, 'voice' => OPENAI_VOICE, 'input' => $text,
                    'response_format' => 'mp3', 'speed' => $rate,
                    'instructions' => 'Habla como la recepcionista de un albergue del Camino de Santiago: cercana, tranquila y clara.'],
                    JSON_UNESCAPED_UNICODE)
            );
            break;
        }
        default:
            fail(500, 'PROVIDER no reconocido: ' . PROVIDER);
    }
} catch (Throwable $e) {
    fail(502, 'No se pudo contactar con el servicio de voz: ' . $e->getMessage());
}

if ($code !== 200 || strlen($out) < 512) {
    fail(502, 'El servicio de voz respondió ' . $code . ': ' . substr(strip_tags($out), 0, 300));
}

if (CACHE_ENABLE) {
    if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0775, true);
    if (!is_file(CACHE_DIR . '/.htaccess')) @file_put_contents(CACHE_DIR . '/.htaccess', "Require all denied\n");
    if (is_writable(CACHE_DIR)) @file_put_contents($file, $out, LOCK_EX);
}

header('Content-Type: audio/mpeg');
header('Content-Length: ' . strlen($out));
header('Cache-Control: public, max-age=2592000');
header('X-TTS-Cache: miss');
echo $out;
