<?php
/**
 * Auditoría SEO integral → prompt maestro para Cursor.
 *
 * GET  action=status&host=     → progreso DOM + repo + análisis cacheado
 * POST action=dom-batch        → scrape HTML de un lote de URLs del inventario
 * POST action=repo-scan        → lee tree + archivos SEO de un repo GitHub privado
 * POST action=cursor-audit     → plan integral de crecimiento (hallazgos + keywords IA + prompt Cursor)
 * POST action=radiografia      → radiografía forense 7d (métricas×device + git SEO + narrativa)
 * POST action=mark-applied     → check “Hecho” en un cambio del plan
 * POST action=unmark-applied   → quitar el check
 * POST action=verify-applied   → releer HTML y pasar a verified lo que ya no detecta el motor
 * POST action=refresh-context  → refresca GA4/PSI/Repo HEAD + reconstruye dossier
 *
 * Credenciales GitHub: data/github.json → { "token": "ghp_..." }
 */

declare(strict_types=1);

if (!defined('ERS_LIBRARY')) {
    define('ERS_LIBRARY', true);
}

$seoAuditStandalone = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__);
require_once __DIR__ . '/gsc.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/dossier.php';
require_once __DIR__ . '/findings.php';
require_once __DIR__ . '/radiografia.php';
require_once dirname(__DIR__) . '/services/DataForSeoService.php';

const SEO_AUDIT_DOM_BATCH = 18;
const SEO_AUDIT_DOM_BUDGET = 42;
const SEO_AUDIT_DOM_TTL = 604800; // 7 días: re-scrape si el HTML cambió de firma
const SEO_AUDIT_REPO_TTL = 21600; // 6 h
const SEO_AUDIT_REPO_BYTES = 110000;
// Deja margen antes del corte del proxy (~60 s) para ensamblar y guardar el plan.
const SEO_AUDIT_AI_BUDGET = 45;
const SEO_AUDIT_VERSION = '2026.12.20-golden-info';
const SEO_AUDIT_PLAN_SCHEMA = '2026.12.20-golden-info';

if ($seoAuditStandalone) {
    header('X-Content-Type-Options: nosniff');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

$dataDir = ersDataDir();

function seoAuditJson(array $payload, int $code = 200): void
{
    gscJson($payload, $code);
}

function seoAuditDomFile(string $dataDir, string $host): string
{
    return $dataDir . '/seo-dom-' . md5($host) . '.json';
}

function seoAuditRepoFile(string $dataDir, string $host): string
{
    return $dataDir . '/seo-repo-' . md5($host) . '.json';
}

function seoAuditNormalizeFocus(string $raw): string
{
    $v = strtolower(trim($raw));
    return in_array($v, ['seo', 'cro', 'integral'], true) ? $v : 'integral';
}

function seoAuditCursorFile(string $dataDir, string $host, string $focus = 'integral'): string
{
    $focus = seoAuditNormalizeFocus($focus);
    $suffix = $focus === 'integral' ? '' : '-' . $focus;
    return $dataDir . '/seo-cursor-' . md5($host) . $suffix . '.json';
}

function seoAuditAppliedFile(string $dataDir, string $host): string
{
    return $dataDir . '/seo-applied-' . md5($host) . '.json';
}

/** Clave estable de un cambio: findingId si hay, si no hash de titulo|archivo|url. */
function seoAuditCambioKey(array $c): string
{
    $fid = trim((string) ($c['findingId'] ?? ''));
    if ($fid !== '') {
        return ersClip($fid, 200);
    }
    $blob = strtolower(
        trim((string) ($c['titulo'] ?? '')) . '|'
        . trim((string) ($c['archivo'] ?? '')) . '|'
        . trim((string) ($c['url'] ?? ''))
    );
    return md5($blob);
}

function seoAuditReadApplied(string $dataDir, string $host): array
{
    $data = gscReadJson(seoAuditAppliedFile($dataDir, $host), []);
    $items = [];
    $seen = [];
    foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = ersClip(trim((string) ($row['id'] ?? '')), 200);
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $status = (string) ($row['status'] ?? 'applied');
        if (!in_array($status, ['applied', 'verified', 'dismissed'], true)) {
            $status = 'applied';
        }
        $seen[$id] = true;
        $items[] = [
            'id' => $id,
            'findingId' => ersClip(trim((string) ($row['findingId'] ?? '')), 200),
            'titulo' => ersClip(trim((string) ($row['titulo'] ?? '')), 160),
            'archivo' => ersClip(trim((string) ($row['archivo'] ?? '')), 260),
            'url' => ersClip(trim((string) ($row['url'] ?? '')), 500),
            'status' => $status,
            'appliedAt' => (int) ($row['appliedAt'] ?? 0),
            'verifiedAt' => (int) ($row['verifiedAt'] ?? 0),
            'commitSha' => ersClip(trim((string) ($row['commitSha'] ?? '')), 64),
        ];
    }
    return ['host' => $host, 'items' => $items];
}

function seoAuditWriteApplied(string $dataDir, string $host, array $items): array
{
    $payload = [
        'host' => $host,
        'items' => array_values(array_slice($items, -200)),
        'updatedAt' => time(),
    ];
    gscWriteJson(seoAuditAppliedFile($dataDir, $host), $payload);
    return $payload;
}

/** Mapas rápidos: por id de cambio y por findingId → status. */
function seoAuditAppliedMaps(string $dataDir, string $host): array
{
    $byId = [];
    $findingStatus = [];
    foreach (seoAuditReadApplied($dataDir, $host)['items'] as $item) {
        $byId[$item['id']] = $item;
        if (!in_array($item['status'], ['applied', 'verified'], true)) {
            continue;
        }
        $findingStatus[$item['id']] = $item['status'];
        if ($item['findingId'] !== '') {
            $findingStatus[$item['findingId']] = $item['status'];
        }
    }
    return ['byId' => $byId, 'findingStatus' => $findingStatus];
}

/** Quita del prompt los hallazgos ya marcados hechos o verificados. */
function seoAuditFilterFindings(array $findings, string $dataDir, string $host): array
{
    $maps = seoAuditAppliedMaps($dataDir, $host);
    if ($maps['findingStatus'] === []) {
        return $findings;
    }
    $out = [];
    foreach ($findings as $f) {
        if (!is_array($f)) {
            continue;
        }
        $id = (string) ($f['id'] ?? '');
        if ($id !== '' && isset($maps['findingStatus'][$id])) {
            continue;
        }
        $out[] = $f;
    }
    return $out;
}

function seoAuditAnnotateCambios(array $cambios, string $dataDir, string $host): array
{
    $maps = seoAuditAppliedMaps($dataDir, $host);
    $out = [];
    foreach ($cambios as $c) {
        if (!is_array($c)) {
            continue;
        }
        $key = seoAuditCambioKey($c);
        $hit = $maps['byId'][$key] ?? null;
        if ($hit === null) {
            $fid = trim((string) ($c['findingId'] ?? ''));
            if ($fid !== '') {
                $hit = $maps['byId'][$fid] ?? null;
            }
        }
        $c['key'] = $key;
        $c['status'] = is_array($hit) ? (string) ($hit['status'] ?? '') : '';
        $c['appliedAt'] = is_array($hit) ? (int) ($hit['appliedAt'] ?? 0) : 0;
        $c['verifiedAt'] = is_array($hit) ? (int) ($hit['verifiedAt'] ?? 0) : 0;
        $out[] = $c;
    }
    return $out;
}

function seoAuditAppliedBlock(string $dataDir, string $host): string
{
    $items = seoAuditReadApplied($dataDir, $host)['items'];
    $applied = [];
    $verified = [];
    foreach ($items as $item) {
        if ($item['status'] === 'verified') {
            $verified[] = $item;
        } elseif ($item['status'] === 'applied') {
            $applied[] = $item;
        }
    }
    if ($applied === [] && $verified === []) {
        return 'Ninguna mejora marcada como hecha todavía.';
    }
    $lines = [];
    if ($verified !== []) {
        $lines[] = 'Ya verificadas (NO las vuelvas a pedir):';
        foreach (array_slice($verified, -12) as $item) {
            $lines[] = '- ' . $item['titulo']
                . ($item['findingId'] !== '' ? ' [' . $item['findingId'] . ']' : '');
        }
    }
    if ($applied !== []) {
        $lines[] = 'Marcadas hechas, pendientes de verificar en HTML/GSC (NO reimplementar; como máximo una nota de deploy/medición pendiente):';
        foreach (array_slice($applied, -12) as $item) {
            $lines[] = '- ' . $item['titulo'];
        }
    }
    return implode("\n", $lines);
}

/**
 * Mejoras que el motor no puede comprobar solo (Maps, fotos, reseñas, sin URL/archivo).
 * Quedan en “Hecho” hasta confirmación humana; nunca pasan solas a verified.
 */
function seoAuditIsManualOnly(array $item): bool
{
    $blob = strtolower(
        trim((string) ($item['titulo'] ?? '')) . ' '
        . trim((string) ($item['archivo'] ?? '')) . ' '
        . trim((string) ($item['url'] ?? '')) . ' '
        . trim((string) ($item['findingId'] ?? ''))
    );
    foreach ([
        'google business', 'business profile', 'google maps', 'gbp',
        'ficha de google', 'mi negocio', 'fotograf', 'photo', 'reseñ', 'review',
        'maps.google', 'abrir en maps',
    ] as $needle) {
        if ($needle !== '' && str_contains($blob, $needle)) {
            return true;
        }
    }
    return trim((string) ($item['url'] ?? '')) === ''
        && trim((string) ($item['archivo'] ?? '')) === '';
}

/**
 * Deshace “Comprobado” falso: verified sin findingId no debió existir
 * (el detector no tenía evidencia; p. ej. fotos en GBP).
 */
function seoAuditRepairFalseVerified(string $dataDir, string $host): int
{
    $pack = seoAuditReadApplied($dataDir, $host);
    $fixed = 0;
    foreach ($pack['items'] as &$item) {
        if (($item['status'] ?? '') !== 'verified') {
            continue;
        }
        $fid = trim((string) ($item['findingId'] ?? ''));
        if ($fid !== '' && !seoAuditIsManualOnly($item)) {
            continue;
        }
        $item['status'] = 'applied';
        $item['verifiedAt'] = 0;
        $fixed += 1;
    }
    unset($item);
    if ($fixed > 0) {
        seoAuditWriteApplied($dataDir, $host, $pack['items']);
    }
    return $fixed;
}

/**
 * Solo verifica con evidencia: findingId conocido que ya no dispara el detector.
 * Sin findingId → intenta reatachar; si no hay match, sigue en applied (no inventa “comprobado”).
 */
function seoAuditAutoVerify(string $dataDir, string $host, array $currentFindings): int
{
    $present = [];
    foreach ($currentFindings as $f) {
        $id = is_array($f) ? (string) ($f['id'] ?? '') : '';
        if ($id !== '') {
            $present[$id] = true;
        }
    }
    $pack = seoAuditReadApplied($dataDir, $host);
    $verified = 0;
    $dirty = false;
    foreach ($pack['items'] as &$item) {
        if (($item['status'] ?? '') !== 'applied') {
            continue;
        }
        if (seoAuditIsManualOnly($item)) {
            continue;
        }
        $fid = trim((string) ($item['findingId'] ?? ''));
        if ($fid === '') {
            $matched = seoAuditMatchFindingId($item, $currentFindings);
            if ($matched !== '') {
                $item['findingId'] = $matched;
                $item['id'] = seoAuditCambioKey($item);
                $dirty = true;
            }
            // Sin id estable no hay prueba de que el problema desapareció.
            continue;
        }
        if (isset($present[$fid])) {
            continue;
        }
        $item['status'] = 'verified';
        $item['verifiedAt'] = time();
        $verified += 1;
        $dirty = true;
    }
    unset($item);
    if ($dirty) {
        seoAuditWriteApplied($dataDir, $host, $pack['items']);
    }
    return $verified;
}

function seoAuditMatchFindingId(array $c, array $findings): string
{
    $url = trim((string) ($c['url'] ?? ''));
    $path = $url !== '' ? (string) (parse_url($url, PHP_URL_PATH) ?: '/') : '';
    $pathNorm = strtolower(rtrim($path, '/') ?: '/');
    $titulo = strtolower(trim((string) ($c['titulo'] ?? '')));
    $archivo = strtolower(trim((string) ($c['archivo'] ?? '')));
    $best = '';
    $bestScore = 0;
    foreach ($findings as $f) {
        if (!is_array($f)) {
            continue;
        }
        $score = 0;
        $fUrl = (string) ($f['url'] ?? '');
        $fPath = strtolower(rtrim((string) ($f['path'] ?? ''), '/') ?: '/');
        $fTitle = strtolower((string) ($f['lines']['es']['title'] ?? ''));
        $fFile = strtolower((string) ($f['file'] ?? ''));
        $kind = strtolower((string) ($f['kind'] ?? ''));
        if ($url !== '' && $fUrl === $url) {
            $score += 5;
        }
        if ($pathNorm !== '/' && $fPath === $pathNorm) {
            $score += 3;
        }
        if ($titulo !== '' && $fTitle !== '' && (str_contains($titulo, $fTitle) || str_contains($fTitle, $titulo))) {
            $score += 4;
        }
        if ($kind !== '' && $titulo !== '' && str_contains($titulo, $kind)) {
            $score += 2;
        }
        if ($archivo !== '' && $fFile !== '' && ($archivo === $fFile || str_ends_with($archivo, $fFile) || str_ends_with($fFile, $archivo))) {
            $score += 3;
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = (string) ($f['id'] ?? '');
        }
    }
    return $bestScore >= 3 ? $best : '';
}

function seoAuditAttachFindingIds(array $cambios, array $findings): array
{
    $out = [];
    foreach ($cambios as $c) {
        if (!is_array($c)) {
            continue;
        }
        if (trim((string) ($c['findingId'] ?? '')) === '') {
            $c['findingId'] = seoAuditMatchFindingId($c, $findings);
        }
        $c['key'] = seoAuditCambioKey($c);
        $out[] = $c;
    }
    return $out;
}

function seoAuditMarkApplied(string $dataDir, string $host, array $raw, string $commitSha = ''): array
{
    $titulo = ersClip(trim((string) ($raw['titulo'] ?? '')), 160);
    if ($titulo === '') {
        throw new RuntimeException('Falta el título del cambio.');
    }
    $item = [
        'id' => '',
        'findingId' => ersClip(trim((string) ($raw['findingId'] ?? '')), 200),
        'titulo' => $titulo,
        'archivo' => ersClip(trim((string) ($raw['archivo'] ?? '')), 260),
        'url' => ersClip(trim((string) ($raw['url'] ?? '')), 500),
        'status' => 'applied',
        'appliedAt' => time(),
        'verifiedAt' => 0,
        'commitSha' => ersClip($commitSha !== '' ? $commitSha : trim((string) ($raw['commitSha'] ?? '')), 64),
    ];
    if ($item['findingId'] === '') {
        $dossier = dossierRead($dataDir, $host);
        if (!empty($dossier['ok'])) {
            $item['findingId'] = seoAuditMatchFindingId($item, findingsDetect($dossier));
        }
    }
    if (trim((string) ($raw['key'] ?? '')) !== '') {
        $item['id'] = ersClip(trim((string) $raw['key']), 200);
    } else {
        $item['id'] = seoAuditCambioKey($item);
    }
    $pack = seoAuditReadApplied($dataDir, $host);
    $items = [];
    $replaced = false;
    foreach ($pack['items'] as $row) {
        if ($row['id'] === $item['id'] || ($item['findingId'] !== '' && $row['findingId'] === $item['findingId'])) {
            $item['appliedAt'] = (int) ($row['appliedAt'] ?? time()) ?: time();
            $items[] = $item;
            $replaced = true;
            continue;
        }
        $items[] = $row;
    }
    if (!$replaced) {
        $items[] = $item;
    }
    seoAuditWriteApplied($dataDir, $host, $items);
    return ['ok' => true, 'host' => $host, 'item' => $item, 'items' => seoAuditReadApplied($dataDir, $host)['items']];
}

function seoAuditUnmarkApplied(string $dataDir, string $host, string $key): array
{
    $key = ersClip(trim($key), 200);
    if ($key === '') {
        throw new RuntimeException('Falta la clave del cambio.');
    }
    $pack = seoAuditReadApplied($dataDir, $host);
    $items = array_values(array_filter(
        $pack['items'],
        static fn (array $row): bool => $row['id'] !== $key && $row['findingId'] !== $key
    ));
    seoAuditWriteApplied($dataDir, $host, $items);
    return ['ok' => true, 'host' => $host, 'items' => $items];
}

function seoAuditVerifyApplied(string $dataDir, string $host): array
{
    @set_time_limit(55);
    $repaired = seoAuditRepairFalseVerified($dataDir, $host);
    $pack = seoAuditReadApplied($dataDir, $host);
    $pendingBefore = 0;
    $manualBefore = 0;
    $urls = [];
    foreach ($pack['items'] as $item) {
        if (($item['status'] ?? '') !== 'applied') {
            continue;
        }
        $pendingBefore += 1;
        if (seoAuditIsManualOnly($item)) {
            $manualBefore += 1;
            continue;
        }
        $url = trim((string) ($item['url'] ?? ''));
        if ($url !== '' && gscUrlBelongsToHost($url, $host)) {
            $urls[] = $url;
        }
    }
    if ($pendingBefore === 0 && $repaired === 0) {
        return [
            'ok' => true,
            'host' => $host,
            'touched' => 0,
            'autoVerified' => 0,
            'repaired' => 0,
            'verified' => 0,
            'pending' => 0,
            'manual' => 0,
            'items' => $pack['items'],
            'findingCounts' => [],
            'note' => 'No hay mejoras en estado “Hecho” para verificar. Marcá el check primero.',
        ];
    }
    $touched = 0;
    if ($urls !== []) {
        $touch = seoAuditTouchDom($dataDir, $host, array_values(array_unique($urls)));
        $touched = (int) ($touch['touched'] ?? count($urls));
    }
    // HTML nuevo debe invalidar el dossier empaquetado para no leer sellos viejos.
    seoAuditInvalidateDossier($dataDir, $host);
    // Solo relee cachés (HTML tocado arriba). Evita el dossierBuild completo que corta por timeout.
    $dossier = dossierRead($dataDir, $host);
    $findings = !empty($dossier['ok']) ? findingsDetect($dossier) : [];
    $auto = seoAuditAutoVerify($dataDir, $host, $findings);
    $items = seoAuditReadApplied($dataDir, $host)['items'];
    $verified = 0;
    $pending = 0;
    $manual = 0;
    foreach ($items as $item) {
        if ($item['status'] === 'verified') {
            $verified += 1;
        } elseif ($item['status'] === 'applied') {
            $pending += 1;
            if (seoAuditIsManualOnly($item)) {
                $manual += 1;
            }
        }
    }
    $note = '';
    if ($repaired > 0) {
        $note = $repaired === 1
            ? 'Se revirtió 1 “Comprobado” sin evidencia (p. ej. Maps/manual). Quedó en Hecho.'
            : "Se revirtieron {$repaired} “Comprobado” sin evidencia. Quedaron en Hecho.";
    }
    if ($manual > 0 && $auto === 0) {
        $manualNote = $manual === 1
            ? '1 mejora es manual/Maps: el sistema no puede comprobarla solo. Dejala en Hecho o desmarcá el check.'
            : "{$manual} mejoras son manuales/Maps: el sistema no puede comprobarlas solo.";
        $note = $note !== '' ? $note . ' ' . $manualNote : $manualNote;
    }

    return [
        'ok' => true,
        'host' => $host,
        'touched' => $touched,
        'autoVerified' => $auto,
        'repaired' => $repaired,
        'verified' => $verified,
        'pending' => $pending,
        'manual' => $manual,
        'items' => $items,
        'findingCounts' => findingsCounts(seoAuditFilterFindings($findings, $dataDir, $host)),
        'note' => $note,
    ];
}

function seoAuditLoadGithubConfig(): array
{
    $data = gscReadJson(ersDataDir() . '/github.json', []);
    $token = trim((string) ($data['token'] ?? $data['apiKey'] ?? $data['pat'] ?? ''));
    if ($token !== '' && (str_starts_with($token, 'PEGAR') || str_starts_with($token, 'YOUR'))) {
        $token = '';
    }
    return ['token' => $token];
}

/** Limpia basura invisible de pastes (ZWSP, BOM, NBSP, barras unicode, etc.). */
function seoAuditCleanRepoRaw(string $raw): string
{
    $raw = trim($raw);
    // BOM / zero-width / bidi marks
    $raw = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}\x{00AD}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $raw) ?? $raw;
    // NBSP y espacios raros → espacio normal, luego trim
    $raw = preg_replace('/[\x{00A0}\x{202F}\x{2000}-\x{200A}\x{205F}\x{3000}]+/u', ' ', $raw) ?? $raw;
    // Barras que se ven igual a "/" pero rompen el regex ASCII
    $raw = str_replace(
        ["\u{2215}", "\u{2044}", "\u{FF0F}", "\u{29F8}", "\\"],
        ['/', '/', '/', '/', ''],
        $raw
    );
    $raw = trim($raw);
    // Comillas tipográficas / wraps al pegar
    $raw = trim($raw, " \t\n\r\0\x0B\"'`“”‘’");
    return $raw;
}

/** Normaliza owner/repo desde URL o slug. */
function seoAuditParseRepo(string $raw): array
{
    $raw = seoAuditCleanRepoRaw($raw);
    if ($raw === '') {
        return ['owner' => '', 'repo' => '', 'slug' => ''];
    }
    // Acepta URL completa, ssh y slug. Extrae el primer owner/repo razonable.
    // Delimitador ~ (no #): el # dentro de [^?#] rompía el patrón y toda URL fallaba.
    if (preg_match('~(?:github\.com[/:]|git@github\.com:)([^/\s?#]+)/([^/\s?#]+)~i', $raw, $m)
        || preg_match('~^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/?~', $raw, $m)
    ) {
        $owner = $m[1];
        $repo = preg_replace('~\.git$~i', '', $m[2]) ?? $m[2];
        $repo = rtrim($repo, '/');
    } else {
        return ['owner' => '', 'repo' => '', 'slug' => ''];
    }
    $owner = trim($owner);
    $repo = trim($repo);
    if ($owner === '' || $repo === '' || !preg_match('~^[A-Za-z0-9_.-]+$~', $owner) || !preg_match('~^[A-Za-z0-9_.-]+$~', $repo)) {
        return ['owner' => '', 'repo' => '', 'slug' => ''];
    }
    return ['owner' => $owner, 'repo' => $repo, 'slug' => $owner . '/' . $repo];
}

/** Repo de la ficha del cliente (store) para este host. */
function seoAuditRepoFromStore(string $host): string
{
    if ($host === '') {
        return '';
    }
    $store = gscReadJson(ersStorePath(), []);
    foreach ($store['clients'] ?? [] as $client) {
        if (!is_array($client)) {
            continue;
        }
        $clientHost = gscSanitizeHost((string) ($client['siteUrl'] ?? ''));
        if ($clientHost === $host) {
            return seoAuditCleanRepoRaw((string) ($client['githubRepo'] ?? ''));
        }
    }
    return '';
}

/**
 * Elige un repo parseable: request primero, si falla cae a la ficha.
 * Devuelve el slug owner/repo (no la URL cruda) para el resto del flujo.
 */
function seoAuditResolveRepo(string $host, string $repoRaw): string
{
    $candidates = [
        seoAuditCleanRepoRaw($repoRaw),
        seoAuditRepoFromStore($host),
    ];
    foreach ($candidates as $candidate) {
        if ($candidate === '') {
            continue;
        }
        $parsed = seoAuditParseRepo($candidate);
        if ($parsed['slug'] !== '') {
            return $parsed['slug'];
        }
    }
    // Devolver crudo limpio para que el error muestre qué llegó.
    return seoAuditCleanRepoRaw($repoRaw) !== ''
        ? seoAuditCleanRepoRaw($repoRaw)
        : seoAuditRepoFromStore($host);
}

function seoAuditInventoryUrls(array $siteCache, string $host): array
{
    return dossierInventoryUrls(ersDataDir(), $host, $siteCache);
}

/** El scrape vive en el dossier: una sola lectura para informe y auditoría. */
function seoAuditFetchDom(string $url): array
{
    return dossierFetchDom($url);
}
function seoAuditDomCache(string $dataDir, string $host): array
{
    $cache = gscReadJson(seoAuditDomFile($dataDir, $host), []);
    if (($cache['host'] ?? '') !== $host) {
        return [
            'host' => $host,
            'version' => SEO_AUDIT_VERSION,
            'pages' => [],
            'updatedAt' => 0,
        ];
    }
    if (!is_array($cache['pages'] ?? null)) {
        $cache['pages'] = [];
    }
    return $cache;
}

function seoAuditDomProgress(array $domCache, array $urls): array
{
    $pages = $domCache['pages'] ?? [];
    $done = 0;
    $failed = 0;
    $pending = [];
    $now = time();
    foreach ($urls as $url) {
        $row = $pages[$url] ?? null;
        // mainWordCount marca el scrape profundo 2026.11.21; sin eso hay que releer.
        $fresh = is_array($row)
            && array_key_exists('h1Count', $row)
            && array_key_exists('mainWordCount', $row)
            && array_key_exists('schemaGraph', $row)
            && array_key_exists('leadParagraph', $row)
            && (($row['fetchedAt'] ?? 0) > 0)
            && ($now - (int) $row['fetchedAt']) < SEO_AUDIT_DOM_TTL;
        if ($fresh) {
            $done += 1;
            if (empty($row['ok'])) {
                $failed += 1;
            }
        } else {
            $pending[] = $url;
        }
    }
    $total = count($urls);
    return [
        'done' => $done,
        'failed' => $failed,
        'total' => $total,
        'remaining' => count($pending),
        'complete' => $total > 0 && $pending === [],
        'pending' => $pending,
        'pct' => $total > 0 ? (int) round(($done / $total) * 100) : 0,
    ];
}

function seoAuditRunDomBatch(string $dataDir, string $host, int $limit = SEO_AUDIT_DOM_BATCH, bool $fresh = false): array
{
    $site = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    $urls = seoAuditInventoryUrls(($site['host'] ?? '') === $host ? $site : [], $host);
    if ($urls === []) {
        throw new RuntimeException('El inventario del sitio no tiene URLs para scrapear.');
    }

    $cache = seoAuditDomCache($dataDir, $host);
    if ($fresh) {
        // Reinicia el lote: el operador pidió releer el HTML del inventario actual.
        $cache['pages'] = [];
        $cache['updatedAt'] = 0;
    }
    $progress = seoAuditDomProgress($cache, $urls);
    $pending = $progress['pending'];
    $batch = array_slice($pending, 0, max(1, min($limit, SEO_AUDIT_DOM_BATCH)));

    @set_time_limit(SEO_AUDIT_DOM_BUDGET + 20);
    $deadline = microtime(true) + SEO_AUDIT_DOM_BUDGET;
    $scraped = 0;

    foreach ($batch as $url) {
        if (gscTimeLeft($deadline) < 4) {
            break;
        }
        $cache['pages'][$url] = seoAuditFetchDom($url);
        $scraped += 1;
    }

    $cache['host'] = $host;
    $cache['version'] = SEO_AUDIT_VERSION;
    $cache['updatedAt'] = time();
    $cache['inventorySig'] = md5(implode('|', $urls));
    gscWriteJson(seoAuditDomFile($dataDir, $host), $cache);

    $after = seoAuditDomProgress($cache, $urls);
    return [
        'ok' => true,
        'host' => $host,
        'scraped' => $scraped,
        'done' => $after['done'],
        'failed' => $after['failed'],
        'total' => $after['total'],
        'remaining' => $after['remaining'],
        'complete' => $after['complete'],
        'pct' => $after['pct'],
        'partial' => !$after['complete'],
        'updatedAt' => $cache['updatedAt'],
    ];
}

/** Relee solo las URLs del plan anterior. El resto del HTML sigue en caché. */
function seoAuditTouchDom(string $dataDir, string $host, array $urls): array
{
    $cache = seoAuditDomCache($dataDir, $host);
    $pick = [];
    foreach ($urls as $url) {
        $url = trim((string) $url);
        if ($url === '' || !gscUrlBelongsToHost($url, $host)) {
            continue;
        }
        $pick[$url] = true;
        if (count($pick) >= 8) {
            break;
        }
    }
    if ($pick === []) {
        return ['ok' => true, 'host' => $host, 'touched' => 0, 'updatedAt' => (int) ($cache['updatedAt'] ?? 0)];
    }

    @set_time_limit(40);
    $deadline = microtime(true) + 24;
    $n = 0;
    foreach (array_keys($pick) as $url) {
        if (gscTimeLeft($deadline) < 3) {
            break;
        }
        $cache['pages'][$url] = seoAuditFetchDom($url);
        $n += 1;
    }
    $cache['host'] = $host;
    $cache['version'] = SEO_AUDIT_VERSION;
    $cache['updatedAt'] = time();
    gscWriteJson(seoAuditDomFile($dataDir, $host), $cache);

    return [
        'ok' => true,
        'host' => $host,
        'touched' => $n,
        'updatedAt' => $cache['updatedAt'],
    ];
}

function seoAuditGithubHttp(string $method, string $url, string $token, int $timeout = 25): array
{
    $headers = [
        'Accept: application/vnd.github+json',
        'User-Agent: MonoStudio-SeoAudit',
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('GitHub: ' . ($err ?: 'sin respuesta'));
        }
        $data = json_decode($raw, true);
        return ['code' => $code, 'data' => is_array($data) ? $data : null, 'raw' => $raw];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers) . "\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException('GitHub: sin respuesta');
    }
    $data = json_decode($raw, true);
    // Sin curl no hay status confiable; si parsea JSON útil asumimos 200.
    $code = is_array($data) ? 200 : 502;
    return ['code' => $code, 'data' => is_array($data) ? $data : null, 'raw' => $raw];
}

/** SHA del HEAD. Vacío si GitHub no responde: el llamador conserva la caché. */
function seoAuditGithubHead(string $owner, string $repo, string $branch, string $token): string
{
    $branch = trim($branch);
    if ($owner === '' || $repo === '' || $branch === '' || $token === '') {
        return '';
    }
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
        . '/git/ref/heads/' . rawurlencode($branch);
    $res = seoAuditGithubHttp('GET', $url, $token, 15);
    if ($res['code'] >= 400 || !is_array($res['data'])) {
        return '';
    }
    return (string) ($res['data']['object']['sha'] ?? '');
}

/** Rutas tocadas entre dos commits. Sin parches: el contenido se baja aparte. */
function seoAuditGithubChangedPaths(string $owner, string $repo, string $base, string $head, string $token): array
{
    if ($owner === '' || $repo === '' || $base === '' || $head === '' || $base === $head || $token === '') {
        return [];
    }
    $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
        . '/compare/' . rawurlencode($base) . '...' . rawurlencode($head);
    $res = seoAuditGithubHttp('GET', $url, $token, 20);
    if ($res['code'] >= 400 || !is_array($res['data'])) {
        return [];
    }
    $paths = [];
    foreach ($res['data']['files'] ?? [] as $file) {
        if (!is_array($file)) {
            continue;
        }
        $name = str_replace('\\', '/', (string) ($file['filename'] ?? ''));
        if ($name === '' || isset($paths[$name])) {
            continue;
        }
        $paths[$name] = true;
        if (count($paths) >= 40) {
            break;
        }
    }
    return array_keys($paths);
}

function seoAuditIsTextPath(string $path): bool
{
    $lower = strtolower(str_replace('\\', '/', $path));
    if (preg_match('#(^|/)(node_modules|dist|build|\.next|coverage|vendor|\.git)/#', $lower)) {
        return false;
    }
    if (preg_match('#\.(png|jpe?g|gif|webp|avif|ico|svg|woff2?|ttf|eot|mp4|pdf|zip|gz|lock)$#', $lower)) {
        return false;
    }
    return (bool) preg_match('#\.(tsx?|jsx?|vue|svelte|astro|php|html?|css|scss|json|md|txt|xml|toml|ya?ml)$#', $lower);
}

/** Archivos que el plan anterior le pidió a Cursor: hay que releer su contenido actual. */
function seoAuditWantedPaths(string $dataDir, string $host): array
{
    $cursor = gscReadJson(seoAuditCursorFile($dataDir, $host), []);
    $set = [];
    foreach ($cursor['insights']['cambios'] ?? [] as $cambio) {
        if (!is_array($cambio)) {
            continue;
        }
        $file = strtolower(str_replace('\\', '/', trim((string) ($cambio['archivo'] ?? ''))));
        if ($file !== '') {
            $set[$file] = true;
        }
    }
    return $set;
}

function seoAuditPathWanted(string $path, array $wanted): bool
{
    if ($wanted === []) {
        return false;
    }
    $key = strtolower(str_replace('\\', '/', $path));
    if (isset($wanted[$key])) {
        return true;
    }
    foreach ($wanted as $w => $_) {
        if ($w !== '' && (str_ends_with($key, '/' . $w) || str_ends_with($w, '/' . $key))) {
            return true;
        }
    }
    return false;
}

function seoAuditIsSeoPath(string $path): bool
{
    $path = str_replace('\\', '/', $path);
    $base = strtolower(basename($path));
    $lower = strtolower($path);

    if (preg_match('#(^|/)\.(git|github|vscode|idea|husky)/#', $lower)) {
        return false;
    }
    if (preg_match('#(^|/)(node_modules|dist|build|\.next|coverage|vendor)/#', $lower)) {
        return false;
    }

    $exact = [
        'package.json', 'robots.txt', 'sitemap.xml', 'sitemap_index.xml',
        'next.config.js', 'next.config.mjs', 'next.config.ts',
        'nuxt.config.js', 'nuxt.config.ts', 'astro.config.mjs', 'astro.config.ts',
        'vite.config.js', 'vite.config.ts', 'index.html', 'app.html',
        'gatsby-config.js', 'gatsby-config.ts', 'hugo.toml', 'hugo.yaml',
        'vercel.json', 'netlify.toml', '_headers',
    ];
    if (in_array($base, $exact, true)) {
        return true;
    }

    if (preg_match('#(seo|metadata|meta|robots|sitemap|canonical|schema|json-ld|structured)#i', $lower)) {
        return true;
    }
    if (preg_match('#(^|/)(app|src|pages|layouts?|components?)/(layout|root-layout|head|seo|meta)#i', $lower)) {
        return true;
    }
    if (preg_match('#(^|/)(app|src)/.*\.(tsx?|jsx?|vue|svelte|astro)$#i', $lower)
        && preg_match('#(layout|page|head|template|document)#i', $base)) {
        return true;
    }
    return false;
}

function seoAuditScorePath(string $path): int
{
    $lower = strtolower($path);
    $base = strtolower(basename($path));
    $score = 10;
    if (in_array($base, ['package.json', 'robots.txt', 'sitemap.xml'], true)) {
        $score += 40;
    }
    if (preg_match('#next\.config|nuxt\.config|astro\.config#', $lower)) {
        $score += 30;
    }
    if (preg_match('#seo|metadata|meta\.|robots#', $lower)) {
        $score += 25;
    }
    if (preg_match('#layout\.(tsx?|jsx?|vue|astro)$#', $lower)) {
        $score += 20;
    }
    if (preg_match('#(^|/)(app|src)/page\.(tsx?|jsx?)$#', $lower) || $base === 'index.html') {
        $score += 15;
    }
    // Preferir archivos cortos (menos ruido).
    $score -= (int) min(20, strlen($path) / 20);
    return $score;
}

function seoAuditRunRepoScan(string $dataDir, string $host, string $repoRaw, bool $fresh = false): array
{
    $repoRaw = seoAuditResolveRepo($host, $repoRaw);
    $parsed = seoAuditParseRepo($repoRaw);
    if ($parsed['slug'] === '') {
        $hint = $repoRaw === ''
            ? 'No hay repo en la ficha del cliente.'
            : ('Valor recibido: "' . ersClip($repoRaw, 80) . '".');
        throw new RuntimeException('Repo inválido. Usá owner/repo o https://github.com/owner/repo. ' . $hint);
    }

    $cacheFile = seoAuditRepoFile($dataDir, $host);
    $cached = gscReadJson($cacheFile, []);
    $sameRepo = ($cached['host'] ?? '') === $host && ($cached['slug'] ?? '') === $parsed['slug'];
    $previousSha = $sameRepo ? (string) ($cached['commitSha'] ?? '') : '';
    $cacheUsable = $sameRepo
        && ($cached['fetchedAt'] ?? 0) > 0
        && ($cached['version'] ?? '') === SEO_AUDIT_VERSION
        && $previousSha !== '';

    // La caché de 6 h no alcanza: un push nuevo tiene que invalidarla aunque el TTL siga vivo.
    if (!$fresh && $cacheUsable) {
        $cfgEarly = seoAuditLoadGithubConfig();
        $head = '';
        $branch = (string) ($cached['branch'] ?? '');
        if ($cfgEarly['token'] !== '' && $branch !== '') {
            try {
                $head = seoAuditGithubHead($parsed['owner'], $parsed['repo'], $branch, $cfgEarly['token']);
            } catch (Throwable) {
                $head = '';
            }
        }
        $ttlOk = (time() - (int) $cached['fetchedAt']) < SEO_AUDIT_REPO_TTL;
        if (($head !== '' && $head === $previousSha) || ($head === '' && $ttlOk)) {
            $cached['cached'] = true;
            $cached['commitChanged'] = false;
            return $cached;
        }
    }

    $cfg = seoAuditLoadGithubConfig();
    if ($cfg['token'] === '') {
        throw new RuntimeException('Falta configurar GitHub. Copiá ers/data/github.example.json a github.json y poné un PAT con permiso repo.');
    }

    @set_time_limit(55);
    $owner = rawurlencode($parsed['owner']);
    $repo = rawurlencode($parsed['repo']);
    $base = 'https://api.github.com/repos/' . $owner . '/' . $repo;

    $metaRes = seoAuditGithubHttp('GET', $base, $cfg['token']);
    if ($metaRes['code'] === 401 || $metaRes['code'] === 403) {
        throw new RuntimeException('GitHub rechazó el token (HTTP ' . $metaRes['code'] . '). Revisá el PAT y los permisos repo.');
    }
    if ($metaRes['code'] === 404) {
        throw new RuntimeException('No se encontró el repo ' . $parsed['slug'] . ' (o el token no tiene acceso).');
    }
    if ($metaRes['code'] >= 400 || !is_array($metaRes['data'])) {
        $msg = is_array($metaRes['data']) ? (string) ($metaRes['data']['message'] ?? '') : '';
        throw new RuntimeException('GitHub HTTP ' . $metaRes['code'] . ($msg !== '' ? ': ' . $msg : ''));
    }

    $defaultBranch = (string) ($metaRes['data']['default_branch'] ?? 'main');
    $head = '';
    try {
        $head = seoAuditGithubHead($parsed['owner'], $parsed['repo'], $defaultBranch, $cfg['token']);
    } catch (Throwable) {
        $head = '';
    }
    $changed = [];
    if ($previousSha !== '' && $head !== '' && $previousSha !== $head) {
        try {
            $changed = seoAuditGithubChangedPaths($parsed['owner'], $parsed['repo'], $previousSha, $head, $cfg['token']);
        } catch (Throwable) {
            $changed = [];
        }
    }
    $changedSet = array_fill_keys($changed, true);
    $wanted = seoAuditWantedPaths($dataDir, $host);

    $treeRes = seoAuditGithubHttp(
        'GET',
        $base . '/git/trees/' . rawurlencode($defaultBranch) . '?recursive=1',
        $cfg['token'],
        40
    );
    if ($treeRes['code'] >= 400 || !is_array($treeRes['data'])) {
        throw new RuntimeException('No se pudo leer el árbol del repo (HTTP ' . $treeRes['code'] . ').');
    }

    $tree = [];
    $extra = [];
    foreach ($treeRes['data']['tree'] ?? [] as $item) {
        if (!is_array($item) || ($item['type'] ?? '') !== 'blob') {
            continue;
        }
        $path = (string) ($item['path'] ?? '');
        if ($path === '') {
            continue;
        }
        $size = (int) ($item['size'] ?? 0);
        if ($size > 120000) {
            continue;
        }
        $isChanged = isset($changedSet[$path]);
        $isWanted = seoAuditPathWanted($path, $wanted);
        $entry = [
            'path' => $path,
            'size' => $size,
            'sha' => (string) ($item['sha'] ?? ''),
            'score' => seoAuditScorePath($path) + (($isChanged || $isWanted) ? 220 : 0),
        ];
        if (seoAuditIsSeoPath($path)) {
            $tree[] = $entry;
        } elseif (($isChanged || $isWanted) && seoAuditIsTextPath($path)) {
            $extra[$path] = $entry;
        }
    }

    usort($tree, static fn ($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['path'], $b['path']));
    $candidates = array_slice($tree, 0, 28);
    $have = [];
    foreach ($candidates as $candidate) {
        $have[$candidate['path']] = true;
    }
    if ($extra !== []) {
        $extraList = array_values($extra);
        usort($extraList, static fn ($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['path'], $b['path']));
        foreach ($extraList as $entry) {
            if (isset($have[$entry['path']])) {
                continue;
            }
            $candidates[] = $entry;
            $have[$entry['path']] = true;
            if (count($candidates) >= 40) {
                break;
            }
        }
    }
    // Los archivos del commit nuevo van primero: si no, el tope de bytes se los come el layout viejo.
    usort($candidates, static fn ($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['path'], $b['path']));

    $files = [];
    $bytes = 0;
    $paths = array_map(static fn ($t) => $t['path'], $tree);
    foreach ($extra as $path => $_) {
        $paths[] = $path;
    }
    $paths = array_values(array_unique($paths));

    foreach ($candidates as $item) {
        if ($bytes >= SEO_AUDIT_REPO_BYTES) {
            break;
        }
        $path = $item['path'];
        $contentRes = seoAuditGithubHttp(
            'GET',
            $base . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)))
                . '?ref=' . rawurlencode($defaultBranch),
            $cfg['token'],
            20
        );
        if ($contentRes['code'] >= 400 || !is_array($contentRes['data'])) {
            continue;
        }
        $encoding = (string) ($contentRes['data']['encoding'] ?? '');
        $rawContent = (string) ($contentRes['data']['content'] ?? '');
        if ($encoding === 'base64') {
            $decoded = base64_decode(preg_replace('#\s+#', '', $rawContent) ?? '', true);
            $text = is_string($decoded) ? $decoded : '';
        } else {
            $text = $rawContent;
        }
        if ($text === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
            continue;
        }
        $room = SEO_AUDIT_REPO_BYTES - $bytes;
        if ($room < 400) {
            break;
        }
        $clip = ersClip($text, min(14000, $room));
        $files[] = [
            'path' => $path,
            'bytes' => strlen($clip),
            'content' => $clip,
        ];
        $bytes += strlen($clip);
    }

    // Sin SHA previo (planes viejos) igual se ve qué archivo cambió de texto.
    if ($changed === [] && $sameRepo && is_array($cached['files'] ?? null)) {
        $oldByPath = [];
        foreach ($cached['files'] as $old) {
            if (!is_array($old)) {
                continue;
            }
            $oldPath = (string) ($old['path'] ?? '');
            if ($oldPath !== '') {
                $oldByPath[$oldPath] = (string) ($old['content'] ?? '');
            }
        }
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path !== '' && isset($oldByPath[$path]) && $oldByPath[$path] !== (string) ($file['content'] ?? '')) {
                $changed[] = $path;
            }
        }
    }

    $payload = [
        'ok' => true,
        'cached' => false,
        'host' => $host,
        'slug' => $parsed['slug'],
        'owner' => $parsed['owner'],
        'repo' => $parsed['repo'],
        'branch' => $defaultBranch,
        'commitSha' => $head,
        'previousCommitSha' => $previousSha,
        'commitChanged' => ($head !== '' && $head !== $previousSha) || $changed !== [],
        'changedFiles' => $changed,
        'fetchedAt' => time(),
        'version' => SEO_AUDIT_VERSION,
        'paths' => array_slice($paths, 0, 400),
        'files' => $files,
        'fileCount' => count($files),
        'pathCount' => count($paths),
        'bytes' => $bytes,
        'private' => (bool) ($metaRes['data']['private'] ?? false),
        'htmlUrl' => (string) ($metaRes['data']['html_url'] ?? ('https://github.com/' . $parsed['slug'])),
    ];
    gscWriteJson($cacheFile, $payload);
    return $payload;
}

function seoAuditLayerKey(string $rawLayer, string $categoria = ''): string
{
    $norm = strtolower(trim($rawLayer));
    if (in_array($norm, ['tecnica', 'técnica', 'technical'], true)) {
        return 'tecnica';
    }
    if (in_array($norm, ['competitiva', 'competencia', 'competitive', 'geo'], true)) {
        return 'competitiva';
    }
    if (in_array($norm, ['comercial', 'conversion', 'conversión', 'cro'], true)) {
        return 'comercial';
    }
    return match ($categoria) {
        'tecnico' => 'tecnica',
        'conversion' => 'comercial',
        default => 'competitiva',
    };
}

function seoAuditLayerLabel(string $layerKey): string
{
    return match ($layerKey) {
        'tecnica' => 'Técnica',
        'comercial' => 'Comercial',
        default => 'Competitiva',
    };
}

/** @return list<string> */
function seoAuditNormalizeSources(mixed $rawSources, string $layerKey = 'competitiva'): array
{
    $allowed = [
        'gsc' => 'GSC',
        'search console' => 'GSC',
        'ga4' => 'GA4',
        'analytics' => 'GA4',
        'dataforseo' => 'DataForSEO',
        'serp' => 'DataForSEO',
        'maps' => 'Maps',
        'google maps' => 'Maps',
        'gbp' => 'Maps',
        'pagespeed' => 'PageSpeed',
        'psi' => 'PageSpeed',
        'html' => 'HTML',
        'dom' => 'HTML',
    ];
    $list = [];
    if (is_string($rawSources)) {
        $rawSources = preg_split('/[,+|\/]+/', $rawSources) ?: [];
    }
    if (is_array($rawSources)) {
        foreach ($rawSources as $item) {
            $k = strtolower(trim((string) $item));
            $mapped = $allowed[$k] ?? '';
            if ($mapped !== '' && !in_array($mapped, $list, true)) {
                $list[] = $mapped;
            }
        }
    }
    if ($list === []) {
        $list = match ($layerKey) {
            'tecnica' => ['GSC', 'PageSpeed'],
            'comercial' => ['GA4', 'Maps'],
            default => ['GSC', 'DataForSEO'],
        };
    }
    return array_slice($list, 0, 4);
}

function seoAuditCursorSchema(): array
{
    $str = ['type' => 'string'];
    $enum = static fn (array $values) => ['type' => 'string', 'enum' => $values];
    $obj = static fn (array $props, ?array $req = null) => [
        'type' => 'object',
        'properties' => $props,
        'required' => $req ?? array_keys($props),
    ];

    return $obj([
        'diagnostico_ejecutivo' => $str,
        'veredicto' => $enum(['intervenir', 'mantener']),
        'lectura_keywords' => [
            'type' => 'array',
            'items' => $obj([
                'query' => $str,
                'tipo' => $enum(['proteger', 'optimizar', 'crear', 'consolidar', 'vigilar']),
                'lectura' => $str,
            ]),
        ],
        'top_acciones' => [
            'type' => 'array',
            'items' => $obj([
                'id' => $str,
                'titulo' => $str,
                'layer' => $enum(['tecnica', 'competitiva', 'comercial']),
                'fuentes' => [
                    'type' => 'array',
                    'items' => $enum(['GSC', 'GA4', 'DataForSEO', 'Maps', 'PageSpeed', 'HTML']),
                ],
                'categoria' => $enum(['conversion', 'seo', 'geo', 'tecnico']),
                'impacto' => $enum(['alto', 'medio']),
                'archivo' => $str,
                'url' => $str,
                'evidencia' => $str,
                'accion' => $str,
                'cursor_spec' => $str,
            ]),
        ],
        'cambios_cursor' => [
            'type' => 'array',
            'items' => $obj([
                'archivo' => $str,
                'cambio' => $str,
                'url' => $str,
            ]),
        ],
    ]);
}

function seoAuditSanitizeCursor(array $raw, string $host, array $knownUrls, array $knownPaths): array
{
    $clip = static fn ($s, int $n): string => ersClip(trim((string) $s), $n);
    $oneOf = static fn ($v, array $allowed, string $fallback): string => in_array($v, $allowed, true) ? $v : $fallback;

    $urlByPath = [];
    foreach ($knownUrls as $url) {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $urlByPath[strtolower($path)] = $url;
        $urlByPath[strtolower(rtrim($path, '/') ?: '/')] = $url;
    }
    $pathSet = [];
    foreach ($knownPaths as $p) {
        $pathSet[strtolower(str_replace('\\', '/', (string) $p))] = (string) $p;
    }

    $resolveUrl = static function (string $url) use ($host, $urlByPath): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (gscUrlBelongsToHost($url, $host)) {
            return $url;
        }
        if ($url[0] === '/') {
            return $urlByPath[strtolower(rtrim($url, '/') ?: '/')] ?? '';
        }
        return '';
    };

    $resolveFile = static function (string $file) use ($pathSet): string {
        $file = trim(str_replace('\\', '/', $file));
        if ($file === '') {
            return '';
        }
        $key = strtolower(ltrim($file, '/'));
        if (isset($pathSet[$key])) {
            return $pathSet[$key];
        }
        // match por sufijo
        foreach ($pathSet as $k => $orig) {
            if (str_ends_with($k, '/' . $key) || $k === $key) {
                return $orig;
            }
        }
        return '';
    };

    $cambios = [];
    foreach (array_slice(is_array($raw['cambios'] ?? null) ? $raw['cambios'] : [], 0, 16) as $c) {
        $titulo = $clip($c['titulo'] ?? '', 160);
        if ($titulo === '') {
            continue;
        }
        $row = [
            'titulo' => $titulo,
            'porque' => $clip($c['porque'] ?? '', 420),
            'impacto' => $oneOf($c['impacto'] ?? '', ['alto', 'medio', 'bajo'], 'medio'),
            'esfuerzo' => $oneOf($c['esfuerzo'] ?? '', ['bajo', 'medio', 'alto'], 'medio'),
            'url' => $resolveUrl((string) ($c['url'] ?? '')),
            'archivo' => $resolveFile((string) ($c['archivo'] ?? '')),
            'findingId' => $clip($c['findingId'] ?? '', 200),
        ];
        $row['key'] = seoAuditCambioKey($row);
        $cambios[] = $row;
    }

    $prompt = $clip($raw['cursorPrompt'] ?? '', 14000);
    if ($prompt === '' && $cambios !== []) {
        $prompt = "Sos un agente de Cursor trabajando en el sitio {$host}.\n\n"
            . "Implementá estos cambios SEO en orden, sin inventar archivos que no existan:\n\n";
        foreach ($cambios as $i => $c) {
            $n = $i + 1;
            $prompt .= "{$n}. {$c['titulo']}\n   Por qué: {$c['porque']}\n";
            if ($c['archivo'] !== '') {
                $prompt .= "   Archivo: {$c['archivo']}\n";
            }
            if ($c['url'] !== '') {
                $prompt .= '   URL: ' . $c['url'] . "\n";
            }
            $prompt .= "\n";
        }
        $prompt .= "Reglas: no inventes rutas; si falta contexto, preguntá; priorizá impacto alto y esfuerzo bajo.";
    }

    return [
        'resumenSimple' => $clip($raw['resumenSimple'] ?? '', 1200),
        'cambios' => $cambios,
        'cursorPrompt' => $prompt,
    ];
}

function seoAuditFallbackPlan(array $sprint, array $dossier = [], string $focus = 'integral'): array
{
    $focus = seoAuditNormalizeFocus($focus);
    $acciones = [];
    $cursor = [];
    $ordered = $sprint;
    if ($focus === 'cro') {
        usort($ordered, static function ($a, $b) {
            $score = static fn ($f) => in_array((string) ($f['category'] ?? ''), ['conversion', 'local'], true) ? 2 : 1;
            return $score($b) <=> $score($a);
        });
    } elseif ($focus === 'seo') {
        usort($ordered, static function ($a, $b) {
            $score = static fn ($f) => in_array((string) ($f['category'] ?? ''), ['index', 'demand', 'onpage', 'geo', 'speed'], true) ? 2 : 1;
            return $score($b) <=> $score($a);
        });
    }
    foreach (array_slice($ordered, 0, 6) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $category = (string) ($finding['category'] ?? '');
        $cat = match ($category) {
            'conversion', 'local' => 'conversion',
            'geo' => 'geo',
            'index', 'speed' => 'tecnico',
            default => 'seo',
        };
        $layer = seoAuditLayerKey('', $cat);
        $fuentes = match ($category) {
            'conversion' => !empty($dossier['sources']['ga4']) ? ['GA4', 'HTML'] : ['GSC', 'HTML'],
            'local' => !empty($dossier['sources']['gbp']) ? ['Maps', 'HTML'] : ['GSC', 'HTML'],
            'speed' => ['PageSpeed', 'GSC'],
            'index' => ['GSC', 'HTML'],
            'geo' => !empty($dossier['sources']['serp']) ? ['DataForSEO', 'GSC'] : ['GSC', 'HTML'],
            default => ['GSC', 'HTML'],
        };
        $sev = (int) ($finding['severity'] ?? 1);
        $file = trim((string) ($finding['file'] ?? ''));
        $url = (string) ($finding['url'] ?? '');
        $tech = ersClip((string) ($finding['techText'] ?? ''), 400);
        $targetHint = $file !== '' ? $file : 'index.html';
        $spec = 'Editar ' . $targetHint . ($url !== '' ? ' (' . $url . ')' : '')
            . ' usando únicamente HTML5 semántico (jerarquía H1-H3 estricta), CSS3 nativo y Vanilla JS. '
            . $tech;
        $acciones[] = [
            'id' => (string) ($finding['id'] ?? ''),
            'titulo' => (string) ($finding['lines']['es']['title'] ?? $finding['kind'] ?? 'Hallazgo'),
            'layer' => $layer,
            'layerLabel' => seoAuditLayerLabel($layer),
            'fuentes' => $fuentes,
            'fuentesLabel' => implode(' + ', $fuentes),
            'categoria' => $cat,
            'impacto' => $sev >= 3 ? 'alto' : 'medio',
            'archivo' => $file,
            'url' => $url,
            'evidencia' => ersClip((string) ($finding['techText'] ?? ''), 240),
            'accion' => $tech,
            'cursor_spec' => ersClip($spec, 1200),
        ];
        if ($file !== '') {
            $cursor[] = [
                'archivo' => $file,
                'cambio' => $tech,
                'url' => $url,
            ];
        }
    }
    $search = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
    $clicks = (int) ($search['clicks'] ?? 0);
    $contacts = (int) ($dossier['ga']['contacts'] ?? 0);
    $diag = 'Respaldo determinista activo sobre ' . $clicks . ' clics (28d)'
        . (!empty($dossier['sources']['ga4']) ? ' y ' . $contacts . ' contactos medidos en GA4.' : ' (GA4 sin vincular).')
        . "\nLas prioridades salen directamente de los hallazgos técnicos, competitivos y de conversión medidos.";
    return [
        'diagnostico_ejecutivo' => $diag,
        'top_acciones' => $acciones,
        'cambios_cursor' => $cursor,
    ];
}

function seoAuditFingerprint(array $dossier, string $serpStamp = '', string $focus = 'integral'): string
{
    $focus = seoAuditNormalizeFocus($focus);
    return md5(
        (string) ($dossier['fingerprint'] ?? '')
        . '|' . SEO_AUDIT_VERSION
        . '|' . DOSSIER_VERSION
        . '|serp:' . $serpStamp
        . '|plan:' . SEO_AUDIT_PLAN_SCHEMA
        . ($focus !== 'integral' ? '|focus:' . $focus : '')
    );
}

function seoAuditSerpStamp(string $dataDir, string $host): string
{
    $raw = gscReadJson(dossierSerpFile($dataDir, $host), []);
    $fetched = (int) ($raw['fetchedAt'] ?? 0);
    $signature = (string) ($raw['signature'] ?? '');
    if ($fetched === 0 && $signature === '') {
        return 'none';
    }
    return $fetched . ':' . $signature;
}

/** Una ficha SERP por keyword+ubicación. El pack ya viene deduplicado en la sonda. */
function seoAuditSerpPacks(array $dossier): array
{
    $out = [];
    $seen = [];
    $source = is_array($dossier['serpPacks'] ?? null) && $dossier['serpPacks'] !== []
        ? $dossier['serpPacks']
        : [];
    if ($source !== []) {
        foreach ($source as $serp) {
            if (!is_array($serp)) {
                continue;
            }
            $keyword = trim((string) ($serp['keyword'] ?? ''));
            if ($keyword === '') {
                continue;
            }
            $locKey = strtolower(trim((string) ($serp['locationName'] ?? ''))) ?: (string) (int) ($serp['locationCode'] ?? 0);
            $key = strtolower($keyword) . '|' . $locKey;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $serp['path'] = (string) ($serp['path'] ?? '/');
            $out[] = $serp;
        }
        return $out;
    }
    foreach ($dossier['pages'] ?? [] as $page) {
        if (!is_array($page) || !is_array($page['serp'] ?? null)) {
            continue;
        }
        $serp = $page['serp'];
        $keyword = trim((string) ($serp['keyword'] ?? ''));
        if ($keyword === '') {
            continue;
        }
        $locKey = strtolower(trim((string) ($serp['locationName'] ?? ''))) ?: (string) (int) ($serp['locationCode'] ?? 0);
        $key = strtolower($keyword) . '|' . $locKey;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $serp['path'] = (string) ($page['path'] ?? '/');
        $out[] = $serp;
    }
    return $out;
}

function seoAuditPaaQuestions(array $dossier): array
{
    $out = [];
    foreach (seoAuditSerpPacks($dossier) as $serp) {
        foreach ($serp['peopleAlsoAsk'] ?? [] as $question) {
            $text = trim(is_array($question) ? (string) ($question['question'] ?? $question['title'] ?? '') : (string) $question);
            if ($text === '' || in_array($text, $out, true)) {
                continue;
            }
            $out[] = $text;
            if (count($out) >= 8) {
                return $out;
            }
        }
    }
    return $out;
}

function seoAuditSerpCited(array $dossier, array $serp): bool
{
    if (!empty($serp['aiOverview']['cited'])) {
        return true;
    }
    $excerpt = gscAscii((string) ($serp['aiOverview']['excerpt'] ?? ''));
    if ($excerpt === '') {
        return false;
    }
    $host = gscAscii((string) ($dossier['host'] ?? ''));
    if ($host !== '' && str_contains($excerpt, $host)) {
        return true;
    }
    $name = trim((string) ($dossier['client']['name'] ?? ''));
    if ($name !== '' && $name !== (string) ($dossier['host'] ?? '')) {
        $ascii = gscAscii($name);
        if (strlen($ascii) >= 4 && str_contains($excerpt, $ascii)) {
            return true;
        }
    }
    return false;
}

/**
 * Normaliza filas de competencia (Top 5 orgánicos reales + fila propia ours).
 * Mantiene H1 y conteo de palabras únicamente en ours y respeta >10 al final cuando está fuera del Top 5.
 *
 * @return list<array<string, mixed>>
 */
function seoAuditSerpRows(array $dossier, array $pack): array
{
    $host = gscSanitizeHost((string) ($dossier['host'] ?? ''));
    $path = (string) ($pack['path'] ?? '/');
    $domRow = is_array($dossier['dom'][$path] ?? null)
        ? $dossier['dom'][$path]
        : (is_array($dossier['dom']['/'] ?? null) ? $dossier['dom']['/'] : []);

    $compRows = is_array($pack['comparison']['rows'] ?? null) ? $pack['comparison']['rows'] : [];
    $oursExisting = null;
    $rivalsMap = [];
    $pushRival = static function (array $item) use (&$rivalsMap, $host): void {
        $rUrl = trim((string) ($item['url'] ?? ''));
        $rDom = trim((string) ($item['domain'] ?? ''));
        if ($rDom === '' && $rUrl !== '') {
            $rDom = gscSanitizeHost($rUrl);
        }
        $rDom = preg_replace('/^www\./i', '', strtolower($rDom)) ?? strtolower($rDom);
        if ($rDom === '' || ($host !== '' && $rDom === $host)) {
            return;
        }
        $rank = isset($item['rank']) && is_numeric($item['rank']) ? (int) $item['rank'] : null;
        $key = $rUrl !== '' ? strtolower($rUrl) : ($rDom . '|' . ($rank ?? 0));
        if (!isset($rivalsMap[$key])) {
            $rivalsMap[$key] = [
                'role' => 'rival',
                'rank' => $rank,
                'rankLabel' => ($rank !== null && $rank > 0) ? '#' . $rank : '—',
                'domain' => $rDom,
                'url' => $rUrl !== '' ? $rUrl : ('https://' . $rDom . '/'),
                'title' => ersClip(trim((string) ($item['title'] ?? '')), 140),
                'description' => ersClip(trim(preg_replace('/\s+/u', ' ', (string) ($item['description'] ?? '')) ?? ''), 180),
                'onpageScore' => isset($item['onpage_score']) && is_numeric($item['onpage_score']) ? round((float) $item['onpage_score'], 1) : null,
                'h1' => ersClip(trim((string) ($item['h1'] ?? '')), 120),
                'h2' => is_array($item['h2'] ?? null) ? array_slice($item['h2'], 0, 6) : [],
                'words' => isset($item['words']) && is_numeric($item['words']) && (int) $item['words'] > 0 ? (int) $item['words'] : null,
                'schema' => is_array($item['schema'] ?? null) ? array_slice($item['schema'], 0, 8) : [],
                'loadTimeMs' => isset($item['load_time_ms']) && is_numeric($item['load_time_ms']) ? (int) $item['load_time_ms'] : null,
                'rating' => isset($item['rating']) && is_numeric($item['rating']) ? round((float) $item['rating'], 1) : null,
                'reviews' => isset($item['reviews']) && is_numeric($item['reviews']) ? (int) $item['reviews'] : null,
                'sitelinks' => (int) ($item['sitelinks'] ?? 0),
                'faqCount' => (int) ($item['faq_count'] ?? 0),
            ];
        } else {
            if ($rivalsMap[$key]['description'] === '' && !empty($item['description'])) {
                $rivalsMap[$key]['description'] = ersClip(trim(preg_replace('/\s+/u', ' ', (string) $item['description']) ?? ''), 180);
            }
            if ($rivalsMap[$key]['title'] === '' && !empty($item['title'])) {
                $rivalsMap[$key]['title'] = ersClip(trim((string) $item['title']), 140);
            }
            if ($rivalsMap[$key]['h1'] === '' && !empty($item['h1'])) {
                $rivalsMap[$key]['h1'] = ersClip(trim((string) $item['h1']), 120);
            }
            if ($rivalsMap[$key]['words'] === null && isset($item['words']) && (int) $item['words'] > 0) {
                $rivalsMap[$key]['words'] = (int) $item['words'];
            }
            if ($rivalsMap[$key]['onpageScore'] === null && isset($item['onpage_score']) && is_numeric($item['onpage_score'])) {
                $rivalsMap[$key]['onpageScore'] = round((float) $item['onpage_score'], 1);
            }
            if ($rivalsMap[$key]['schema'] === [] && !empty($item['schema']) && is_array($item['schema'])) {
                $rivalsMap[$key]['schema'] = array_slice($item['schema'], 0, 8);
            }
        }
    };

    foreach ($compRows as $r) {
        if (!is_array($r)) {
            continue;
        }
        if (($r['role'] ?? '') === 'ours' && $oursExisting === null) {
            $oursExisting = $r;
        } elseif (($r['role'] ?? '') === 'rival') {
            $pushRival($r);
        }
    }
    foreach (is_array($pack['competitors'] ?? null) ? $pack['competitors'] : [] as $rv) {
        if (is_array($rv)) {
            $pushRival($rv);
        }
    }
    foreach (is_array($pack['organicTop'] ?? null) ? $pack['organicTop'] : (is_array($pack['organic_top'] ?? null) ? $pack['organic_top'] : []) as $org) {
        if (!is_array($org)) {
            continue;
        }
        if (!empty($org['ours'])) {
            continue;
        }
        $pushRival($org);
    }

    $rivals = array_values($rivalsMap);
    usort($rivals, static fn (array $a, array $b): int => ((int) ($a['rank'] ?? 999)) <=> ((int) ($b['rank'] ?? 999)));
    $rivals = array_slice($rivals, 0, 5);

    $ourPack = is_array($pack['our'] ?? null) ? $pack['our'] : [];
    $ourPos = isset($pack['position']) && is_numeric($pack['position']) ? (int) $pack['position'] : null;
    if ($ourPos === null && isset($oursExisting['rank']) && is_numeric($oursExisting['rank'])) {
        $cand = (int) $oursExisting['rank'];
        if ($cand >= 1 && $cand <= 20) {
            $ourPos = $cand;
        }
    }
    if ($ourPos === null && isset($ourPack['rank']) && is_numeric($ourPack['rank'])) {
        $cand = (int) $ourPack['rank'];
        if ($cand >= 1 && $cand <= 20) {
            $ourPos = $cand;
        }
    }
    $ourUrl = trim((string) ($ourPack['url'] ?? ($oursExisting['url'] ?? ($host !== '' ? 'https://' . $host . $path : ''))));
    $ourTitle = trim((string) ($ourPack['title'] ?? ($oursExisting['title'] ?? ($domRow['title'] ?? ''))));
    $ourDesc = trim((string) ($ourPack['description'] ?? ($oursExisting['description'] ?? ($domRow['meta'] ?? ''))));
    $ourH1 = trim((string) ($oursExisting['h1'] ?? ($domRow['h1'] ?? '')));
    $ourH2 = is_array($domRow['h2List'] ?? null) ? array_slice($domRow['h2List'], 0, 6) : [];
    $ourSchemas = is_array($domRow['schemas'] ?? null) ? array_slice($domRow['schemas'], 0, 8) : [];
    $ourWords = isset($oursExisting['words']) && is_numeric($oursExisting['words'])
        ? (int) $oursExisting['words']
        : (isset($domRow['mainWordCount']) || isset($domRow['wordCount'])
            ? (int) ($domRow['mainWordCount'] ?? $domRow['wordCount'] ?? 0)
            : null);

    $oursRow = [
        'role' => 'ours',
        'rank' => $ourPos,
        'rankLabel' => ($ourPos !== null && $ourPos >= 1 && $ourPos <= 20) ? '#' . $ourPos : '>20',
        'domain' => $host !== '' ? $host : gscSanitizeHost($ourUrl),
        'url' => $ourUrl,
        'title' => ersClip($ourTitle, 140),
        'description' => ersClip(preg_replace('/\s+/u', ' ', $ourDesc) ?? $ourDesc, 180),
        'onpageScore' => null,
        'h1' => ersClip($ourH1, 120),
        'h2' => $ourH2,
        'words' => $ourWords,
        'schema' => $ourSchemas,
    ];

    if ($ourPos !== null && $ourPos >= 1 && $ourPos <= 5) {
        $out = $rivals;
        $out[] = $oursRow;
        usort($out, static function (array $a, array $b): int {
            $ra = (int) ($a['rank'] ?? 999);
            $rb = (int) ($b['rank'] ?? 999);
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return ($a['role'] === 'ours' ? 0 : 1) <=> ($b['role'] === 'ours' ? 0 : 1);
        });
        return $out;
    }

    $out = $rivals;
    $out[] = $oursRow;
    return $out;
}

function seoAuditSerpBrief(array $dossier): string
{
    $packs = seoAuditSerpPacks($dossier);
    if ($packs === []) {
        return 'Sin puente DataForSEO en esta pasada. No inventes posición, Local Pack ni AI Overview.';
    }
    $lines = [];
    foreach (array_slice($packs, 0, 3) as $serp) {
        $position = $serp['position'] ?? null;
        $pos = $position === null || $position === '' ? 'fuera del top 10' : (string) $position;
        $aio = is_array($serp['aiOverview'] ?? null) ? $serp['aiOverview'] : [];
        $present = !empty($aio['present']);
        $paa = [];
        foreach ($serp['peopleAlsoAsk'] ?? [] as $question) {
            $text = trim(is_array($question) ? (string) ($question['question'] ?? $question['title'] ?? '') : (string) $question);
            if ($text !== '') {
                $paa[] = $text;
            }
        }
        $lines[] = 'Keyword «' . (string) ($serp['keyword'] ?? '') . '»'
            . ' · ' . (string) (($serp['locationLabel'] ?? '') !== '' ? $serp['locationLabel'] : ($serp['locationName'] ?? ''))
            . ' · posición ' . $pos
            . ' · Local Pack ' . (!empty($serp['localPack']) ? 'sí' : 'no')
            . ' · AI Overview ' . ($present ? 'sí' : 'no')
            . ($present ? ' · cita al cliente ' . (seoAuditSerpCited($dossier, $serp) ? 'sí' : 'no') : '');
        $cleanExcerpt = DataForSeoService::cleanAiExcerpt((string) ($aio['excerpt'] ?? ''), 240);
        if ($present && $cleanExcerpt !== '') {
            $lines[] = '  extracto: ' . $cleanExcerpt;
        }
        if ($paa !== []) {
            $lines[] = '  PAA: ' . implode(' | ', array_slice($paa, 0, 8));
        }
        $rows = seoAuditSerpRows($dossier, $serp);
        $ours = null;
        $rivals = [];
        foreach ($rows as $row) {
            if (($row['role'] ?? '') === 'ours' && $ours === null) {
                $ours = $row;
            } elseif (($row['role'] ?? '') === 'rival' && count($rivals) < 5) {
                $rivals[] = $row;
            }
        }
        if ($ours !== null) {
            $lines[] = '  nosotros: h1 «' . ersClip((string) ($ours['h1'] ?? ''), 80) . '» · '
                . (int) ($ours['words'] ?? 0) . ' palabras';
        }
        foreach ($rivals as $rival) {
            $lines[] = '  top: pos ' . (int) ($rival['rank'] ?? 0)
                . ' · ' . (string) ($rival['domain'] ?? '')
                . ' · ' . ersClip((string) ($rival['title'] ?? ''), 90)
                . (($rival['description'] ?? '') !== '' ? ' · ' . ersClip((string) $rival['description'], 120) : '');
        }
    }
    return implode("\n", $lines);
}

function seoAuditPaaBlock(array $dossier): string
{
    $questions = seoAuditPaaQuestions($dossier);
    if ($questions === []) {
        return 'Sin preguntas People Also Ask en el puente SERP.';
    }
    $lines = ['Preguntas textuales (no las reformules):'];
    foreach ($questions as $question) {
        $lines[] = '- ' . $question;
    }
    return implode("\n", $lines);
}

function seoAuditGapBlock(array $dossier): string
{
    $packs = seoAuditSerpPacks($dossier);
    if ($packs === []) {
        return 'Sin comparativa Top 5.';
    }
    $lines = [];
    foreach (array_slice($packs, 0, 3) as $serp) {
        $rows = seoAuditSerpRows($dossier, $serp);
        if ($rows === []) {
            continue;
        }
        $lines[] = '«' . (string) ($serp['keyword'] ?? '') . '»';
        foreach ($rows as $row) {
            $role = (string) ($row['role'] ?? '');
            if ($role === 'ours') {
                $lines[] = '- nosotros (' . (string) ($row['rankLabel'] ?? '>10') . ')'
                    . ' · palabras ' . (int) ($row['words'] ?? 0)
                    . ' · h1 «' . ersClip((string) ($row['h1'] ?? ''), 80) . '»'
                    . ' · title «' . ersClip((string) ($row['title'] ?? ''), 90) . '»';
                continue;
            }
            $lines[] = '- rival ' . (int) ($row['rank'] ?? 0)
                . ' · ' . (string) ($row['domain'] ?? '')
                . ' · title «' . ersClip((string) ($row['title'] ?? ''), 90) . '»'
                . (($row['description'] ?? '') !== '' ? ' · snippet «' . ersClip((string) $row['description'], 120) . '»' : '');
        }
    }
    return $lines === [] ? 'Sin filas de comparativa Top 5.' : implode("\n", $lines);
}

function seoAuditRelevantPaths(array $repo, array $sprint, array $cards): array
{
    $picked = [];
    foreach ($repo['changedFiles'] ?? [] as $path) {
        $path = trim((string) $path);
        if ($path !== '') {
            $picked[$path] = true;
        }
    }
    foreach ($sprint as $finding) {
        $file = trim((string) ($finding['file'] ?? ''));
        if ($file !== '') {
            $picked[$file] = true;
        }
    }
    foreach ($cards as $card) {
        $file = trim((string) ($card['targetFile'] ?? ''));
        if ($file !== '') {
            $picked[$file] = true;
        }
    }
    $out = array_keys($picked);
    foreach ($repo['paths'] ?? [] as $path) {
        if (count($out) >= 40) {
            break;
        }
        $path = (string) $path;
        if ($path !== '' && !isset($picked[$path])) {
            $picked[$path] = true;
            $out[] = $path;
        }
    }
    return $out;
}

function seoAuditResolveKnownUrl(string $url, string $host, array $knownUrls): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $urlByPath = [];
    foreach ($knownUrls as $known) {
        $path = parse_url((string) $known, PHP_URL_PATH) ?: '/';
        $urlByPath[strtolower($path)] = (string) $known;
        $urlByPath[strtolower(rtrim($path, '/') ?: '/')] = (string) $known;
    }
    if (gscUrlBelongsToHost($url, $host)) {
        return $url;
    }
    if ($url[0] === '/') {
        return $urlByPath[strtolower(rtrim($url, '/') ?: '/')] ?? '';
    }
    return '';
}

function seoAuditResolveKnownFile(string $file, array $knownPaths): string
{
    $file = trim(str_replace('\\', '/', $file));
    if ($file === '') {
        return '';
    }
    $pathSet = [];
    foreach ($knownPaths as $path) {
        $pathSet[strtolower(str_replace('\\', '/', (string) $path))] = (string) $path;
    }
    $key = strtolower(ltrim($file, '/'));
    if (isset($pathSet[$key])) {
        return $pathSet[$key];
    }
    foreach ($pathSet as $known => $orig) {
        if (str_ends_with($known, '/' . $key) || $known === $key) {
            return $orig;
        }
    }
    return '';
}

/**
 * Resuelve ruta real del repo si existe; si no hay repo o es un archivo nuevo a crear
 * (llms.txt, sitemap.xml, landing comunal, módulo Vanilla JS/CSS/PHP), sanea la ruta relativa
 * bloqueando plugins WP, frameworks pesados o path traversal.
 */
function seoAuditSanitizeFileTarget(string $file, array $knownPaths): string
{
    $resolved = seoAuditResolveKnownFile($file, $knownPaths);
    if ($resolved !== '') {
        return $resolved;
    }
    $clean = trim(str_replace('\\', '/', $file));
    $clean = ltrim($clean, './');
    $clean = ltrim($clean, '/');
    if ($clean === '' || str_contains($clean, '..')) {
        return '';
    }
    $lower = strtolower($clean);
    if (
        str_contains($lower, 'wp-content/plugins')
        || str_contains($lower, 'node_modules')
        || preg_match('#\.(jsx|tsx|vue|svelte)$#i', $clean)
    ) {
        return '';
    }
    if (!preg_match('#^[a-zA-Z0-9_./-]+\.(html|htm|php|css|js|xml|txt|json|svg)$#i', $clean)) {
        return '';
    }
    return ersClip($clean, 240);
}

/**
 * Acepta URLs existentes del inventario y también nuevas rutas internas válidas del dominio
 * cuando Gemini propone crear una landing comunal/servicio o llms.txt.
 */
function seoAuditResolveTargetUrl(string $url, string $host, array $knownUrls): string
{
    $known = seoAuditResolveKnownUrl($url, $host, $knownUrls);
    if ($known !== '') {
        return $known;
    }
    $url = trim($url);
    if ($url === '' || $host === '') {
        return '';
    }
    if ($url[0] === '/' && preg_match('#^/[a-zA-Z0-9_./-]*$#', $url) && !str_contains($url, '..')) {
        return 'https://' . $host . $url;
    }
    return '';
}

function seoAuditSanitizePlan(array $raw, array $sprint, string $host, array $knownUrls, array $knownPaths): array
{
    $clip = static fn ($value, int $limit): string => ersClip(trim((string) $value), $limit);
    $sprintById = [];
    foreach ($sprint as $finding) {
        if (is_array($finding) && (string) ($finding['id'] ?? '') !== '') {
            $sprintById[(string) $finding['id']] = $finding;
        }
    }

    $diag = [];
    foreach (preg_split('/\R/', (string) ($raw['diagnostico_ejecutivo'] ?? '')) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $diag[] = $clip($line, 340);
        if (count($diag) >= 4) {
            break;
        }
    }

    $used = [];
    $acciones = [];
    foreach (array_slice(is_array($raw['top_acciones'] ?? null) ? $raw['top_acciones'] : [], 0, 9) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $titulo = $clip($row['titulo'] ?? '', 160);
        if ($titulo === '') {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if (!isset($sprintById[$id])) {
            $matchedId = '';
            $needle = strtolower($titulo);
            foreach ($sprintById as $sid => $finding) {
                if (isset($used[$sid])) {
                    continue;
                }
                $known = strtolower((string) ($finding['lines']['es']['title'] ?? ''));
                if ($known !== '' && (str_contains($needle, $known) || str_contains($known, $needle))) {
                    $matchedId = $sid;
                    break;
                }
            }
            if ($matchedId !== '') {
                $id = $matchedId;
            }
        }
        // Si la acción es evolutiva (CRO, comparativa SERP, landing comunal, JS nativo) y no mapea
        // a un hallazgo previo, conserva un ID propio estable sin secuestrar otro findingId.
        if ($id === '' || isset($used[$id])) {
            $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower($id)) ?? '';
            $slug = trim($slug, '-');
            $id = ($slug !== '' && !isset($used['accion|' . $slug]))
                ? 'accion|' . substr($slug, 0, 48)
                : 'accion|' . substr(md5($titulo . '|' . ($row['archivo'] ?? '') . '|' . ($row['url'] ?? '')), 0, 12);
        }
        $used[$id] = true;

        $linkedFinding = $sprintById[$id] ?? null;
        $categoriaRaw = (string) ($row['categoria'] ?? '');
        $categoria = in_array($categoriaRaw, ['conversion', 'seo', 'geo', 'tecnico'], true) ? $categoriaRaw : 'seo';
        $layer = seoAuditLayerKey((string) ($row['layer'] ?? ''), $categoria);
        $fuentes = seoAuditNormalizeSources($row['fuentes'] ?? null, $layer);
        $impacto = in_array((string) ($row['impacto'] ?? ''), ['alto', 'medio'], true) ? (string) $row['impacto'] : 'alto';

        $archivo = seoAuditSanitizeFileTarget((string) ($row['archivo'] ?? ''), $knownPaths);
        if ($archivo === '' && is_array($linkedFinding) && trim((string) ($linkedFinding['file'] ?? '')) !== '') {
            $archivo = trim((string) $linkedFinding['file']);
        }
        $url = seoAuditResolveTargetUrl((string) ($row['url'] ?? ''), $host, $knownUrls);
        if ($url === '' && is_array($linkedFinding)) {
            $url = (string) ($linkedFinding['url'] ?? '');
            if ($url === '' && is_array($linkedFinding['evidence']['sampleUrls'] ?? null)) {
                $url = (string) ($linkedFinding['evidence']['sampleUrls'][0] ?? '');
            }
        }

        $accionText = $clip($row['accion'] ?? '', 480);
        $cursorSpec = $clip($row['cursor_spec'] ?? $row['cursorSpec'] ?? '', 1400);
        if ($cursorSpec === '' && $accionText !== '') {
            $cursorSpec = $clip(
                ($archivo !== '' ? "Archivo objetivo: {$archivo}. " : '')
                . ($url !== '' ? "URL: {$url}. " : '')
                . $accionText,
                1400
            );
        }

        $acciones[] = [
            'id' => $clip($id, 200),
            'titulo' => $titulo,
            'layer' => $layer,
            'layerLabel' => seoAuditLayerLabel($layer),
            'fuentes' => $fuentes,
            'fuentesLabel' => implode(' + ', $fuentes),
            'categoria' => $categoria,
            'impacto' => $impacto,
            'archivo' => $archivo,
            'url' => $url,
            'evidencia' => $clip($row['evidencia'] ?? '', 300),
            'accion' => $accionText,
            'cursor_spec' => $cursorSpec,
        ];
        if (count($acciones) >= 7) {
            break;
        }
    }

    // Orden estricto: impacto alto primero, preservando el orden estratégico interno de Gemini.
    $indexed = [];
    foreach ($acciones as $idx => $item) {
        $indexed[] = ['idx' => $idx, 'w' => ($item['impacto'] ?? '') === 'alto' ? 2 : 1, 'item' => $item];
    }
    usort($indexed, static fn (array $a, array $b): int => ($b['w'] <=> $a['w']) ?: ($a['idx'] <=> $b['idx']));
    $acciones = array_map(static fn (array $x): array => $x['item'], $indexed);

    $cursor = [];
    $seenFiles = [];
    foreach (array_slice(is_array($raw['cambios_cursor'] ?? null) ? $raw['cambios_cursor'] : [], 0, 16) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cambio = $clip($row['cambio'] ?? '', 520);
        $archivo = seoAuditSanitizeFileTarget((string) ($row['archivo'] ?? ''), $knownPaths);
        if ($cambio === '' || $archivo === '') {
            continue;
        }
        $sig = strtolower($archivo) . '|' . substr(md5($cambio), 0, 8);
        if (isset($seenFiles[$sig])) {
            continue;
        }
        $seenFiles[$sig] = true;
        $cursor[] = [
            'archivo' => $archivo,
            'cambio' => $cambio,
            'url' => seoAuditResolveTargetUrl((string) ($row['url'] ?? ''), $host, $knownUrls),
        ];
        if (count($cursor) >= 12) {
            break;
        }
    }

    // Si alguna acción tiene archivo y no quedó en cambios_cursor, sumarla para que #cursorFiles quede completo.
    foreach ($acciones as $acc) {
        if (count($cursor) >= 12) {
            break;
        }
        $archivo = (string) ($acc['archivo'] ?? '');
        if ($archivo === '') {
            continue;
        }
        $already = false;
        foreach ($cursor as $existing) {
            if (strcasecmp($existing['archivo'], $archivo) === 0) {
                $already = true;
                break;
            }
        }
        if (!$already) {
            $cursor[] = [
                'archivo' => $archivo,
                'cambio' => $clip(($acc['cursor_spec'] ?? '') !== '' ? $acc['cursor_spec'] : ($acc['accion'] ?? $acc['titulo']), 520),
                'url' => (string) ($acc['url'] ?? ''),
            ];
        }
    }

    return [
        'diagnostico_ejecutivo' => implode("\n", $diag),
        'top_acciones' => $acciones,
        'cambios_cursor' => $cursor,
    ];
}

function seoAuditEnsurePaaAction(array $acciones, array $paa): array
{
    if ($paa === []) {
        return $acciones;
    }
    foreach ($acciones as $accion) {
        $blob = strtolower(
            (string) ($accion['accion'] ?? '') . ' '
            . (string) ($accion['titulo'] ?? '') . ' '
            . (string) ($accion['evidencia'] ?? '') . ' '
            . (string) ($accion['cursor_spec'] ?? '')
        );
        if (str_contains($blob, 'faq') || str_contains($blob, 'answer-first') || str_contains($blob, 'answer first') || str_contains($blob, 'people also')) {
            return $acciones;
        }
    }
    $question = $paa[0];
    $extra = 'Incluí respuesta directa answer-first (40-60 palabras bajo H2) para «' . $question . '» y conectala al grafo JSON-LD FAQPage/Service mediante @id.';
    if ($acciones === []) {
        return [[
            'id' => 'accion|paa',
            'titulo' => 'Capturar respuesta directa y FAQ del SERP',
            'layer' => 'competitiva',
            'layerLabel' => 'Competitiva',
            'fuentes' => ['DataForSEO', 'GSC'],
            'fuentesLabel' => 'DataForSEO + GSC',
            'categoria' => 'geo',
            'impacto' => 'alto',
            'archivo' => 'index.html',
            'url' => '',
            'evidencia' => 'People Also Ask detectado en DataForSEO: ' . ersClip($question, 160),
            'accion' => ersClip($extra, 480),
            'cursor_spec' => ersClip('En index.html (o landing principal de la query), añadir sección semántica <section> con <h2>' . $question . '</h2>, párrafo inicial de respuesta directa (40-60 palabras) y bloque JSON-LD FAQPage enlazado por @id.', 1200),
        ]];
    }
    $idx = count($acciones) - 1;
    foreach ($acciones as $i => $accion) {
        if (($accion['layer'] ?? '') === 'competitiva' || ($accion['categoria'] ?? '') === 'geo') {
            $idx = $i;
            break;
        }
    }
    $acciones[$idx]['accion'] = ersClip(trim((string) ($acciones[$idx]['accion'] ?? '') . ' ' . $extra), 480);
    if (!empty($acciones[$idx]['cursor_spec'])) {
        $acciones[$idx]['cursor_spec'] = ersClip(trim((string) $acciones[$idx]['cursor_spec'] . ' ' . $extra), 1400);
    }
    return $acciones;
}

/** Lo que el panel actual pinta como checklist. El id de la acción es el findingId. */
function seoAuditLegacyCambios(array $acciones, array $sprint): array
{
    $byId = [];
    foreach ($sprint as $finding) {
        if (is_array($finding)) {
            $byId[(string) ($finding['id'] ?? '')] = $finding;
        }
    }
    $out = [];
    foreach ($acciones as $accion) {
        if (!is_array($accion)) {
            continue;
        }
        $finding = $byId[(string) ($accion['id'] ?? '')] ?? null;
        $url = trim((string) ($accion['url'] ?? ''));
        if ($url === '' && is_array($finding)) {
            $url = (string) ($finding['url'] ?? '');
            if ($url === '' && is_array($finding['evidence']['sampleUrls'] ?? null)) {
                $url = (string) ($finding['evidence']['sampleUrls'][0] ?? '');
            }
        }
        $archivo = trim((string) ($accion['archivo'] ?? ''));
        if ($archivo === '' && is_array($finding)) {
            $archivo = (string) ($finding['file'] ?? '');
        }
        $evidencia = trim((string) ($accion['evidencia'] ?? ''));
        $texto = trim((string) ($accion['accion'] ?? ''));
        $layer = seoAuditLayerKey((string) ($accion['layer'] ?? ''), (string) ($accion['categoria'] ?? ''));
        $fuentes = seoAuditNormalizeSources($accion['fuentes'] ?? null, $layer);
        $row = [
            'titulo' => (string) ($accion['titulo'] ?? ''),
            'porque' => ersClip(trim($evidencia . ($evidencia !== '' && $texto !== '' ? ' ' : '') . $texto), 460),
            'impacto' => (string) ($accion['impacto'] ?? 'medio'),
            'esfuerzo' => 'medio',
            'url' => $url,
            'archivo' => $archivo,
            'findingId' => (string) ($accion['id'] ?? ''),
            'layer' => $layer,
            'layerLabel' => seoAuditLayerLabel($layer),
            'fuentes' => $fuentes,
            'fuentesLabel' => implode(' + ', $fuentes),
            'cursorSpec' => trim((string) ($accion['cursor_spec'] ?? '')),
        ];
        $row['key'] = seoAuditCambioKey($row);
        $out[] = $row;
    }
    return $out;
}

function seoAuditKwAiSig(?array $ai): string
{
    if ($ai === null || !is_array($ai['insights'] ?? null)) {
        return 'none';
    }
    return (int) ($ai['basedOn'] ?? 0) . ':' . (int) ($ai['generatedAt'] ?? 0);
}

function seoAuditMeasurementNote(): string
{
    return <<<TXT

## Medición
Analytics no tiene eventos clave de contacto. Antes de cerrar el trabajo, instrumentá y marcá como key events:
- click_whatsapp (clic en wa.me o api.whatsapp.com)
- phone_click (clic en tel:)
- generate_lead o form_submit (envío del formulario)
No inventes el ID de medición. Si no está en el repo, dejá el snippet comentado y preguntá.
TXT;
}

/** Bloque cerrado con NAP oficial de Google Business Profile. */
function seoAuditGbpBlock(array $dossier): string
{
    $gbp = is_array($dossier['gbp'] ?? null) ? $dossier['gbp'] : [];
    if (empty($gbp['ok'])) {
        if (!empty($gbp['linked'])) {
            return "Ficha vinculada pero sin datos frescos de Places. No inventes NAP.";
        }
        return 'Sin ficha de Google Business Profile vinculada. No inventes nombre, dirección ni teléfono local.';
    }
    $hours = is_array($gbp['regularOpeningHours'] ?? null) ? $gbp['regularOpeningHours'] : [];
    $lines = [
        'placeId: ' . (string) ($gbp['placeId'] ?? ''),
        'Nombre oficial: ' . (string) ($gbp['displayName'] ?? ''),
        'Categoría: ' . (string) ($gbp['primaryTypeDisplayName'] ?? ''),
        'Dirección: ' . (string) ($gbp['formattedAddress'] ?? ''),
        'Teléfono: ' . trim((string) (($gbp['internationalPhoneNumber'] ?? '') ?: ($gbp['nationalPhoneNumber'] ?? ''))),
        'Sitio en la ficha: ' . (string) ($gbp['websiteUri'] ?? ''),
        'Maps URL: ' . (string) ($gbp['googleMapsUri'] ?? ''),
        'Estado: ' . (string) ($gbp['businessStatus'] ?? ''),
        'Rating: ' . (isset($gbp['rating']) ? (string) $gbp['rating'] : '—')
            . ' · Reseñas: ' . (int) ($gbp['userRatingCount'] ?? 0)
            . ' · Delta reseñas: ' . (int) ($gbp['reviewsDelta'] ?? 0),
        'Fotos: ' . (int) ($gbp['photosCount'] ?? 0),
    ];
    if ($hours !== []) {
        $lines[] = 'Horarios:';
        foreach (array_slice($hours, 0, 7) as $h) {
            $lines[] = '  - ' . $h;
        }
    } else {
        $lines[] = 'Horarios: (vacío en la ficha)';
    }
    $siteNap = is_array($dossier['siteNap'] ?? null) ? $dossier['siteNap'] : [];
    if ($siteNap !== []) {
        $lines[] = '';
        $lines[] = 'NAP detectado en el HTML del sitio (para cruzar, no inventar):';
        $lines[] = '  teléfonos web: ' . implode(', ', array_slice($siteNap['phones'] ?? [], 0, 4));
        $lines[] = '  address web: ' . (string) ($siteNap['address'] ?? '');
        $lines[] = '  schema local: ' . (!empty($siteNap['hasLocalSchema']) ? implode(', ', $siteNap['schemaTypes'] ?? []) : 'ausente');
        $lines[] = '  maps link en web: ' . (!empty($siteNap['hasMapsLink']) ? 'sí' : 'no');
    }
    $lines[] = '';
    $lines[] = 'REGLA: cualquier JSON-LD LocalBusiness, footer o bloque de contacto debe usar EXACTAMENTE este NAP de Maps. Cero datos inventados.';
    return implode("\n", $lines);
}

function seoAuditCycleFile(string $dataDir, string $host): string
{
    return $dataDir . '/seo-cycle-' . md5($host) . '.json';
}

function seoAuditReadCycle(string $dataDir, string $host): array
{
    $data = gscReadJson(seoAuditCycleFile($dataDir, $host), []);
    $snaps = is_array($data['snapshots'] ?? null) ? $data['snapshots'] : [];
    return ['host' => $host, 'snapshots' => $snaps];
}

/** Últimas pasadas + tareas SEO cerradas, para no repetir el mismo plan. */
function seoAuditCycleBlock(string $dataDir, string $host, array $dossier): string
{
    $snaps = seoAuditReadCycle($dataDir, $host)['snapshots'];
    $prev = null;
    for ($i = count($snaps) - 1; $i >= 0; $i--) {
        if (is_array($snaps[$i])) {
            $prev = $snaps[$i];
            break;
        }
    }

    $done = [];
    $clientId = (string) ($dossier['client']['id'] ?? '');
    if ($clientId !== '') {
        $cutoffMs = (int) ((time() - 45 * 86400) * 1000);
        foreach (ersReadStore()['tasks'] ?? [] as $task) {
            if (!is_array($task) || (string) ($task['clientId'] ?? '') !== $clientId) {
                continue;
            }
            $doneAt = (int) ($task['doneAt'] ?? 0);
            if ($doneAt < $cutoffMs) {
                continue;
            }
            $kind = (string) ($task['kind'] ?? '');
            if (!str_starts_with($kind, 'seo')) {
                continue;
            }
            $title = trim((string) ($task['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $done[] = $title;
            if (count($done) >= 8) {
                break;
            }
        }
    }

    if ($prev === null && $done === []) {
        return 'Sin ciclo anterior. Esta es la primera pasada: priorizá quick wins medibles.';
    }

    $lines = [];
    if (is_array($prev)) {
        $search = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
        $lines[] = 'Pasada previa (' . gmdate('Y-m-d', (int) ($prev['at'] ?? 0)) . '): '
            . (int) ($prev['clicks'] ?? 0) . ' clics 28d, posición ' . ($prev['position'] ?? '—')
            . '. Ahora: ' . (int) ($search['clicks'] ?? 0) . ' clics, posición '
            . round((float) ($search['position'] ?? 0), 1) . '.';
        $cambios = [];
        foreach ($prev['cambios'] ?? [] as $titulo) {
            $titulo = trim((string) $titulo);
            if ($titulo !== '') {
                $cambios[] = $titulo;
            }
        }
        if ($cambios !== []) {
            $lines[] = 'Ya se pidió (no lo repitas igual; proponé el siguiente escalón):';
            foreach ($cambios as $titulo) {
                $lines[] = '- ' . $titulo;
            }
        }
    }
    if ($done !== []) {
        $lines[] = 'Tareas SEO cerradas en los últimos 45 días:';
        foreach ($done as $title) {
            $lines[] = '- ' . $title;
        }
    }
    $lines[] = 'Si una mejora anterior ya está hecha, no la vuelvas a pedir.';
    return implode("\n", $lines);
}

function seoAuditRememberCycle(string $dataDir, string $host, array $dossier, array $findings, array $insights): void
{
    $cycle = seoAuditReadCycle($dataDir, $host);
    $search = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
    $cambios = [];
    foreach (array_slice(is_array($insights['cambios'] ?? null) ? $insights['cambios'] : [], 0, 8) as $cambio) {
        $titulo = trim((string) (is_array($cambio) ? ($cambio['titulo'] ?? '') : ''));
        if ($titulo !== '') {
            $cambios[] = $titulo;
        }
    }
    $ids = [];
    foreach (array_slice($findings, 0, 24) as $finding) {
        $id = (string) ($finding['id'] ?? '');
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    $snaps = array_values(array_filter($cycle['snapshots'], 'is_array'));
    $snaps[] = [
        'at' => time(),
        'clicks' => (int) ($search['clicks'] ?? 0),
        'position' => round((float) ($search['position'] ?? 0), 1),
        'findingIds' => $ids,
        'cambios' => $cambios,
    ];
    if (count($snaps) > 3) {
        $snaps = array_slice($snaps, -3);
    }
    gscWriteJson(seoAuditCycleFile($dataDir, $host), ['host' => $host, 'snapshots' => $snaps]);
}

/** Title, meta y H1 reales — legado; preferí Page SEO Cards. */
function seoAuditDomBrief(array $dossier, array $findings): string
{
    $cards = dossierBuildPageCards($dossier, $findings, is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [], 12);
    return dossierPageCardsBlock($cards);
}

/**
 * Construye el contexto estructurado y compacto de las 5 APIs reales de $dossier para Gemini.
 * Si una fuente no tiene datos para este sitio, se marca explícitamente como "sin_datos".
 */
function seoAuditUnifiedContext(array $dossier): array
{
    $host = (string) ($dossier['host'] ?? '');
    $sources = is_array($dossier['sources'] ?? null) ? $dossier['sources'] : [];
    $missing = [];
    $missingNotes = [];

    // 1. Search Console (GSC)
    $gscCtx = 'sin_datos';
    if (!empty($sources['gsc'])) {
        $search = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
        $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
        $buckets = is_array($kw['buckets'] ?? null) ? $kw['buckets'] : [];
        $pages = is_array($dossier['pages'] ?? null) ? $dossier['pages'] : [];
        $inv = is_array($dossier['inventory'] ?? null) ? $dossier['inventory'] : [];

        $opp = [];
        $seenQ = [];
        foreach (array_merge($buckets['striking'] ?? [], $buckets['lowCtr'] ?? []) as $qRow) {
            if (!is_array($qRow)) {
                continue;
            }
            $qText = trim((string) ($qRow['q'] ?? ''));
            if ($qText === '' || isset($seenQ[strtolower($qText)])) {
                continue;
            }
            $seenQ[strtolower($qText)] = true;
            $opp[] = [
                'query' => $qText,
                'url' => dossierNormPath((string) ($qRow['page'] ?? '/')),
                'impresiones' => (int) ($qRow['impressions'] ?? 0),
                'clics' => (int) ($qRow['clicks'] ?? 0),
                'ctr_pct' => round(((float) ($qRow['ctr'] ?? 0)) * 100, 1),
                'posicion' => round((float) ($qRow['position'] ?? 0), 1),
                'clics_potenciales' => (int) ($qRow['gain'] ?? $qRow['ctrGain'] ?? 0),
            ];
            if (count($opp) >= 14) {
                break;
            }
        }

        // Lectura de keywords determinista: reemplaza al botón "Keywords IA" separado.
        $slimQ = static function (array $rows, int $max): array {
            $out = [];
            foreach (array_slice($rows, 0, $max) as $r) {
                if (!is_array($r) || trim((string) ($r['q'] ?? '')) === '') {
                    continue;
                }
                $out[] = [
                    'query' => (string) $r['q'],
                    'clics' => (int) ($r['clicks'] ?? 0),
                    'impresiones' => (int) ($r['impressions'] ?? 0),
                    'posicion' => round((float) ($r['position'] ?? 0), 1),
                    'delta_clics' => (int) ($r['dClicks'] ?? 0),
                    'delta_impresiones' => (int) ($r['dImpr'] ?? 0),
                    'nueva' => !empty($r['isNew']),
                ];
            }
            return $out;
        };
        $kwSummary = is_array($kw['summary'] ?? null) ? $kw['summary'] : [];
        $kwRising = $slimQ($buckets['rising'] ?? [], 8);
        $kwFalling = $slimQ($buckets['falling'] ?? [], 8);

        $topQueries = [];
        foreach (array_slice($buckets['top'] ?? [], 0, 12) as $qRow) {
            if (!is_array($qRow)) {
                continue;
            }
            $topQueries[] = [
                'query' => (string) ($qRow['q'] ?? ''),
                'clics' => (int) ($qRow['clicks'] ?? 0),
                'impresiones' => (int) ($qRow['impressions'] ?? 0),
                'posicion' => round((float) ($qRow['position'] ?? 0), 1),
            ];
        }

        $fallingPages = $pages;
        usort($fallingPages, static fn ($a, $b) => ((int) ($a['deltaClicks'] ?? 0)) <=> ((int) ($b['deltaClicks'] ?? 0)));
        $drops = [];
        foreach ($fallingPages as $p) {
            if (!is_array($p) || (int) ($p['deltaClicks'] ?? 0) >= 0) {
                continue;
            }
            $drops[] = [
                'path' => (string) ($p['path'] ?? '/'),
                'clics_28d' => (int) ($p['clicks'] ?? 0),
                'clics_previos' => (int) ($p['prevClicks'] ?? 0),
                'delta_clics' => (int) ($p['deltaClicks'] ?? 0),
                'posicion' => round((float) ($p['position'] ?? 0), 1),
            ];
            if (count($drops) >= 5) {
                break;
            }
        }

        $crawlAlerts = [];
        foreach ($pages as $p) {
            if (!is_array($p)) {
                continue;
            }
            $tone = (string) ($p['indexTone'] ?? '');
            $redir = (int) ($p['redirectCount'] ?? 0);
            $xRob = strtolower((string) ($p['xRobots'] ?? ''));
            if (($tone !== '' && $tone !== 'indexed') || $redir > 0 || str_contains($xRob, 'noindex')) {
                $crawlAlerts[] = [
                    'path' => (string) ($p['path'] ?? '/'),
                    'estado' => (string) (($p['indexLabel'] ?? '') ?: ($tone ?: 'alerta')),
                    'motivo' => ersClip((string) (($p['indexReason'] ?? '') ?: ($redir > 0 ? "redirecciones={$redir}" : $xRob)), 120),
                    'ultimo_rastreo' => (string) ($p['lastCrawl'] ?? ''),
                ];
            }
            if (count($crawlAlerts) >= 6) {
                break;
            }
        }

        $cannibal = [];
        foreach (array_slice($buckets['cannibal'] ?? [], 0, 3) as $cRow) {
            if (!is_array($cRow)) {
                continue;
            }
            $cUrls = [];
            foreach (array_slice(is_array($cRow['pages'] ?? null) ? $cRow['pages'] : [], 0, 3) as $cp) {
                $cUrls[] = dossierNormPath(is_array($cp) ? (string) ($cp['url'] ?? $cp['page'] ?? '') : (string) $cp);
            }
            $cannibal[] = [
                'query' => (string) ($cRow['q'] ?? ''),
                'urls' => $cUrls,
            ];
        }

        $gscCtx = [
            'estado' => 'conectado',
            'periodo_28d' => [
                'clics' => (int) ($search['clicks'] ?? 0),
                'impresiones' => (int) ($search['impressions'] ?? 0),
                'ctr_pct' => round(((float) ($search['ctr'] ?? 0)) * 100, 2),
                'posicion_media' => round((float) ($search['position'] ?? 0), 1),
                'variacion_vs_previo' => [
                    'clics_delta' => (int) ($search['clicksDelta'] ?? 0),
                    'impresiones_delta' => (int) ($search['impressionsDelta'] ?? 0),
                    'ctr_delta_pp' => round(((float) ($search['ctrDelta'] ?? 0)) * 100, 2),
                    'posicion_delta' => round((float) ($search['positionDelta'] ?? 0), 2),
                ],
            ],
            'top_queries' => $topQueries,
            'resumen_keywords' => [
                'queries_visibles' => (int) ($kwSummary['queries'] ?? 0),
                'clics_recuperables_estimados' => (int) ($kwSummary['potentialClicks'] ?? 0),
                'clics_en_queries_anonimizadas' => $kwSummary['hiddenClicks'] ?? null,
                'porcentaje_clics_marca' => round(((float) ($kwSummary['brandShare'] ?? 0)) * 100),
            ],
            'queries_en_alza' => $kwRising,
            'queries_cayendo' => $kwFalling,
            'oportunidades_4_20_bajo_ctr' => $opp,
            'canibalizacion' => $cannibal,
            'paginas_caida_fuerte' => $drops,
            'indexacion_rastreo' => [
                'total_inventario' => (int) ($inv['total'] ?? count($pages)),
                'fuera_de_indice' => (int) ($inv['notIndexed'] ?? 0),
                'alertas_url' => $crawlAlerts,
            ],
        ];
    } else {
        $missing[] = 'gsc';
    }

    // 2. Google Analytics 4 (GA4)
    $gaCtx = 'sin_datos';
    $ga = is_array($dossier['ga'] ?? null) ? $dossier['ga'] : null;
    if (!empty($sources['ga4']) && is_array($ga)) {
        $sessions = (int) ($ga['current']['sessions'] ?? $ga['totals']['sessions'] ?? 0);
        $prevSessions = (int) ($ga['previous']['sessions'] ?? 0);
        $orgSessions = (int) ($ga['organic']['sessions'] ?? 0);
        $keyEvents = (int) ($ga['keyEvents'] ?? 0);
        $contacts = (int) ($ga['contacts'] ?? 0);
        $effectiveLeads = max($contacts, $keyEvents);
        $gscClicks = (int) ($dossier['search']['clicks'] ?? 0);

        $channels = [];
        foreach (array_slice(is_array($ga['channels'] ?? null) ? $ga['channels'] : [], 0, 5) as $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $channels[] = [
                'canal' => (string) ($ch['name'] ?? ''),
                'sesiones' => (int) ($ch['sessions'] ?? 0),
                'eventos_clave' => (int) ($ch['keyEvents'] ?? 0),
            ];
        }

        $leaks = [];
        $rankedPages = is_array($dossier['pages'] ?? null) ? $dossier['pages'] : [];
        usort($rankedPages, static fn ($a, $b) => ((int) ($b['ga']['sessions'] ?? 0) + (int) ($b['clicks'] ?? 0))
            <=> ((int) ($a['ga']['sessions'] ?? 0) + (int) ($a['clicks'] ?? 0)));
        foreach ($rankedPages as $p) {
            if (!is_array($p)) {
                continue;
            }
            $pSess = (int) ($p['ga']['sessions'] ?? 0);
            $pClicks = (int) ($p['clicks'] ?? 0);
            $pCts = is_array($p['ga']['contacts'] ?? null)
                ? ((int) ($p['ga']['contacts']['whatsapp'] ?? 0) + (int) ($p['ga']['contacts']['llamada'] ?? 0) + (int) ($p['ga']['contacts']['formulario'] ?? 0) + (int) ($p['ga']['contacts']['email'] ?? 0))
                : 0;
            $pEv = (int) ($p['ga']['keyEvents'] ?? 0);
            if (($pSess >= 8 || $pClicks >= 10) && max($pCts, $pEv) === 0) {
                $leaks[] = [
                    'path' => (string) ($p['path'] ?? '/'),
                    'sesiones' => $pSess,
                    'clics_gsc' => $pClicks,
                    'contactos' => 0,
                ];
            }
            if (count($leaks) >= 5) {
                break;
            }
        }

        $rateSess = $sessions > 0 ? round(($effectiveLeads / $sessions) * 100, 2) : 0.0;
        $rateGsc = $gscClicks > 0 ? round(($effectiveLeads / $gscClicks) * 100, 2) : null;
        $bd = is_array($ga['contactBreakdown'] ?? null) ? $ga['contactBreakdown'] : [];

        $gaCtx = [
            'estado' => 'conectado',
            'sesiones_28d' => $sessions,
            'sesiones_previas_28d' => $prevSessions,
            'sesiones_organicas_28d' => $orgSessions,
            'canales_principales' => $channels,
            'eventos_clave_instrumentados' => !empty($sources['keyEvents']),
            'conversiones_contacto' => [
                'contactos_totales' => $contacts,
                'eventos_clave_totales' => $keyEvents,
                'whatsapp' => (int) ($bd['whatsapp'] ?? 0),
                'llamadas' => (int) ($bd['llamada'] ?? 0),
                'formularios' => (int) ($bd['formulario'] ?? 0),
                'email' => (int) ($bd['email'] ?? 0),
            ],
            'cruce_trafico_vs_contacto' => [
                'tasa_contacto_sobre_sesiones_pct' => $rateSess,
                'tasa_contacto_sobre_clics_gsc_pct' => $rateGsc,
                'landings_con_trafico_sin_contacto' => $leaks,
            ],
        ];
    } else {
        $missing[] = 'ga4';
        $gaMsg = trim((string) ($dossier['gaMeta']['message'] ?? ''));
        $missingNotes['ga4'] = $gaMsg !== '' ? $gaMsg : 'Propiedad GA4 pendiente de vincular en Host';
    }

    // 3. DataForSEO (SERP, Local Pack, AI Overview Citations, Rival On-Page, Search Volume & Keyword Gap)
    $serpCtx = 'sin_datos';
    $serpPacks = seoAuditSerpPacks($dossier);
    $kwMetrics = is_array($dossier['keywordMetrics'] ?? null) ? $dossier['keywordMetrics'] : [];
    $compGap = is_array($dossier['competitorGap'] ?? null) ? $dossier['competitorGap'] : ['domain' => '', 'keywords' => []];
    if ($serpPacks !== []) {
        $cuts = [];
        foreach (array_slice($serpPacks, 0, 3) as $pack) {
            $aio = is_array($pack['aiOverview'] ?? null) ? $pack['aiOverview'] : [];
            $rows = seoAuditSerpRows($dossier, $pack);
            $oursRow = null;
            $rivalRows = [];
            foreach ($rows as $r) {
                if (($r['role'] ?? '') === 'ours' && $oursRow === null) {
                    $oursRow = $r;
                } elseif (($r['role'] ?? '') === 'rival' && count($rivalRows) < 5) {
                    $entry = [
                        'dominio' => (string) ($r['domain'] ?? ''),
                        'posicion' => $r['rank'] ?? null,
                        'url' => (string) ($r['url'] ?? ''),
                        'title' => ersClip((string) ($r['title'] ?? ''), 120),
                        'descripcion' => ersClip((string) ($r['description'] ?? ''), 140),
                    ];
                    if (($r['h1'] ?? '') !== '') {
                        $entry['h1'] = (string) $r['h1'];
                    }
                    if (!empty($r['h2'])) {
                        $entry['h2'] = array_slice((array) $r['h2'], 0, 5);
                    }
                    if (($r['words'] ?? null) !== null) {
                        $entry['palabras'] = (int) $r['words'];
                    }
                    if (!empty($r['schema'])) {
                        $entry['schema'] = array_slice((array) $r['schema'], 0, 6);
                    }
                    if (($r['onpageScore'] ?? null) !== null) {
                        $entry['onpage_score'] = $r['onpageScore'];
                    }
                    if (($r['rating'] ?? null) !== null) {
                        $entry['rating_serp'] = $r['rating'];
                        $entry['resenas_serp'] = $r['reviews'] ?? null;
                    }
                    $rivalRows[] = $entry;
                }
            }
            $paa = [];
            foreach (array_slice(is_array($pack['peopleAlsoAsk'] ?? null) ? $pack['peopleAlsoAsk'] : [], 0, 6) as $q) {
                $qt = trim(is_array($q) ? (string) ($q['question'] ?? $q['title'] ?? '') : (string) $q);
                if ($qt !== '') {
                    $paa[] = $qt;
                }
            }
            $aiRefs = [];
            foreach (array_slice(is_array($aio['references'] ?? null) ? $aio['references'] : [], 0, 5) as $ref) {
                if (is_array($ref) && (($ref['domain'] ?? '') !== '' || ($ref['url'] ?? '') !== '')) {
                    $aiRefs[] = [
                        'dominio' => (string) ($ref['domain'] ?? ''),
                        'url' => (string) ($ref['url'] ?? ''),
                        'titulo' => (string) ($ref['title'] ?? ''),
                    ];
                }
            }
            $cuts[] = [
                'keyword' => (string) ($pack['keyword'] ?? ''),
                'ubicacion' => (string) (($pack['locationLabel'] ?? '') !== '' ? $pack['locationLabel'] : ($pack['locationName'] ?? 'Chile')),
                'url_objetivo' => (string) ($pack['path'] ?? '/'),
                'posicion_organica' => ($pack['position'] ?? null) !== null ? (int) $pack['position'] : 'fuera_top_20',
                'local_pack_maps' => !empty($pack['localPack']),
                'local_pack_posicion_propia' => $pack['localPackOursRank'] ?? null,
                'local_pack_competidores' => array_slice(is_array($pack['localPackItems'] ?? null) ? $pack['localPackItems'] : [], 0, 4),
                'ai_overview' => [
                    'presente' => !empty($aio['present']),
                    'cita_al_sitio' => seoAuditSerpCited($dossier, $pack),
                    'extracto' => DataForSeoService::cleanAiExcerpt((string) ($aio['excerpt'] ?? ''), 240),
                    'fuentes_citadas' => $aiRefs,
                ],
                'people_also_ask' => $paa,
                'busquedas_relacionadas' => array_slice(is_array($pack['relatedSearches'] ?? null) ? $pack['relatedSearches'] : [], 0, 8),
                'onpage_propio' => [
                    'palabras' => $oursRow['words'] ?? null,
                    'h1' => ersClip((string) ($oursRow['h1'] ?? ''), 100),
                    'h2' => is_array($oursRow['h2'] ?? null) ? array_slice($oursRow['h2'], 0, 5) : [],
                    'schema' => is_array($oursRow['schema'] ?? null) ? array_slice($oursRow['schema'], 0, 6) : [],
                ],
                'competidores_top5' => $rivalRows,
            ];
        }
        $serpCtx = [
            'estado' => 'conectado',
            'cortes' => $cuts,
            'metricas_keywords_chile' => array_values(array_slice($kwMetrics, 0, 18)),
            'brecha_keywords_rival_lider' => !empty($compGap['keywords']) ? $compGap : 'sin_datos',
        ];
    } else {
        $missing[] = 'dataforseo';
        $missingNotes['dataforseo'] = 'Sin caché SERP de DataForSEO disponible para esta pasada';
    }

    // 4. Google Maps (Places / GBP)
    $mapsCtx = 'sin_datos';
    $gbp = is_array($dossier['gbp'] ?? null) ? $dossier['gbp'] : [];
    if (!empty($gbp['ok'])) {
        $rating = $gbp['rating'] ?? null;
        $revCount = (int) ($gbp['userRatingCount'] ?? 0);
        $revDelta = (int) ($gbp['reviewsDelta'] ?? 0);
        $photos = (int) ($gbp['photosCount'] ?? 0);
        $hasHours = !empty($gbp['regularOpeningHours']);
        $activity = $revDelta > 0
            ? "activa (+{$revDelta} reseñas recientes)"
            : ($revCount >= 15 && (float) $rating >= 4.2 ? 'sólida sin nuevas reseñas 28d' : ($revCount < 10 ? 'baja tracción de reseñas' : 'estable'));
        $siteNap = is_array($dossier['siteNap'] ?? null) ? $dossier['siteNap'] : [];

        $mapsCtx = [
            'estado' => 'conectado',
            'nombre_ficha' => (string) ($gbp['displayName'] ?? ''),
            'categoria' => (string) ($gbp['primaryTypeDisplayName'] ?? ''),
            'calificacion_promedio' => $rating,
            'cantidad_resenas' => $revCount,
            'delta_resenas_28d' => $revDelta,
            'fotos_ficha' => $photos,
            'horarios_cargados' => $hasHours,
            'senal_actividad_local' => $activity,
            'direccion_oficial' => (string) ($gbp['formattedAddress'] ?? ''),
            'telefono_oficial' => trim((string) (($gbp['internationalPhoneNumber'] ?? '') ?: ($gbp['nationalPhoneNumber'] ?? ''))),
            'consistencia_en_web' => [
                'schema_local_presente' => !empty($siteNap['hasLocalSchema']),
                'link_maps_presente' => !empty($siteNap['hasMapsLink']),
            ],
        ];
    } else {
        $missing[] = 'google_maps';
        $missingNotes['google_maps'] = !empty($gbp['linked'])
            ? 'placeId vinculado pero sin caché fresca de Places'
            : 'Sin placeId vinculado en Google Maps';
    }

    // 5. PageSpeed Insights (PSI)
    $psiCtx = 'sin_datos';
    $psiPages = is_array($dossier['psi']['pages'] ?? null) ? $dossier['psi']['pages'] : [];
    if (!empty($sources['psi']) && $psiPages !== []) {
        $homeUrl = 'https://' . $host . '/';
        $homePsi = is_array($dossier['psi']['home'] ?? null) ? $dossier['psi']['home'] : ($psiPages[$homeUrl] ?? null);
        $formatPsi = static function (string $u, array $r): array {
            $desk = is_numeric($r['scoreDesktop'] ?? null)
                ? (int) $r['scoreDesktop']
                : (is_numeric($r['desktop']['score'] ?? null) ? (int) $r['desktop']['score'] : null);
            return [
                'path' => dossierNormPath($u),
                'movil_score' => $r['score'] ?? null,
                'desktop_score' => $desk,
                'seo_score' => $r['seo'] ?? null,
                'lcp' => (string) ($r['lcp'] ?? ''),
                'cls' => (string) ($r['cls'] ?? ''),
                'inp' => (string) ($r['inp'] ?? ''),
                'crux_field' => (string) ($r['field'] ?? ''),
            ];
        };
        $internalPsi = [];
        foreach ($psiPages as $u => $r) {
            if (!is_array($r)) {
                continue;
            }
            if (dossierNormPath((string) $u) === '/') {
                if (!is_array($homePsi)) {
                    $homePsi = $r;
                }
                continue;
            }
            $internalPsi[] = $formatPsi((string) $u, $r);
            if (count($internalPsi) >= 6) {
                break;
            }
        }
        $psiCtx = [
            'estado' => 'conectado',
            'home' => is_array($homePsi) ? $formatPsi($homeUrl, $homePsi) : 'sin_datos',
            'urls_internas_auditadas' => $internalPsi,
        ];
    } else {
        $missing[] = 'pagespeed';
        $missingNotes['pagespeed'] = 'Sin mediciones de PageSpeed en caché';
    }

    $geo = is_array($dossier['geo'] ?? null) ? $dossier['geo'] : [];
    return [
        'sitio' => $host,
        'cliente' => (string) ($dossier['client']['name'] ?? $host),
        'arquitectura_single_page' => !empty($dossier['singlePage']),
        'fuentes_sin_datos' => $missing,
        'detalle_fuentes_sin_datos' => $missingNotes,
        'gsc' => $gscCtx,
        'ga4' => $gaCtx,
        'dataforseo' => $serpCtx,
        'google_maps' => $mapsCtx,
        'pagespeed' => $psiCtx,
        'geo_archivos' => [
            'robots_txt_ok' => !empty($geo['robots']['ok']),
            'bots_ia_bloqueados' => array_values(array_slice(is_array($geo['robots']['blocked'] ?? null) ? $geo['robots']['blocked'] : [], 0, 6)),
            'llms_txt_ok' => !empty($geo['llms']['ok']),
            'llms_tiene_servicios' => !empty($geo['llms']['hasServices']),
            'llms_tiene_cobertura' => !empty($geo['llms']['hasCoverage']),
            'llms_tiene_contacto' => !empty($geo['llms']['hasContact']),
        ],
    ];
}

function seoAuditComputeHealth(array $dossier, array $allFindings): array
{
    $search = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
    $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
    $critCount = 0;
    foreach ($allFindings as $f) {
        if (is_array($f) && (int) ($f['severity'] ?? 0) >= 3) {
            $critCount++;
        }
    }
    $health = ersComputeSeoStars([
        'available' => !empty($dossier['sources']['gsc']),
        'clicks' => (int) ($search['clicks'] ?? 0),
        'deltaClicks' => (int) ($search['clicksDelta'] ?? 0),
        'critical' => $critCount,
        'notIndexed' => (int) ($dossier['inventory']['notIndexed'] ?? 0),
        'potentialClicks' => (int) ($kw['summary']['potentialClicks'] ?? 0),
        'mapsDown' => (($dossier['gbp']['businessStatus'] ?? 'OPERATIONAL') !== 'OPERATIONAL' && !empty($dossier['gbp']['ok'])),
    ]);
    $health['critical'] = $critCount;
    return $health;
}

/**
 * Info de Oro para Antigravity: telemetría verificada 100% real de las 5 APIs + reglas de arquitectura.
 * Evita recetas de código a ciegas; le entrega a Antigravity la verdad externa exacta para cruzar con el repo local.
 */
function seoAuditBuildGoldenInfo(
    array $dossier,
    array $findings,
    array $health,
    string $focus = 'integral',
    ?array $insights = null
): string {
    $host = (string) ($dossier['host'] ?? '');
    if ($host === '' || empty($dossier['ok'])) {
        return '';
    }
    $focus = seoAuditNormalizeFocus($focus);
    $clientName = (string) ($dossier['client']['name'] ?? $host);
    $singlePage = !empty($dossier['singlePage']);
    $sources = is_array($dossier['sources'] ?? null) ? $dossier['sources'] : [];
    $freshness = is_array($dossier['freshness'] ?? null) ? $dossier['freshness'] : [];
    $kwMetrics = is_array($dossier['keywordMetrics'] ?? null) ? $dossier['keywordMetrics'] : [];
    $compGap = is_array($dossier['competitorGap'] ?? null) ? $dossier['competitorGap'] : ['domain' => '', 'keywords' => []];

    $fmtAge = static function (int $ts): string {
        if ($ts <= 0) {
            return 'sin sello';
        }
        $diff = max(0, time() - $ts);
        if ($diff < 3600) {
            return 'hace ' . max(1, (int) round($diff / 60)) . 'm';
        }
        if ($diff < 86400) {
            return 'hace ' . (int) round($diff / 3600) . 'h';
        }
        return 'hace ' . (int) round($diff / 86400) . 'd (' . gmdate('Y-m-d', $ts) . ')';
    };

    $kwMetaStr = static function (string $query) use ($kwMetrics): string {
        $key = function_exists('mb_strtolower') ? mb_strtolower(trim($query), 'UTF-8') : strtolower(trim($query));
        $m = $kwMetrics[$key] ?? null;
        if (!is_array($m)) {
            return '';
        }
        $bits = [];
        if (($m['volume'] ?? null) !== null) {
            $bits[] = 'vol Chile ' . $m['volume'] . '/mes';
        }
        if (($m['cpc'] ?? null) !== null && (float) $m['cpc'] > 0) {
            $bits[] = 'CPC US$' . $m['cpc'];
        }
        if (($m['difficulty'] ?? null) !== null) {
            $bits[] = 'KD ' . $m['difficulty'] . '/100';
        }
        if (($m['intent'] ?? '') !== '') {
            $bits[] = 'intención ' . $m['intent'];
        }
        return $bits !== [] ? ' [' . implode(' · ', $bits) . ']' : '';
    };

    $focusLabel = match ($focus) {
        'seo' => 'Foco Tráfico Orgánico (SEO Técnico + IA / GEO)',
        'cro' => 'Foco Conversión Comercial (CRO + Leads WhatsApp/Llamadas/Formularios)',
        default => 'Foco Integral (SEO + IA / GEO + Conversión Comercial)',
    };
    $stars = (int) ($health['stars'] ?? 0);
    $starIcons = $stars > 0 ? str_repeat('★', $stars) . str_repeat('☆', max(0, 5 - $stars)) : 'Sin calificar';
    $archRule = $singlePage
        ? '**ARQUITECTURA ONE-PAGE ESTRICTA:** Este sitio opera exclusivamente en una sola página principal (`index.html` / `/`). **PROHIBIDO** proponer o crear nuevas landings internas, páginas por comuna o rutas secundarias. Toda optimización SEO, GEO y CRO debe concentrarse en el `index` único.'
        : '**ARQUITECTURA ABIERTA:** Se permite optimizar URLs existentes y, solo si la demanda real medida en GSC / DataForSEO lo justifica con claridad, proponer secciones nuevas o páginas específicas.';

    $out = [];
    $out[] = "# INFO DE ORO (TELEMETRÍA VERIFICADA) — {$host}\n"
        . "- **Cliente / Proyecto:** {$clientName} (`https://{$host}/`)\n"
        . "- **Estado de Salud ERS:** {$starIcons} ({$stars}/5) — " . (string) ($health['label'] ?? '') . ' · ' . (string) ($health['advice'] ?? '') . "\n"
        . "- **Modo Operativo:** {$focusLabel}\n"
        . "- {$archRule}\n\n"
        . "## Misión para Antigravity\n"
        . "Tienes acceso directo al **100% del código fuente actual en este repositorio**. Este documento NO es una receta a ciegas: es la **telemetría privada verificada de nuestras APIs externas** (lo único que no puedes ver desde el repo).\n"
        . "1. **Cruza esta evidencia real contra el código completo del repositorio local.** Si alguna alerta del HTML publicado ya fue corregida en el código local (deploy pendiente), descártala.\n"
        . "2. **Dame los lineamientos estratégicos priorizados por retorno real** (o ejecútalos si te lo pido) respetando las queries marcadas como `PROTEGER`.\n"
        . "3. **Stack nativo obligatorio:** HTML5 semántico (un solo `<h1>`, jerarquía `<h2>`→`<h3>` limpia), CSS3 nativo mobile-first, Vanilla JS modular y PHP puro cuando aplique. Cero frameworks pesados, cero plugins WP, cero datos o NAP inventados.";

    // Síntesis ejecutiva previa de Gemini (si existe), claramente marcada como lectura orientativa
    $diag = is_array($insights) ? trim((string) ($insights['diagnostico_ejecutivo'] ?? $insights['resumenSimple'] ?? '')) : '';
    if ($diag !== '') {
        $verdictTag = (($insights['veredicto'] ?? '') === 'mantener') ? 'MANTENER (NO TOCAR LO QUE YA RINDE)' : 'INTERVENIR CON PRECISIÓN';
        $out[] = "## Síntesis Ejecutiva Previa (ERS · Veredicto: {$verdictTag})\n" . $diag;
    }

    // 1. Matriz de estado de APIs
    $serpPacks = seoAuditSerpPacks($dossier);
    $apiLines = [
        '## 1. Matriz de Conexión y Frescura de APIs',
        '- **Google Search Console (GSC):** ' . (!empty($sources['gsc']) ? 'CONECTADA (' . $fmtAge((int) ($freshness['gsc']['updatedAt'] ?? 0)) . ')' : 'SIN DATOS (no inventar clics ni queries)'),
        '- **Google Analytics 4 (GA4):** ' . (!empty($sources['ga4'])
            ? 'CONECTADA (' . $fmtAge((int) ($freshness['ga4']['updatedAt'] ?? 0)) . ') · Eventos clave de contacto: ' . (!empty($sources['keyEvents']) ? 'INSTRUMENTADOS' : 'NO CONFIGURADOS AÚN (0 eventos = falta medición, NO falla de diseño)')
            : 'SIN VINCULAR' . (($dossier['gaMeta']['message'] ?? '') !== '' ? ' (' . $dossier['gaMeta']['message'] . ')' : '') . ' — no asumir tasa de conversión'),
        '- **DataForSEO (SERP + Rivales On-Page + Volumen):** ' . ($serpPacks !== []
            ? 'CONECTADA (' . count($serpPacks) . ' corte(s) SERP en `' . ((string) ($dossier['serpLocation']['label'] ?: ($dossier['serpLocation']['name'] ?: 'Chile'))) . '`)'
            : 'SIN DATOS SERP' . (($dossier['serpError'] ?? '') !== '' ? ' (' . $dossier['serpError'] . ')' : '')),
        '- **Google Business Profile / Maps:** ' . (!empty($sources['gbp'])
            ? 'CONECTADA (' . $fmtAge((int) ($freshness['gbp']['updatedAt'] ?? 0)) . ')'
            : 'SIN FICHA VINCULADA — prohibido inventar dirección, rating o reseñas locales'),
        '- **PageSpeed Insights (CWV):** ' . (!empty($sources['psi'])
            ? 'CONECTADA (' . $fmtAge((int) ($freshness['psi']['updatedAt'] ?? 0)) . ')'
            : 'SIN MEDICIÓN EN CACHÉ'),
        '- **HTML Scrapeado en Producción:** ' . ((int) ($dossier['domProgress']['done'] ?? 0)) . '/' . ((int) ($dossier['domProgress']['total'] ?? 0)) . ' URLs (' . $fmtAge((int) ($freshness['dom']['updatedAt'] ?? 0)) . ')',
    ];
    $out[] = implode("\n", $apiLines);

    // 2. Search Console
    if (!empty($sources['gsc'])) {
        $s = is_array($dossier['search'] ?? null) ? $dossier['search'] : [];
        $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
        $buckets = is_array($kw['buckets'] ?? null) ? $kw['buckets'] : [];
        $kwSum = is_array($kw['summary'] ?? null) ? $kw['summary'] : [];
        $w = is_array($dossier['windows'] ?? null) ? $dossier['windows'] : [];

        $gscBlock = [];
        $gscBlock[] = '## 2. Google Search Console (Demanda Orgánica Real)';
        $gscBlock[] = '- **Ventana 28d (' . ($w['start'] ?? '') . ' a ' . ($w['end'] ?? '') . '):** '
            . (int) ($s['clicks'] ?? 0) . ' clics (Δ ' . ((int) ($s['clicksDelta'] ?? 0) >= 0 ? '+' : '') . (int) ($s['clicksDelta'] ?? 0) . ') · '
            . (int) ($s['impressions'] ?? 0) . ' impresiones (Δ ' . ((int) ($s['impressionsDelta'] ?? 0) >= 0 ? '+' : '') . (int) ($s['impressionsDelta'] ?? 0) . ') · '
            . 'CTR ' . round(((float) ($s['ctr'] ?? 0)) * 100, 2) . '% · '
            . 'Posición media ' . round((float) ($s['position'] ?? 0), 1);
        if ($kwSum !== []) {
            $gscBlock[] = '- **Estructura de demanda:** ' . (int) ($kwSum['queries'] ?? 0) . ' queries visibles · '
                . round(((float) ($kwSum['brandShare'] ?? 0)) * 100) . '% clics de marca · '
                . '+' . (int) ($kwSum['potentialClicks'] ?? 0) . ' clics recuperables estimados en pos 4–20 / bajo CTR.';
        }
        $devs = [];
        foreach (is_array($dossier['devices'] ?? null) ? $dossier['devices'] : [] as $dv) {
            if (is_array($dv) && ($dv['name'] ?? '') !== '') {
                $dImpr = (int) ($dv['impressions'] ?? 0);
                $dClicks = (int) ($dv['clicks'] ?? 0);
                $dCtr = $dImpr > 0 ? round(($dClicks / $dImpr) * 100, 1) : 0;
                $devs[] = ucfirst(strtolower((string) $dv['name'])) . ": {$dClicks} clics / {$dImpr} imp (CTR {$dCtr}%)";
            }
        }
        if ($devs !== []) {
            $gscBlock[] = '- **Dispositivos:** ' . implode(' · ', $devs);
        }

        // Top Queries a PROTEGER
        $topRows = array_slice(is_array($buckets['top'] ?? null) ? $buckets['top'] : [], 0, 12);
        if ($topRows !== []) {
            $gscBlock[] = "\n### Queries Principales (PROTEGER las que ya traen clics)";
            foreach ($topRows as $r) {
                if (!is_array($r) || trim((string) ($r['q'] ?? '')) === '') {
                    continue;
                }
                $q = (string) $r['q'];
                $cl = (int) ($r['clicks'] ?? 0);
                $im = (int) ($r['impressions'] ?? 0);
                $pos = round((float) ($r['position'] ?? 0), 1);
                $tag = $cl > 0 ? '[PROTEGER] ' : '';
                $gscBlock[] = "- {$tag}«{$q}» — {$cl} clics · {$im} imp · pos {$pos}" . $kwMetaStr($q);
            }
        }

        // Oportunidades Striking Distance + Low CTR
        $oppRows = [];
        $seenOpp = [];
        foreach (array_merge($buckets['striking'] ?? [], $buckets['lowCtr'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $q = trim((string) ($r['q'] ?? ''));
            if ($q === '' || isset($seenOpp[strtolower($q)])) {
                continue;
            }
            $seenOpp[strtolower($q)] = true;
            $oppRows[] = $r;
            if (count($oppRows) >= 14) {
                break;
            }
        }
        if ($oppRows !== []) {
            $gscBlock[] = "\n### Oportunidades de Crecimiento Rápido (Posición 4–20 y Bajo CTR)";
            foreach ($oppRows as $r) {
                $q = (string) $r['q'];
                $pPath = dossierNormPath((string) ($r['page'] ?? '/'));
                $cl = (int) ($r['clicks'] ?? 0);
                $im = (int) ($r['impressions'] ?? 0);
                $ctr = round(((float) ($r['ctr'] ?? 0)) * 100, 1);
                $pos = round((float) ($r['position'] ?? 0), 1);
                $gain = (int) ($r['gain'] ?? $r['ctrGain'] ?? 0);
                $gscBlock[] = "- «{$q}» en `{$pPath}` — pos {$pos} · {$im} imp · {$cl} clics (CTR {$ctr}%) · potencial +{$gain} clics" . $kwMetaStr($q);
            }
        }

        // Canibalización / Caídas si existen
        $cann = array_slice(is_array($buckets['cannibal'] ?? null) ? $buckets['cannibal'] : [], 0, 3);
        if ($cann !== []) {
            $gscBlock[] = "\n### Canibalización Detectada";
            foreach ($cann as $cRow) {
                if (!is_array($cRow)) {
                    continue;
                }
                $cUrls = [];
                foreach (array_slice(is_array($cRow['pages'] ?? null) ? $cRow['pages'] : [], 0, 3) as $cp) {
                    $cUrls[] = '`' . dossierNormPath(is_array($cp) ? (string) ($cp['url'] ?? $cp['page'] ?? '') : (string) $cp) . '`';
                }
                $gscBlock[] = '- «' . (string) ($cRow['q'] ?? '') . '» repartida entre ' . implode(' vs ', $cUrls);
            }
        }
        $out[] = implode("\n", $gscBlock);
    }

    // 3. DataForSEO 100%
    if ($serpPacks !== []) {
        $dfsBlock = ['## 3. Inteligencia Competitiva DataForSEO (SERP, Mapa, IA y Radiografía On-Page Rivales)'];
        foreach (array_slice($serpPacks, 0, 3) as $idx => $pack) {
            $n = $idx + 1;
            $kwStr = (string) ($pack['keyword'] ?? '');
            $locStr = (string) (($pack['locationLabel'] ?? '') !== '' ? $pack['locationLabel'] : ($pack['locationName'] ?? 'Chile'));
            $posVal = ($pack['position'] ?? null) !== null ? '#' . (int) $pack['position'] : 'Fuera del Top 20';
            $aio = is_array($pack['aiOverview'] ?? null) ? $pack['aiOverview'] : [];
            $cited = seoAuditSerpCited($dossier, $pack);

            $dfsBlock[] = "\n### Corte SERP {$n}: «{$kwStr}» en {$locStr}" . $kwMetaStr($kwStr);
            $dfsBlock[] = "- **Posición orgánica actual:** {$posVal} (URL objetivo: `" . (string) ($pack['path'] ?? '/') . "`)";

            // Local Pack Maps
            $lpItems = is_array($pack['localPackItems'] ?? null) ? $pack['localPackItems'] : [];
            if (!empty($pack['localPack'])) {
                $oursLp = ($pack['localPackOursRank'] ?? null) !== null ? 'Sí (#' . (int) $pack['localPackOursRank'] . ')' : 'No aparecemos en el Top Pack';
                $dfsBlock[] = "- **Local Pack (Google Maps en SERP):** Presente · Nuestra presencia: {$oursLp}";
                foreach (array_slice($lpItems, 0, 3) as $lp) {
                    if (!is_array($lp)) {
                        continue;
                    }
                    $lpRating = ($lp['rating'] ?? null) !== null ? $lp['rating'] . '★' : 'sin rating';
                    $lpRevs = ($lp['reviews'] ?? null) !== null ? $lp['reviews'] . ' reseñas' : '0 reseñas';
                    $lpDom = ($lp['domain'] ?? '') !== '' ? ' (' . $lp['domain'] . ')' : '';
                    $dfsBlock[] = '  - Maps #' . (int) ($lp['rank'] ?? 0) . ': **' . (string) ($lp['title'] ?? '') . "**{$lpDom} — {$lpRating}, {$lpRevs}";
                }
            } else {
                $dfsBlock[] = '- **Local Pack (Google Maps en SERP):** No se dispara para esta búsqueda';
            }

            // AI Overview + Referencias citadas
            if (!empty($aio['present'])) {
                $dfsBlock[] = '- **AI Overview (Respuesta IA de Google):** Presente · ¿Cita a nuestro sitio?: ' . ($cited ? 'SÍ' : 'NO');
                $cleanEx = DataForSeoService::cleanAiExcerpt((string) ($aio['excerpt'] ?? ''), 280);
                if ($cleanEx !== '') {
                    $dfsBlock[] = '  - Extracto IA: «' . $cleanEx . '»';
                }
                $refs = is_array($aio['references'] ?? null) ? $aio['references'] : [];
                if ($refs !== []) {
                    $refStrs = [];
                    foreach (array_slice($refs, 0, 5) as $ref) {
                        if (is_array($ref)) {
                            $refStrs[] = ((string) ($ref['domain'] ?? '')) . (($ref['url'] ?? '') !== '' ? ' (' . $ref['url'] . ')' : '');
                        }
                    }
                    if ($refStrs !== []) {
                        $dfsBlock[] = '  - **Fuentes citadas por Google IA:** ' . implode(' · ', $refStrs);
                    }
                }
            } else {
                $dfsBlock[] = '- **AI Overview:** No presente en esta query';
            }

            // Comparativa On-Page propia vs Top Rivales
            $rows = seoAuditSerpRows($dossier, $pack);
            if ($rows !== []) {
                $dfsBlock[] = '- **Radiografía On-Page (Nosotros vs Líderes del SERP):**';
                foreach ($rows as $r) {
                    $isOurs = ($r['role'] ?? '') === 'ours';
                    $prefix = $isOurs
                        ? '  - **[NOSOTROS ' . ($r['rankLabel'] ?? '>20') . ']** `' . ($r['domain'] ?? '') . '`'
                        : '  - **[RIVAL ' . ($r['rankLabel'] ?? '—') . ']** `' . ($r['domain'] ?? '') . '` (' . ($r['url'] ?? '') . ')';
                    $metaBits = [];
                    if (($r['words'] ?? null) !== null) {
                        $metaBits[] = (int) $r['words'] . ' palabras';
                    }
                    if (($r['onpageScore'] ?? null) !== null) {
                        $metaBits[] = 'OnPage ' . $r['onpageScore'] . '/100';
                    }
                    if (($r['rating'] ?? null) !== null) {
                        $metaBits[] = 'RichSnippet ' . $r['rating'] . '★ (' . (int) ($r['reviews'] ?? 0) . ')';
                    }
                    if (!empty($r['schema'])) {
                        $metaBits[] = 'Schema: ' . implode(',', (array) $r['schema']);
                    }
                    $line = $prefix . ($metaBits !== [] ? ' — ' . implode(' · ', $metaBits) : '');
                    $line .= "\n    - Title: «" . (string) ($r['title'] ?? '—') . '»';
                    if (($r['h1'] ?? '') !== '') {
                        $line .= "\n    - H1: «" . (string) $r['h1'] . '»';
                    }
                    if (!empty($r['h2'])) {
                        $line .= "\n    - H2 principales: " . implode(' | ', array_slice((array) $r['h2'], 0, 5));
                    }
                    if (!$isOurs && ($r['description'] ?? '') !== '') {
                        $line .= "\n    - Snippet SERP: «" . (string) $r['description'] . '»';
                    }
                    $dfsBlock[] = $line;
                }
            }

            // PAA & Related Searches
            $paa = array_slice(is_array($pack['peopleAlsoAsk'] ?? null) ? $pack['peopleAlsoAsk'] : [], 0, 6);
            if ($paa !== []) {
                $qList = [];
                foreach ($paa as $q) {
                    $qt = trim(is_array($q) ? (string) ($q['question'] ?? $q['title'] ?? '') : (string) $q);
                    if ($qt !== '') {
                        $qList[] = '«' . $qt . '»';
                    }
                }
                if ($qList !== []) {
                    $dfsBlock[] = '- **People Also Ask (Preguntas reales en Google):** ' . implode(' · ', $qList);
                }
            }
            $rels = array_slice(is_array($pack['relatedSearches'] ?? null) ? $pack['relatedSearches'] : [], 0, 8);
            if ($rels !== []) {
                $dfsBlock[] = '- **Búsquedas Relacionadas (Entidades semánticas Google):** ' . implode(' · ', $rels);
            }
        }

        // Competitor Keyword Gap
        $gapKws = is_array($compGap['keywords'] ?? null) ? $compGap['keywords'] : [];
        if ($gapKws !== [] && ($compGap['domain'] ?? '') !== '') {
            $dfsBlock[] = "\n### Brecha de Keywords en Chile del Competidor Directo (`" . $compGap['domain'] . "`)";
            foreach (array_slice($gapKws, 0, 10) as $gk) {
                if (!is_array($gk)) {
                    continue;
                }
                $volBit = ($gk['volume'] ?? null) !== null ? $gk['volume'] . ' búsq/mes' : 'vol s/d';
                $cpcBit = ($gk['cpc'] ?? null) !== null && (float) $gk['cpc'] > 0 ? ' · CPC US$' . $gk['cpc'] : '';
                $kdBit = ($gk['difficulty'] ?? null) !== null ? ' · KD ' . $gk['difficulty'] : '';
                $intBit = ($gk['intent'] ?? '') !== '' ? ' · ' . $gk['intent'] : '';
                $dfsBlock[] = '- «' . (string) ($gk['keyword'] ?? '') . '» — Rival #' . (int) ($gk['rival_position'] ?? 0) . " ({$volBit}{$cpcBit}{$kdBit}{$intBit})";
            }
        }
        $out[] = implode("\n", $dfsBlock);
    }

    // 4. Google Analytics 4
    $ga = is_array($dossier['ga'] ?? null) ? $dossier['ga'] : null;
    if (!empty($sources['ga4']) && is_array($ga)) {
        $sess = (int) ($ga['current']['sessions'] ?? $ga['totals']['sessions'] ?? 0);
        $prevSess = (int) ($ga['previous']['sessions'] ?? 0);
        $orgSess = (int) ($ga['organic']['sessions'] ?? 0);
        $engRate = round(((float) ($ga['current']['engagementRate'] ?? 0)) * 100, 1);
        $hasKE = !empty($sources['keyEvents']);
        $contacts = (int) ($ga['contacts'] ?? 0);
        $keyEvents = (int) ($ga['keyEvents'] ?? 0);
        $bd = is_array($ga['contactBreakdown'] ?? null) ? $ga['contactBreakdown'] : [];

        $gaBlock = [
            '## 4. Google Analytics 4 (Tráfico y Conversión Real)',
            "- **Sesiones 28d:** {$sess} (período previo: {$prevSess}) · **Sesiones Orgánicas:** {$orgSess} · **Engagement Rate:** {$engRate}%",
        ];
        if (!$hasKE) {
            $gaBlock[] = '- **Estado de Conversión:** ⚠️ **GA4 NO TIENE EVENTOS CLAVE DE CONTACTO INSTRUMENTADOS** (`click_whatsapp`, `phone_click`, `generate_lead`). Cualquier `0` en contactos refleja falta de tracking, NO falta de interés del usuario. Priorizar instrumentar estos eventos en Vanilla JS (`gtag`).';
        } else {
            $leads = max($contacts, $keyEvents);
            $convPct = $sess > 0 ? round(($leads / $sess) * 100, 2) : 0;
            $gaBlock[] = "- **Conversiones / Contactos Reales (28d):** {$leads} (Tasa de conversión: {$convPct}%) — "
                . 'WhatsApp: ' . (int) ($bd['whatsapp'] ?? 0)
                . ' · Llamadas: ' . (int) ($bd['llamada'] ?? 0)
                . ' · Formularios: ' . (int) ($bd['formulario'] ?? 0)
                . ' · Email: ' . (int) ($bd['email'] ?? 0);
        }
        $chans = [];
        foreach (array_slice(is_array($ga['channels'] ?? null) ? $ga['channels'] : [], 0, 5) as $ch) {
            if (is_array($ch) && ($ch['name'] ?? '') !== '') {
                $chans[] = $ch['name'] . ': ' . (int) ($ch['sessions'] ?? 0) . ' ses' . ($hasKE ? ' (' . (int) ($ch['keyEvents'] ?? 0) . ' conv)' : '');
            }
        }
        if ($chans !== []) {
            $gaBlock[] = '- **Canales de Adquisición:** ' . implode(' · ', $chans);
        }
        $out[] = implode("\n", $gaBlock);
    }

    // 5. Google Business Profile (Maps) + PageSpeed + GEO
    $out[] = "## 5. NAP Oficial Google Business Profile (Maps)\n" . seoAuditGbpBlock($dossier);

    $psiPages = is_array($dossier['psi']['pages'] ?? null) ? $dossier['psi']['pages'] : [];
    $geo = is_array($dossier['geo'] ?? null) ? $dossier['geo'] : [];
    $techLines = ['## 6. Velocidad (PageSpeed Insights) y Archivos GEO'];
    if (!empty($sources['psi']) && $psiPages !== []) {
        foreach (array_slice($psiPages, 0, 5, true) as $pUrl => $pRow) {
            if (!is_array($pRow)) {
                continue;
            }
            $desk = $pRow['scoreDesktop'] ?? ($pRow['desktop']['score'] ?? '—');
            $techLines[] = '- `' . dossierNormPath((string) $pUrl) . '`: Móvil **' . ($pRow['score'] ?? '—') . '/100** · Desktop **' . $desk . '/100**'
                . ' · SEO ' . ($pRow['seo'] ?? '—') . '/100 · A11y ' . ($pRow['accessibility'] ?? '—') . '/100'
                . (($pRow['lcp'] ?? '') !== '' ? ' · LCP ' . $pRow['lcp'] : '')
                . (($pRow['cls'] ?? '') !== '' ? ' · CLS ' . $pRow['cls'] : '')
                . (($pRow['inp'] ?? '') !== '' ? ' · INP ' . $pRow['inp'] : '')
                . (($pRow['field'] ?? '') !== '' ? ' · CrUX ' . $pRow['field'] : '');
        }
    } else {
        $techLines[] = '- **PageSpeed:** Sin mediciones en caché.';
    }
    $blockedBots = is_array($geo['robots']['blocked'] ?? null) ? $geo['robots']['blocked'] : [];
    $techLines[] = '- **robots.txt:** ' . (!empty($geo['robots']['ok']) ? 'OK (HTTP 200)' : 'Sin respuesta / pendiente')
        . ($blockedBots !== [] ? ' · ⚠️ Bloquea bots IA: ' . implode(', ', $blockedBots) : ' · Bots IA permitidos');
    $techLines[] = '- **llms.txt:** ' . (!empty($geo['llms']['ok'])
        ? 'OK (servicios=' . (!empty($geo['llms']['hasServices']) ? 'sí' : 'no')
            . ', cobertura=' . (!empty($geo['llms']['hasCoverage']) ? 'sí' : 'no')
            . ', contacto=' . (!empty($geo['llms']['hasContact']) ? 'sí' : 'no') . ')'
        : 'Ausente o incompleto en producción (`/llms.txt`)');
    $out[] = implode("\n", $techLines);

    // 7. Page SEO Cards & Alertas filtradas
    $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
    $cards = dossierBuildPageCards($dossier, $findings, $kw, $singlePage ? 1 : 10);
    $out[] = "## 7. Estado On-Page Medido en Producción (Verificar vs Código Local)\n" . dossierPageCardsBlock($cards);

    if ($findings !== []) {
        $out[] = "## 8. Señales Automáticas Detectadas en Producción (Pre-filtradas)\n"
            . "_Nota: Verifica cada punto contra el código actual del repositorio antes de actuar._\n"
            . findingsSprintBlock(array_slice($findings, 0, 8));
    }

    return ersClip(trim(implode("\n\n", array_filter($out, static fn ($p) => trim((string) $p) !== ''))), 32000);
}

/**
 * Ensambla la Info de Oro unificada para Antigravity.
 */
function seoAuditAssembleCursorPrompt(
    string $host,
    array $insights,
    array $findings,
    array $dossier,
    array $cards,
    string $delta,
    bool $codeChanged,
    string $focus = 'integral'
): string {
    $health = is_array($insights['salud'] ?? null)
        ? $insights['salud']
        : seoAuditComputeHealth($dossier, $findings);
    return seoAuditBuildGoldenInfo($dossier, $findings, $health, $focus, $insights);
}

/** Invalida dossier-<md5>.json para forzar rebuild en la próxima lectura. */
function seoAuditInvalidateDossier(string $dataDir, string $host): void
{
    $file = dossierCacheFile($dataDir, $host);
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Refresco inteligente de contexto (GA4/PSI/GBP + HEAD repo ligero) sin re-scrapear todo el HTML.
 */
function seoAuditRefreshContext(string $dataDir, string $host, string $repoRaw = '', bool $fresh = true): array
{
    @set_time_limit(55);
    $sa = gscLoadServiceAccount($dataDir, $dataDir . '/gsc-service-account.json');
    $dossier = dossierBuild($dataDir, $sa, $host, $fresh, true);

    $repoNote = '';
    $repoRaw = seoAuditResolveRepo($host, $repoRaw);
    $parsed = seoAuditParseRepo($repoRaw);
    if ($parsed['slug'] !== '') {
        try {
            seoAuditRunRepoScan($dataDir, $host, $repoRaw, false);
            $repoNote = 'Repo verificado';
        } catch (Throwable $e) {
            $repoNote = 'Repo: ' . ersClip($e->getMessage(), 120);
        }
    }

    seoAuditInvalidateDossier($dataDir, $host);
    $dossier = dossierBuild($dataDir, $sa, $host, false, false);

    return [
        'ok' => true,
        'host' => $host,
        'dossierOk' => !empty($dossier['ok']),
        'freshness' => is_array($dossier['freshness'] ?? null)
            ? $dossier['freshness']
            : dossierFreshnessLedger($dataDir, $host, $dossier),
        'sources' => $dossier['sources'] ?? [],
        'repoNote' => $repoNote,
        'gaMessage' => (string) ($dossier['gaMeta']['message'] ?? ''),
    ];
}

/** Extractos del repo ya descargados. El scan los guardaba y el prompt no los usaba. */
function seoAuditRepoExcerpt(array $repo, array $findings, array $cards = []): string
{
    $files = is_array($repo['files'] ?? null) ? $repo['files'] : [];
    if ($files === []) {
        return '';
    }
    $needles = [];
    $changed = [];
    foreach ($repo['changedFiles'] ?? [] as $changedPath) {
        $changed[strtolower(str_replace('\\', '/', (string) $changedPath))] = true;
    }
    foreach ($findings as $finding) {
        $file = strtolower(str_replace('\\', '/', (string) ($finding['file'] ?? '')));
        if ($file !== '') {
            $needles[$file] = true;
        }
        $slug = strtolower(basename(trim((string) ($finding['path'] ?? ''), '/')));
        if ($slug !== '' && $slug !== '/') {
            $needles[$slug] = true;
        }
    }
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        $file = strtolower(str_replace('\\', '/', (string) ($card['targetFile'] ?? '')));
        if ($file !== '') {
            $needles[$file] = true;
        }
        $slug = strtolower(basename(trim((string) ($card['path'] ?? ''), '/')));
        if ($slug !== '' && $slug !== '/') {
            $needles[$slug] = true;
        }
    }

    $ranked = [];
    foreach ($files as $file) {
        if (!is_array($file)) {
            continue;
        }
        $path = (string) ($file['path'] ?? '');
        $content = (string) ($file['content'] ?? '');
        if ($path === '' || $content === '') {
            continue;
        }
        $lower = strtolower(str_replace('\\', '/', $path));
        $score = 0;
        if (isset($changed[$lower])) {
            $score += 120;
        }
        if (preg_match('#(^|/)(layout|robots\.txt|sitemap)#', $lower)) {
            $score += 50;
        }
        if (isset($needles[$lower])) {
            $score += 80;
        }
        foreach ($needles as $needle => $_) {
            if ($needle !== '' && str_contains($lower, $needle)) {
                $score += 25;
            }
        }
        if (preg_match('#seo|metadata|head#', $lower)) {
            $score += 15;
        }
        $ranked[] = ['path' => $path, 'content' => $content, 'score' => $score];
    }
    usort($ranked, static fn ($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['path'], $b['path']));

    $chunks = [];
    $budget = 45000;
    foreach ($ranked as $file) {
        if ($file['score'] < 15 && $chunks !== []) {
            continue;
        }
        if ($budget < 600 || count($chunks) >= 8) {
            break;
        }
        $clip = ersClip($file['content'], min(9000, $budget));
        $chunks[] = '### ' . $file['path'] . "\n" . $clip;
        $budget -= strlen($clip);
    }
    return implode("\n\n", $chunks);
}

/** Commit, HTML y Dossier iguales al plan guardado: no gastar otra redacción. */
function seoAuditSameInputsPlan(string $dataDir, string $host, string $focus = 'integral'): ?array
{
    $focus = seoAuditNormalizeFocus($focus);
    $cacheFile = seoAuditCursorFile($dataDir, $host, $focus);
    $cached = gscReadJson($cacheFile, []);
    if (
        ($cached['host'] ?? '') !== $host
        || !is_array($cached['insights'] ?? null)
        || ($cached['version'] ?? '') !== SEO_AUDIT_VERSION
        || ($cached['narrative'] ?? '') === 'fallback'
        || seoAuditNormalizeFocus((string) ($cached['focus'] ?? 'integral')) !== $focus
    ) {
        return null;
    }
    require_once dirname(__DIR__) . '/services/DataForSeoService.php';
    $dfs = new DataForSeoService($dataDir);
    if ($dfs->isConfigured() && !dossierHasValidSerp($dataDir, $host)) {
        return null;
    }

    $repo = gscReadJson(seoAuditRepoFile($dataDir, $host), []);
    $dom = gscReadJson(seoAuditDomFile($dataDir, $host), []);
    $gsc = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    $kw = gscReadJson(gscKeywordCacheFile($dataDir, $host), []);
    $commitSha = ($repo['host'] ?? '') === $host ? (string) ($repo['commitSha'] ?? '') : '';
    $domStamp = (int) ($dom['updatedAt'] ?? 0);
    $gscAt = (int) ($gsc['fetchedAt'] ?? 0);
    $kwAt = (int) ($kw['fetchedAt'] ?? 0);
    $serpStamp = seoAuditSerpStamp($dataDir, $host);
    $dossier = dossierRead($dataDir, $host);
    $fingerprint = seoAuditFingerprint($dossier, $serpStamp, $focus);
    $same = $commitSha !== ''
        && $commitSha === (string) ($cached['commitSha'] ?? '')
        && $domStamp > 0
        && $domStamp === (int) ($cached['domStamp'] ?? 0)
        && $gscAt > 0
        && $gscAt === (int) ($cached['gscFetchedAt'] ?? 0)
        && $kwAt === (int) ($cached['kwFetchedAt'] ?? -1)
        && $fingerprint === (string) ($cached['fingerprint'] ?? '')
        && (string) ($cached['dossierVersion'] ?? '') === DOSSIER_VERSION
        && (string) ($cached['serpStamp'] ?? '') === $serpStamp
        && (string) ($cached['planSchema'] ?? '') === SEO_AUDIT_PLAN_SCHEMA;
    if (!$same) {
        return null;
    }

    $short = substr($commitSha, 0, 7);
    $cached['cached'] = true;
    $cached['stale'] = false;
    $cached['codeUnchanged'] = true;
    $cached['codeChanged'] = false;
    $cached['codeNote'] = 'El código en GitHub sigue en el commit ' . $short
        . ' y el dossier no cambió. Si ya aplicaste el plan en Cursor, hacé push a la rama por defecto y volvé a generar: el siguiente plan sale de ese código.';
    if (is_array($cached['insights']['cambios'] ?? null)) {
        $cached['insights']['cambios'] = seoAuditAnnotateCambios($cached['insights']['cambios'], $dataDir, $host);
    }
    $cached['applied'] = seoAuditReadApplied($dataDir, $host)['items'];
    gscWriteJson($cacheFile, $cached);
    return $cached;
}

function seoAuditCodeDeltaBlock(array $repo, string $prevSha): string
{
    $sha = (string) ($repo['commitSha'] ?? '');
    $changed = [];
    foreach ($repo['changedFiles'] ?? [] as $path) {
        $path = trim((string) $path);
        if ($path !== '') {
            $changed[] = $path;
        }
    }
    if ($sha === '') {
        return 'Sin commit de GitHub. El plan sale del HTML publicado y, si hay, de la caché del repo.';
    }
    $lines = ['Commit actual: ' . $sha];
    if ($prevSha === '' && $changed === []) {
        $lines[] = 'Primera pasada con el commit fijado. La siguiente compara contra este SHA.';
        return implode("\n", $lines);
    }
    if ($prevSha !== '' && $prevSha === $sha && $changed === []) {
        $lines[] = 'Mismo commit que el plan anterior. No hay código nuevo en GitHub.';
        return implode("\n", $lines);
    }
    if ($prevSha !== '') {
        $lines[] = 'Commit del plan anterior: ' . $prevSha;
    }
    $lines[] = 'El código avanzó respecto del plan anterior. Estos archivos ya se editaron: no pidas el mismo cambio otra vez.';
    if ($changed === []) {
        $lines[] = '(El diff no listó archivos. Igual no repitas tareas del ciclo anterior sobre un archivo cuyo contenido ya ves más abajo.)';
    } else {
        foreach (array_slice($changed, 0, 30) as $path) {
            $lines[] = '- ' . $path;
        }
    }
    $lines[] = 'Si el HTML publicado todavía muestra el problema viejo, es un deploy pendiente: no pidas reimplementarlo. Proponé el siguiente escalón.';
    return implode("\n", $lines);
}

function seoAuditRunCursor(string $dataDir, string $host, bool $fresh = false, string $focus = 'integral'): array
{
    $deadline = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + SEO_AUDIT_AI_BUDGET;
    $focus = seoAuditNormalizeFocus($focus);
    // $fresh pide otra redacción, pero con el mismo commit y el mismo HTML sale el mismo plan.
    $unchanged = seoAuditSameInputsPlan($dataDir, $host, $focus);
    if ($unchanged !== null) {
        return $unchanged;
    }

    // Modelo avanzado: el Prompt de Oro es el entregable principal, no se escatima razonamiento.
    $cfg = ersLoadGeminiProConfig();
    if ($cfg['apiKey'] === '') {
        throw new RuntimeException('Falta configurar Gemini (ers/data/gemini.json).');
    }

    $site = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    $hasSite = ($site['host'] ?? '') === $host;
    $urls = seoAuditInventoryUrls($hasSite ? $site : [], $host);
    // Sincronizar sitio refresca las fuentes; la redacción usa ese contexto sin esperar a otras APIs.
    $dossier = dossierRead($dataDir, $host);
    if (empty($dossier['ok'])) {
        throw new RuntimeException('No hay inventario para este sitio. Cargá Search Console, páginas en la ficha o el HTML de la home.');
    }
    $domProgress = $dossier['domProgress'] ?? ['done' => 0, 'total' => 0, 'complete' => false];
    if ((int) ($domProgress['done'] ?? 0) === 0) {
        throw new RuntimeException('Todavía no hay HTML scrapeado. Pulsá “Sincronizar sitio” o “Releer HTML” al menos una vez.');
    }

    // Los buckets de keywords (striking, CTR, alza, caída, canibalización) viajan en el contexto unificado:
    // un solo botón alimenta todo, sin una segunda corrida de "Keywords IA".
    $kwNote = '';
    $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
    $serpStamp = seoAuditSerpStamp($dataDir, $host);

    $repo = $dossier['repo'] ?? [];
    $allFindings = findingsDetect($dossier);
    seoAuditAutoVerify($dataDir, $host, $allFindings);
    $findings = seoAuditFilterFindings($allFindings, $dataDir, $host);
    $appliedIds = array_keys(seoAuditAppliedMaps($dataDir, $host)['findingStatus']);
    $sprint = findingsDecant($findings, $appliedIds, $dossier);
    $fingerprint = seoAuditFingerprint($dossier, $serpStamp, $focus);

    $cacheFile = seoAuditCursorFile($dataDir, $host, $focus);
    $cached = gscReadJson($cacheFile, []);
    if (
        !$fresh
        && ($cached['host'] ?? '') === $host
        && ($cached['fingerprint'] ?? '') === $fingerprint
        && is_array($cached['insights'] ?? null)
        && ($cached['version'] ?? '') === SEO_AUDIT_VERSION
        && ($cached['planSchema'] ?? '') === SEO_AUDIT_PLAN_SCHEMA
        && seoAuditNormalizeFocus((string) ($cached['focus'] ?? 'integral')) === $focus
    ) {
        $cached['cached'] = true;
        $cached['stale'] = false;
        if (is_array($cached['insights']['cambios'] ?? null)) {
            $cached['insights']['cambios'] = seoAuditAnnotateCambios($cached['insights']['cambios'], $dataDir, $host);
        }
        $cached['applied'] = seoAuditReadApplied($dataDir, $host)['items'];
        return $cached;
    }

    $prevSha = (string) ($cached['commitSha'] ?? '');
    $commitSha = (string) ($repo['commitSha'] ?? '');
    $changedNow = is_array($repo['changedFiles'] ?? null) && $repo['changedFiles'] !== [];
    $codeChanged = $changedNow || ($commitSha !== '' && $prevSha !== '' && $commitSha !== $prevSha);
    $delta = seoAuditCodeDeltaBlock($repo, $prevSha);
    $repoLabel = ($repo['slug'] ?? '') !== '' ? (string) $repo['slug'] : 'no conectado';
    if ($commitSha !== '') {
        $repoLabel .= ' @ ' . substr($commitSha, 0, 7);
    }

    $search = $dossier['search'] ?? [];
    $pageCards = dossierBuildPageCards($dossier, $findings, $kw, 12);
    $paths = seoAuditRelevantPaths($repo, $sprint, $pageCards);
    $unifiedContext = seoAuditUnifiedContext($dossier);
    $critCount = 0;
    foreach ($allFindings as $f) {
        if (is_array($f) && (int) ($f['severity'] ?? 0) >= 3) {
            $critCount++;
        }
    }
    $health = ersComputeSeoStars([
        'available' => !empty($dossier['sources']['gsc']),
        'clicks' => (int) ($search['clicks'] ?? 0),
        'deltaClicks' => (int) ($search['clicksDelta'] ?? 0),
        'critical' => $critCount,
        'notIndexed' => (int) ($dossier['inventory']['notIndexed'] ?? 0),
        'potentialClicks' => (int) ($kw['summary']['potentialClicks'] ?? 0),
        'mapsDown' => (($dossier['gbp']['businessStatus'] ?? 'OPERATIONAL') !== 'OPERATIONAL' && !empty($dossier['gbp']['ok'])),
    ]);
    $unifiedContext['salud_actual'] = [
        'estrellas_1_a_5' => $health['stars'],
        'lectura' => $health['label'] . ' · ' . $health['advice'],
        'alertas_criticas' => $critCount,
    ];
    $unifiedJson = json_encode($unifiedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $repoExcerpt = ersClip(seoAuditRepoExcerpt($repo, $sprint, $pageCards), 14000);

    $parts = [
        '## 1. CONTEXTO UNIFICADO DE LAS 5 FUENTES (JSON REAL)',
        $unifiedJson,
        '',
        '## 2. SPRINT DE HALLAZGOS DETECTADOS EN DOM / GSC',
        findingsSprintBlock($sprint),
        '',
        '## 3. PAGE SEO CARDS (ESTADO ACTUAL POR URL — RESPETAR QUERIES PROTEGER)',
        dossierPageCardsBlock($pageCards),
        '',
        '## 4. NAP OFICIAL Y CONSISTENCIA GOOGLE BUSINESS PROFILE',
        seoAuditGbpBlock($dossier),
        '',
        '## 5. HISTORIAL DE CICLOS Y CAMBIOS YA APLICADOS (NO REPETIR)',
        seoAuditAppliedBlock($dataDir, $host),
        '',
        seoAuditCycleBlock($dataDir, $host, $dossier),
        '',
        '## 6. REPOSITORIO Y RUTAS CONOCIDAS (' . $repoLabel . ')',
        $paths === []
            ? 'Sin repo GitHub vinculado: proponé rutas estándar limpias del sitio (ej. index.html, sitemap.xml, llms.txt, landings por servicio/comuna en HTML5/CSS3/JS nativo o PHP puro).'
            : implode("\n", array_map(static fn ($p) => '- ' . $p, $paths)),
        '',
        '## 7. DIFF DEL REPO',
        $delta,
    ];
    if ($repoExcerpt !== '') {
        $parts[] = '';
        $parts[] = '## 8. EXTRACTOS REALES DE CÓDIGO DEL REPO';
        $parts[] = $repoExcerpt;
    }

    $focusDirective = match ($focus) {
        'seo' => "\n\n### MODO ACTIVO: SOLO TRÁFICO ORGÁNICO (SEO + IA/GEO)\n"
            . "- Concentrá el 100% de las acciones en **maximizar clics desde Google Search y citas en IA (AI Overview / ChatGPT / Perplexity)**.\n"
            . "- Priorizá: indexación de URLs públicas bloqueadas, `sitemap.xml`, `robots.txt` + `llms.txt`, reescritura de `<title>`/`<meta description>` para posiciones 4–20 y CTR bajo, bloques *answer-first* (40–60 palabras bajo `<h2>`), tablas comparativas HTML reales vs Top 3 de DataForSEO, `FAQPage` con las preguntas textuales de *People Also Ask*, grafo JSON-LD con `@id` y Core Web Vitals móviles.\n"
            . "- No gastes cupos en rediseños visuales puramente estéticos o botones de WhatsApp salvo que afecten velocidad o indexación.",
        'cro' => "\n\n### MODO ACTIVO: CONVERSIÓN Y CLIENTES (CRO)\n"
            . "- Concentrá el 100% de las acciones en **convertir las visitas actuales en leads reales (WhatsApp, llamadas, formularios)**.\n"
            . "- Priorizá: rediseño del Hero *above-the-fold* en móvil (390px) con propuesta de valor clara y CTAs de WhatsApp/llamada visibles sin scroll, barra sticky móvil de contacto rápido, reducción de fricción en formularios, prueba social verificable usando calificación y reseñas reales de Google Maps (SOLO si `google_maps` está conectado), comparativas de servicio/precio o calculadoras ligeras en Vanilla JS, e instrumentación de eventos GA4 (`click_whatsapp`, `phone_click`, `generate_lead`) si faltan.\n"
            . "- Mantené intactas las keywords `PROTEGER` para no perder tráfico orgánico mientras subís la tasa de contacto.",
        default => "\n\n### MODO ACTIVO: INTEGRAL (TRÁFICO SEO/IA + CONVERSIÓN)\n"
            . "- Equilibrá las 3 capas para traer más clics calificados desde Google/IA y convertirlos en contactos comerciales.",
    };

    $singlePageRule = !empty($dossier['singlePage'])
        ? "\n- **REGLA ESTRICTA SITIO ONE-PAGE:** `arquitectura_single_page` es `true`. PROHIBIDO proponer nuevas landings internas, páginas comunales o archivos HTML extra; toda mejora debe concentrarse en `index.html` (`/`)."
        : '';

    $system = <<<TXT
Sos el Director de Crecimiento SEO Técnico + GEO/AEO + CRO de Mono Studio OS.
Tu misión es cruzar TODAS las fuentes reales del JSON unificado (`gsc`, `ga4`, `dataforseo`, `google_maps`, `pagespeed`, más `Page SEO Cards` y `HTML/Repo`) para entregar un Diagnóstico Ejecutivo veraz, sin falsos positivos y de máximo retorno comercial.{$focusDirective}{$singlePageRule}

### SÍNTESIS CRUZADA OBLIGATORIA EN 3 CAPAS
Razoná conectando las 5 fuentes y clasificá cada acción en su capa exacta (`layer`):

1. **Capa 1 — Base Técnica y Rastreo (`layer: "tecnica"`, respaldada por `GSC` + `PageSpeed` + `HTML`):**
   - Priorizá únicamente correcciones con impacto real en negocio: páginas fuera de índice o bloqueadas, errores de rastreo/canonical, Core Web Vitals móviles críticos (LCP, CLS, INP), enlazado interno hacia páginas comerciales huérfanas, archivo `llms.txt` completo (servicios, cobertura geográfica, contacto real) y grafo Schema JSON-LD interconectado con `@id` (`Organization` / `LocalBusiness` / `Service` / `FAQPage` / `WebSite`).
2. **Capa 2 — Ventaja Competitiva y GEO/AEO (`layer: "competitiva"`, respaldada por `DataForSEO` + `GSC`):**
   - Compará el sitio contra los 3 competidores que hoy lideran la SERP y el AI Overview.
   - Si el sitio tiene queries en posiciones 4–20, CTR bajo o está ausente del AI Overview / Local Pack, proponé evolución real de producto y contenido que supere al #1: bloques semánticos *answer-first* (respuesta directa de 40–60 palabras bajo `<h2>`), tablas comparativas HTML reales (`<table>`), `FAQPage` respondiendo las preguntas textuales de *People Also Ask*, nuevas landings transaccionales por comuna/servicio con demanda real, o herramientas interactivas ligeras en **Vanilla JS** (cotizadores rápidos, calculadoras de referencia, selectores de servicio) sin dependencias externas.
3. **Capa 3 — Conversión y Prueba Social (`layer: "comercial"`, respaldada por `GA4` + `Maps`):**
   - Cruzá sesiones y clics orgánicos contra conversiones de contacto reales (`whatsapp`, `llamadas`, `formularios`).
   - Si hay tráfico en landings comerciales pero pocos o cero contactos, proponé mejoras concretas de CRO: rediseño del Hero *above-the-fold* (propuesta de valor diferencial + CTA de WhatsApp y llamada visibles sin scroll en móvil), integración de prueba social verificable usando la calificación promedio y cantidad de reseñas reales de Google Maps (SOLO si `google_maps` está conectado), e instrumentación de eventos GA4 (`click_whatsapp`, `phone_click`, `generate_lead`) si `eventos_clave_instrumentados` es `false`.

### REGLAS CRÍTICAS DE INTEGRIDAD Y STACK
- **Fuentes `"sin_datos"`:** Si una API figura como `"sin_datos"` (ej. `ga4`, `google_maps`, `dataforseo` o `pagespeed`), PROHIBIDO inventar cifras, rankings, puntajes, reseñas o NAP. Trabajá a fondo con las fuentes conectadas sin colapsar el plan y, si corresponde, sugerí vincular las fuentes faltantes como máximo UNA sola vez de forma concisa.
- **Anti-regresión SEO:** Al editar títulos, H1 o copy de URLs existentes, conservá siempre los términos de `PROTEGER` de su Page SEO Card. No pidas reimplementar cambios ya marcados en el historial o en el diff del repo.
- **Stack técnico obligatorio para Cursor:** Todo `cursor_spec` y `cambios_cursor` DEBE especificarse exclusivamente en **HTML5 semántico (un solo `<h1>`, jerarquía `<h2>`→`<h3>` ordenada), CSS3 nativo mobile-first, Vanilla JavaScript modular y PHP puro**. PROHIBIDO sugerir plugins de WordPress (Yoast, RankMath, Elementor, WP Rocket), React, Next.js, Tailwind CDN o librerías pesadas.

### FORMATO DE SALIDA JSON ESTRICTO
- `diagnostico_ejecutivo`: Máximo 3 a 4 líneas claras, directas y sin jerga innecesaria (separadas por salto de línea `\n`). Debe concluir qué está pasando al cruzar tráfico + competencia + contactos con cifras reales y cuál es la jugada #1 de mayor retorno esta semana.
- `veredicto`: `"intervenir"` si hay evidencia real de mejora; `"mantener"` si el sitio ya rinde bien (`salud_actual.estrellas_1_a_5` = 5) y no hay fallos reales ni brechas claras. Con `"mantener"`, `top_acciones` puede ir vacío o con 1–2 micro-ajustes quirúrgicos; no toques H1, `<title>` ni URLs que ya posicionan en Top 3.
- `lectura_keywords`: Hasta 10 lecturas de `gsc.top_queries`, `oportunidades_4_20_bajo_ctr`, `queries_en_alza`, `queries_cayendo` y `canibalizacion`. Cada una: `query` textual del JSON, `tipo` (`"proteger"` | `"optimizar"` | `"crear"` | `"consolidar"` | `"vigilar"`) y `lectura` (1 frase con la cifra real que la justifica). Solo queries que existan en el JSON.
- `top_acciones`: De **0 a 6 acciones**, SOLO las que tengan evidencia cuantitativa real en el JSON (query, URL, métrica o línea de código citada). PROHIBIDO rellenar para completar un cupo, inventar búsquedas, métricas, FAQs sin respaldo o mejoras estéticas genéricas. Ordenadas por impacto en negocio. En cada acción:
  - `id`: ID exacto del hallazgo del sprint si resuelve uno, o un slug descriptivo corto (ej. `cro-hero-whatsapp`, `geo-comparativa-serp`, `landing-comuna`).
  - `titulo`: Título ejecutivo claro y directo.
  - `layer`: `"tecnica"` | `"competitiva"` | `"comercial"`.
  - `fuentes`: Array con las APIs reales que respaldan esta acción (`"GSC"`, `"GA4"`, `"DataForSEO"`, `"Maps"`, `"PageSpeed"`, `"HTML"`).
  - `categoria`: `"conversion"` | `"seo"` | `"geo"` | `"tecnico"`.
  - `impacto`: `"alto"` | `"medio"`.
  - `archivo`: Archivo exacto a modificar o crear (ej. `index.html`, `llms.txt`, `sitemap.xml`, `servicios-providencia.html`).
  - `url`: URL o ruta objetivo del sitio.
  - `evidencia`: 1–2 oraciones con los datos cruzados exactos que justifican el cambio.
  - `accion`: Qué se va a construir o corregir y por qué mueve ingresos/tráfico.
  - `cursor_spec`: Instrucción técnica lista para pegar en Cursor Agent: archivos exactos, estructura HTML5 (`<h1>`–`<h3>`), clases/estilos CSS3 o lógica Vanilla JS/PHP, propiedades exactas de Schema JSON-LD con `@id` y criterio verificable de éxito.
- `cambios_cursor`: Lista consolidada de archivos exactos a crear o modificar (`archivo`, `cambio` técnico detallado, `url`).
TXT;

    $payload = [
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => implode("\n", $parts)]]]],
        'generationConfig' => array_merge([
            'temperature' => 0.25,
            // El tope cubre tokens de razonamiento + JSON; con thinking high menos de esto trunca la respuesta.
            'maxOutputTokens' => 24576,
            'responseMimeType' => 'application/json',
            'responseSchema' => seoAuditCursorSchema(),
        ], ersGeminiThinkingConfig($cfg)),
    ];

    $raw = null;
    $narrative = 'gemini';
    try {
        $res = ersGeminiHttp(ersGeminiUrl($cfg), $payload, SEO_AUDIT_AI_BUDGET, $deadline);
        $text = '';
        foreach ($res['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }
        $text = trim((string) preg_replace('#^```(?:json)?\s*|\s*```$#m', '', trim($text)));
        $decoded = json_decode($text, true);
        if (is_array($decoded) && isset($decoded['diagnostico_ejecutivo'], $decoded['top_acciones']) && is_array($decoded['top_acciones'])) {
            if (!isset($decoded['cambios_cursor']) || !is_array($decoded['cambios_cursor'])) {
                $decoded['cambios_cursor'] = [];
            }
            $raw = $decoded;
        }
    } catch (Throwable) {
        $raw = null;
    }

    if (!is_array($raw)) {
        $raw = seoAuditFallbackPlan($sprint, $dossier, $focus);
        $narrative = 'fallback';
    }

    $plan = seoAuditSanitizePlan($raw, $sprint, $host, $urls, $repo['paths'] ?? []);
    $veredicto = ($raw['veredicto'] ?? '') === 'mantener' && $narrative === 'gemini' ? 'mantener' : 'intervenir';
    $lecturaKw = [];
    if ($narrative === 'gemini') {
        $tipos = ['proteger', 'optimizar', 'crear', 'consolidar', 'vigilar'];
        foreach (array_slice(is_array($raw['lectura_keywords'] ?? null) ? $raw['lectura_keywords'] : [], 0, 10) as $row) {
            if (!is_array($row) || trim((string) ($row['query'] ?? '')) === '') {
                continue;
            }
            $lecturaKw[] = [
                'query' => ersClip(trim((string) $row['query']), 120),
                'tipo' => in_array($row['tipo'] ?? '', $tipos, true) ? $row['tipo'] : 'vigilar',
                'lectura' => ersClip(trim((string) ($row['lectura'] ?? '')), 240),
            ];
        }
    }
    // Si el modelo dictamina "mantener", respetamos acciones vacías: no se rellena con el fallback.
    if ($plan['top_acciones'] === [] && $sprint !== [] && $veredicto !== 'mantener') {
        $plan = seoAuditSanitizePlan(seoAuditFallbackPlan($sprint, $dossier, $focus), $sprint, $host, $urls, $repo['paths'] ?? []);
        $narrative = 'fallback';
    }
    $insights = $plan;
    $maps = seoAuditAppliedMaps($dataDir, $host);
    if ($maps['findingStatus'] !== []) {
        $insights['top_acciones'] = array_values(array_filter(
            $insights['top_acciones'],
            static function (array $accion) use ($maps): bool {
                $id = trim((string) ($accion['id'] ?? ''));
                return $id === '' || !isset($maps['findingStatus'][$id]);
            }
        ));
    }
    $insights['veredicto'] = $veredicto;
    $insights['lectura_keywords'] = $lecturaKw;
    $insights['salud'] = $health;
    $insights['resumenSimple'] = (string) ($plan['diagnostico_ejecutivo'] ?? '');
    $insights['cambios'] = seoAuditAnnotateCambios(seoAuditLegacyCambios($insights['top_acciones'], $sprint), $dataDir, $host);
    $insights['decant'] = [];
    foreach ($sprint as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $insights['decant'][] = [
            'id' => (string) ($finding['id'] ?? ''),
            'kind' => (string) ($finding['kind'] ?? ''),
            'category' => (string) ($finding['category'] ?? ''),
            'tier' => (int) ($finding['tier'] ?? 6),
            'severity' => (int) ($finding['severity'] ?? 0),
            'impact' => (int) ($finding['impact'] ?? 0),
            'path' => (string) ($finding['path'] ?? ''),
            'url' => (string) ($finding['url'] ?? ''),
            'file' => (string) ($finding['file'] ?? ''),
            'urlCount' => (int) ($finding['evidence']['urlCount'] ?? 1),
            'sampleUrls' => array_slice(is_array($finding['evidence']['sampleUrls'] ?? null) ? $finding['evidence']['sampleUrls'] : [], 0, 5),
            'template' => (string) ($finding['evidence']['template'] ?? ''),
            'techText' => (string) ($finding['techText'] ?? ''),
        ];
    }
    seoAuditRememberCycle($dataDir, $host, $dossier, $sprint, $insights);
    $insights['cursorPrompt'] = seoAuditAssembleCursorPrompt(
        $host,
        $insights,
        $sprint,
        $dossier,
        $pageCards,
        $delta,
        $codeChanged,
        $focus
    );
    $out = [
        'ok' => true,
        'cached' => false,
        'stale' => false,
        'host' => $host,
        'focus' => $focus,
        'model' => $cfg['model'],
        'thinkingLevel' => $cfg['thinkingLevel'] ?? ERS_GEMINI_DEFAULT_THINKING,
        'narrative' => $narrative,
        'generatedAt' => time(),
        'fingerprint' => $fingerprint,
        'coverage' => [
            'domDone' => (int) ($domProgress['done'] ?? 0),
            'domTotal' => (int) ($domProgress['total'] ?? 0),
            'domComplete' => (bool) ($domProgress['complete'] ?? false),
            'repo' => ($repo['slug'] ?? '') !== '',
            'repoSlug' => (string) ($repo['slug'] ?? ''),
            'keywords' => $kw !== [],
            'sources' => array_merge(
                is_array($dossier['sources'] ?? null) ? $dossier['sources'] : [],
                ['keywords' => $kw !== []]
            ),
            'findingCounts' => findingsCounts($findings),
            'sprintCount' => count($sprint),
        ],
        'keywordsAi' => null,
        'insights' => $insights,
        'commitSha' => $commitSha,
        'previousCommitSha' => $prevSha,
        'codeChanged' => $codeChanged,
        'codeUnchanged' => false,
        'codeNote' => $codeChanged
            ? ('Plan sobre el código nuevo ' . substr($commitSha, 0, 7) . '.')
            : '',
        'domStamp' => (int) ($domProgress['updatedAt'] ?? 0),
        'gscFetchedAt' => (int) ($site['fetchedAt'] ?? 0),
        'kwFetchedAt' => (int) (gscReadJson(gscKeywordCacheFile($dataDir, $host), [])['fetchedAt'] ?? 0),
        'dossierVersion' => DOSSIER_VERSION,
        'serpStamp' => $serpStamp,
        'planSchema' => SEO_AUDIT_PLAN_SCHEMA,
        'applied' => seoAuditReadApplied($dataDir, $host)['items'],
        'version' => SEO_AUDIT_VERSION,
    ];
    gscWriteJson($cacheFile, $out);
    return $out;
}

/**
 * Recorte de lectura para la pantalla. No recalcula hallazgos ni llama a la red.
 */
function seoAuditBoardView(string $dataDir, array $dossier, array $findings, array $appliedItems): array
{
    $done = [];
    foreach ($appliedItems as $item) {
        if (!is_array($item) || !in_array($item['status'] ?? '', ['applied', 'verified'], true)) {
            continue;
        }
        if (($item['id'] ?? '') !== '') {
            $done[(string) $item['id']] = (string) $item['status'];
        }
        if (($item['findingId'] ?? '') !== '') {
            $done[(string) $item['findingId']] = (string) $item['status'];
        }
    }

    $catalog = [];
    foreach (array_slice($findings, 0, 48) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $id = (string) ($finding['id'] ?? '');
        $catalog[] = [
            'id' => $id,
            'kind' => (string) ($finding['kind'] ?? ''),
            'category' => (string) ($finding['category'] ?? ''),
            'severity' => (int) ($finding['severity'] ?? 0),
            'path' => (string) ($finding['path'] ?? ''),
            'url' => (string) ($finding['url'] ?? ''),
            'file' => (string) ($finding['file'] ?? ''),
            'title' => (string) ($finding['lines']['es']['title'] ?? ''),
            'line' => ersClip((string) ($finding['lines']['es']['line'] ?? ''), 220),
            'status' => $done[$id] ?? 'pending',
        ];
    }

    $serp = [];
    foreach (seoAuditSerpPacks($dossier) as $pack) {
        $keyword = trim((string) ($pack['keyword'] ?? ''));
        if ($keyword === '') {
            continue;
        }
        $rows = seoAuditSerpRows($dossier, $pack);
        $paa = [];
        foreach (array_slice(is_array($pack['peopleAlsoAsk'] ?? null) ? $pack['peopleAlsoAsk'] : [], 0, 8) as $question) {
            $text = trim(is_array($question) ? (string) ($question['question'] ?? $question['title'] ?? '') : (string) $question);
            if ($text !== '') {
                $paa[] = $text;
            }
        }
        $aio = is_array($pack['aiOverview'] ?? null) ? $pack['aiOverview'] : [];
        $serp[] = [
            'keyword' => $keyword,
            'locationLabel' => (string) (($pack['locationLabel'] ?? '') !== '' ? $pack['locationLabel'] : ($pack['locationName'] ?? '')),
            'locationName' => (string) ($pack['locationName'] ?? ''),
            'locationCode' => (int) ($pack['locationCode'] ?? 0),
            'position' => $pack['position'] ?? null,
            'localPack' => !empty($pack['localPack']),
            'localPackOursRank' => $pack['localPackOursRank'] ?? null,
            'localPackItems' => array_slice(is_array($pack['localPackItems'] ?? null) ? $pack['localPackItems'] : [], 0, 5),
            'aiOverview' => [
                'present' => !empty($aio['present']),
                'excerpt' => DataForSeoService::cleanAiExcerpt((string) ($aio['excerpt'] ?? ''), 320),
                'cited' => seoAuditSerpCited($dossier, $pack),
                'references' => array_slice(is_array($aio['references'] ?? null) ? $aio['references'] : [], 0, 6),
            ],
            'peopleAlsoAsk' => $paa,
            'relatedSearches' => array_slice(is_array($pack['relatedSearches'] ?? null) ? $pack['relatedSearches'] : [], 0, 10),
            'rows' => $rows,
            'path' => (string) ($pack['path'] ?? '/'),
        ];
        if (count($serp) >= 3) {
            break;
        }
    }

    $pages = [];
    foreach (array_slice(is_array($dossier['pages'] ?? null) ? $dossier['pages'] : [], 0, 40) as $page) {
        if (!is_array($page)) {
            continue;
        }
        $contacts = is_array($page['ga']['contacts'] ?? null) ? $page['ga']['contacts'] : [];
        $pages[] = [
            'path' => (string) ($page['path'] ?? ''),
            'url' => (string) ($page['url'] ?? ''),
            'clicks' => (int) ($page['clicks'] ?? 0),
            'impressions' => (int) ($page['impressions'] ?? 0),
            'ctr' => (float) ($page['ctr'] ?? 0),
            'position' => (float) ($page['position'] ?? 0),
            'deltaClicks' => (int) ($page['deltaClicks'] ?? 0),
            'indexTone' => (string) ($page['indexTone'] ?? ''),
            'indexLabel' => (string) ($page['indexLabel'] ?? ''),
            'indexReason' => (string) ($page['indexReason'] ?? ''),
            'lastCrawl' => (string) ($page['lastCrawl'] ?? ''),
            'error' => (string) ($page['error'] ?? ''),
            'thermometer' => (string) ($page['thermometer'] ?? ''),
            'topQueries' => array_slice(is_array($page['topQueries'] ?? null) ? $page['topQueries'] : [], 0, 3),
            'sessions' => (int) ($page['ga']['sessions'] ?? 0),
            'keyEvents' => (int) ($page['ga']['keyEvents'] ?? 0),
            'contacts' => (int) ($contacts['whatsapp'] ?? 0) + (int) ($contacts['llamada'] ?? 0) + (int) ($contacts['formulario'] ?? 0) + (int) ($contacts['email'] ?? 0),
            'psiScore' => $page['psiScore'] ?? null,
            'psiDesktop' => $page['psiDesktop'] ?? null,
            'psiLcp' => (string) ($page['psiLcp'] ?? ''),
            'psiCls' => (string) ($page['psiCls'] ?? ''),
            'psiInp' => (string) ($page['psiInp'] ?? ''),
        ];
    }
    usort($pages, static fn ($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['impressions'] <=> $a['impressions']));

    $cards = [];
    if (!empty($dossier['ok'])) {
        $kw = is_array($dossier['keywords'] ?? null) ? $dossier['keywords'] : [];
        foreach (array_slice(dossierBuildPageCards($dossier, $findings, $kw, 12), 0, 12) as $card) {
            if (!is_array($card)) {
                continue;
            }
            $cards[] = [
                'path' => (string) ($card['path'] ?? ''),
                'url' => (string) ($card['url'] ?? ''),
                'title' => ersClip((string) ($card['title'] ?? ''), 140),
                'h1' => ersClip((string) ($card['h1'] ?? ''), 120),
                'clicks' => (int) ($card['clicks'] ?? 0),
                'position' => round((float) ($card['position'] ?? 0), 1),
                'psiScore' => $card['psiScore'] ?? null,
                'targetFile' => (string) ($card['targetFile'] ?? ''),
                'hasSerp' => is_array($card['serp'] ?? null),
            ];
        }
    }

    $geo = is_array($dossier['geo'] ?? null) ? $dossier['geo'] : [];
    $prefs = dossierHostPrefs($dataDir, (string) ($dossier['host'] ?? ''));
    $repo = is_array($dossier['repo'] ?? null) ? $dossier['repo'] : [];
    $ga = is_array($dossier['ga'] ?? null) ? $dossier['ga'] : null;
    return [
        'serp' => $serp,
        'ga' => $ga !== null ? [
            'ok' => true,
            'property' => (string) ($ga['property'] ?? ''),
            'sessions' => (int) ($ga['current']['sessions'] ?? $ga['totals']['sessions'] ?? 0),
            'prevSessions' => (int) ($ga['previous']['sessions'] ?? 0),
            'organicSessions' => (int) ($ga['organic']['sessions'] ?? 0),
            'keyEvents' => (int) ($ga['keyEvents'] ?? 0),
            'contacts' => (int) ($ga['contacts'] ?? 0),
            'hasKeyEvents' => !empty($ga['hasKeyEvents']),
            'contactBreakdown' => is_array($ga['contactBreakdown'] ?? null) ? $ga['contactBreakdown'] : [],
        ] : ['ok' => false, 'property' => (string) ($prefs['ga4Property'] ?? '')],
        'geo' => [
            'fetchedAt' => (int) ($geo['fetchedAt'] ?? 0),
            'robotsOk' => !empty($geo['robots']['ok']),
            'robotsStatus' => (int) ($geo['robots']['status'] ?? 0),
            'blocked' => array_values(array_slice(is_array($geo['robots']['blocked'] ?? null) ? $geo['robots']['blocked'] : [], 0, 6)),
            'llmsOk' => !empty($geo['llms']['ok']),
            'llmsStatus' => (int) ($geo['llms']['status'] ?? 0),
            'llmsServices' => !empty($geo['llms']['hasServices']),
            'llmsCoverage' => !empty($geo['llms']['hasCoverage']),
            'llmsContact' => !empty($geo['llms']['hasContact']),
        ],
        'pages' => $pages,
        'cards' => $cards,
        'findings' => $catalog,
        'keywordMetrics' => array_values(array_slice(is_array($dossier['keywordMetrics'] ?? null) ? $dossier['keywordMetrics'] : [], 0, 24)),
        'competitorGap' => is_array($dossier['competitorGap'] ?? null) ? $dossier['competitorGap'] : ['domain' => '', 'keywords' => []],
        'host' => [
            'seoKeyword' => (string) ($prefs['seoKeyword'] ?? ''),
            'locationCode' => (int) ($prefs['locationCode'] ?? 0),
            'locationName' => (string) ($prefs['locationName'] ?? ''),
            'singlePage' => !empty($prefs['singlePage']),
        ],
        'repo' => [
            'slug' => (string) ($repo['slug'] ?? ''),
            'commitSha' => (string) ($repo['commitSha'] ?? ''),
            'changedFiles' => array_values(array_slice(is_array($repo['changedFiles'] ?? null) ? $repo['changedFiles'] : [], 0, 12)),
        ],
    ];
}

function seoAuditStatus(string $dataDir, string $host, string $repoRaw = '', string $focus = 'integral'): array
{
    $focus = seoAuditNormalizeFocus($focus);
    $site = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    $hasSite = ($site['host'] ?? '') === $host;
    $urls = seoAuditInventoryUrls($hasSite ? $site : [], $host);
    $dom = seoAuditDomCache($dataDir, $host);
    $domProgress = seoAuditDomProgress($dom, $urls);

    $repoRaw = seoAuditResolveRepo($host, $repoRaw);
    $parsed = seoAuditParseRepo($repoRaw);
    $repo = gscReadJson(seoAuditRepoFile($dataDir, $host), []);
    $repoSha = ($repo['host'] ?? '') === $host ? (string) ($repo['commitSha'] ?? '') : '';
    $repoOk = ($repo['host'] ?? '') === $host
        && ($parsed['slug'] === '' || ($repo['slug'] ?? '') === $parsed['slug'])
        && ($repo['fetchedAt'] ?? 0) > 0
        && ($repo['version'] ?? '') === SEO_AUDIT_VERSION
        && (
            (time() - (int) $repo['fetchedAt']) < SEO_AUDIT_REPO_TTL
            || $repoSha !== ''
        );

    $cursor = gscReadJson(seoAuditCursorFile($dataDir, $host, $focus), []);
    $hasCursor = ($cursor['host'] ?? '') === $host && is_array($cursor['insights'] ?? null);
    $availableModes = [];
    foreach (['integral', 'seo', 'cro'] as $mKey) {
        $mData = $mKey === $focus ? $cursor : gscReadJson(seoAuditCursorFile($dataDir, $host, $mKey), []);
        $availableModes[$mKey] = ($mData['host'] ?? '') === $host && is_array($mData['insights'] ?? null);
    }

    $kw = gscKeywordsCached($dataDir, $host);
    $kwAi = $kw !== []
        ? gscKeywordAiFor($dataDir, $host, (int) ($kw['fetchedAt'] ?? 0))
        : null;
    $dossier = dossierRead($dataDir, $host);
    $allFindings = !empty($dossier['ok']) ? findingsDetect($dossier) : [];
    // Repara “Comprobado” sin evidencia (Maps/manual) antes de anotar la UI.
    seoAuditRepairFalseVerified($dataDir, $host);
    if ($allFindings !== []) {
        seoAuditAutoVerify($dataDir, $host, $allFindings);
    }
    $findings = seoAuditFilterFindings($allFindings, $dataDir, $host);
    $serpStamp = seoAuditSerpStamp($dataDir, $host);
    $fingerprint = seoAuditFingerprint($dossier, $serpStamp, $focus);
    $appliedItems = seoAuditReadApplied($dataDir, $host)['items'];

    $planSha = (string) ($cursor['commitSha'] ?? '');
    if ($hasCursor) {
        $cursor['stale'] = ($cursor['fingerprint'] ?? '') !== $fingerprint
            || ($cursor['version'] ?? '') !== SEO_AUDIT_VERSION
            || ($cursor['planSchema'] ?? '') !== SEO_AUDIT_PLAN_SCHEMA
            || ($cursor['serpStamp'] ?? '') !== $serpStamp
            || ($cursor['dossierVersion'] ?? '') !== DOSSIER_VERSION
            || ($repoSha !== '' && $planSha !== '' && $repoSha !== $planSha);
        if (is_array($cursor['insights']['cambios'] ?? null)) {
            $cursor['insights']['cambios'] = seoAuditAnnotateCambios($cursor['insights']['cambios'], $dataDir, $host);
        }
    }

    $gh = seoAuditLoadGithubConfig();
    require_once dirname(__DIR__) . '/services/DataForSeoService.php';
    $dfsService = new DataForSeoService($dataDir);
    $serpFile = gscReadJson(dossierSerpFile($dataDir, $host), []);
    $serpConfigured = $dfsService->isConfigured();
    $serpError = dossierSerpError($dataDir, $serpFile, $host);
    $prefs = dossierHostPrefs($dataDir, $host);
    $cfgCode = (int) ($prefs['locationCode'] ?? 0);
    $cfgName = DataForSeoService::normalizeLocationName((string) ($prefs['locationName'] ?? ''));
    $autoLoc = null;
    if ($cfgCode <= 0 && $cfgName === '') {
        $gbpAddr = trim((string) ($dossier['gbp']['formattedAddress'] ?? ''));
        if ($gbpAddr !== '' && $serpConfigured) {
            $pid = dossierProjectId($host);
            if ($pid !== '') {
                $autoLoc = $dfsService->detectLocationFromAddress($pid, $gbpAddr);
            }
        }
    }
    $diagSite = is_array($site['diagnostics'] ?? null) ? $site['diagnostics'] : [];
    $sitemapUrl = (string) ($prefs['sitemapUrl'] ?: ($diagSite['sitemapUrl'] ?? ''));
    $sitemapCount = (int) ($diagSite['fromSitemap'] ?? 0);
    if ($sitemapCount === 0) {
        $smCache = gscReadJson(dossierSitemapFile($dataDir, $host), []);
        if (($smCache['host'] ?? '') === $host && is_array($smCache['urls'] ?? null)) {
            $sitemapCount = count($smCache['urls']);
            if ($sitemapUrl === '') {
                $sitemapUrl = (string) ($smCache['sitemap'] ?? '');
            }
        }
    }
    $gemCfg = ersLoadGeminiConfig();
    $coverage = is_array($dossier['sources'] ?? null) ? $dossier['sources'] : [
        'gsc' => false, 'ga4' => false, 'keyEvents' => false, 'psi' => false, 'dom' => false, 'repo' => false, 'keywords' => false, 'gbp' => false,
    ];
    $coverage['keywords'] = $kw !== [];
    unset($coverage['keywordsAi']);

    $health = !empty($dossier['ok'])
        ? seoAuditComputeHealth($dossier, $allFindings)
        : ['stars' => 0, 'label' => 'Sin calificar', 'advice' => 'Sincronizá el sitio', 'doNotTouch' => false, 'critical' => 0];
    $goldenInfo = !empty($dossier['ok'])
        ? seoAuditBuildGoldenInfo($dossier, $findings, $health, $focus, ($hasCursor && empty($cursor['stale'])) ? $cursor['insights'] : null)
        : '';
    if ($hasCursor && $goldenInfo !== '') {
        $cursor['insights']['cursorPrompt'] = $goldenInfo;
        $cursor['insights']['goldenInfo'] = $goldenInfo;
    }

    return [
        'ok' => true,
        'host' => $host,
        'focus' => $focus,
        'singlePage' => !empty($prefs['singlePage']),
        'health' => $health,
        'goldenInfo' => $goldenInfo,
        'availableModes' => $availableModes,
        'siteReady' => $hasSite && $urls !== [],
        'geminiConfigured' => ($gemCfg['apiKey'] ?? '') !== '',
        'serpConfigured' => $serpConfigured,
        'serpError' => $serpError,
        'serpLocation' => [
            'configuredCode' => $cfgCode,
            'configuredName' => $cfgName,
            'autoCode' => (int) ($autoLoc['location_code'] ?? 0),
            'autoName' => (string) ($autoLoc['location_name'] ?? ''),
            'autoLabel' => (string) ($autoLoc['label'] ?? ($serpFile['locationLabel'] ?? '')),
            'effectiveCode' => (int) ($cfgCode ?: ($autoLoc['location_code'] ?? 0) ?: ($serpFile['locationCode'] ?? DOSSIER_SERP_CHILE)),
            'effectiveName' => (string) ($cfgName !== '' ? $cfgName : (($serpFile['locationName'] ?? '') ?: ($autoLoc['location_name'] ?? 'Chile'))),
            'effectiveLabel' => (string) ($cfgName !== ''
                ? (($serpFile['locationName'] ?? '') === $cfgName && ($serpFile['locationLabel'] ?? '') !== '' ? $serpFile['locationLabel'] : $cfgName)
                : (($serpFile['locationLabel'] ?? '') ?: ($autoLoc['label'] ?? 'Chile'))),
        ],
        'sitemap' => [
            'url' => $sitemapUrl,
            'source' => (string) ($diagSite['sitemapSource'] ?? ''),
            'count' => $sitemapCount,
            'error' => (string) ($diagSite['sitemapError'] ?? ''),
            'ok' => $sitemapUrl !== '' && $sitemapCount > 0,
        ],
        'dom' => [
            'done' => $domProgress['done'],
            'failed' => $domProgress['failed'],
            'total' => $domProgress['total'],
            'remaining' => $domProgress['remaining'],
            'complete' => $domProgress['complete'],
            'pct' => $domProgress['pct'],
            'updatedAt' => (int) ($dom['updatedAt'] ?? 0),
        ],
        'repo' => [
            'configured' => $parsed['slug'] !== '',
            'slug' => $parsed['slug'] !== '' ? $parsed['slug'] : (string) ($repo['slug'] ?? ''),
            'ready' => $repoOk,
            'tokenConfigured' => $gh['token'] !== '',
            'fetchedAt' => (int) ($repo['fetchedAt'] ?? 0),
            'commitSha' => $repoSha,
            'fileCount' => (int) ($repo['fileCount'] ?? 0),
            'pathCount' => (int) ($repo['pathCount'] ?? 0),
            'error' => '',
        ],
        'keywordsReady' => $kw !== [],
        'coverage' => $coverage,
        'gaMessage' => (string) ($dossier['gaMeta']['message'] ?? ''),
        'findingCounts' => findingsCounts($findings),
        'applied' => $appliedItems,
        'audit' => $hasCursor ? [
            'ready' => true,
            'stale' => (bool) ($cursor['stale'] ?? false),
            'generatedAt' => (int) ($cursor['generatedAt'] ?? 0),
            'model' => (string) ($cursor['model'] ?? ''),
            'thinkingLevel' => (string) ($cursor['thinkingLevel'] ?? ''),
            'narrative' => (string) ($cursor['narrative'] ?? 'gemini'),
            'insights' => $cursor['insights'],
            'keywordsAi' => $cursor['keywordsAi'] ?? null,
            'coverage' => $cursor['coverage'] ?? null,
            'commitSha' => $planSha,
            'codeChanged' => (bool) ($cursor['codeChanged'] ?? false),
            'codeUnchanged' => (bool) ($cursor['codeUnchanged'] ?? false),
            'codeNote' => (string) ($cursor['codeNote'] ?? ''),
            'applied' => $appliedItems,
        ] : [
            'ready' => false,
            'stale' => false,
            'generatedAt' => 0,
            'model' => '',
            'thinkingLevel' => '',
            'narrative' => '',
            'insights' => null,
            'keywordsAi' => null,
            'coverage' => null,
            'commitSha' => '',
            'codeChanged' => false,
            'codeUnchanged' => false,
            'codeNote' => '',
            'applied' => $appliedItems,
        ],
        'canGenerate' => $domProgress['done'] > 0 && $hasSite,
        'freshness' => dossierFreshnessLedger($dataDir, $host, is_array($dossier) ? $dossier : [], [
            'cursor' => $hasCursor ? $cursor : [],
        ]),
        'gscMeta' => [
            'fullFetchedAt' => (int) ($site['fullFetchedAt'] ?? $site['fetchedAt'] ?? 0),
            'radarRefreshedAt' => (int) ($site['radarRefreshedAt'] ?? 0),
            'isPartialRadar' => !empty($site['radarRefresh']),
            'fetchedAt' => (int) ($site['fetchedAt'] ?? 0),
        ],
        'radiografia' => seoAuditRadiografiaStatus($dataDir, $host, $repoSha),
        'board' => !empty($dossier['ok']) ? seoAuditBoardView($dataDir, $dossier, $allFindings, $appliedItems) : null,
    ];
}

/** Resumen de caché de radiografía 7d para el status del panel. */
function seoAuditRadiografiaStatus(string $dataDir, string $host, string $repoSha = ''): array
{
    $siteLocal = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    $gscStamp = (int) ($siteLocal['fullFetchedAt'] ?? $siteLocal['fetchedAt'] ?? 0);
    $rad = gscReadJson(radiografiaFile($dataDir, $host), []);
    $ready = ($rad['host'] ?? '') === $host
        && is_string($rad['markdown'] ?? null)
        && $rad['markdown'] !== '';
    $stale = $ready && (
        (string) ($rad['version'] ?? '') !== RADIOGRAFIA_VERSION
        || (int) ($rad['gscFetchedAt'] ?? 0) !== $gscStamp
        || ($repoSha !== '' && (string) ($rad['commitSha'] ?? '') !== '' && (string) ($rad['commitSha'] ?? '') !== $repoSha)
    );
    return [
        'ready' => $ready,
        'stale' => $stale,
        'generatedAt' => (int) ($rad['generatedAt'] ?? 0),
        'narrative' => (string) ($rad['narrative'] ?? ''),
        'model' => (string) ($rad['model'] ?? ''),
        'windows' => is_array($rad['windows'] ?? null) ? $rad['windows'] : null,
        'detectorCount' => is_array($rad['detectors'] ?? null) ? count($rad['detectors']) : 0,
    ];
}

// --- Router (solo si este archivo es el script pedido; el cron lo incluye como librería) ---

if ($seoAuditStandalone) {
$action = (string) ($_GET['action'] ?? '');
if ($action === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $peek = json_decode((string) file_get_contents('php://input'), true);
    if (is_array($peek) && isset($peek['action'])) {
        $action = (string) $peek['action'];
        // re-buffer? already consumed — store for handlers
        $GLOBALS['seo_audit_input'] = $peek;
    }
}

function seoAuditInput(): array
{
    if (isset($GLOBALS['seo_audit_input']) && is_array($GLOBALS['seo_audit_input'])) {
        return $GLOBALS['seo_audit_input'];
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = json_decode((string) file_get_contents('php://input'), true);
        return is_array($raw) ? $raw : [];
    }
    return $_GET;
}

try {
    if ($action === 'status') {
        $host = gscSanitizeHost((string) ($_GET['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $repo = (string) ($_GET['repo'] ?? '');
        $focus = seoAuditNormalizeFocus((string) ($_GET['focus'] ?? 'integral'));
        seoAuditJson(seoAuditStatus($dataDir, $host, $repo, $focus));
    }

    if ($action === 'dom-batch') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $limit = (int) ($input['limit'] ?? SEO_AUDIT_DOM_BATCH);
        $fresh = in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;
        seoAuditJson(seoAuditRunDomBatch($dataDir, $host, $limit, $fresh));
    }

    if ($action === 'dom-touch') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $urls = is_array($input['urls'] ?? null) ? $input['urls'] : [];
        seoAuditJson(seoAuditTouchDom($dataDir, $host, $urls));
    }

    if ($action === 'repo-scan') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        $repo = (string) ($input['repo'] ?? '');
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $fresh = in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;
        seoAuditJson(seoAuditRunRepoScan($dataDir, $host, $repo, $fresh));
    }

    if ($action === 'cursor-audit') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $fresh = in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;
        $focus = seoAuditNormalizeFocus((string) ($input['focus'] ?? 'integral'));
        seoAuditJson(seoAuditRunCursor($dataDir, $host, $fresh, $focus));
    }

    if ($action === 'radiografia') {
        $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? seoAuditInput() : $_GET;
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        // GET: solo lectura de caché (sin Gemini ni GSC en vivo).
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $rad = gscReadJson(radiografiaFile($dataDir, $host), []);
            if (($rad['host'] ?? '') !== $host || !is_string($rad['markdown'] ?? null) || $rad['markdown'] === '') {
                seoAuditJson(['ok' => false, 'ready' => false, 'host' => $host, 'markdown' => '']);
            }
            $rad['ok'] = true;
            $rad['ready'] = true;
            $rad['cached'] = true;
            seoAuditJson($rad);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $repo = (string) ($input['repo'] ?? '');
        $fresh = in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;
        seoAuditJson(radiografiaRun($dataDir, $host, $repo, $fresh));
    }

    if ($action === 'mark-applied') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $cambio = is_array($input['cambio'] ?? null) ? $input['cambio'] : $input;
        $commitSha = (string) ($input['commitSha'] ?? '');
        seoAuditJson(seoAuditMarkApplied($dataDir, $host, $cambio, $commitSha));
    }

    if ($action === 'unmark-applied') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        $key = (string) ($input['key'] ?? $input['id'] ?? '');
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        seoAuditJson(seoAuditUnmarkApplied($dataDir, $host, $key));
    }

    if ($action === 'verify-applied') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        seoAuditJson(seoAuditVerifyApplied($dataDir, $host));
    }

    if ($action === 'serp-sync') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $repo = (string) ($input['repo'] ?? '');
        $focus = seoAuditNormalizeFocus((string) ($input['focus'] ?? 'integral'));
        @set_time_limit(90);
        dossierEnsureSerp($dataDir, $host, true, false);
        seoAuditInvalidateDossier($dataDir, $host);
        seoAuditJson(seoAuditStatus($dataDir, $host, $repo, $focus));
    }

    if ($action === 'refresh-context') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            seoAuditJson(['error' => 'Método no permitido'], 405);
        }
        $input = seoAuditInput();
        $host = gscSanitizeHost((string) ($input['host'] ?? ''));
        if ($host === '') {
            seoAuditJson(['error' => 'Indica el dominio del cliente'], 400);
        }
        $repo = (string) ($input['repo'] ?? '');
        $fresh = !isset($input['fresh']) || in_array((string) ($input['fresh'] ?? ''), ['1', 'true'], true) || ($input['fresh'] ?? null) === true;
        seoAuditJson(seoAuditRefreshContext($dataDir, $host, $repo, $fresh));
    }

    seoAuditJson(['error' => 'Acción no reconocida. Usá status, dom-batch, dom-touch, repo-scan, cursor-audit, radiografia, mark-applied, unmark-applied, verify-applied, serp-sync o refresh-context.'], 400);
} catch (Throwable $e) {
    seoAuditJson(['error' => $e->getMessage()], 500);
}
}
