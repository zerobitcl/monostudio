<?php
/**
 * Mono Studio OS — Google Search Console
 * Autenticación: cuenta de servicio (JWT). Sin OAuth de usuario.
 *
 * GET  action=sites            → propiedades que ve el bot
 * GET  action=site&host=x.cl   → métricas, señales e inventario de un cliente
 * POST action=config           → override de sitemap/URLs para un host
 * POST action=index            → reenvía sitemap + inspecciona URLs (pedir rastreo)
 * GET  action=keywords&host=x  → queries agrupadas en oportunidades (determinista)
 * POST action=keywords-ai      → lectura de esas queries con Gemini (bajo demanda)
 *
 * Credenciales: data/gsc-service-account.json (el JSON que baja Google Cloud)
 */

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');

$dataDir = dirname(__DIR__) . '/data';
$configFile = $dataDir . '/gsc.json';
$keyFilePreferred = $dataDir . '/gsc-service-account.json';
$tokenFile = $dataDir . '/gsc-token.json';

const GSC_SCOPE = 'https://www.googleapis.com/auth/webmasters';
const GSC_CACHE_TTL = 21600; // 6 h — "Actualizar" / fresh=1 fuerza refresh
/** Respuesta parcial: no bloquear 6h; el operador debe poder completar al instante. */
const GSC_PARTIAL_TTL = 300;
/** Reusar indexStatus de la pasada anterior si es más reciente que esto. */
const GSC_INDEX_REUSE_TTL = 86400;
const GSC_MAX_MANUAL_PAGES = 40;
const GSC_MAX_SITEMAP_URLS = 400;
const GSC_MAX_QUERIES_PER_PAGE = 5;
const GSC_MAX_URL_INSPECTIONS = 18;
const GSC_MAX_INDEX_URLS = 8;
const GSC_SITEMAP_SUBMIT_TTL = 900;
const GSC_TREND_DAYS = 180;
const GSC_HISTORY_DAYS = 360;

/** Peticiones simultáneas a Google. Más alto arriesga rate limiting. */
const GSC_CONCURRENCY = 6;

/**
 * Segundos de trabajo antes de devolver lo que haya. El proxy del hosting corta
 * con 504 alrededor de los 60s, así que cerramos antes y marcamos `partial`.
 */
const GSC_TIME_BUDGET = 40;

const GSC_KW_ROWS = 5000;
const GSC_KW_BUCKET = 25;
const GSC_KW_MIN_IMPRESSIONS = 20;
const GSC_KW_AI_TIMEOUT = 45;
/** Invalida solo la caché de keywords cuando cambia su forma; GSC_VERSION invalidaría todo. */
const GSC_KW_VERSION = '2026.10.12-hidden';
const GSC_KW_AI_VERSION = '2026.11.14-inventory';

/** Sube al cambiar la lógica de resolución de propiedad; sirve para saber qué versión está viva en el server. */
const GSC_VERSION = '2026.10.31-pipeline';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function gscTimeLeft(float $deadline): float
{
    return $deadline - microtime(true);
}

function gscJson(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function gscReadJson(string $path, array $fallback = []): array
{
    if (!is_file($path)) {
        return $fallback;
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return $fallback;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $fallback;
}

function gscWriteJson(string $path, array $data): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        return false;
    }
    $payload = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return false;
    }
    $tmp = $path . '.tmp';
    return file_put_contents($tmp, $payload, LOCK_EX) !== false && rename($tmp, $path);
}

function gscHttp(string $method, string $url, ?array $body = null, array $headers = [], int $timeout = 25): array
{
    $payload = $body !== null ? json_encode($body) : null;
    $headerList = $headers;
    if ($payload !== null) {
        $headerList[] = 'Content-Type: application/json';
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerList,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        } elseif ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'error' => $err ?: 'cURL falló', 'data' => null];
        }
        $data = json_decode($raw, true);
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => null, 'data' => $data];
    }

    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerList),
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ];
    if ($payload !== null) {
        $opts['http']['content'] = $payload;
    }
    $raw = @file_get_contents($url, false, stream_context_create($opts));
    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'No se pudo contactar a Google', 'data' => null];
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'error' => null,
        'data' => json_decode((string) $raw, true),
    ];
}

/**
 * Ejecuta varias peticiones en paralelo con curl_multi. Sin curl cae a modo
 * secuencial, que es lento pero correcto.
 *
 * @param array<string,array{method:string,url:string,body?:?array,headers?:string[]}> $jobs
 * @return array<string,array{ok:bool,status:int,error:?string,data:mixed}>
 */
function gscMultiFetch(array $jobs, int $concurrency = GSC_CONCURRENCY): array
{
    if ($jobs === []) {
        return [];
    }

    if (!function_exists('curl_multi_init')) {
        $out = [];
        foreach ($jobs as $key => $job) {
            $out[$key] = gscHttp($job['method'], $job['url'], $job['body'] ?? null, $job['headers'] ?? []);
        }
        return $out;
    }

    $results = [];
    $multi = curl_multi_init();
    $handles = [];
    $pending = $jobs;

    $push = static function () use (&$pending, &$handles, $multi, $concurrency): void {
        while ($pending !== [] && count($handles) < $concurrency) {
            $key = array_key_first($pending);
            $job = $pending[$key];
            unset($pending[$key]);

            $headers = $job['headers'] ?? [];
            $payload = isset($job['body']) && $job['body'] !== null ? json_encode($job['body']) : null;
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
            }

            $ch = curl_init($job['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $job['method'],
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 8,
            ]);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }

            curl_multi_add_handle($multi, $ch);
            $handles[(int) $ch] = ['handle' => $ch, 'key' => $key];
        }
    };

    $push();

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 0.5);
        }

        while ($info = curl_multi_info_read($multi)) {
            $ch = $info['handle'];
            $entry = $handles[(int) $ch] ?? null;
            if ($entry !== null) {
                $raw = curl_multi_getcontent($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                $results[$entry['key']] = [
                    'ok' => $code >= 200 && $code < 300,
                    'status' => $code,
                    'error' => $err !== '' ? $err : null,
                    'data' => is_string($raw) ? json_decode($raw, true) : null,
                ];
                unset($handles[(int) $ch]);
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }

        $push();
        $running = $running > 0 || $handles !== [] || $pending !== [];
    } while ($running && $status === CURLM_OK);

    curl_multi_close($multi);

    foreach ($jobs as $key => $_) {
        $results[$key] ??= ['ok' => false, 'status' => 0, 'error' => 'Sin respuesta', 'data' => null];
    }
    return $results;
}

function gscJobError(array $res, string $fallback): string
{
    return (string) ($res['data']['error']['message'] ?? $res['error'] ?? $fallback);
}

function gscAnalyticsJob(string $token, string $property, string $start, string $end, array $extra = []): array
{
    return [
        'method' => 'POST',
        'url' => 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($property) . '/searchAnalytics/query',
        'body' => array_merge(['startDate' => $start, 'endDate' => $end, 'rowLimit' => 1000], $extra),
        'headers' => ['Authorization: Bearer ' . $token],
    ];
}

function gscInspectJob(string $token, string $property, string $url): array
{
    return [
        'method' => 'POST',
        'url' => 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
        'body' => ['inspectionUrl' => $url, 'siteUrl' => $property, 'languageCode' => 'es-CL'],
        'headers' => ['Authorization: Bearer ' . $token],
    ];
}

function gscFormPost(string $url, array $fields): array
{
    $body = http_build_query($fields);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'error' => $err ?: 'cURL falló', 'data' => null];
        }
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'data' => json_decode($raw, true)];
    }

    $raw = @file_get_contents($url, false, stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 25,
            'ignore_errors' => true,
        ],
    ]));
    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'No se pudo contactar a Google', 'data' => null];
    }
    return ['ok' => true, 'status' => 200, 'data' => json_decode($raw, true)];
}

function gscSanitizePages(array $pages): array
{
    $out = [];
    foreach (array_slice($pages, 0, GSC_MAX_MANUAL_PAGES) as $page) {
        if (is_string($page)) {
            $url = trim($page);
            $label = '';
        } elseif (is_array($page)) {
            $url = trim((string) ($page['url'] ?? ''));
            $label = trim((string) ($page['label'] ?? ''));
        } else {
            continue;
        }
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            continue;
        }
        if (gscIsAgencyHost($url)) {
            continue;
        }
        $url = preg_replace('#\#.*$#', '', $url) ?? $url;
        $clip = static fn (string $s, int $n): string => function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
        $out[] = ['url' => $clip($url, 500), 'label' => $clip($label, 80)];
    }
    return gscMergePages($out);
}

function gscSanitizeSitemapUrl(string $url): string
{
    $url = trim($url);
    if ($url === '' || !preg_match('#^https?://#i', $url) || gscIsAgencyHost($url)) {
        return '';
    }
    return preg_replace('#\#.*$#', '', $url) ?? $url;
}

function gscIsAgencyHost(string $url): bool
{
    return gscHost($url) === 'monostudio.cl';
}

function gscIsServiceAccount(array $data): bool
{
    return ($data['type'] ?? '') === 'service_account'
        && !empty($data['client_email'])
        && !empty($data['private_key']);
}

function gscLoadServiceAccount(string $dataDir, string $preferred): array
{
    $candidates = [$preferred];
    foreach (glob($dataDir . '/*.json') ?: [] as $file) {
        // El .example.json tiene forma de cuenta de servicio pero no sirve para firmar.
        if ($file !== $preferred && !str_contains(basename($file), '.example.')) {
            $candidates[] = $file;
        }
    }

    foreach ($candidates as $file) {
        $data = gscReadJson($file);
        if (gscIsServiceAccount($data)) {
            $data['_path'] = basename($file);
            return $data;
        }
    }

    return [];
}

function gscB64Url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function gscReportLang(string $value): string
{
    $value = strtolower(trim($value));
    return in_array($value, ['es', 'en', 'pt'], true) ? $value : 'es';
}

/** ID numérico de una propiedad GA4. Acepta "properties/123" o el número pelado. */
function gscGa4Property(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    return strlen($digits) >= 6 && strlen($digits) <= 15 ? $digits : '';
}

/** Place ID de Google Maps / Places (ChIJ… o places/ChIJ…). */
function gscPlaceId(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('#^places/([A-Za-z0-9_-]+)$#', $value, $m)) {
        return $m[1];
    }
    if (preg_match('#^[A-Za-z0-9_-]{10,}$#', $value)) {
        return $value;
    }
    return '';
}

function gscHostEntry(array $entry): array
{
    return [
        'sitemapUrl' => gscSanitizeSitemapUrl((string) ($entry['sitemapUrl'] ?? '')),
        'pages' => gscSanitizePages(is_array($entry['pages'] ?? null) ? $entry['pages'] : []),
        'reportLang' => gscReportLang((string) ($entry['reportLang'] ?? 'es')),
        'ga4Property' => gscGa4Property((string) ($entry['ga4Property'] ?? '')),
        'placeId' => gscPlaceId((string) ($entry['placeId'] ?? '')),
        'placeQuery' => function_exists('ersClip')
            ? ersClip(trim((string) ($entry['placeQuery'] ?? '')), 200)
            : substr(trim((string) ($entry['placeQuery'] ?? '')), 0, 200),
        'seoKeyword' => function_exists('ersClip')
            ? ersClip(trim((string) ($entry['seoKeyword'] ?? '')), 120)
            : substr(trim((string) ($entry['seoKeyword'] ?? '')), 0, 120),
        'locationCode' => max(0, (int) ($entry['locationCode'] ?? 0)),
        'locationName' => (static function (string $loc): string {
            $loc = trim(preg_replace('/\s*,\s*/', ',', preg_replace('/\s+/u', ' ', $loc) ?? $loc) ?? $loc);
            return function_exists('ersClip') ? ersClip($loc, 140) : substr($loc, 0, 140);
        })((string) ($entry['locationName'] ?? '')),
        'singlePage' => !empty($entry['singlePage']),
    ];
}

/** Lo que cambia las métricas de GSC. Idioma y GA4 no invalidan esa caché. */
function gscHostOpsSig(array $entry): string
{
    return md5(json_encode([
        (string) ($entry['sitemapUrl'] ?? ''),
        $entry['pages'] ?? [],
    ], JSON_UNESCAPED_SLASHES) ?: '');
}

function gscAccessToken(array $sa, string $tokenFile, string $scope = GSC_SCOPE): string
{
    $cached = gscReadJson($tokenFile, []);
    $token = (string) ($cached['access_token'] ?? '');
    $exp = (int) ($cached['expires_at'] ?? 0);
    $cachedScope = (string) ($cached['scope'] ?? '');
    if ($token !== '' && $exp > time() + 60 && $cachedScope === $scope) {
        return $token;
    }

    $email = (string) ($sa['client_email'] ?? '');
    $privateKey = (string) ($sa['private_key'] ?? '');
    if ($email === '' || $privateKey === '') {
        throw new RuntimeException('Falta el JSON de la cuenta de servicio en /ers/data/gsc-service-account.json');
    }
    if (!function_exists('openssl_sign')) {
        throw new RuntimeException('PHP no tiene OpenSSL; no se puede firmar el JWT de Google.');
    }

    $now = time();
    $header = gscB64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
    $claims = gscB64Url(json_encode([
        'iss' => $email,
        'scope' => $scope,
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ], JSON_UNESCAPED_SLASHES));
    $unsigned = $header . '.' . $claims;

    $key = openssl_pkey_get_private($privateKey);
    if ($key === false) {
        throw new RuntimeException('La private_key del JSON de servicio no es válida.');
    }
    $ok = openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256);
    if (PHP_VERSION_ID < 80000) {
        openssl_pkey_free($key);
    }
    if (!$ok || $signature === '') {
        throw new RuntimeException('No se pudo firmar el JWT de la cuenta de servicio.');
    }

    $res = gscFormPost('https://oauth2.googleapis.com/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $unsigned . '.' . gscB64Url($signature),
    ]);

    $access = $res['data']['access_token'] ?? null;
    if (!$res['ok'] || !is_string($access) || $access === '') {
        $msg = $res['data']['error_description'] ?? $res['data']['error'] ?? $res['error'] ?? 'Google rechazó la cuenta de servicio';
        throw new RuntimeException((string) $msg);
    }

    gscWriteJson($tokenFile, [
        'access_token' => $access,
        'expires_at' => time() + (int) ($res['data']['expires_in'] ?? 3500),
        'email' => $email,
        'scope' => $scope,
    ]);

    return $access;
}

function gscQueryAnalytics(string $token, string $siteUrl, string $start, string $end, array $extra = []): array
{
    $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query';
    $body = array_merge([
        'startDate' => $start,
        'endDate' => $end,
        'rowLimit' => 1000,
    ], $extra);

    $res = gscHttp('POST', $endpoint, $body, ['Authorization: Bearer ' . $token]);
    if (!$res['ok']) {
        $msg = $res['data']['error']['message'] ?? $res['error'] ?? 'Error al consultar Search Console';
        throw new RuntimeException((string) $msg);
    }

    return is_array($res['data']) ? $res['data'] : [];
}

function gscListSites(string $token): array
{
    $res = gscHttp('GET', 'https://www.googleapis.com/webmasters/v3/sites', null, [
        'Authorization: Bearer ' . $token,
    ]);
    if (!$res['ok']) {
        $msg = $res['data']['error']['message'] ?? $res['error'] ?? 'No se pudieron listar las propiedades GSC';
        throw new RuntimeException((string) $msg);
    }
    $entries = $res['data']['siteEntry'] ?? [];
    return is_array($entries) ? $entries : [];
}

function gscAddSite(string $token, string $property): bool
{
    $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($property);
    $res = gscHttp('PUT', $endpoint, null, ['Authorization: Bearer ' . $token]);
    return $res['ok'] || (int) ($res['status'] ?? 0) === 204;
}

function gscHost(string $url): string
{
    if (stripos($url, 'sc-domain:') === 0) {
        return strtolower(substr($url, strlen('sc-domain:')));
    }
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    return preg_replace('#^www\.#', '', $host) ?? $host;
}

function gscPropertyCandidates(string $pageUrl, array $sites): array
{
    $host = gscHost($pageUrl);
    $candidates = [];
    if ($host !== '') {
        $candidates[] = 'sc-domain:' . $host;
    }

    foreach ($sites as $entry) {
        $site = (string) ($entry['siteUrl'] ?? '');
        if ($site === '' || gscHost($site) !== $host) {
            continue;
        }
        $candidates[] = $site;
    }

    $unique = [];
    foreach ($candidates as $item) {
        if ($item !== '' && !in_array($item, $unique, true)) {
            $unique[] = $item;
        }
    }
    return $unique;
}

function gscProbeProperty(string $token, string $property): array
{
    try {
        $end = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-3 days');
        $start = $end->modify('-1 day');
        gscQueryAnalytics($token, $property, $start->format('Y-m-d'), $end->format('Y-m-d'));
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function gscHumanizeError(string $message, string $host): string
{
    if (stripos($message, 'sufficient permission') !== false) {
        return "Google rechazó la propiedad URL https://{$host}/. En Search Console el bot debe estar en la propiedad de dominio y la API consulta sc-domain:{$host}. Quita y vuelve a agregar gsc-reader-bot con permiso Completo en esa propiedad de dominio.";
    }
    return $message;
}

/**
 * Reusa la propiedad ya validada en caché (evita PUT sites + list + probe).
 * Solo fuerza resolución completa si no hay candidata o el probe falla.
 */
function gscResolvePropertyCached(string $token, string $pageUrl, array &$sites, string $cachedProperty = ''): array
{
    $cachedProperty = trim($cachedProperty);
    if ($cachedProperty !== '') {
        $probe = gscProbeProperty($token, $cachedProperty);
        if ($probe['ok']) {
            return ['property' => $cachedProperty, 'error' => '', 'cached' => true];
        }
    }
    return gscResolveProperty($token, $pageUrl, $sites);
}

function gscResolveProperty(string $token, string $pageUrl, array &$sites): array
{
    // No registrar la propiedad en la cuenta del bot: eso fabricaba hosts
    // huérfanos (un dominio del sitemap aparecía después como “sin vincular”).
    $host = gscHost($pageUrl);
    $lastError = '';
    $tried = [];
    foreach (gscPropertyCandidates($pageUrl, $sites) as $candidate) {
        $tried[] = $candidate;
        $probe = gscProbeProperty($token, $candidate);
        if ($probe['ok']) {
            return ['property' => $candidate, 'error' => '', 'cached' => false];
        }
        $lastError = $probe['error'] ?: $lastError;
    }

    $listed = array_values(array_filter(array_map(
        static fn ($e) => (string) ($e['siteUrl'] ?? ''),
        $sites
    ), static fn ($s) => gscHost($s) === $host));

    $hint = $listed !== []
        ? ' El bot ve: ' . implode(', ', $listed) . '.'
        : ' El bot no ve sc-domain:' . $host . ' ni ninguna URL de ese host.';

    return [
        'property' => '',
        'error' => gscHumanizeError($lastError ?: 'Sin acceso a ' . $host, $host)
            . $hint
            . ' Probé: ' . ($tried !== [] ? implode(', ', $tried) : '—')
            . ' [v' . GSC_VERSION . ']',
        'cached' => false,
    ];
}

/** Top queries por URL a partir de una sola consulta page+query. */
function gscQueriesByPage(array $payload, int $perPage = GSC_MAX_QUERIES_PER_PAGE): array
{
    $byPage = [];
    foreach ($payload['rows'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $page = (string) ($row['keys'][0] ?? '');
        $query = trim((string) ($row['keys'][1] ?? ''));
        if ($page === '' || $query === '') {
            continue;
        }
        $key = rtrim($page, '/');
        $entry = [
            'query' => $query,
            'clicks' => (int) round((float) ($row['clicks'] ?? 0)),
            'impressions' => (int) round((float) ($row['impressions'] ?? 0)),
        ];
        $byPage[$key][] = $entry;
        if ($page !== $key) {
            $byPage[$page][] = $entry;
        }
    }
    foreach ($byPage as $key => &$rows) {
        usort($rows, static fn ($a, $b) => ($b['impressions'] <=> $a['impressions']) ?: ($b['clicks'] <=> $a['clicks']));
        $seen = [];
        $unique = [];
        foreach ($rows as $row) {
            $q = $row['query'];
            if (isset($seen[$q])) {
                continue;
            }
            $seen[$q] = true;
            $unique[] = $row;
            if (count($unique) >= $perPage) {
                break;
            }
        }
        $rows = $unique;
    }
    unset($rows);
    return $byPage;
}

/**
 * IndexStatus usable de la pasada anterior (< 24h). Evita re-inspeccionar
 * en fresh/partial y agotar el presupuesto de 40s.
 */
function gscReuseIndexMap(array $prevCache): array
{
    $fetchedAt = (int) ($prevCache['fetchedAt'] ?? 0);
    if ($fetchedAt <= 0 || (time() - $fetchedAt) >= GSC_INDEX_REUSE_TTL) {
        return [];
    }
    $map = [];
    foreach ($prevCache['pages'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $url = (string) ($row['url'] ?? '');
        $status = $row['indexStatus'] ?? null;
        if ($url === '' || !is_array($status) || ($status['tone'] ?? '') === '') {
            continue;
        }
        $map[$url] = [
            'indexStatus' => $status,
            'indexRequest' => is_array($row['indexRequest'] ?? null) ? $row['indexRequest'] : null,
        ];
    }
    return $map;
}

function gscIndexRows(array $payload): array
{
    $map = [];
    foreach ($payload['rows'] ?? [] as $row) {
        $keys = $row['keys'] ?? [];
        $url = is_array($keys) ? (string) ($keys[0] ?? '') : '';
        if ($url !== '') {
            $map[rtrim($url, '/')] = $row;
            $map[$url] = $row;
        }
    }
    return $map;
}

function gscMetricRow(?array $row): array
{
    $clicks = (float) ($row['clicks'] ?? 0);
    $impr = (float) ($row['impressions'] ?? 0);
    $ctr = (float) ($row['ctr'] ?? 0);
    $pos = (float) ($row['position'] ?? 0);
    return [
        'clicks' => (int) round($clicks),
        'impressions' => (int) round($impr),
        'ctr' => $ctr,
        'position' => $pos,
    ];
}

function gscDelta(array $now, array $prev): array
{
    return [
        'clicks' => $now['clicks'] - $prev['clicks'],
        'impressions' => $now['impressions'] - $prev['impressions'],
        'ctr' => $now['ctr'] - $prev['ctr'],
        'position' => $prev['position'] > 0 && $now['position'] > 0
            ? $prev['position'] - $now['position']
            : 0,
    ];
}

function gscPageKey(string $url): string
{
    return rtrim(strtolower(trim($url)), '/');
}

function gscMergePages(array ...$groups): array
{
    $out = [];
    $seen = [];
    foreach ($groups as $pages) {
        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            $url = trim((string) ($page['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $key = gscPageKey($url);
            if (isset($seen[$key])) {
                if (($out[$seen[$key]]['label'] ?? '') === '' && !empty($page['label'])) {
                    $out[$seen[$key]]['label'] = trim((string) $page['label']);
                }
                if (($out[$seen[$key]]['lastmod'] ?? '') === '' && !empty($page['lastmod'])) {
                    $out[$seen[$key]]['lastmod'] = trim((string) $page['lastmod']);
                }
                continue;
            }
            $seen[$key] = count($out);
            $out[] = [
                'url' => $url,
                'label' => trim((string) ($page['label'] ?? '')),
                'lastmod' => trim((string) ($page['lastmod'] ?? '')),
            ];
        }
    }
    return $out;
}

function gscSiteHomeUrl(string $siteUrl, array $pages = [], string $sitemapUrl = ''): string
{
    if ($pages !== []) {
        return (string) ($pages[0]['url'] ?? '');
    }
    if ($sitemapUrl !== '') {
        $host = gscHost($sitemapUrl);
        return $host !== '' ? 'https://' . $host . '/' : '';
    }
    $host = gscHost($siteUrl);
    return $host !== '' ? 'https://' . $host . '/' : '';
}

function gscSitemapCandidates(string $siteUrl, array $pages, string $sitemapUrl): array
{
    $out = [];
    if ($sitemapUrl !== '') {
        $out[] = $sitemapUrl;
    }
    $home = rtrim(gscSiteHomeUrl($siteUrl, $pages, $sitemapUrl), '/');
    if ($home !== '') {
        $out[] = $home . '/sitemap_index.xml';
        $out[] = $home . '/sitemap.xml';
    }

    $unique = [];
    foreach ($out as $item) {
        if ($item !== '' && !in_array($item, $unique, true)) {
            $unique[] = $item;
        }
    }
    return $unique;
}

function gscFetchText(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_USERAGENT => 'MonoStudio-GSC/1.0',
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            throw new RuntimeException($error !== '' ? $error : 'No se pudo descargar el sitemap');
        }
        return (string) $raw;
    }

    $raw = @file_get_contents($url, false, stream_context_create([
        'http' => [
            'timeout' => 25,
            'ignore_errors' => true,
            'header' => "User-Agent: MonoStudio-GSC/1.0\r\n",
        ],
    ]));
    if ($raw === false || $raw === '') {
        throw new RuntimeException('No se pudo descargar el sitemap');
    }
    return (string) $raw;
}

function gscParseSitemapXml(string $xml): array
{
    if (!function_exists('simplexml_load_string')) {
        throw new RuntimeException('PHP no tiene SimpleXML para leer sitemaps.');
    }

    libxml_use_internal_errors(true);
    $node = simplexml_load_string($xml);
    if ($node === false) {
        throw new RuntimeException('El sitemap XML no es válido.');
    }

    $root = strtolower($node->getName());
    $namespaces = $node->getNamespaces(true);
    $defaultNs = $namespaces[''] ?? null;
    $children = $defaultNs ? $node->children($defaultNs) : $node;
    $urls = [];
    $sitemaps = [];

    if ($root === 'urlset') {
        foreach ($children->url as $entry) {
            $loc = trim((string) ($entry->loc ?? ''));
            if ($loc === '' || !preg_match('#^https?://#i', $loc) || gscIsAgencyHost($loc)) {
                continue;
            }
            $lastmod = trim((string) ($entry->lastmod ?? ''));
            $urls[] = [
                'url' => $loc,
                'lastmod' => $lastmod !== '' ? $lastmod : '',
            ];
        }
    } elseif ($root === 'sitemapindex') {
        foreach ($children->sitemap as $entry) {
            $loc = trim((string) ($entry->loc ?? ''));
            if ($loc !== '' && preg_match('#^https?://#i', $loc)) {
                $sitemaps[] = $loc;
            }
        }
    } else {
        throw new RuntimeException('La fuente XML no parece un sitemap.');
    }

    return ['root' => $root, 'urls' => $urls, 'sitemaps' => $sitemaps];
}

function gscDiscoverPagesFromSitemap(array $candidates, float $deadline = INF): array
{
    $visited = [];
    $queue = $candidates;
    $pages = [];
    $source = '';
    $lastError = '';

    while ($queue !== [] && count($pages) < GSC_MAX_SITEMAP_URLS && count($visited) < 18) {
        // Leer sitemaps anidados no puede consumir el presupuesto de las métricas.
        if (gscTimeLeft($deadline) < 12) {
            break;
        }
        $current = array_shift($queue);
        if (!$current || isset($visited[$current])) {
            continue;
        }
        $visited[$current] = true;
        try {
            $parsed = gscParseSitemapXml(gscFetchText($current));
            if ($source === '') {
                $source = $current;
            }
            foreach ($parsed['urls'] as $entry) {
                if (count($pages) >= GSC_MAX_SITEMAP_URLS) {
                    break;
                }
                if (is_string($entry)) {
                    $pages[] = ['url' => $entry, 'label' => '', 'lastmod' => ''];
                    continue;
                }
                $loc = (string) ($entry['url'] ?? '');
                if ($loc === '') {
                    continue;
                }
                $pages[] = [
                    'url' => $loc,
                    'label' => '',
                    'lastmod' => (string) ($entry['lastmod'] ?? ''),
                ];
            }
            foreach ($parsed['sitemaps'] as $child) {
                if (!isset($visited[$child]) && count($queue) < 18) {
                    $queue[] = $child;
                }
            }
        } catch (Throwable $e) {
            $lastError = $e->getMessage();
        }
    }

    return [
        'source' => $source,
        'pages' => gscMergePages($pages),
        'error' => $source === '' ? $lastError : '',
    ];
}

function gscListSitemaps(string $token, string $siteUrl): array
{
    $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/sitemaps';
    $res = gscHttp('GET', $endpoint, null, ['Authorization: Bearer ' . $token]);
    if (!$res['ok']) {
        $msg = $res['data']['error']['message'] ?? $res['error'] ?? 'No se pudieron leer los sitemaps';
        throw new RuntimeException((string) $msg);
    }
    $items = $res['data']['sitemap'] ?? [];
    return is_array($items) ? $items : [];
}

function gscUrlBelongsToHost(string $url, string $host): bool
{
    return $host !== '' && gscHost($url) === $host && (bool) preg_match('#^https?://#i', $url);
}

/**
 * Notifica a Google el sitemap. Es el único canal oficial masivo: no existe API
 * de «solicitar indexación» para sitios normales (esa cuota de ~10/día es solo UI).
 */
function gscSubmitSitemap(string $token, string $property, string $sitemapUrl): array
{
    $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/'
        . rawurlencode($property)
        . '/sitemaps/'
        . rawurlencode($sitemapUrl);
    $res = gscHttp('PUT', $endpoint, null, ['Authorization: Bearer ' . $token]);
    if ($res['ok'] || (int) ($res['status'] ?? 0) === 204) {
        return ['ok' => true, 'error' => ''];
    }
    $msg = $res['data']['error']['message'] ?? $res['error'] ?? 'No se pudo reenviar el sitemap';
    return ['ok' => false, 'error' => (string) $msg];
}

/** Solo “descubierta, aún no rastreada”. noindex, canónica y 404 no se reenvían. */
function gscPageCanResubmit(array $row): bool
{
    if (!empty($row['error'])) {
        return false;
    }
    $status = is_array($row['indexStatus'] ?? null) ? $row['indexStatus'] : [];
    if ((string) ($status['tone'] ?? '') === 'indexed') {
        return false;
    }
    if (!empty($status['canResubmit'])) {
        return true;
    }
    $reason = (string) ($status['reason'] ?? '');
    $coverage = (string) ($status['coverage'] ?? '');
    return str_starts_with($reason, 'Descubierta') || stripos($coverage, 'Discovered') !== false;
}

function gscPendingIndexUrls(array $cached): array
{
    $urls = [];
    foreach ($cached['pages'] ?? [] as $row) {
        if (!is_array($row) || !gscPageCanResubmit($row)) {
            continue;
        }
        $url = (string) ($row['url'] ?? '');
        if ($url !== '') {
            $urls[] = $url;
        }
    }
    return $urls;
}

function gscApplyIndexToCache(string $cacheFile, array $results, array $sitemapMeta): array
{
    $cached = gscReadJson($cacheFile, []);
    if (!is_array($cached['pages'] ?? null)) {
        return $cached;
    }

    $byUrl = [];
    foreach ($results as $item) {
        $url = (string) ($item['url'] ?? '');
        if ($url !== '') {
            $byUrl[$url] = $item;
        }
    }

    foreach ($cached['pages'] as $i => $row) {
        $url = (string) ($row['url'] ?? '');
        if (!isset($byUrl[$url])) {
            continue;
        }
        $item = $byUrl[$url];
        if (!empty($item['indexStatus'])) {
            $cached['pages'][$i]['indexStatus'] = $item['indexStatus'];
        }
        $cached['pages'][$i]['indexRequest'] = $item['indexRequest'] ?? null;
    }

    if ($sitemapMeta !== []) {
        $diag = is_array($cached['diagnostics'] ?? null) ? $cached['diagnostics'] : [];
        $cached['diagnostics'] = array_merge($diag, $sitemapMeta);
    }

    $cached['inventory'] = gscBuildInventory($cached['pages']);
    $cached['signals'] = gscBuildSignals($cached['pages']);
    gscWriteJson($cacheFile, $cached);
    return $cached;
}

function gscAggregateWeekdays(array $daily): array
{
    $buckets = [];
    foreach ($daily as $row) {
        $stamp = strtotime((string) ($row['date'] ?? ''));
        if ($stamp === false) {
            continue;
        }
        $idx = (int) date('w', $stamp);
        if (!isset($buckets[$idx])) {
            $buckets[$idx] = ['clicks' => 0, 'impressions' => 0, 'days' => 0];
        }
        $buckets[$idx]['clicks'] += (int) ($row['clicks'] ?? 0);
        $buckets[$idx]['impressions'] += (int) ($row['impressions'] ?? 0);
        $buckets[$idx]['days']++;
    }

    $labels = ['Dom', 'Lun', 'Mar', 'Mie', 'Jue', 'Vie', 'Sab'];
    $out = [];
    foreach ($buckets as $idx => $bucket) {
        $days = max(1, (int) $bucket['days']);
        $out[] = [
            'label' => $labels[$idx] ?? (string) $idx,
            'clicks' => (int) round($bucket['clicks'] / $days),
            'impressions' => (int) round($bucket['impressions'] / $days),
        ];
    }
    usort($out, static fn ($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['impressions'] <=> $a['impressions']));
    return $out;
}

function gscAggregateMonths(array $daily): array
{
    $buckets = [];
    foreach ($daily as $row) {
        $date = (string) ($row['date'] ?? '');
        if (!preg_match('#^\d{4}-\d{2}-\d{2}$#', $date)) {
            continue;
        }
        $month = substr($date, 0, 7);
        if (!isset($buckets[$month])) {
            $buckets[$month] = ['clicks' => 0, 'impressions' => 0];
        }
        $buckets[$month]['clicks'] += (int) ($row['clicks'] ?? 0);
        $buckets[$month]['impressions'] += (int) ($row['impressions'] ?? 0);
    }
    ksort($buckets);
    $out = [];
    foreach ($buckets as $month => $bucket) {
        $out[] = [
            'label' => $month,
            'clicks' => $bucket['clicks'],
            'impressions' => $bucket['impressions'],
        ];
    }
    return array_slice($out, -6);
}

function gscMergeDailyBucket(array &$bucket, array $rows): void
{
    foreach ($rows as $row) {
        $date = (string) ($row['date'] ?? '');
        if ($date === '') {
            continue;
        }
        if (!isset($bucket[$date])) {
            $bucket[$date] = ['date' => $date, 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0];
        }
        $bucket[$date]['clicks'] += (int) ($row['clicks'] ?? 0);
        $bucket[$date]['impressions'] += (int) ($row['impressions'] ?? 0);
        if (($row['impressions'] ?? 0) > 0) {
            $bucket[$date]['position'] += ((float) ($row['position'] ?? 0)) * ((int) ($row['impressions'] ?? 0));
        }
    }
}

function gscDailyInRange(array $rows, string $start, string $end): array
{
    return array_values(array_filter(
        $rows,
        static fn ($row) => ($row['date'] ?? '') >= $start && ($row['date'] ?? '') <= $end
    ));
}

function gscTotalsFromDaily(array $rows): array
{
    $clicks = 0;
    $impressions = 0;
    $posWeight = 0.0;
    foreach ($rows as $row) {
        $c = (int) ($row['clicks'] ?? 0);
        $i = (int) ($row['impressions'] ?? 0);
        $clicks += $c;
        $impressions += $i;
        $posWeight += ((float) ($row['position'] ?? 0)) * $i;
    }
    return [
        'clicks' => $clicks,
        'impressions' => $impressions,
        'ctr' => $impressions > 0 ? $clicks / $impressions : 0,
        'position' => $impressions > 0 ? $posWeight / $impressions : 0,
    ];
}

function gscBuildPeriods(array $daily, DateTimeImmutable $end): array
{
    $defs = [
        ['id' => '7d', 'label' => '7 días', 'days' => 7],
        ['id' => '28d', 'label' => '28 días', 'days' => 28],
        ['id' => '90d', 'label' => '3 meses', 'days' => 90],
        ['id' => '180d', 'label' => '6 meses', 'days' => 180],
    ];
    $out = [];
    foreach ($defs as $def) {
        $start = $end->modify('-' . ($def['days'] - 1) . ' days');
        $prevEnd = $start->modify('-1 day');
        $prevStart = $prevEnd->modify('-' . ($def['days'] - 1) . ' days');
        $now = gscTotalsFromDaily(gscDailyInRange($daily, $start->format('Y-m-d'), $end->format('Y-m-d')));
        $prev = gscTotalsFromDaily(gscDailyInRange($daily, $prevStart->format('Y-m-d'), $prevEnd->format('Y-m-d')));
        $out[] = [
            'id' => $def['id'],
            'label' => $def['label'],
            'days' => $def['days'],
            'range' => ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')],
            'totals' => $now,
            'previous' => $prev,
            'delta' => gscDelta($now, $prev),
        ];
    }
    return $out;
}

function gscClicksPct(array $period): ?float
{
    $prev = (int) ($period['previous']['clicks'] ?? 0);
    $now = (int) ($period['totals']['clicks'] ?? 0);
    if ($prev <= 0) {
        return null;
    }
    return (($now - $prev) / $prev) * 100;
}

/**
 * Lectura de operador, no un dump de métricas. Máximo 6 puntos para que el PDF
 * se pueda entregar al cliente sin reescribirlo.
 */
function gscBuildAnalysis(array $periods, array $inventory, array $pages, array $trend): array
{
    $byId = [];
    foreach ($periods as $period) {
        $byId[(string) ($period['id'] ?? '')] = $period;
    }
    $p28 = $byId['28d'] ?? null;
    $p90 = $byId['90d'] ?? null;
    $p180 = $byId['180d'] ?? null;
    $out = [];

    $fmtPct = static function (?float $n): string {
        if ($n === null) {
            return 'sin base comparable';
        }
        $sign = $n > 0 ? '+' : '';
        return $sign . round($n) . '% clics';
    };

    if ($p28 && $p90 && $p180) {
        $c28 = gscClicksPct($p28);
        $c90 = gscClicksPct($p90);
        $c180 = gscClicksPct($p180);
        $tone = ($c28 ?? 0) >= 0 ? 'up' : 'down';
        $out[] = [
            'tone' => $tone,
            'title' => 'Clics por horizonte',
            'body' => '28 días: ' . $fmtPct($c28) . ' · 3 meses: ' . $fmtPct($c90) . ' · 6 meses: ' . $fmtPct($c180) . ', siempre vs el tramo anterior igual de largo.',
        ];
        if ($c28 !== null && $c180 !== null && $c28 > 8 && $c180 < -5) {
            $out[] = [
                'tone' => 'up',
                'title' => 'Rebote reciente',
                'body' => 'El último mes recupera clics sobre una caída de 6 meses. Hay que sostener lo que se movió ahora (titles, internos, páginas nuevas) antes de que se enfríe.',
            ];
        } elseif ($c28 !== null && $c180 !== null && $c28 < -8 && $c180 > 5) {
            $out[] = [
                'tone' => 'down',
                'title' => 'Frenazo de corto plazo',
                'body' => 'El semestre es positivo, pero los últimos 28 días se desinflaron. Prioriza las URLs que más clicaban y perdieron posición.',
            ];
        }
    }

    $not = (int) ($inventory['notIndexed'] ?? 0);
    if ($not > 0) {
        $out[] = [
            'tone' => 'bad',
            'title' => 'Cobertura',
            'body' => $not === 1
                ? '1 página fuera del índice. Sin índice no hay impresiones: indexar esa URL vale más que reescribir copy.'
                : $not . ' páginas fuera del índice. Sin cobertura no hay tráfico orgánico; sitemap e Indexar primero.',
        ];
    }

    if ($p28) {
        $dImp = (int) ($p28['delta']['impressions'] ?? 0);
        $dCtr = (float) ($p28['delta']['ctr'] ?? 0);
        $dPos = (float) ($p28['delta']['position'] ?? 0);
        $dClk = (int) ($p28['delta']['clicks'] ?? 0);
        if ($dImp >= 200 && $dCtr < -0.002) {
            $out[] = [
                'tone' => 'warn',
                'title' => 'Más visibilidad, peor CTR',
                'body' => 'Las impresiones subieron y el CTR bajó. Títulos y meta descriptions no están convirtiendo la demanda nueva.',
            ];
        }
        if ($dPos >= 0.8 && $dClk < 0) {
            $out[] = [
                'tone' => 'warn',
                'title' => 'Mejor posición, menos clics',
                'body' => 'El ranking mejoró y aun así cayeron los clics. Suele ser estacionalidad o un mix de queries con menos intención.',
            ];
        }
    }

    $losers = array_values(array_filter(
        $pages,
        static fn ($row) => (int) (($row['delta']['clicks'] ?? 0)) <= -5
    ));
    usort($losers, static fn ($a, $b) => ((int) ($a['delta']['clicks'] ?? 0)) <=> (int) ($b['delta']['clicks'] ?? 0));
    if ($losers !== []) {
        $lost = abs((int) ($losers[0]['delta']['clicks'] ?? 0));
        $out[] = [
            'tone' => 'down',
            'title' => 'Mayor caída',
            'body' => gscPageTitle($losers[0]) . ' perdió ' . $lost . ' clics vs los 28 días previos.',
        ];
    }

    $weekdays = $trend['weekdays'] ?? [];
    if (isset($weekdays[0]['label'])) {
        $out[] = [
            'tone' => 'ok',
            'title' => 'Mejor día',
            'body' => $weekdays[0]['label'] . ' concentra más clics. Publica o empuja contenidos con ese lead time.',
        ];
    }

    if ($out === []) {
        $out[] = [
            'tone' => 'ok',
            'title' => 'Sin incidentes graves',
            'body' => 'El sitio está estable en el rango medido. El siguiente palanca es CTR en las URLs con más impresiones y poco clic.',
        ];
    }

    return array_slice($out, 0, 6);
}

/**
 * Normaliza el resultado de URL Inspection a un estado accionable.
 * El `reason` es lo que el operador necesita leer en 2 segundos.
 */
function gscIndexLabel(array $status): array
{
    $verdict = strtoupper((string) ($status['verdict'] ?? ''));
    $coverage = (string) ($status['coverageState'] ?? '');
    $robots = strtoupper((string) ($status['robotsTxtState'] ?? ''));
    $fetch = strtoupper((string) ($status['pageFetchState'] ?? ''));
    $indexing = strtoupper((string) ($status['indexingState'] ?? ''));
    $lastCrawl = (string) ($status['lastCrawlTime'] ?? '');

    $label = $coverage !== '' ? $coverage : 'Sin inspección';
    $tone = 'neutral';
    $reason = $coverage !== '' ? $coverage : 'Google aún no devolvió estado de cobertura.';

    $isIndexed = $verdict === 'PASS'
        || stripos($coverage, 'Submitted and indexed') !== false
        || (stripos($coverage, 'Indexed') !== false && stripos($coverage, 'not indexed') === false);

    $isIssue = $verdict === 'FAIL'
        || stripos($coverage, 'not indexed') !== false
        || stripos($coverage, 'Excluded') !== false
        || stripos($coverage, 'Error') !== false
        || stripos($coverage, 'Blocked') !== false
        || stripos($coverage, 'Soft 404') !== false
        || stripos($coverage, 'Redirect') !== false
        || stripos($coverage, 'Duplicate') !== false
        || stripos($coverage, 'Alternate page') !== false
        || in_array($indexing, [
            'BLOCKED_BY_META_TAG',
            'BLOCKED_BY_HTTP_HEADER',
            'BLOCKED_BY_ROBOTS_TXT',
        ], true)
        || in_array($fetch, [
            'SOFT_404',
            'NOT_FOUND',
            'ACCESS_DENIED',
            'SERVER_ERROR',
            'REDIRECT_ERROR',
            'BLOCKED_ROBOTS_TXT',
            'BLOCKED_4XX',
        ], true)
        || $robots === 'DISALLOWED';

    if ($isIndexed) {
        $label = 'Indexada';
        $tone = 'indexed';
        $reason = 'Google la tiene en el índice.';
    } elseif ($isIssue) {
        $tone = 'issue';
        $label = 'Fuera del índice';
        $reason = gscIndexReason($coverage, $robots, $fetch, $indexing);
    }

    return [
        'label' => $label,
        'tone' => $tone,
        'coverage' => $coverage,
        'reason' => $reason,
        'robots' => $robots,
        'fetch' => $fetch,
        'indexing' => $indexing,
        'lastCrawl' => $lastCrawl,
        'canResubmit' => !$isIndexed && str_starts_with($reason, 'Descubierta'),
    ];
}

/** Motivo corto en español a partir de los flags técnicos de Inspection. */
function gscIndexReason(string $coverage, string $robots, string $fetch, string $indexing): string
{
    if ($robots === 'DISALLOWED' || $indexing === 'BLOCKED_BY_ROBOTS_TXT' || $fetch === 'BLOCKED_ROBOTS_TXT') {
        return 'robots.txt bloquea el rastreo.';
    }
    if ($indexing === 'BLOCKED_BY_META_TAG') {
        return 'Meta robots noindex en la página.';
    }
    if ($indexing === 'BLOCKED_BY_HTTP_HEADER') {
        return 'Cabecera X-Robots-Tag con noindex.';
    }
    if ($fetch === 'SOFT_404' || stripos($coverage, 'Soft 404') !== false) {
        return 'Google la trata como soft 404.';
    }
    if ($fetch === 'NOT_FOUND' || stripos($coverage, 'not found') !== false) {
        return 'La URL responde 404.';
    }
    if ($fetch === 'SERVER_ERROR') {
        return 'Error de servidor al rastrear.';
    }
    if ($fetch === 'ACCESS_DENIED' || $fetch === 'BLOCKED_4XX') {
        return 'El bot no pudo acceder (permiso/4xx).';
    }
    if (stripos($coverage, 'Redirect') !== false || $fetch === 'REDIRECT_ERROR') {
        return 'Redirección problemática o cadena de redirects.';
    }
    if (stripos($coverage, 'Duplicate') !== false || stripos($coverage, 'Alternate page') !== false) {
        return 'Google eligió otra URL canónica.';
    }
    if (stripos($coverage, 'Excluded by') !== false && stripos($coverage, 'noindex') !== false) {
        return 'Excluida por noindex.';
    }
    if (stripos($coverage, 'Discovered') !== false) {
        return 'Descubierta pero aún no rastreada: falta crawl budget o enlaces internos.';
    }
    if (stripos($coverage, 'Crawled') !== false) {
        return 'Rastreada pero no indexada: calidad, canónica o señal débil.';
    }
    if ($coverage !== '') {
        return $coverage;
    }
    return 'Google no la tiene en el índice.';
}

function gscThermometer(array $now, array $delta, float $siteCtr): array
{
    if ($now['impressions'] >= 80 && $now['position'] > 0 && $now['position'] <= 15 && $now['ctr'] < max($siteCtr * 0.7, 0.012)) {
        return ['label' => 'Pide empujón', 'tone' => 'push'];
    }
    if ($delta['clicks'] <= -5 || ($delta['position'] ?? 0) < -1.5) {
        return ['label' => 'Cayendo', 'tone' => 'down'];
    }
    if ($now['clicks'] > 0 || $now['impressions'] >= 40) {
        return ['label' => 'Activa', 'tone' => 'up'];
    }
    return ['label' => 'Sin tracción', 'tone' => 'neutral'];
}

/** Nombre corto y legible de una URL: "/servicios/seo" → "servicios/seo". */
function gscPageTitle(array $row): string
{
    $label = trim((string) ($row['label'] ?? ''));
    if ($label !== '' && !preg_match('#^https?://#i', $label)) {
        return $label;
    }
    $path = trim((string) (parse_url((string) ($row['url'] ?? ''), PHP_URL_PATH) ?? ''), '/');
    return $path === '' ? 'Home' : $path;
}

/**
 * Señales del operador. Los umbrales viven en findings.php; aquí solo se
 * proyectan a los kinds que la agenda ya usa.
 */
function gscBuildSignals(array $rows): array
{
    if (!function_exists('findingsSignalsFromRows')) {
        require_once __DIR__ . '/findings.php';
    }
    return findingsSignalsFromRows($rows);
}

/**
 * Fusiona señales SEO locales (GBP) desde el caché de Places.
 * No llama a la red: si no hay caché GBP, deja las señales GSC intactas.
 */
function gscMergeLocalSignals(string $dataDir, string $host, array $signals): array
{
    $host = gscSanitizeHost($host);
    if ($host === '') {
        return $signals;
    }
    if (!function_exists('gbpPackForDossier')) {
        require_once __DIR__ . '/gbp.php';
    }
    if (!function_exists('findingsLocalSignals')) {
        require_once __DIR__ . '/findings.php';
    }
    $gbp = gbpPackForDossier($dataDir, $host, false, false);
    if (empty($gbp['ok']) && empty($gbp['linked'])) {
        return $signals;
    }
    $siteNap = [];
    $keywords = [];
    if (function_exists('dossierSiteNap') && function_exists('dossierDomIndex')) {
        $dom = dossierDomIndex($dataDir, $host);
        $siteNap = dossierSiteNap($dom['pages'] ?? []);
    } elseif (function_exists('dossierPack')) {
        // dossierPack ya incluye siteNap si hay DOM cacheado.
        try {
            $pack = dossierPack($dataDir, $host);
            $siteNap = is_array($pack['siteNap'] ?? null) ? $pack['siteNap'] : [];
            $keywords = is_array($pack['keywords'] ?? null) ? $pack['keywords'] : [];
        } catch (Throwable) {
        }
    }
    $local = findingsLocalSignals([
        'ok' => true,
        'host' => $host,
        'gbp' => $gbp,
        'siteNap' => $siteNap,
        'dom' => [],
        'pages' => [],
        'keywords' => $keywords,
        'sources' => ['gbp' => !empty($gbp['ok'])],
    ]);
    if ($local === []) {
        return $signals;
    }
    $seen = [];
    foreach ($signals as $s) {
        if (is_array($s) && isset($s['id'])) {
            $seen[(string) $s['id']] = true;
        }
    }
    foreach ($local as $s) {
        $id = (string) ($s['id'] ?? '');
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $signals[] = $s;
    }
    usort($signals, static function ($a, $b) {
        return ((int) ($b['severity'] ?? 0)) <=> ((int) ($a['severity'] ?? 0));
    });
    return array_slice($signals, 0, 28);
}

/** Inventario: cuántas páginas existen, cuántas rinden y cuántas están indexadas. */
function gscBuildInventory(array $rows): array
{
    $inventory = [
        'total' => count($rows),
        'withData' => 0,
        'noData' => 0,
        'checked' => 0,
        'indexed' => 0,
        'notIndexed' => 0,
        'unchecked' => 0,
        'blocked' => 0,
        'critical' => false,
    ];

    foreach ($rows as $row) {
        if (!empty($row['error'])) {
            $inventory['blocked']++;
            continue;
        }
        if ((int) ($row['current']['impressions'] ?? 0) > 0) {
            $inventory['withData']++;
        } else {
            $inventory['noData']++;
        }
        $tone = (string) ($row['indexStatus']['tone'] ?? '');
        if ($tone === '') {
            $inventory['unchecked']++;
            continue;
        }
        $inventory['checked']++;
        if ($tone === 'indexed') {
            $inventory['indexed']++;
        } elseif ($tone === 'issue') {
            $inventory['notIndexed']++;
        } else {
            $inventory['unchecked']++;
        }
    }

    $inventory['critical'] = $inventory['notIndexed'] > 0 || $inventory['blocked'] > 0;
    return $inventory;
}

/** Un archivo de caché por host: refrescar un cliente no invalida a los demás. */
function gscHostCacheFile(string $dataDir, string $host): string
{
    return $dataDir . '/gsc-cache-' . md5($host) . '.json';
}

function gscSanitizeHost(string $value): string
{
    $host = gscHost(preg_match('#^[a-z]+:#i', $value) ? $value : 'https://' . ltrim($value, '/'));
    if ($host === '' || $host === 'monostudio.cl' || !preg_match('#^[a-z0-9.-]+\.[a-z]{2,}$#i', $host)) {
        return '';
    }
    return strtolower($host);
}

/**
 * El config pasó de un único sitio a un mapa por host: un ERS con varios clientes
 * necesita overrides independientes. Migra el formato antiguo al vuelo.
 */
function gscNormalizeConfig(array $config): array
{
    $hosts = [];

    if (is_array($config['hosts'] ?? null)) {
        foreach ($config['hosts'] as $rawHost => $entry) {
            $host = gscSanitizeHost((string) $rawHost);
            if ($host === '' || !is_array($entry)) {
                continue;
            }
            $hosts[$host] = gscHostEntry($entry);
        }
        return ['hosts' => $hosts];
    }

    $ensure = static function (array &$hosts, string $host): void {
        if ($host !== '' && !isset($hosts[$host])) {
            $hosts[$host] = ['sitemapUrl' => '', 'pages' => []];
        }
    };

    foreach (gscSanitizePages($config['pages'] ?? []) as $page) {
        $host = gscSanitizeHost((string) $page['url']);
        $ensure($hosts, $host);
        if ($host !== '') {
            $hosts[$host]['pages'][] = $page;
        }
    }

    $legacySitemap = gscSanitizeSitemapUrl((string) ($config['sitemapUrl'] ?? ''));
    if ($legacySitemap !== '') {
        $host = gscSanitizeHost($legacySitemap);
        $ensure($hosts, $host);
        if ($host !== '') {
            $hosts[$host]['sitemapUrl'] = $legacySitemap;
        }
    }

    $ensure($hosts, gscSanitizeHost((string) ($config['siteUrl'] ?? '')));

    foreach ($hosts as $host => $entry) {
        $hosts[$host] = gscHostEntry($entry);
    }

    return ['hosts' => $hosts];
}

/* ------------------------------------------------------------
   Keywords: oportunidades por query
   ------------------------------------------------------------ */

/**
 * CTR orgánico esperado por posición (curva conservadora de estudios públicos).
 * Sirve para ordenar oportunidades por clics recuperables, no para prometer cifras.
 */
function gscExpectedCtr(float $position): float
{
    if ($position <= 0) {
        return 0.0;
    }
    $curve = [1 => 0.28, 2 => 0.155, 3 => 0.10, 4 => 0.072, 5 => 0.054, 6 => 0.042, 7 => 0.033, 8 => 0.027, 9 => 0.022, 10 => 0.019];
    $p = (int) max(1, round($position));
    if ($p <= 10) {
        return $curve[$p];
    }
    return $p <= 20 ? 0.009 : 0.003;
}

function gscAscii(string $value): string
{
    return strtolower(strtr($value, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
    ]));
}

/**
 * Las queries de marca inflan CTR y posición: si no se separan, el sitio parece
 * sano aunque no capte demanda nueva. Heurística: el primer label del dominio.
 */
function gscBrandToken(string $host): string
{
    $token = preg_replace('#[^a-z0-9]#', '', gscAscii(explode('.', $host)[0] ?? '')) ?? '';
    return strlen($token) >= 4 ? $token : '';
}

function gscIsBrandQuery(string $query, string $token): bool
{
    if ($token === '') {
        return false;
    }
    $flat = preg_replace('#[^a-z0-9]#', '', gscAscii($query)) ?? '';
    return $flat !== '' && str_contains($flat, $token);
}

function gscKeywordMetrics(array $payload): array
{
    $out = [];
    foreach ($payload['rows'] ?? [] as $row) {
        $query = trim((string) ($row['keys'][0] ?? ''));
        if ($query !== '') {
            $out[$query] = gscMetricRow($row);
        }
    }
    return $out;
}

/** query → páginas que rankean para ella, ordenadas por impresiones. */
function gscKeywordPages(array $payload): array
{
    $out = [];
    foreach ($payload['rows'] ?? [] as $row) {
        $query = trim((string) ($row['keys'][0] ?? ''));
        $url = trim((string) ($row['keys'][1] ?? ''));
        if ($query === '' || $url === '') {
            continue;
        }
        $out[$query][] = ['url' => $url] + gscMetricRow($row);
    }
    foreach ($out as &$pages) {
        usort($pages, static fn ($a, $b) => $b['impressions'] <=> $a['impressions']);
    }
    unset($pages);
    return $out;
}

function gscKeywordRow(string $query, array $now, array $prev, array $pages, bool $brand): array
{
    $delta = gscDelta($now, $prev);
    $pos = $now['position'];
    $impr = $now['impressions'];

    // Llegar al top 3 desde página 1, o a página 1 desde la 2: saltos realistas en un ciclo.
    $gain = 0;
    if ($pos >= 4 && $pos <= 20) {
        $target = $pos <= 10 ? 3 : 8;
        $gain = (int) max(0, round($impr * (gscExpectedCtr($target) - $now['ctr'])));
    }
    $ctrGain = $pos > 0 && $pos <= 6
        ? (int) max(0, round($impr * (gscExpectedCtr($pos) - $now['ctr'])))
        : 0;

    return [
        'q' => $query,
        'brand' => $brand,
        'clicks' => $now['clicks'],
        'impressions' => $impr,
        'ctr' => round($now['ctr'], 4),
        'position' => round($pos, 1),
        'dClicks' => $delta['clicks'],
        'dImpr' => $delta['impressions'],
        'dPos' => round($delta['position'], 1),
        'page' => (string) ($pages[0]['url'] ?? ''),
        'pages' => count($pages),
        'gain' => $gain,
        'ctrGain' => $ctrGain,
        'isNew' => $prev['impressions'] === 0 && $impr > 0,
        'lost' => $impr === 0 && $prev['clicks'] > 0,
    ];
}

/**
 * Agrupa queries en listas accionables. Todo es determinista: la IA interpreta
 * estas listas, nunca calcula métricas, así no puede inventar números.
 */
function gscBuildKeywords(array $now, array $prev, array $pagesByQuery, string $host, ?array $site = null): array
{
    $brandToken = gscBrandToken($host);
    $rows = [];
    $totalClicks = 0;
    $brandClicks = 0;

    // PHP convierte claves numéricas ("2024") en int; con strict_types hay que castear.
    foreach ($now as $query => $cur) {
        $query = (string) $query;
        $brand = gscIsBrandQuery($query, $brandToken);
        $totalClicks += $cur['clicks'];
        if ($brand) {
            $brandClicks += $cur['clicks'];
        }
        $rows[] = gscKeywordRow($query, $cur, $prev[$query] ?? gscMetricRow(null), $pagesByQuery[$query] ?? [], $brand);
    }
    foreach ($prev as $query => $before) {
        if (!isset($now[$query]) && $before['clicks'] >= 3) {
            $query = (string) $query;
            $rows[] = gscKeywordRow($query, gscMetricRow(null), $before, [], gscIsBrandQuery($query, $brandToken));
        }
    }

    $pick = static function (callable $filter, callable $sort) use ($rows): array {
        $list = array_values(array_filter($rows, $filter));
        usort($list, $sort);
        return array_slice($list, 0, GSC_KW_BUCKET);
    };
    $min = GSC_KW_MIN_IMPRESSIONS;

    $buckets = [
        'striking' => $pick(
            static fn ($r) => !$r['brand'] && $r['impressions'] >= $min && $r['gain'] > 0,
            static fn ($a, $b) => $b['gain'] <=> $a['gain']
        ),
        'lowCtr' => $pick(
            static fn ($r) => !$r['brand'] && $r['impressions'] >= $min * 2 && $r['position'] <= 6
                && $r['ctr'] < gscExpectedCtr($r['position']) * 0.5,
            static fn ($a, $b) => $b['ctrGain'] <=> $a['ctrGain']
        ),
        'rising' => $pick(
            static fn ($r) => $r['impressions'] >= $min
                && ($r['isNew'] || $r['dImpr'] >= max($min, ($r['impressions'] - $r['dImpr']) * 0.5)),
            static fn ($a, $b) => $b['dImpr'] <=> $a['dImpr']
        ),
        'falling' => $pick(
            static fn ($r) => $r['dClicks'] <= -3 || ($r['impressions'] >= 30 && $r['dPos'] <= -2),
            static fn ($a, $b) => ($a['dClicks'] <=> $b['dClicks']) ?: ($a['dPos'] <=> $b['dPos'])
        ),
        // Sin umbral de impresiones: en sitios chicos ninguna query llega al mínimo
        // y la lista quedaba vacía justo donde más falta contexto.
        'top' => $pick(
            static fn ($r) => $r['clicks'] > 0 || $r['impressions'] > 0,
            static fn ($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['impressions'] <=> $a['impressions'])
        ),
        'cannibal' => [],
    ];

    foreach ($pagesByQuery as $query => $pages) {
        $total = array_sum(array_column($pages, 'impressions'));
        if ($total < 30 || gscIsBrandQuery((string) $query, $brandToken)) {
            continue;
        }
        $contenders = array_values(array_filter($pages, static fn ($p) => $p['impressions'] / $total >= 0.15));
        if (count($contenders) < 2) {
            continue;
        }
        $buckets['cannibal'][] = [
            'q' => (string) $query,
            'impressions' => $total,
            'pages' => array_map(static fn ($p) => [
                'url' => $p['url'],
                'clicks' => $p['clicks'],
                'impressions' => $p['impressions'],
                'position' => round($p['position'], 1),
                'share' => round($p['impressions'] / $total, 2),
            ], array_slice($contenders, 0, 4)),
        ];
    }
    usort($buckets['cannibal'], static fn ($a, $b) => $b['impressions'] <=> $a['impressions']);
    $buckets['cannibal'] = array_slice($buckets['cannibal'], 0, GSC_KW_BUCKET);

    // Una query puede estar en striking y lowCtr: se cuenta su mejor escenario, no ambos.
    $potential = [];
    foreach (array_merge($buckets['striking'], $buckets['lowCtr']) as $r) {
        $potential[$r['q']] = max($potential[$r['q']] ?? 0, $r['gain'], $r['ctrGain']);
    }

    // GSC omite queries poco frecuentes (privacidad) al agrupar por query, pero no en
    // el total del sitio: la diferencia son clics reales que ninguna query explica.
    $siteClicks = $site !== null ? (int) $site['clicks'] : null;

    return [
        'summary' => [
            'queries' => count($now),
            'clicks' => $totalClicks,
            'siteClicks' => $siteClicks,
            'siteImpressions' => $site !== null ? (int) $site['impressions'] : null,
            'hiddenClicks' => $siteClicks !== null ? max(0, $siteClicks - $totalClicks) : null,
            'brandToken' => $brandToken,
            'brandShare' => $totalClicks > 0 ? round($brandClicks / $totalClicks, 3) : 0,
            'potentialClicks' => array_sum($potential),
            'counts' => array_map('count', $buckets),
        ],
        'buckets' => $buckets,
    ];
}

function gscKeywordCacheFile(string $dataDir, string $host): string
{
    return $dataDir . '/gsc-kw-' . md5($host) . '.json';
}

function gscKeywordAiFile(string $dataDir, string $host): string
{
    return $dataDir . '/gsc-kw-ai-' . md5($host) . '.json';
}

function gscFetchKeywords(string $token, string $property, string $host): array
{
    $end = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-3 days');
    $start = $end->modify('-27 days');
    $prevEnd = $start->modify('-1 day');
    $prevStart = $prevEnd->modify('-27 days');
    $range = static fn (DateTimeImmutable $a, DateTimeImmutable $b) => ['start' => $a->format('Y-m-d'), 'end' => $b->format('Y-m-d')];
    $cur = $range($start, $end);
    $before = $range($prevStart, $prevEnd);

    $res = gscMultiFetch([
        'now' => gscAnalyticsJob($token, $property, $cur['start'], $cur['end'], ['dimensions' => ['query'], 'rowLimit' => GSC_KW_ROWS]),
        'prev' => gscAnalyticsJob($token, $property, $before['start'], $before['end'], ['dimensions' => ['query'], 'rowLimit' => GSC_KW_ROWS]),
        'pages' => gscAnalyticsJob($token, $property, $cur['start'], $cur['end'], ['dimensions' => ['query', 'page'], 'rowLimit' => GSC_KW_ROWS]),
        'site' => gscAnalyticsJob($token, $property, $cur['start'], $cur['end']),
    ]);
    if (!$res['now']['ok']) {
        throw new RuntimeException(gscJobError($res['now'], 'Search Console no devolvió queries'));
    }

    $data = static fn (array $r) => $r['ok'] && is_array($r['data']) ? $r['data'] : [];
    return [
        'host' => $host,
        'property' => $property,
        'version' => GSC_VERSION,
        'kwVersion' => GSC_KW_VERSION,
        'fetchedAt' => time(),
        'range' => $cur,
        'previousRange' => $before,
    ] + gscBuildKeywords(
        gscKeywordMetrics($data($res['now'])),
        gscKeywordMetrics($data($res['prev'])),
        gscKeywordPages($data($res['pages'])),
        $host,
        $res['site']['ok'] ? gscMetricRow($data($res['site'])['rows'][0] ?? null) : null
    );
}

/** El análisis IA viejo se sigue mostrando marcado como desfasado: rehacerlo cuesta tokens. */
function gscKeywordAiFor(string $dataDir, string $host, int $basedOn): ?array
{
    $ai = gscReadJson(gscKeywordAiFile($dataDir, $host), []);
    if (!is_array($ai['insights'] ?? null)) {
        return null;
    }
    $ai['stale'] = (int) ($ai['basedOn'] ?? 0) !== $basedOn
        || (string) ($ai['promptVersion'] ?? '') !== GSC_KW_AI_VERSION;
    return $ai;
}

/**
 * Inventario real (title/h1 ya scrapeados) y rubro de Maps.
 * Sin esto la IA propone páginas que el sitio ya tiene.
 */
function gscKeywordsContextBlock(array $kw): string
{
    $host = gscSanitizeHost((string) ($kw['host'] ?? ''));
    if ($host === '') {
        return '';
    }
    $dataDir = dirname(__DIR__) . '/data';
    $lines = [];

    if (!function_exists('gbpPackForDossier')) {
        require_once __DIR__ . '/gbp.php';
    }
    $gbp = gbpPackForDossier($dataDir, $host, false, false);
    if (!empty($gbp['ok'])) {
        $bits = array_values(array_filter([
            trim((string) ($gbp['displayName'] ?? '')),
            trim((string) ($gbp['primaryTypeDisplayName'] ?? '')),
            trim((string) ($gbp['formattedAddress'] ?? '')),
        ], static fn ($bit) => $bit !== ''));
        if ($bits !== []) {
            $lines[] = '## NEGOCIO EN GOOGLE MAPS (rubro y localidad reales; no inventes ciudad)';
            $lines[] = implode(' · ', $bits);
        }
    }

    $dom = gscReadJson($dataDir . '/seo-dom-' . md5($host) . '.json', []);
    $pages = is_array($dom['pages'] ?? null) && ($dom['host'] ?? '') === $host ? $dom['pages'] : [];
    $wanted = [];
    foreach ($kw['buckets'] ?? [] as $rows) {
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            $page = is_array($row) ? (string) ($row['page'] ?? '') : '';
            if ($page !== '') {
                $wanted[$page] = true;
            }
        }
    }

    $listed = [];
    $push = static function (string $url, array $page) use (&$listed): void {
        if (empty($page['ok'])) {
            return;
        }
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $title = trim((string) ($page['title'] ?? ''));
        $h1 = trim((string) ($page['h1'] ?? ''));
        if ($title === '' && $h1 === '') {
            return;
        }
        $listed[$path] = $path . ' | title: ' . $title . ($h1 !== '' ? ' | h1: ' . $h1 : '');
    };
    foreach (array_keys($wanted) as $url) {
        if (isset($pages[$url]) && is_array($pages[$url])) {
            $push($url, $pages[$url]);
        }
    }
    foreach ($pages as $url => $page) {
        if (count($listed) >= 36 || !is_array($page)) {
            continue;
        }
        $push((string) $url, $page);
    }
    if ($listed !== []) {
        if ($lines !== []) {
            $lines[] = '';
        }
        $lines[] = '## PÁGINAS QUE YA EXISTEN (path | title actual | h1). No propongas crear una de estas. En title/meta citá el title actual.';
        foreach ($listed as $line) {
            $lines[] = $line;
        }
    }
    return implode("\n", $lines);
}

function gscKeywordLine(array $r): string
{
    $path = $r['page'] !== '' ? (parse_url($r['page'], PHP_URL_PATH) ?: '/') : '-';
    return implode(' | ', [
        $r['q'],
        $r['clicks'],
        $r['impressions'],
        round($r['ctr'] * 100, 1) . '%',
        $r['position'],
        ($r['dClicks'] > 0 ? '+' : '') . $r['dClicks'],
        ($r['dPos'] > 0 ? '+' : '') . $r['dPos'],
        $path,
    ]);
}

function gscKeywordsAiPrompt(array $kw): string
{
    $s = $kw['summary'] ?? [];
    $lines = [
        'Sitio: ' . ($kw['host'] ?? ''),
        'Rango: ' . ($kw['range']['start'] ?? '') . ' a ' . ($kw['range']['end'] ?? '') . ' (vs 28 días previos)',
        'Queries visibles: ' . ($s['queries'] ?? 0) . ' · clics atribuidos a esas queries: ' . ($s['clicks'] ?? 0)
            . ' · % clics de marca: ' . round(((float) ($s['brandShare'] ?? 0)) * 100) . '%'
            . ' · clics recuperables estimados: ' . ($s['potentialClicks'] ?? 0),
    ];
    if (($s['siteClicks'] ?? null) !== null) {
        $lines[] = 'Total real del sitio: ' . $s['siteClicks'] . ' clics · ' . ($s['siteImpressions'] ?? 0) . ' impresiones'
            . ' · clics en queries anonimizadas por Google: ' . ($s['hiddenClicks'] ?? 0);
    }
    array_push(
        $lines,
        '',
        'Formato de filas: query | clics | impresiones | ctr | posición | Δclics | Δposición (+ = mejoró) | página',
    );
    $sections = [
        'top' => 'TOP POR CLICS',
        'striking' => 'POSICIÓN 4-20 CON DEMANDA (striking distance)',
        'lowCtr' => 'TOP 6 CON CTR BAJO',
        'rising' => 'EN ALZA / NUEVAS',
        'falling' => 'CAYENDO',
    ];
    foreach ($sections as $key => $title) {
        $rows = array_slice($kw['buckets'][$key] ?? [], 0, 15);
        if ($rows === []) {
            continue;
        }
        $lines[] = '';
        $lines[] = '## ' . $title;
        foreach ($rows as $r) {
            $lines[] = gscKeywordLine($r) . ($r['brand'] ? ' [marca]' : '') . ($r['isNew'] ? ' [nueva]' : '');
        }
    }
    $cannibal = array_slice($kw['buckets']['cannibal'] ?? [], 0, 8);
    if ($cannibal !== []) {
        $lines[] = '';
        $lines[] = '## CANIBALIZACIÓN (varias URLs compiten por la query)';
        foreach ($cannibal as $c) {
            $pages = array_map(
                static fn ($p) => (parse_url($p['url'], PHP_URL_PATH) ?: '/') . ' ' . round($p['share'] * 100) . '% pos ' . $p['position'],
                $c['pages']
            );
            $lines[] = $c['q'] . ' | ' . $c['impressions'] . ' imp | ' . implode(', ', $pages);
        }
    }
    $context = gscKeywordsContextBlock($kw);
    if ($context !== '') {
        $lines[] = '';
        $lines[] = $context;
    }
    return implode("\n", $lines);
}

function gscKeywordsAiSchema(): array
{
    $str = ['type' => 'string'];
    $list = ['type' => 'array', 'items' => $str];
    $enum = static fn (array $values) => ['type' => 'string', 'enum' => $values];
    $obj = static fn (array $props) => [
        'type' => 'object',
        'properties' => $props,
        'required' => array_keys($props),
    ];

    return $obj([
        'resumen' => $str,
        'clusters' => ['type' => 'array', 'items' => $obj([
            'tema' => $str,
            'intencion' => $enum(['informacional', 'comercial', 'transaccional', 'local', 'navegacional']),
            'queries' => $list,
            'lectura' => $str,
        ])],
        'acciones' => ['type' => 'array', 'items' => $obj([
            'titulo' => $str,
            'detalle' => $str,
            'tipo' => $enum(['title_meta', 'ampliar_contenido', 'contenido_nuevo', 'enlazado_interno', 'canibalizacion', 'tecnico']),
            'url' => $str,
            'queries' => $list,
            'impacto' => $enum(['alto', 'medio', 'bajo']),
            'esfuerzo' => $enum(['bajo', 'medio', 'alto']),
        ])],
        'ideas' => ['type' => 'array', 'items' => $obj([
            'titulo' => $str,
            'keyword' => $str,
            'porque' => $str,
        ])],
    ]);
}

/**
 * La IA solo puede citar queries y URLs que existen en los datos; lo demás se
 * descarta. Es la defensa contra keywords inventadas que el cliente luego busca.
 */
function gscSanitizeKeywordAi(array $raw, array $kw): array
{
    $host = (string) ($kw['host'] ?? '');
    $known = [];
    foreach ($kw['buckets'] ?? [] as $rows) {
        foreach ($rows as $r) {
            $known[gscAscii((string) $r['q'])] = ['q' => (string) $r['q'], 'page' => (string) ($r['page'] ?? '')];
        }
    }
    $clip = static fn ($s, int $n): string => function_exists('mb_substr')
        ? mb_substr(trim((string) $s), 0, $n)
        : substr(trim((string) $s), 0, $n);
    $queries = static function ($list) use ($known): array {
        $out = [];
        foreach (is_array($list) ? $list : [] as $q) {
            $hit = $known[gscAscii(trim((string) $q))] ?? null;
            if ($hit && !in_array($hit['q'], $out, true)) {
                $out[] = $hit['q'];
            }
        }
        return array_slice($out, 0, 8);
    };
    $oneOf = static fn ($v, array $allowed, string $fallback): string => in_array($v, $allowed, true) ? $v : $fallback;

    $clusters = [];
    foreach (array_slice(is_array($raw['clusters'] ?? null) ? $raw['clusters'] : [], 0, 5) as $c) {
        $qs = $queries($c['queries'] ?? []);
        if ($qs === [] || trim((string) ($c['tema'] ?? '')) === '') {
            continue;
        }
        $clusters[] = [
            'tema' => $clip($c['tema'], 80),
            'intencion' => $oneOf($c['intencion'] ?? '', ['informacional', 'comercial', 'transaccional', 'local', 'navegacional'], 'informacional'),
            'queries' => $qs,
            'lectura' => $clip($c['lectura'] ?? '', 400),
        ];
    }

    $actions = [];
    foreach (array_slice(is_array($raw['acciones'] ?? null) ? $raw['acciones'] : [], 0, 6) as $a) {
        $title = $clip($a['titulo'] ?? '', 140);
        if ($title === '') {
            continue;
        }
        $qs = $queries($a['queries'] ?? []);
        $url = trim((string) ($a['url'] ?? ''));
        if (!gscUrlBelongsToHost($url, $host)) {
            $url = $qs !== [] ? ($known[gscAscii($qs[0])]['page'] ?? '') : '';
        }
        $actions[] = [
            'titulo' => $title,
            'detalle' => $clip($a['detalle'] ?? '', 600),
            'tipo' => $oneOf($a['tipo'] ?? '', ['title_meta', 'ampliar_contenido', 'contenido_nuevo', 'enlazado_interno', 'canibalizacion', 'tecnico'], 'ampliar_contenido'),
            'url' => $url,
            'queries' => $qs,
            'impacto' => $oneOf($a['impacto'] ?? '', ['alto', 'medio', 'bajo'], 'medio'),
            'esfuerzo' => $oneOf($a['esfuerzo'] ?? '', ['bajo', 'medio', 'alto'], 'medio'),
        ];
    }

    $ideas = [];
    foreach (array_slice(is_array($raw['ideas'] ?? null) ? $raw['ideas'] : [], 0, 4) as $i) {
        $title = $clip($i['titulo'] ?? '', 140);
        if ($title !== '') {
            $ideas[] = [
                'titulo' => $title,
                'keyword' => $clip($i['keyword'] ?? '', 100),
                'porque' => $clip($i['porque'] ?? '', 300),
            ];
        }
    }

    return [
        'resumen' => $clip($raw['resumen'] ?? '', 700),
        'clusters' => $clusters,
        'acciones' => $actions,
        'ideas' => $ideas,
    ];
}

function gscKeywordsAi(array $kw): array
{
    require_once __DIR__ . '/lib.php';
    $cfg = ersLoadGeminiConfig();
    if ($cfg['apiKey'] === '') {
        throw new RuntimeException('Falta configurar Gemini (ers/data/gemini.json).');
    }

    $system = <<<TXT
Sos un consultor SEO senior que analiza datos reales de Google Search Console de un sitio de un cliente en Chile.
Respondés en español neutro-chileno, directo, sin teoría ni relleno.

REGLAS
- Usá SOLO queries y URLs que aparecen en los datos. Copiá las queries textuales, sin corregirlas.
- No inventes métricas ni volúmenes de búsqueda; si citás un número, tiene que estar en los datos.
- Las queries [marca] no son oportunidad de crecimiento: mencionalas solo si caen.
- Priorizá por clics recuperables: striking distance y CTR bajo primero, luego tendencias.
- Google anonimiza las queries poco frecuentes: si "clics atribuidos" es menor al total real, la diferencia son clics reales de búsquedas ocultas. Nunca digas que el sitio no tiene clics si el total real es mayor a 0; explicá que el tráfico existe pero está repartido en búsquedas de cola larga.
- Con pocas queries visibles, trabajá con las impresiones: qué temas ya muestran demanda y qué página debería capturarla.
- Cada acción tiene que ser ejecutable esta semana por un dev/redactor: qué cambiar y en qué URL.
- "ideas" = contenidos NUEVOS que cubran demanda que hoy ninguna página atiende bien (queries en posición > 10 o con la página equivocada). Si esa URL ya está en PÁGINAS QUE YA EXISTEN, no es contenido nuevo: proponé ampliarla. Si no hay evidencia, devolvé lista vacía.
- Si hay PÁGINAS QUE YA EXISTEN, una acción title_meta tiene que citar el title actual y decir el title nuevo. No inventes páginas que ya figuran ahí.
- Si hay NEGOCIO EN GOOGLE MAPS, el rubro y la ciudad salen de ese bloque. No inventes localidad.
- resumen: máximo 3 frases, con el hallazgo más importante primero.
- Máximo 5 clusters, 6 acciones, 4 ideas.
TXT;

    $payload = [
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => gscKeywordsAiPrompt($kw)]]]],
        'generationConfig' => array_merge([
            'temperature' => 0.35,
            'maxOutputTokens' => 8192,
            'responseMimeType' => 'application/json',
            'responseSchema' => gscKeywordsAiSchema(),
        ], ersGeminiThinkingConfig($cfg)),
    ];

    $res = ersGeminiHttp(ersGeminiUrl($cfg), $payload, GSC_KW_AI_TIMEOUT);
    $text = '';
    foreach ($res['candidates'][0]['content']['parts'] ?? [] as $part) {
        if (empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }
    $text = trim((string) preg_replace('#^```(?:json)?|```$#m', '', $text));
    $raw = json_decode($text, true);
    if (!is_array($raw)) {
        throw new RuntimeException('Gemini no devolvió un análisis válido. Reintenta.');
    }

    return [
        'model' => $cfg['model'],
        'generatedAt' => time(),
        'basedOn' => (int) ($kw['fetchedAt'] ?? 0),
        'promptVersion' => GSC_KW_AI_VERSION,
        'insights' => gscSanitizeKeywordAi($raw, $kw),
    ];
}

/**
 * Carga buckets de keywords ya cacheados (sin refetch). Usado por el plan integral.
 */
function gscKeywordsCached(string $dataDir, string $host): array
{
    $kw = gscReadJson(gscKeywordCacheFile($dataDir, $host), []);
    $valid = isset($kw['fetchedAt'])
        && ($kw['host'] ?? '') === $host
        && ($kw['version'] ?? '') === GSC_VERSION
        && ($kw['kwVersion'] ?? '') === GSC_KW_VERSION
        && isset($kw['buckets']);
    return $valid ? $kw : [];
}

/**
 * Reusa o regenera Keywords IA. El plan de Cursor y el botón legacy comparten esto.
 *
 * @return array{kw: array, ai: ?array, generated: bool}
 */
function gscEnsureKeywordsAi(string $dataDir, string $host, bool $fresh = false): array
{
    $kw = gscKeywordsCached($dataDir, $host);
    if ($kw === []) {
        return ['kw' => [], 'ai' => null, 'generated' => false];
    }
    if ((int) ($kw['summary']['queries'] ?? 0) <= 0) {
        return ['kw' => $kw, 'ai' => null, 'generated' => false];
    }

    $ai = gscKeywordAiFor($dataDir, $host, (int) $kw['fetchedAt']);
    if (!$fresh && $ai !== null && empty($ai['stale'])) {
        return ['kw' => $kw, 'ai' => $ai, 'generated' => false];
    }

    $ai = gscKeywordsAi($kw);
    gscWriteJson(gscKeywordAiFile($dataDir, $host), $ai);
    $ai['stale'] = false;
    return ['kw' => $kw, 'ai' => $ai, 'generated' => true];
}

/** Resumen determinista de oportunidades (sin Gemini) para el prompt de crecimiento. */
function gscKeywordsBucketsBrief(array $kw): string
{
    if ($kw === [] || empty($kw['buckets'])) {
        return 'Sin buckets de keywords todavía.';
    }
    $s = is_array($kw['summary'] ?? null) ? $kw['summary'] : [];
    $lines = [
        'Queries visibles: ' . (int) ($s['queries'] ?? 0)
            . ' · clics atribuidos: ' . (int) ($s['clicks'] ?? 0)
            . ' · clics recuperables estimados: ' . (int) ($s['potentialClicks'] ?? 0)
            . ' · % marca: ' . round(((float) ($s['brandShare'] ?? 0)) * 100) . '%',
    ];
    if (($s['siteClicks'] ?? null) !== null) {
        $lines[] = 'Total sitio: ' . (int) $s['siteClicks'] . ' clics · ocultos: ' . (int) ($s['hiddenClicks'] ?? 0);
    }
    $sections = [
        'striking' => 'Striking distance (pos 4-20)',
        'lowCtr' => 'CTR bajo en top 6',
        'rising' => 'En alza / nuevas',
        'falling' => 'Cayendo',
        'cannibal' => 'Canibalización',
    ];
    foreach ($sections as $key => $title) {
        $rows = array_slice($kw['buckets'][$key] ?? [], 0, 8);
        if ($rows === []) {
            continue;
        }
        $lines[] = '';
        $lines[] = '### ' . $title;
        if ($key === 'cannibal') {
            foreach ($rows as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $pages = array_map(
                    static function ($p) {
                        $path = parse_url((string) ($p['url'] ?? ''), PHP_URL_PATH) ?: '/';
                        return $path . ' ' . round(((float) ($p['share'] ?? 0)) * 100) . '% pos ' . ($p['position'] ?? '?');
                    },
                    is_array($c['pages'] ?? null) ? $c['pages'] : []
                );
                $lines[] = '- «' . ($c['q'] ?? '') . '» · ' . (int) ($c['impressions'] ?? 0) . ' imp · ' . implode(', ', $pages);
            }
            continue;
        }
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $path = ($r['page'] ?? '') !== '' ? (parse_url((string) $r['page'], PHP_URL_PATH) ?: '/') : '-';
            $lines[] = '- «' . ($r['q'] ?? '') . '» · ' . (int) ($r['clicks'] ?? 0) . ' clics · '
                . (int) ($r['impressions'] ?? 0) . ' imp · CTR ' . round(((float) ($r['ctr'] ?? 0)) * 100, 1)
                . '% · pos ' . ($r['position'] ?? '?') . ' · ' . $path
                . (!empty($r['brand']) ? ' [marca]' : '');
        }
    }
    return implode("\n", $lines);
}

/**
 * Bloque cerrado de estrategia Keywords IA para pegar en el prompt de Cursor.
 * Solo queries/URLs ya sanitizadas.
 */
function gscKeywordsGrowthBlock(?array $ai): string
{
    $insights = is_array($ai['insights'] ?? null) ? $ai['insights'] : null;
    if ($insights === null) {
        return 'Sin lectura IA de keywords (usar solo buckets + hallazgos de demanda).';
    }
    $lines = [];
    if (($insights['resumen'] ?? '') !== '') {
        $lines[] = 'Resumen: ' . trim((string) $insights['resumen']);
    }
    $acciones = is_array($insights['acciones'] ?? null) ? $insights['acciones'] : [];
    if ($acciones !== []) {
        $lines[] = '';
        $lines[] = 'ACCIONES DE CRECIMIENTO POR QUERY (lista cerrada: no inventes otras queries)';
        foreach ($acciones as $i => $a) {
            if (!is_array($a)) {
                continue;
            }
            $n = $i + 1;
            $qs = array_values(array_filter(array_map('strval', is_array($a['queries'] ?? null) ? $a['queries'] : [])));
            $lines[] = $n . '. [' . ($a['tipo'] ?? '') . '] impacto ' . ($a['impacto'] ?? 'medio')
                . ' · esfuerzo ' . ($a['esfuerzo'] ?? 'medio')
                . ' · ' . ($a['titulo'] ?? '');
            if (($a['detalle'] ?? '') !== '') {
                $lines[] = '   ' . trim((string) $a['detalle']);
            }
            if (($a['url'] ?? '') !== '') {
                $lines[] = '   URL: ' . $a['url'];
            }
            if ($qs !== []) {
                $lines[] = '   Queries: «' . implode('», «', $qs) . '»';
            }
        }
    }
    $clusters = is_array($insights['clusters'] ?? null) ? $insights['clusters'] : [];
    if ($clusters !== []) {
        $lines[] = '';
        $lines[] = 'TEMAS / INTENCIÓN';
        foreach ($clusters as $c) {
            if (!is_array($c)) {
                continue;
            }
            $qs = array_values(array_filter(array_map('strval', is_array($c['queries'] ?? null) ? $c['queries'] : [])));
            $lines[] = '- ' . ($c['tema'] ?? '') . ' (' . ($c['intencion'] ?? '') . ')'
                . ($qs !== [] ? ': «' . implode('», «', array_slice($qs, 0, 6)) . '»' : '');
            if (($c['lectura'] ?? '') !== '') {
                $lines[] = '  ' . trim((string) $c['lectura']);
            }
        }
    }
    $ideas = is_array($insights['ideas'] ?? null) ? $insights['ideas'] : [];
    if ($ideas !== []) {
        $lines[] = '';
        $lines[] = 'CONTENIDO NUEVO (demanda sin página fuerte)';
        foreach ($ideas as $idea) {
            if (!is_array($idea)) {
                continue;
            }
            $lines[] = '- ' . ($idea['titulo'] ?? '')
                . (($idea['keyword'] ?? '') !== '' ? ' · keyword «' . $idea['keyword'] . '»' : '');
            if (($idea['porque'] ?? '') !== '') {
                $lines[] = '  ' . trim((string) $idea['porque']);
            }
        }
    }
    return $lines === [] ? 'Keywords IA sin acciones útiles.' : implode("\n", $lines);
}

if (defined('ERS_LIBRARY')) {
    return;
}

$rawConfig = gscReadJson($configFile, []);
$config = gscNormalizeConfig($rawConfig);
$rawHosts = is_array($rawConfig['hosts'] ?? null) ? $rawConfig['hosts'] : null;
if ($rawHosts === null || ($rawConfig['hosts'] ?? null) !== $config['hosts']) {
    // Solo invalida la caché del host cuya firma operativa cambió (sitemap/pages).
    // reportLang / ga4Property no tocan métricas y no deben borrar la cartera.
    if (is_array($rawHosts)) {
        foreach ($config['hosts'] as $cfgHost => $entry) {
            $prev = $rawHosts[$cfgHost] ?? null;
            if (!is_array($prev) || gscHostOpsSig($prev) !== gscHostOpsSig($entry)) {
                @unlink(gscHostCacheFile($dataDir, $cfgHost));
            }
        }
        foreach ($rawHosts as $oldHost => $_) {
            if (!isset($config['hosts'][$oldHost])) {
                @unlink(gscHostCacheFile($dataDir, (string) $oldHost));
            }
        }
    }
    gscWriteJson($configFile, $config);
}

$serviceAccount = gscLoadServiceAccount($dataDir, $keyFilePreferred);
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($action === '' || $action === 'sites' || $action === 'status')) {
    $sites = [];
    $sitesError = '';
    if ($serviceAccount !== []) {
        try {
            $token = gscAccessToken($serviceAccount, $tokenFile);
            $sites = array_values(array_filter(array_map(
                static fn ($e) => [
                    'property' => (string) ($e['siteUrl'] ?? ''),
                    'host' => gscHost((string) ($e['siteUrl'] ?? '')),
                    'permission' => (string) ($e['permissionLevel'] ?? ''),
                ],
                gscListSites($token)
            ), static fn ($e) => $e['property'] !== '' && $e['host'] !== 'monostudio.cl'));
        } catch (Throwable $e) {
            $sitesError = $e->getMessage();
        }
    }

    gscJson([
        'connected' => $serviceAccount !== [],
        'version' => GSC_VERSION,
        'serviceEmail' => (string) ($serviceAccount['client_email'] ?? ''),
        'hosts' => array_keys($config['hosts']),
        'properties' => $sites,
        'error' => $sitesError,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'config') {
    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        gscJson(['error' => 'JSON inválido'], 400);
    }

    $host = gscSanitizeHost((string) ($input['host'] ?? ''));
    if ($host === '') {
        gscJson(['error' => 'Indica un dominio válido'], 400);
    }

    $prev = is_array($config['hosts'][$host] ?? null) ? $config['hosts'][$host] : [];
    $next = gscHostEntry([
        'sitemapUrl' => (string) ($input['sitemapUrl'] ?? ($prev['sitemapUrl'] ?? '')),
        'pages' => is_array($input['pages'] ?? null) ? $input['pages'] : ($prev['pages'] ?? []),
        'reportLang' => array_key_exists('reportLang', $input)
            ? (string) $input['reportLang']
            : (string) ($prev['reportLang'] ?? 'es'),
        'ga4Property' => array_key_exists('ga4Property', $input)
            ? (string) $input['ga4Property']
            : (string) ($prev['ga4Property'] ?? ''),
        'placeId' => array_key_exists('placeId', $input)
            ? (string) $input['placeId']
            : (string) ($prev['placeId'] ?? ''),
        'placeQuery' => array_key_exists('placeQuery', $input)
            ? (string) $input['placeQuery']
            : (string) ($prev['placeQuery'] ?? ''),
        'seoKeyword' => array_key_exists('seoKeyword', $input)
            ? (string) $input['seoKeyword']
            : (string) ($prev['seoKeyword'] ?? ''),
        'locationCode' => array_key_exists('locationCode', $input)
            ? (int) $input['locationCode']
            : (int) ($prev['locationCode'] ?? 0),
        'locationName' => array_key_exists('locationName', $input)
            ? (string) $input['locationName']
            : (string) ($prev['locationName'] ?? ''),
        'singlePage' => array_key_exists('singlePage', $input)
            ? (!empty($input['singlePage']) && $input['singlePage'] !== 'false' && $input['singlePage'] !== '0')
            : !empty($prev['singlePage']),
    ]);
    $config['hosts'][$host] = $next;

    if (!gscWriteJson($configFile, $config)) {
        gscJson(['error' => 'No se pudo guardar la configuración'], 500);
    }

    if (gscHostOpsSig($prev) !== gscHostOpsSig($next)) {
        @unlink(gscHostCacheFile($dataDir, $host));
    }
    gscJson(['ok' => true, 'host' => $host] + $config['hosts'][$host]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'index') {
    if ($serviceAccount === []) {
        gscJson([
            'error' => 'No hay cuenta de servicio. Sube el JSON a ers/data/gsc-service-account.json.',
        ], 400);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        gscJson(['error' => 'JSON inválido'], 400);
    }

    $host = gscSanitizeHost((string) ($input['host'] ?? ''));
    if ($host === '') {
        gscJson(['error' => 'Indica el dominio del cliente'], 400);
    }

    $cacheFile = gscHostCacheFile($dataDir, $host);
    $cached = gscReadJson($cacheFile, []);

    $requested = [];
    if (is_array($input['urls'] ?? null)) {
        $requested = $input['urls'];
    } elseif (isset($input['url'])) {
        $requested = [$input['url']];
    }
    $requested = array_values(array_filter(array_map(
        static fn ($u) => is_string($u) ? trim($u) : '',
        $requested
    )));

    if ($requested === []) {
        $requested = gscPendingIndexUrls($cached);
    }
    if ($requested === []) {
        gscJson(['error' => 'No hay páginas pendientes. Abre el sitio en SEO primero.'], 400);
    }

    $urls = [];
    foreach ($requested as $url) {
        if (!gscUrlBelongsToHost($url, $host)) {
            gscJson(['error' => 'La URL no pertenece a ' . $host], 400);
        }
        if (!in_array($url, $urls, true)) {
            $urls[] = $url;
        }
        if (count($urls) >= GSC_MAX_INDEX_URLS) {
            break;
        }
    }

    try {
        $token = gscAccessToken($serviceAccount, $tokenFile);
        $sites = [];
        try {
            $sites = gscListSites($token);
        } catch (Throwable $e) {
            // gscResolveProperty prueba candidatos aunque list sites falle.
        }

        $seedUrl = 'https://' . $host . '/';
        $resolved = gscResolveProperty($token, $seedUrl, $sites);
        $property = (string) ($resolved['property'] ?? '');
        if ($property === '') {
            gscJson([
                'error' => (string) ($resolved['error'] ?? 'Search Console no ve este dominio.'),
            ], 400);
        }

        $override = is_array($config['hosts'][$host] ?? null) ? $config['hosts'][$host] : [];
        $sitemapUrl = gscSanitizeSitemapUrl((string) ($override['sitemapUrl'] ?? ''));
        if ($sitemapUrl === '') {
            $sitemapUrl = gscSanitizeSitemapUrl((string) ($cached['diagnostics']['sitemapUrl'] ?? ''));
        }
        if ($sitemapUrl === '') {
            try {
                foreach (gscListSitemaps($token, $property) as $item) {
                    $candidate = gscSanitizeSitemapUrl((string) ($item['path'] ?? ''));
                    if ($candidate !== '' && gscHost($candidate) === $host) {
                        $sitemapUrl = $candidate;
                        break;
                    }
                }
            } catch (Throwable $e) {
                // Sin sitemap igual inspeccionamos: el operador ve el estado real.
            }
        }

        $lastSubmit = (int) ($cached['diagnostics']['lastSitemapSubmitAt'] ?? 0);
        $sameFeed = (string) ($cached['diagnostics']['lastSitemapSubmitted'] ?? '') === $sitemapUrl;
        $sitemapOk = false;
        $sitemapSkipped = false;
        $sitemapError = '';

        if ($sitemapUrl === '') {
            $sitemapError = 'No hay sitemap conocido para reenviar.';
        } elseif ($sameFeed && $lastSubmit > time() - GSC_SITEMAP_SUBMIT_TTL) {
            $sitemapOk = true;
            $sitemapSkipped = true;
        } else {
            $put = gscSubmitSitemap($token, $property, $sitemapUrl);
            $sitemapOk = $put['ok'];
            $sitemapError = $put['error'];
        }

        $jobs = [];
        foreach ($urls as $idx => $url) {
            $jobs[$idx] = gscInspectJob($token, $property, $url);
        }

        $now = time();
        $results = [];
        $indexed = 0;
        foreach (gscMultiFetch($jobs) as $idx => $res) {
            $url = $urls[$idx];
            if ($res['ok']) {
                $index = $res['data']['inspectionResult']['indexStatusResult'] ?? [];
                $status = gscIndexLabel(is_array($index) ? $index : []);
            } else {
                $msg = gscJobError($res, 'No se pudo inspeccionar la URL');
                if (stripos($msg, 'quota') !== false) {
                    $msg = 'Se acabó la cuota diaria de inspección (2.000/propiedad). Mañana puedes seguir.';
                }
                $status = [
                    'label' => 'Sin inspección',
                    'tone' => 'neutral',
                    'coverage' => $msg,
                    'reason' => $msg,
                    'robots' => '',
                    'fetch' => '',
                    'indexing' => '',
                    'lastCrawl' => '',
                ];
            }
            if (($status['tone'] ?? '') === 'indexed') {
                $indexed++;
            }
            $results[] = [
                'url' => $url,
                'indexStatus' => $status,
                'indexRequest' => [
                    'at' => $now,
                    'sitemap' => $sitemapOk,
                ],
            ];
        }

        $sitemapMeta = [
            'sitemapUrl' => $sitemapUrl,
            'lastSitemapSubmitAt' => $sitemapSkipped ? $lastSubmit : ($sitemapOk ? $now : $lastSubmit),
            'lastSitemapSubmitted' => $sitemapOk ? $sitemapUrl : (string) ($cached['diagnostics']['lastSitemapSubmitted'] ?? ''),
        ];
        $updated = gscApplyIndexToCache($cacheFile, $results, $sitemapMeta);

        $count = count($results);
        if ($indexed === $count) {
            $message = $count === 1 ? 'Google ya la tiene en el índice.' : 'Google ya las tiene en el índice.';
        } elseif ($sitemapOk) {
            $message = $sitemapSkipped
                ? 'Sitemap ya estaba enviado. Estado actualizado; el rastreo lo encola Google.'
                : 'Sitemap reenviado. Google encola el rastreo; no es instantáneo.';
        } elseif ($sitemapError !== '') {
            $message = 'Estado actualizado. Sitemap: ' . $sitemapError;
        } else {
            $message = 'Estado actualizado.';
        }

        gscJson([
            'ok' => true,
            'host' => $host,
            'property' => $property,
            'sitemapUrl' => $sitemapUrl,
            'sitemapSubmitted' => $sitemapOk && !$sitemapSkipped,
            'sitemapSkipped' => $sitemapSkipped,
            'sitemapError' => $sitemapError,
            'message' => $message,
            'results' => $results,
            'inventory' => $updated['inventory'] ?? null,
            'signals' => $updated['signals'] ?? null,
            'pages' => $updated['pages'] ?? null,
        ]);
    } catch (Throwable $e) {
        gscJson(['error' => $e->getMessage()], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($action === 'site' || $action === 'query')) {
    try {
        if ($serviceAccount === []) {
            gscJson([
                'error' => 'No hay cuenta de servicio. Sube el JSON a ers/data/gsc-service-account.json y agrega su email como usuario en Search Console.',
            ], 400);
        }

        @set_time_limit(GSC_TIME_BUDGET + 30);
        $deadline = microtime(true) + GSC_TIME_BUDGET;

        $host = gscSanitizeHost((string) ($_GET['host'] ?? ''));
        if ($host === '' && $config['hosts'] !== []) {
            $host = (string) array_key_first($config['hosts']);
        }
        if ($host === '') {
            gscJson(['error' => 'Indica el dominio del cliente que quieres analizar'], 400);
        }

        $override = is_array($config['hosts'][$host] ?? null) ? $config['hosts'][$host] : [];
        $sitemapUrl = gscSanitizeSitemapUrl((string) ($override['sitemapUrl'] ?? ''));
        $manualPages = gscSanitizePages($override['pages'] ?? []);
        $fallbackSite = 'sc-domain:' . $host;
        $seedUrl = 'https://' . $host . '/';

        $hostCacheFile = gscHostCacheFile($dataDir, $host);
        $pageSig = md5(json_encode([$host, $sitemapUrl, $manualPages, GSC_VERSION], JSON_UNESCAPED_SLASHES));
        $cached = gscReadJson($hostCacheFile, []);
        $fresh = (string) ($_GET['fresh'] ?? '') === '1';
        $cacheTtl = !empty($cached['partial']) ? GSC_PARTIAL_TTL : GSC_CACHE_TTL;
        $fullAt = (int) ($cached['fullFetchedAt'] ?? $cached['fetchedAt'] ?? 0);
        if (
            !$fresh
            && $fullAt > 0
            && empty($cached['error'])
            && (time() - $fullAt) < $cacheTtl
            && ($cached['pageSig'] ?? '') === $pageSig
            && empty($cached['radarRefresh'])
        ) {
            $cached['cached'] = true;
            $cached['fullFetchedAt'] = $fullAt;
            $cached['reportLang'] = gscReportLang((string) ($override['reportLang'] ?? 'es'));
            $cached['ga4Property'] = gscGa4Property((string) ($override['ga4Property'] ?? ''));
            $cached['placeId'] = gscPlaceId((string) ($override['placeId'] ?? ''));
            $cached['placeQuery'] = (string) ($override['placeQuery'] ?? '');
            $cached['seoKeyword'] = ersClip(trim((string) ($override['seoKeyword'] ?? '')), 120);
            $cached['locationCode'] = max(0, (int) ($override['locationCode'] ?? 0));
            $cached['locationName'] = (string) ($override['locationName'] ?? '');
            // Señales locales desde caché GBP (sin red).
            if (function_exists('gscMergeLocalSignals')) {
                $cached['signals'] = gscMergeLocalSignals($dataDir, $host, is_array($cached['signals'] ?? null) ? $cached['signals'] : []);
            }
            gscJson($cached);
        }
        // Radar parcial: sirve la caché si el barrido completo aún está dentro del TTL.
        if (
            !$fresh
            && $fullAt > 0
            && empty($cached['error'])
            && (time() - $fullAt) < $cacheTtl
            && ($cached['pageSig'] ?? '') === $pageSig
            && !empty($cached['radarRefresh'])
        ) {
            $cached['cached'] = true;
            $cached['fullFetchedAt'] = $fullAt;
            $cached['isPartialRadar'] = true;
            $cached['reportLang'] = gscReportLang((string) ($override['reportLang'] ?? 'es'));
            $cached['ga4Property'] = gscGa4Property((string) ($override['ga4Property'] ?? ''));
            $cached['placeId'] = gscPlaceId((string) ($override['placeId'] ?? ''));
            $cached['placeQuery'] = (string) ($override['placeQuery'] ?? '');
            $cached['seoKeyword'] = ersClip(trim((string) ($override['seoKeyword'] ?? '')), 120);
            $cached['locationCode'] = max(0, (int) ($override['locationCode'] ?? 0));
            $cached['locationName'] = (string) ($override['locationName'] ?? '');
            if (function_exists('gscMergeLocalSignals')) {
                $cached['signals'] = gscMergeLocalSignals($dataDir, $host, is_array($cached['signals'] ?? null) ? $cached['signals'] : []);
            }
            gscJson($cached);
        }

        $prevIndexMap = gscReuseIndexMap($cached);
        $cachedProperty = (string) ($cached['diagnostics']['property'] ?? '');

        $token = gscAccessToken($serviceAccount, $tokenFile);
        $sites = [];
        try {
            $sites = gscListSites($token);
        } catch (Throwable $e) {
            // Seguimos: gscResolveProperty prueba candidatos aunque list sites falle.
        }

        $primary = gscResolvePropertyCached($token, $seedUrl, $sites, $cachedProperty);
        $primaryProperty = (string) ($primary['property'] ?? '');
        $sitemapItems = [];
        $sitemapApiError = '';
        if ($primaryProperty !== '') {
            try {
                $sitemapItems = gscListSitemaps($token, $primaryProperty);
            } catch (Throwable $e) {
                $sitemapApiError = $e->getMessage();
            }
        }

        // El sitemap declarado en GSC es más fiable que adivinar /sitemap.xml.
        if ($sitemapUrl === '') {
            foreach ($sitemapItems as $item) {
                $candidate = gscSanitizeSitemapUrl((string) ($item['path'] ?? ''));
                if ($candidate !== '' && gscHost($candidate) === $host) {
                    $sitemapUrl = $candidate;
                    break;
                }
            }
        }

        $sitemapDiscovery = gscDiscoverPagesFromSitemap(
            gscSitemapCandidates($fallbackSite, $manualPages, $sitemapUrl),
            $deadline
        );
        $pages = gscMergePages($manualPages, $sitemapDiscovery['pages']);
        if ($pages === []) {
            $pages = [['url' => $seedUrl, 'label' => 'Home']];
        }

        $resolvedByHost = [$host => $primary];

        $end = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-3 days');
        $start = $end->modify('-27 days');
        $prevEnd = $start->modify('-1 day');
        $prevStart = $prevEnd->modify('-27 days');
        $historyStart = $end->modify('-' . (GSC_HISTORY_DAYS - 1) . ' days');
        $visibleStart = $end->modify('-' . (GSC_TREND_DAYS - 1) . ' days');

        $startIso = $start->format('Y-m-d');
        $endIso = $end->format('Y-m-d');
        $prevStartIso = $prevStart->format('Y-m-d');
        $prevEndIso = $prevEnd->format('Y-m-d');
        $historyStartIso = $historyStart->format('Y-m-d');
        $visibleStartIso = $visibleStart->format('Y-m-d');

        $groups = [];
        $unmatched = [];
        foreach ($pages as $page) {
            $pageHost = gscHost($page['url']);
            if (!array_key_exists($pageHost, $resolvedByHost)) {
                $resolvedByHost[$pageHost] = gscResolvePropertyCached(
                    $token,
                    $page['url'],
                    $sites,
                    $pageHost === $host ? $cachedProperty : ''
                );
            }
            $resolved = $resolvedByHost[$pageHost];
            $property = (string) ($resolved['property'] ?? '');
            if ($property === '') {
                $unmatched[] = [
                    'page' => $page,
                    'error' => (string) ($resolved['error'] ?? 'Sin acceso'),
                ];
                continue;
            }
            $groups[$property][] = $page;
        }

        $nowMap = [];
        $prevMap = [];
        $queriesByPage = [];
        $deviceBucket = [];
        $countryBucket = [];
        $totals = ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0];
        $totalsBefore = ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0];
        $propertyErrors = [];
        $weightNow = 0;
        $weightPrev = 0;
        $dailyBucket = [];
        $partial = false;

        // Métricas + queries page×query + device/country en paralelo.
        foreach ($groups as $property => $groupPages) {
            $jobs = [
                'current' => gscAnalyticsJob($token, $property, $startIso, $endIso, ['dimensions' => ['page']]),
                'previous' => gscAnalyticsJob($token, $property, $prevStartIso, $prevEndIso, ['dimensions' => ['page']]),
                'totalsNow' => gscAnalyticsJob($token, $property, $startIso, $endIso),
                'totalsPrev' => gscAnalyticsJob($token, $property, $prevStartIso, $prevEndIso),
                'daily' => gscAnalyticsJob($token, $property, $historyStartIso, $endIso, [
                    'dimensions' => ['date'],
                    'rowLimit' => GSC_HISTORY_DAYS + 10,
                ]),
                'device' => gscAnalyticsJob($token, $property, $startIso, $endIso, [
                    'dimensions' => ['device'],
                    'rowLimit' => 10,
                ]),
                'country' => gscAnalyticsJob($token, $property, $startIso, $endIso, [
                    'dimensions' => ['country'],
                    'rowLimit' => 15,
                ]),
            ];
            if (gscTimeLeft($deadline) > 10) {
                $jobs['pageQuery'] = gscAnalyticsJob($token, $property, $startIso, $endIso, [
                    'dimensions' => ['page', 'query'],
                    'rowLimit' => 5000,
                ]);
            } else {
                $partial = true;
            }

            $res = gscMultiFetch($jobs);

            if (!$res['current']['ok']) {
                $propertyErrors[$property] = gscJobError($res['current'], 'Error al consultar Search Console');
                continue;
            }

            $nowMap += gscIndexRows(is_array($res['current']['data']) ? $res['current']['data'] : []);
            if ($res['previous']['ok'] && is_array($res['previous']['data'])) {
                $prevMap += gscIndexRows($res['previous']['data']);
            }
            if (($res['pageQuery']['ok'] ?? false) && is_array($res['pageQuery']['data'] ?? null)) {
                foreach (gscQueriesByPage($res['pageQuery']['data']) as $urlKey => $rows) {
                    $queriesByPage[$urlKey] = $rows;
                }
            }
            if (($res['device']['ok'] ?? false) && is_array($res['device']['data'] ?? null)) {
                foreach ($res['device']['data']['rows'] ?? [] as $row) {
                    $name = strtolower((string) ($row['keys'][0] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    if (!isset($deviceBucket[$name])) {
                        $deviceBucket[$name] = ['name' => $name, 'clicks' => 0, 'impressions' => 0];
                    }
                    $deviceBucket[$name]['clicks'] += (int) round((float) ($row['clicks'] ?? 0));
                    $deviceBucket[$name]['impressions'] += (int) round((float) ($row['impressions'] ?? 0));
                }
            }
            if (($res['country']['ok'] ?? false) && is_array($res['country']['data'] ?? null)) {
                foreach ($res['country']['data']['rows'] ?? [] as $row) {
                    $code = strtoupper((string) ($row['keys'][0] ?? ''));
                    if ($code === '') {
                        continue;
                    }
                    if (!isset($countryBucket[$code])) {
                        $countryBucket[$code] = ['code' => $code, 'clicks' => 0, 'impressions' => 0];
                    }
                    $countryBucket[$code]['clicks'] += (int) round((float) ($row['clicks'] ?? 0));
                    $countryBucket[$code]['impressions'] += (int) round((float) ($row['impressions'] ?? 0));
                }
            }

            if ($res['daily']['ok']) {
                $dailyRowsRaw = [];
                foreach ($res['daily']['data']['rows'] ?? [] as $row) {
                    $date = (string) ($row['keys'][0] ?? '');
                    if ($date !== '') {
                        $dailyRowsRaw[] = ['date' => $date] + gscMetricRow($row);
                    }
                }
                gscMergeDailyBucket($dailyBucket, $dailyRowsRaw);
            }

            $tNow = gscMetricRow($res['totalsNow']['data']['rows'][0] ?? null);
            $tPrev = gscMetricRow($res['totalsPrev']['data']['rows'][0] ?? null);
            $totals['clicks'] += $tNow['clicks'];
            $totals['impressions'] += $tNow['impressions'];
            $totalsBefore['clicks'] += $tPrev['clicks'];
            $totalsBefore['impressions'] += $tPrev['impressions'];
            if ($tNow['impressions'] > 0) {
                $totals['position'] += $tNow['position'] * $tNow['impressions'];
                $weightNow += $tNow['impressions'];
            }
            if ($tPrev['impressions'] > 0) {
                $totalsBefore['position'] += $tPrev['position'] * $tPrev['impressions'];
                $weightPrev += $tPrev['impressions'];
            }
        }

        $devices = array_values($deviceBucket);
        usort($devices, static fn ($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['impressions'] <=> $a['impressions']));
        $countries = array_values($countryBucket);
        usort($countries, static fn ($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['impressions'] <=> $a['impressions']));
        $countries = array_slice($countries, 0, 8);

        // URLs con tráfico en GSC que el sitemap no listó: no se pierden.
        $knownKeys = [];
        foreach ($pages as $page) {
            $knownKeys[gscPageKey((string) ($page['url'] ?? ''))] = true;
        }
        $trafficPages = [];
        foreach ($nowMap as $urlKey => $row) {
            $url = (string) ($row['keys'][0] ?? $urlKey);
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                continue;
            }
            if (!gscUrlBelongsToHost($url, $host)) {
                continue;
            }
            $key = gscPageKey($url);
            if (isset($knownKeys[$key])) {
                continue;
            }
            $trafficPages[] = [
                'url' => $url,
                'label' => '',
                '_impr' => (int) round((float) ($row['impressions'] ?? 0)),
            ];
        }
        usort($trafficPages, static fn ($a, $b) => ($b['_impr'] <=> $a['_impr']));
        $room = max(0, GSC_MAX_SITEMAP_URLS - count($pages));
        $fromTraffic = 0;
        foreach (array_slice($trafficPages, 0, $room) as $extra) {
            unset($extra['_impr']);
            $pages[] = $extra;
            $knownKeys[gscPageKey($extra['url'])] = true;
            $fromTraffic++;
            if ($primaryProperty !== '') {
                $groups[$primaryProperty][] = $extra;
            }
        }

        $totals['ctr'] = $totals['impressions'] > 0 ? $totals['clicks'] / $totals['impressions'] : 0;
        $totalsBefore['ctr'] = $totalsBefore['impressions'] > 0 ? $totalsBefore['clicks'] / $totalsBefore['impressions'] : 0;
        $totals['position'] = $weightNow > 0 ? $totals['position'] / $weightNow : 0;
        $totalsBefore['position'] = $weightPrev > 0 ? $totalsBefore['position'] / $weightPrev : 0;

        $pageRows = [];
        $seen = [];
        foreach ($pages as $page) {
            $key = rtrim($page['url'], '/');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $pageHost = gscHost($page['url']);
            $property = (string) ($resolvedByHost[$pageHost]['property'] ?? $primaryProperty);
            $error = null;
            foreach ($unmatched as $miss) {
                if ($miss['page']['url'] === $page['url']) {
                    $error = $miss['error'];
                    break;
                }
            }
            if ($error === null && $property !== '' && isset($propertyErrors[$property])) {
                $error = $propertyErrors[$property];
            }
            $now = gscMetricRow($nowMap[$page['url']] ?? $nowMap[$key] ?? null);
            $prev = gscMetricRow($prevMap[$page['url']] ?? $prevMap[$key] ?? null);
            $delta = gscDelta($now, $prev);
            $queries = $queriesByPage[$page['url']] ?? $queriesByPage[$key] ?? [];
            $reused = $prevIndexMap[$page['url']] ?? null;
            $pageRows[] = [
                'url' => $page['url'],
                'label' => $page['label'] !== '' ? $page['label'] : $page['url'],
                'property' => $property,
                'error' => $error,
                'current' => $now,
                'previous' => $prev,
                'delta' => $delta,
                'queries' => $queries,
                'lastmod' => (string) ($page['lastmod'] ?? ''),
                'indexStatus' => is_array($reused) ? ($reused['indexStatus'] ?? null) : null,
                'indexRequest' => is_array($reused) ? ($reused['indexRequest'] ?? null) : null,
                'thermometer' => gscThermometer($now, $delta, (float) $totals['ctr']),
            ];
        }

        usort($pageRows, static fn ($a, $b) => (($b['current']['impressions'] ?? 0) <=> ($a['current']['impressions'] ?? 0)) ?: (($b['current']['clicks'] ?? 0) <=> ($a['current']['clicks'] ?? 0)));

        $enrichable = [];
        foreach ($pageRows as $idx => $row) {
            if (($row['error'] ?? null) === null && ($row['property'] ?? '') !== '') {
                $enrichable[] = $idx;
            }
        }

        // Inspección solo de URLs sin indexStatus fresco (<24h).
        if (gscTimeLeft($deadline) > 10) {
            $inspectJobs = [];
            foreach ($enrichable as $idx) {
                if (count($inspectJobs) >= GSC_MAX_URL_INSPECTIONS) {
                    break;
                }
                if (is_array($pageRows[$idx]['indexStatus'] ?? null) && ($pageRows[$idx]['indexStatus']['tone'] ?? '') !== '') {
                    continue;
                }
                $inspectJobs[$idx] = gscInspectJob(
                    $token,
                    (string) $pageRows[$idx]['property'],
                    (string) $pageRows[$idx]['url']
                );
            }

            if ($inspectJobs !== []) {
                foreach (gscMultiFetch($inspectJobs) as $idx => $res) {
                    if ($res['ok']) {
                        $index = $res['data']['inspectionResult']['indexStatusResult'] ?? [];
                        $pageRows[$idx]['indexStatus'] = gscIndexLabel(is_array($index) ? $index : []);
                        continue;
                    }
                    $pageRows[$idx]['indexStatus'] = [
                        'label' => 'Sin inspección',
                        'tone' => 'neutral',
                        'coverage' => gscJobError($res, 'No se pudo inspeccionar la URL'),
                        'reason' => gscJobError($res, 'No se pudo inspeccionar la URL'),
                        'robots' => '',
                        'fetch' => '',
                        'indexing' => '',
                        'lastCrawl' => '',
                    ];
                }
            }
        } else {
            $partial = true;
        }

        ksort($dailyBucket);
        $dailyRows = array_values(array_map(static function (array $row): array {
            if (($row['impressions'] ?? 0) > 0) {
                $row['ctr'] = $row['clicks'] / $row['impressions'];
                $row['position'] = $row['position'] / $row['impressions'];
            } else {
                $row['ctr'] = 0;
                $row['position'] = 0;
            }
            return $row;
        }, $dailyBucket));

        $periods = gscBuildPeriods($dailyRows, $end);
        foreach ($periods as &$period) {
            if (($period['id'] ?? '') === '28d') {
                $period['totals'] = $totals;
                $period['previous'] = $totalsBefore;
                $period['delta'] = gscDelta($totals, $totalsBefore);
                $period['range'] = ['start' => $startIso, 'end' => $endIso];
            }
        }
        unset($period);
        $periods = array_values(array_filter(
            $periods,
            static function (array $period): bool {
                if (($period['id'] ?? '') === '28d') {
                    return true;
                }
                return ((int) ($period['totals']['impressions'] ?? 0) > 0)
                    || ((int) ($period['previous']['impressions'] ?? 0) > 0);
            }
        ));

        $dailyVisible = gscDailyInRange($dailyRows, $visibleStartIso, $endIso);
        $inventory = gscBuildInventory($pageRows);
        $signals = gscBuildSignals($pageRows);
        // Refresco silencioso de GBP si hay placeId (respeta TTL).
        if (gscPlaceId((string) ($override['placeId'] ?? '')) !== '') {
            try {
                if (!function_exists('gbpEnsure')) {
                    require_once __DIR__ . '/gbp.php';
                }
                gbpEnsure($dataDir, $host, false);
            } catch (Throwable) {
            }
        }
        $signals = gscMergeLocalSignals($dataDir, $host, $signals);
        $trend = [
            'weekdays' => gscAggregateWeekdays($dailyVisible),
            'months' => gscAggregateMonths($dailyVisible),
        ];

        $diagnostics = [
            'property' => $primaryProperty,
            'sitemapSource' => $sitemapDiscovery['source'] ?? '',
            'sitemapUrl' => $sitemapUrl,
            'sitemapError' => $sitemapDiscovery['error'] ?? '',
            'sitemapApiError' => $sitemapApiError,
            'sitemapItems' => array_map(static fn ($item) => [
                'path' => (string) ($item['path'] ?? ''),
                'lastSubmitted' => (string) ($item['lastSubmitted'] ?? ''),
                'isPending' => (bool) ($item['isPending'] ?? false),
                'warnings' => (int) ($item['warnings'] ?? 0),
                'errors' => (int) ($item['errors'] ?? 0),
            ], $sitemapItems),
            'properties' => array_values(array_map(static fn ($e) => [
                'property' => (string) ($e['siteUrl'] ?? ''),
                'permission' => (string) ($e['permissionLevel'] ?? ''),
            ], $sites)),
            'fromSitemap' => count($sitemapDiscovery['pages'] ?? []),
            'fromManual' => count($manualPages),
            'fromTraffic' => $fromTraffic,
        ];

        // Sin propiedad accesible no hay métricas: devolvemos el motivo, no una tabla vacía.
        if ($groups === [] && $unmatched !== []) {
            gscJson([
                'connected' => true,
                'host' => $host,
                'error' => $unmatched[0]['error'],
                'diagnostics' => $diagnostics,
                'pages' => [],
                'signals' => [],
                'inventory' => gscBuildInventory([]),
            ], 200);
        }

        $nowStamp = time();
        $payload = [
            'connected' => true,
            'cached' => false,
            'fetchedAt' => $nowStamp,
            'fullFetchedAt' => $nowStamp,
            'radarRefresh' => false,
            'radarRefreshedAt' => (int) ($cached['radarRefreshedAt'] ?? 0),
            'pageSig' => $pageSig,
            'host' => $host,
            'version' => GSC_VERSION,
            'partial' => $partial,
            'elapsed' => round(GSC_TIME_BUDGET - gscTimeLeft($deadline), 1),
            'range' => ['start' => $startIso, 'end' => $endIso],
            'totals' => $totals,
            'totalsDelta' => gscDelta($totals, $totalsBefore),
            'periods' => $periods,
            'analysis' => gscBuildAnalysis($periods, $inventory, $pageRows, $trend),
            'daily' => array_map(static fn ($row) => [
                'date' => $row['date'],
                'clicks' => (int) $row['clicks'],
                'impressions' => (int) $row['impressions'],
            ], $dailyVisible),
            'trend' => $trend,
            'devices' => $devices,
            'countries' => $countries,
            'inventory' => $inventory,
            'signals' => $signals,
            'diagnostics' => $diagnostics,
            'pages' => $pageRows,
            'reportLang' => gscReportLang((string) ($override['reportLang'] ?? 'es')),
            'ga4Property' => gscGa4Property((string) ($override['ga4Property'] ?? '')),
            'placeId' => gscPlaceId((string) ($override['placeId'] ?? '')),
            'placeQuery' => (string) ($override['placeQuery'] ?? ''),
            'seoKeyword' => ersClip(trim((string) ($override['seoKeyword'] ?? '')), 120),
            'locationCode' => max(0, (int) ($override['locationCode'] ?? 0)),
            'locationName' => (string) ($override['locationName'] ?? ''),
        ];
        gscWriteJson($hostCacheFile, $payload);
        gscJson($payload);
    } catch (Throwable $e) {
        gscJson(['error' => $e->getMessage()], 500);
    }
}

if ($action === 'keywords' || $action === 'keywords-ai') {
    try {
        if ($serviceAccount === []) {
            gscJson(['error' => 'No hay cuenta de servicio. Sube el JSON a ers/data/gsc-service-account.json.'], 400);
        }

        $isAi = $action === 'keywords-ai';
        if ($isAi && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            gscJson(['error' => 'Método no permitido'], 405);
        }
        $input = $isAi ? json_decode((string) file_get_contents('php://input'), true) : $_GET;
        $input = is_array($input) ? $input : [];

        $kwHost = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($kwHost === '') {
            gscJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $fresh = in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;

        @set_time_limit(($isAi ? GSC_KW_AI_TIMEOUT : GSC_TIME_BUDGET) + 20);

        $kwFile = gscKeywordCacheFile($dataDir, $kwHost);
        $kw = gscReadJson($kwFile, []);
        $kwValid = isset($kw['fetchedAt'])
            && ($kw['version'] ?? '') === GSC_VERSION
            && ($kw['kwVersion'] ?? '') === GSC_KW_VERSION;

        // La IA analiza lo que el operador ve en pantalla, aunque la caché esté vieja:
        // refrescar GSC + Gemini en la misma request se come el límite de 60s del proxy.
        $needsFetch = $isAi
            ? !$kwValid
            : ($fresh || !$kwValid || (time() - (int) $kw['fetchedAt']) >= GSC_CACHE_TTL);

        if ($needsFetch) {
            $token = gscAccessToken($serviceAccount, $tokenFile);
            $sites = [];
            try {
                $sites = gscListSites($token);
            } catch (Throwable $e) {
                // gscResolveProperty prueba candidatos aunque list sites falle.
            }
            $siteCache = gscReadJson(gscHostCacheFile($dataDir, $kwHost), []);
            $resolved = gscResolvePropertyCached(
                $token,
                'https://' . $kwHost . '/',
                $sites,
                (string) ($siteCache['diagnostics']['property'] ?? $kw['property'] ?? '')
            );
            $property = (string) ($resolved['property'] ?? '');
            if ($property === '') {
                gscJson(['error' => (string) ($resolved['error'] ?? 'Search Console no ve este dominio.')], 400);
            }
            $kw = gscFetchKeywords($token, $property, $kwHost);
            gscWriteJson($kwFile, $kw);
            $kw['cached'] = false;
        } else {
            $kw['cached'] = true;
        }

        if (!$isAi) {
            $kw['ai'] = gscKeywordAiFor($dataDir, $kwHost, (int) $kw['fetchedAt']);
            gscJson($kw);
        }

        $pack = gscEnsureKeywordsAi($dataDir, $kwHost, $fresh);
        if (($pack['ai'] ?? null) === null) {
            throw new RuntimeException('No hay queries suficientes para analizar con IA.');
        }
        gscJson(['ok' => true, 'host' => $kwHost, 'ai' => $pack['ai']]);
    } catch (Throwable $e) {
        gscJson(['error' => $e->getMessage()], 500);
    }
}

gscJson(['error' => 'Método no permitido'], 405);
