<?php
/**
 * Motor de mejora continua. El botón manual trae SERP y On-Page de rivales.
 * No redacta un segundo plan: conserva las tareas ya guardadas.
 *
 * GET  action=status&proyecto_id=&host=
 * GET  action=locations&proyecto_id=&q=
 * POST action=run     { proyecto_id, url_objetivo, keyword, location_code, force? }
 * POST action=task    { proyecto_id, host, task_id, estado }
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/DataForSeoService.php';

$ersGrowthStandalone = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__);

const ERS_GROWTH_TTL = 604800;

function ersGrowthFail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['error' => ersClip($message, 400)], JSON_UNESCAPED_UNICODE);
    exit;
}

function ersGrowthFold(string $value): string
{
    $value = trim($value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function ersGrowthNormUrl(string $url): string
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) {
        return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return '';
    }
    $host = strtolower((string) $parts['host']);
    $host = preg_replace('#^www\.#', '', $host) ?? $host;
    $path = (string) ($parts['path'] ?? '/');
    if ($path === '') {
        $path = '/';
    }
    $path = $path === '/' ? '/' : rtrim(rawurldecode($path), '/');
    return 'https://' . $host . $path;
}

function ersGrowthSameUrl(string $a, string $b): bool
{
    $na = ersGrowthNormUrl($a);
    $nb = ersGrowthNormUrl($b);
    return $na !== '' && $na === $nb;
}

function ersGrowthClient(string $projectId): ?array
{
    $projectId = strtolower(trim($projectId));
    if (!ersLooksLikeUuid($projectId)) {
        return null;
    }
    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $projectId);
    if ($idx < 0 || !is_array($store['clients'][$idx] ?? null)) {
        return null;
    }
    return $store['clients'][$idx];
}

/** La URL tiene que ser de este cliente. Un alias no abre el sitio de otro. */
function ersGrowthAssertUrl(array $client, string $url): string
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) {
        throw new InvalidArgumentException('La URL objetivo no es válida.');
    }
    $host = gscSanitizeHost($url);
    $allowed = [];
    foreach (ersClientHosts($client) as $candidate) {
        $clean = gscSanitizeHost($candidate);
        if ($clean !== '') {
            $allowed[$clean] = true;
        }
    }
    if ($host === '' || !isset($allowed[$host])) {
        throw new InvalidArgumentException('La URL no pertenece a este proyecto.');
    }
    return $host;
}

function ersGrowthPlanPath(string $dataDir, string $projectId, string $host): string
{
    return $dataDir . '/dfs/' . strtolower($projectId) . '/latest-' . md5($host) . '.json';
}

function ersGrowthReadPlan(string $dataDir, string $projectId, string $host): ?array
{
    $plan = gscReadJson(ersGrowthPlanPath($dataDir, $projectId, $host), []);
    if (($plan['proyecto_id'] ?? '') !== strtolower($projectId) || ($plan['host'] ?? '') !== $host) {
        return null;
    }
    return $plan;
}

function ersGrowthWritePlan(string $dataDir, array $plan): void
{
    $path = ersGrowthPlanPath($dataDir, (string) $plan['proyecto_id'], (string) $plan['host']);
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('No se pudo guardar el plan.');
    }
    if (!gscWriteJson($path, $plan)) {
        throw new RuntimeException('No se pudo guardar el plan.');
    }
}

/** @return array<string, mixed> */
function ersGrowthGsc(string $dataDir, string $host, string $url): array
{
    $empty = [
        'ok' => false,
        'source' => 'none',
        'error' => '',
        'range' => ['start' => '', 'end' => '', 'days' => 28],
        'url' => $url,
        'clicks' => 0,
        'impressions' => 0,
        'ctr' => 0,
        'position' => 0,
        'queries_4_15' => [],
    ];
    $cache = gscReadJson(gscHostCacheFile($dataDir, $host), []);
    if (($cache['host'] ?? '') !== $host) {
        $cache = [];
    }
    $exact = $url;
    foreach ($cache['pages'] ?? [] as $row) {
        if (is_array($row) && ersGrowthSameUrl((string) ($row['url'] ?? ''), $url)) {
            $exact = (string) $row['url'];
            break;
        }
    }
    try {
        $sa = gscLoadServiceAccount($dataDir, $dataDir . '/gsc-service-account.json');
        if ($sa === []) {
            throw new RuntimeException('Falta la cuenta de servicio de Search Console.');
        }
        $token = gscAccessToken($sa, $dataDir . '/gsc-token.json');
        $property = (string) ($cache['diagnostics']['property'] ?? '');
        $end = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-3 days');
        $start = $end->modify('-27 days');
        $range = ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'days' => 28];
        $pull = static function (string $property, string $pageUrl) use ($token, $range): array {
            $filter = [[
                'filters' => [[
                    'dimension' => 'page',
                    'operator' => 'equals',
                    'expression' => $pageUrl,
                ]],
            ]];
            $totals = gscQueryAnalytics($token, $property, $range['start'], $range['end'], [
                'dimensionFilterGroups' => $filter,
                'rowLimit' => 1,
            ]);
            $queries = gscQueryAnalytics($token, $property, $range['start'], $range['end'], [
                'dimensions' => ['query'],
                'dimensionFilterGroups' => $filter,
                'rowLimit' => 100,
            ]);
            return [$totals, $queries];
        };
        if ($property === '') {
            $sites = gscListSites($token);
            $resolved = gscResolveProperty($token, $exact, $sites);
            $property = (string) ($resolved['property'] ?? '');
            if ($property === '') {
                throw new RuntimeException((string) ($resolved['error'] ?? 'Sin acceso a Search Console.'));
            }
        }
        try {
            [$totals, $queries] = $pull($property, $exact);
        } catch (Throwable $first) {
            $sites = gscListSites($token);
            $resolved = gscResolveProperty($token, $exact, $sites);
            $property = (string) ($resolved['property'] ?? '');
            if ($property === '') {
                throw $first;
            }
            [$totals, $queries] = $pull($property, $exact);
        }
        $metric = gscMetricRow($totals['rows'][0] ?? null);
        if ($metric['impressions'] === 0 && $exact !== $url) {
            [$totals, $queries] = $pull($property, $url);
            $metric = gscMetricRow($totals['rows'][0] ?? null);
            $exact = $url;
        }
        return [
            'ok' => true,
            'source' => 'live',
            'error' => '',
            'range' => $range,
            'url' => $exact,
            'clicks' => $metric['clicks'],
            'impressions' => $metric['impressions'],
            'ctr' => round((float) $metric['ctr'], 4),
            'position' => round((float) $metric['position'], 1),
            'queries_4_15' => ersGrowthQueries($queries),
        ];
    } catch (Throwable $e) {
        $fallback = ersGrowthGscFromCache($cache, $dataDir, $host, $url);
        if ($fallback !== []) {
            $fallback['ok'] = true;
            $fallback['error'] = '';
            return $fallback;
        }
        $empty['error'] = ersClip($e->getMessage(), 300);
        return $empty;
    }
}

/** @param array<string, mixed> $payload @return array<int, array<string, mixed>> */
function ersGrowthQueries(array $payload): array
{
    $out = [];
    foreach ($payload['rows'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $query = trim((string) ($row['keys'][0] ?? ''));
        $pos = (float) ($row['position'] ?? 0);
        if ($query === '' || $pos < 4 || $pos > 15) {
            continue;
        }
        $out[] = [
            'query' => ersClip($query, 160),
            'clicks' => (int) round((float) ($row['clicks'] ?? 0)),
            'impressions' => (int) round((float) ($row['impressions'] ?? 0)),
            'ctr' => round((float) ($row['ctr'] ?? 0), 4),
            'position' => round($pos, 1),
        ];
    }
    usort($out, static fn (array $a, array $b): int => $b['impressions'] <=> $a['impressions']);
    return array_slice($out, 0, 25);
}

/** @param array<string, mixed> $cache @return array<string, mixed> */
function ersGrowthGscFromCache(array $cache, string $dataDir, string $host, string $url): array
{
    if (($cache['host'] ?? '') !== $host) {
        return [];
    }
    $metric = null;
    $exact = $url;
    foreach ($cache['pages'] ?? [] as $row) {
        if (!is_array($row) || !ersGrowthSameUrl((string) ($row['url'] ?? ''), $url)) {
            continue;
        }
        $metric = is_array($row['current'] ?? null) ? $row['current'] : null;
        $exact = (string) $row['url'];
        break;
    }
    $queries = [];
    $kw = gscReadJson(gscKeywordCacheFile($dataDir, $host), []);
    if (($kw['host'] ?? '') === $host) {
        $seen = [];
        foreach ($kw['buckets'] ?? [] as $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row) || !ersGrowthSameUrl((string) ($row['page'] ?? ''), $url)) {
                    continue;
                }
                $pos = (float) ($row['position'] ?? 0);
                $query = trim((string) ($row['q'] ?? ''));
                if ($query === '' || $pos < 4 || $pos > 15 || isset($seen[$query])) {
                    continue;
                }
                $seen[$query] = true;
                $queries[] = [
                    'query' => ersClip($query, 160),
                    'clicks' => (int) ($row['clicks'] ?? 0),
                    'impressions' => (int) ($row['impressions'] ?? 0),
                    'ctr' => round((float) ($row['ctr'] ?? 0), 4),
                    'position' => round($pos, 1),
                ];
            }
        }
    }
    if ($metric === null && $queries === []) {
        return [];
    }
    $range = is_array($cache['range'] ?? null) ? $cache['range'] : [];
    return [
        'ok' => true,
        'source' => 'cache',
        'error' => '',
        'range' => [
            'start' => (string) ($range['start'] ?? ''),
            'end' => (string) ($range['end'] ?? ''),
            'days' => 28,
        ],
        'url' => $exact,
        'clicks' => (int) ($metric['clicks'] ?? 0),
        'impressions' => (int) ($metric['impressions'] ?? 0),
        'ctr' => round((float) ($metric['ctr'] ?? 0), 4),
        'position' => round((float) ($metric['position'] ?? 0), 1),
        'queries_4_15' => array_slice($queries, 0, 25),
    ];
}

/** @return array<string, mixed> */
function ersGrowthGa4(string $dataDir, string $host, string $url): array
{
    $path = dossierNormPath($url);
    $base = [
        'ok' => false,
        'error' => '',
        'range' => ['start' => '', 'end' => ''],
        'property' => '',
        'page' => [
            'path' => $path,
            'found' => false,
            'sessions_mobile' => 0,
            'sessions_desktop' => 0,
            'sessions_tablet' => 0,
            'engagement_rate' => null,
            'bounce_rate' => null,
            'key_events' => 0,
        ],
        'contacts' => [
            'scope' => 'sitio',
            'whatsapp' => 0,
            'llamada' => 0,
            'formulario' => 0,
            'email' => 0,
        ],
    ];
    try {
        $sa = gscLoadServiceAccount($dataDir, $dataDir . '/gsc-service-account.json');
        if ($sa === []) {
            throw new RuntimeException('Falta la cuenta de servicio para Analytics.');
        }
        $gsc = gscReadJson(gscHostCacheFile($dataDir, $host), []);
        if (($gsc['host'] ?? '') !== $host) {
            $gsc = [];
        }
        $windows = dossierWindows($gsc);
        $prefs = dossierHostPrefs($dataDir, $host);
        $resolved = dossierResolveProperty($dataDir, $sa, $host, (string) ($prefs['ga4Property'] ?? ''));
        $property = (string) ($resolved['id'] ?? '');
        if ($property === '') {
            throw new RuntimeException((string) ($resolved['error'] ?: 'Sin propiedad de Analytics para este sitio.'));
        }
        $ga = dossierFetchGa($dataDir, $sa, $host, $property, $windows, false);
        $base['ok'] = !empty($ga['ok']);
        $base['property'] = $property;
        $base['range'] = ['start' => $windows['start'], 'end' => $windows['end']];
        $base['error'] = (string) ($ga['error'] ?? '');
        $devices = is_array($ga['landingDevices'][$path] ?? null) ? $ga['landingDevices'][$path] : [];
        $pageEvents = 0;
        foreach (['mobile' => 'sessions_mobile', 'desktop' => 'sessions_desktop', 'tablet' => 'sessions_tablet'] as $name => $field) {
            $hit = is_array($devices[$name] ?? null) ? $devices[$name] : [];
            $base['page'][$field] = (int) ($hit['sessions'] ?? 0);
            $pageEvents += (int) ($hit['keyEvents'] ?? 0);
        }
        $found = $devices !== [];
        foreach ($ga['landings'] ?? [] as $landing) {
            if (!is_array($landing) || ($landing['path'] ?? '') !== $path) {
                continue;
            }
            $found = true;
            $rate = isset($landing['engagementRate']) ? (float) $landing['engagementRate'] : null;
            $base['page']['engagement_rate'] = $rate !== null ? round($rate, 4) : null;
            $base['page']['bounce_rate'] = $rate !== null ? round(max(0, 1 - $rate), 4) : null;
            if ($pageEvents === 0) {
                $pageEvents = (int) ($landing['keyEvents'] ?? $landing['conversions'] ?? 0);
            }
            break;
        }
        $base['page']['found'] = $found;
        $base['page']['key_events'] = $pageEvents;
        $contacts = is_array($ga['contactBreakdown'] ?? null) ? $ga['contactBreakdown'] : [];
        foreach (['whatsapp', 'llamada', 'formulario', 'email'] as $kind) {
            $base['contacts'][$kind] = (int) ($contacts[$kind] ?? 0);
        }
        return $base;
    } catch (Throwable $e) {
        $base['error'] = ersClip($e->getMessage(), 300);
        return $base;
    }
}

/** @param array<string, mixed> $serp @param array<int, array<string, mixed>> $pages @param array<string, mixed>|null $local @return array<string, mixed> */
function ersGrowthComparison(string $url, array $serp, array $pages, ?array $local = null): array
{
    $host = gscSanitizeHost($url);
    $rivalsRaw = [];
    foreach (is_array($serp['competitors'] ?? null) ? $serp['competitors'] : [] as $rival) {
        if (is_array($rival)) {
            $rivalsRaw[] = $rival;
        }
    }
    if (count($rivalsRaw) < 5 && is_array($serp['organic_top'] ?? null)) {
        $seen = [];
        foreach ($rivalsRaw as $existing) {
            $seen[ersGrowthNormUrl((string) ($existing['url'] ?? ''))] = true;
        }
        foreach ($serp['organic_top'] as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            $candUrl = trim((string) ($cand['url'] ?? ''));
            $candDom = gscSanitizeHost($candUrl !== '' ? $candUrl : (string) ($cand['domain'] ?? ''));
            if ($candUrl === '' || ($host !== '' && $candDom === $host) || ersGrowthSameUrl($candUrl, $url)) {
                continue;
            }
            $norm = ersGrowthNormUrl($candUrl);
            if (isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $rivalsRaw[] = $cand;
            if (count($rivalsRaw) >= 5) {
                break;
            }
        }
    }

    $onpageByUrl = [];
    foreach ($pages as $opRow) {
        if (!is_array($opRow)) {
            continue;
        }
        $normOp = ersGrowthNormUrl((string) ($opRow['url'] ?? ''));
        if ($normOp !== '' && empty($opRow['error'])) {
            $onpageByUrl[$normOp] = $opRow;
        }
    }

    $rivalRows = [];
    $scores = [];
    $wordsList = [];
    foreach ($rivalsRaw as $rival) {
        $rivalUrl = trim((string) ($rival['url'] ?? ''));
        if ($rivalUrl === '' || ersGrowthSameUrl($rivalUrl, $url)) {
            continue;
        }
        $rivalDomain = trim((string) ($rival['domain'] ?? ''));
        if ($rivalDomain === '') {
            $rivalDomain = gscSanitizeHost($rivalUrl);
        }
        if ($host !== '' && $rivalDomain === $host) {
            continue;
        }
        $rank = isset($rival['rank']) && is_numeric($rival['rank']) ? (int) $rival['rank'] : null;
        $op = $onpageByUrl[ersGrowthNormUrl($rivalUrl)] ?? null;
        $opScore = is_array($op) && isset($op['onpage_score']) && is_numeric($op['onpage_score'])
            ? round((float) $op['onpage_score'], 1)
            : null;
        $opWords = is_array($op) && (int) ($op['plain_text_word_count'] ?? 0) > 0
            ? (int) $op['plain_text_word_count']
            : null;
        if ($opScore !== null && count($scores) < 3) {
            $scores[] = $opScore;
        }
        if ($opWords !== null && count($wordsList) < 3) {
            $wordsList[] = $opWords;
        }
        $opH1List = is_array($op['h1'] ?? null) ? $op['h1'] : [];
        $rivalRows[] = [
            'role' => 'rival',
            'rank' => $rank,
            'rank_label' => $rank !== null && $rank > 0 ? '#' . $rank : '—',
            'domain' => $rivalDomain,
            'url' => $rivalUrl,
            'title' => trim((string) ($rival['title'] ?? ($op['title'] ?? ''))),
            'description' => trim((string) ($rival['description'] ?? ($op['description'] ?? ''))),
            'onpage_score' => $opScore,
            'h1' => isset($opH1List[0]) ? (string) $opH1List[0] : '',
            'h2' => is_array($op['h2'] ?? null) ? array_slice($op['h2'], 0, 8) : [],
            'h3' => is_array($op['h3'] ?? null) ? array_slice($op['h3'], 0, 6) : [],
            'words' => $opWords,
            'schema' => is_array($op['schema'] ?? null) ? $op['schema'] : [],
            'internal_links' => is_array($op) ? ($op['internal_links'] ?? null) : null,
            'load_time_ms' => is_array($op) ? ($op['load_time_ms'] ?? null) : null,
            'rating' => $rival['rating'] ?? null,
            'reviews' => $rival['reviews'] ?? null,
            'sitelinks' => (int) ($rival['sitelinks'] ?? 0),
            'faq_count' => (int) ($rival['faq_count'] ?? 0),
            'errors' => is_array($op['errors'] ?? null) ? $op['errors'] : [],
        ];
        if (count($rivalRows) >= 5) {
            break;
        }
    }

    usort($rivalRows, static fn (array $a, array $b): int => ((int) ($a['rank'] ?? 999)) <=> ((int) ($b['rank'] ?? 999)));

    $ourSerp = is_array($serp['our'] ?? null) ? $serp['our'] : null;
    $ourPos = isset($serp['position']) && is_numeric($serp['position']) ? (int) $serp['position'] : null;
    if ($ourPos === null && is_array($ourSerp) && isset($ourSerp['rank']) && is_numeric($ourSerp['rank'])) {
        $candRank = (int) $ourSerp['rank'];
        if ($candRank >= 1 && $candRank <= 20) {
            $ourPos = $candRank;
        }
    }
    $ourTitle = trim((string) ($ourSerp['title'] ?? ''));
    if ($ourTitle === '') {
        $ourTitle = trim((string) ($local['title'] ?? ''));
    }
    $ourDesc = trim((string) ($ourSerp['description'] ?? ''));
    if ($ourDesc === '') {
        $ourDesc = trim((string) ($local['meta'] ?? ''));
    }
    $oursRow = [
        'role' => 'ours',
        'rank' => $ourPos,
        'rank_label' => $ourPos !== null && $ourPos <= 20 ? '#' . $ourPos : '>20',
        'domain' => $host,
        'url' => $ourSerp['url'] ?? $url,
        'title' => $ourTitle,
        'description' => $ourDesc,
        'onpage_score' => null,
        'h1' => (string) ($local['h1'] ?? ''),
        'h2' => is_array($local['h2'] ?? null) ? $local['h2'] : [],
        'words' => isset($local['words']) ? (int) $local['words'] : null,
        'schema' => is_array($local['schema'] ?? null) ? $local['schema'] : [],
        'errors' => ['HTML propio'],
    ];

    $rows = [];
    if ($ourPos !== null && $ourPos >= 1 && $ourPos <= 5) {
        $rows = $rivalRows;
        $rows[] = $oursRow;
        usort($rows, static function (array $a, array $b): int {
            $ra = (int) ($a['rank'] ?? 999);
            $rb = (int) ($b['rank'] ?? 999);
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return ($a['role'] === 'ours' ? 0 : 1) <=> ($b['role'] === 'ours' ? 0 : 1);
        });
    } else {
        // Si nuestro sitio está fuera del Top 5 (6..20 o >20), siempre va al final debajo del Top 5.
        $rows = $rivalRows;
        $rows[] = $oursRow;
    }

    $top3AvgScore = $scores !== [] ? round(array_sum($scores) / count($scores), 1) : null;
    $top3AvgWords = $wordsList !== [] ? (int) round(array_sum($wordsList) / count($wordsList)) : null;

    return [
        'rows' => $rows,
        'own_score' => null,
        'top3_avg_score' => $top3AvgScore,
        'top3_avg_words' => $top3AvgWords,
        'pages' => $pages,
    ];
}

/** @param array<string, mixed> $raw @param array<int, array<string, mixed>> $previous @return array<int, array<string, mixed>> */
function ersGrowthTasks(array $raw, array $previous): array
{
    $prev = [];
    foreach ($previous as $task) {
        if (is_array($task) && ($task['id'] ?? '') !== '') {
            $prev[(string) $task['id']] = $task;
        }
    }
    $cats = ['quick_wins_seo', 'alertas_cro', 'brecha_tecnica_vs_top1', 'oportunidades_locales'];
    $out = [];
    foreach ($cats as $cat) {
        $list = $raw[$cat] ?? [];
        if (!is_array($list)) {
            continue;
        }
        foreach (array_slice($list, 0, 4) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $action = trim((string) ($item['accion_exacta'] ?? ''));
            if ($action === '') {
                continue;
            }
            $priority = strtolower(trim((string) ($item['prioridad'] ?? 'media')));
            if (!in_array($priority, ['alta', 'media', 'baja'], true)) {
                $priority = 'media';
            }
            $impact = strtolower(trim((string) ($item['impacto'] ?? 'trafico')));
            if (!in_array($impact, ['trafico', 'ctr', 'leads'], true)) {
                $impact = 'trafico';
            }
            $id = substr(hash('sha256', $cat . '|' . ersGrowthFold(preg_replace('/\s+/', ' ', $action) ?? $action)), 0, 16);
            $old = $prev[$id] ?? null;
            $state = 'pendiente';
            $appliedAt = 0;
            $appliedOn = '';
            if (is_array($old) && ($old['estado'] ?? '') === 'aplicado') {
                $state = 'aplicado';
                $appliedAt = (int) ($old['appliedAt'] ?? 0);
                $appliedOn = (string) ($old['appliedOn'] ?? '');
            }
            $out[] = [
                'id' => $id,
                'categoria' => $cat,
                'prioridad' => $priority,
                'impacto' => $impact,
                'accion_exacta' => ersClip($action, 1200),
                'estado' => $state,
                'appliedAt' => $appliedAt,
                'appliedOn' => $appliedOn,
            ];
        }
    }
    return $out;
}

/** @param array<string, mixed> $bundle */
function ersGrowthGemini(array $bundle, array $previous): array
{
    $cfg = ersLoadGeminiConfig();
    if (($cfg['apiKey'] ?? '') === '') {
        throw new RuntimeException('Falta configurar Gemini en ers/data/gemini.json.');
    }
    $system = <<<TXT
Sos el estratega de adquisición local de Mono Studio en Chile. Tu único trabajo es conseguir clientes de la ciudad indicada y dejar la URL en el puesto 1 de Google (orgánico y Local Pack) y citada en respuestas de IAs.

REGLAS
- Usá exclusivamente el JSON del usuario. No inventes métricas, queries, Schema ni textos que no se apoyen en esos datos.
- ctr de Search Console es un ratio: 0.05 = 5%.
- queries_4_15 son las consultas de ESA url entre el puesto 4 y el 15. quick_wins_seo solo usa las que están entre 4 y 10.
- ga4_data.contacts es del sitio entero, 28 días. Los leads de la URL son page.key_events. Si page.found es false, no diagnostiques CRO como si la URL tuviera cero tráfico: falta el dato.
- Si no hay evidencia para una categoría, devolvé su array vacío.
- Máximo 4 tareas por categoría.
- Cada accion_exacta es el cambio listo para pegar: title, meta description, H1-H3, bloque, Schema o sección. Nada genérico.

CATEGORÍAS
- quick_wins_seo: Title, Meta Description y H1-H3 exactos para keywords en posición 4-10.
- alertas_cro: WhatsApp, propuesta de valor en móvil o velocidad, solo si hay sesiones y pocos leads en la URL.
- brecha_tecnica_vs_top1: diferencias reales contra el orgánico #1 (leader). Si leader.ours es true, compará contra competitors[0] y decilo. Estructura H1-H3, entidades de la ciudad/comuna y Schema LocalBusiness, Service o FAQPage.
- oportunidades_locales: secciones o landings satélite a partir de queries_4_15 y people_also_ask. Incluí la URL sugerida y el H1.

prioridad: alta, media o baja. impacto: trafico, ctr o leads.
TXT;
    $taskSchema = [
        'type' => 'OBJECT',
        'properties' => [
            'prioridad' => ['type' => 'STRING'],
            'impacto' => ['type' => 'STRING'],
            'accion_exacta' => ['type' => 'STRING'],
        ],
        'required' => ['prioridad', 'impacto', 'accion_exacta'],
    ];
    $list = ['type' => 'ARRAY', 'items' => $taskSchema];
    $payload = json_encode($bundle, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        throw new RuntimeException('No se pudo armar el contexto para Gemini.');
    }
    $body = [
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [[
            'role' => 'user',
            'parts' => [['text' => ersClip($payload, 60000)]],
        ]],
        'generationConfig' => array_merge([
            'temperature' => 0.2,
            'maxOutputTokens' => 8192,
            'responseMimeType' => 'application/json',
            'responseSchema' => [
                'type' => 'OBJECT',
                'properties' => [
                    'quick_wins_seo' => $list,
                    'alertas_cro' => $list,
                    'brecha_tecnica_vs_top1' => $list,
                    'oportunidades_locales' => $list,
                ],
                'required' => ['quick_wins_seo', 'alertas_cro', 'brecha_tecnica_vs_top1', 'oportunidades_locales'],
            ],
        ], ersGeminiThinkingConfig($cfg)),
    ];
    $response = ersGeminiHttp(ersGeminiUrl($cfg), $body, 90);
    $raw = '';
    foreach ($response['candidates'][0]['content']['parts'] ?? [] as $part) {
        if (isset($part['text']) && is_string($part['text']) && empty($part['thought'])) {
            $raw .= $part['text'];
        }
    }
    $raw = trim($raw);
    $raw = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $raw) ?? $raw;
    $decoded = json_decode(trim($raw), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Gemini no devolvió un plan JSON usable.');
    }
    return ersGrowthTasks($decoded, $previous);
}

/** @return array<string, mixed> */
function ersGrowthPublicSerp(array $serp): array
{
    return $serp;
}

/**
 * Una sola llamada SERP por pareja keyword+ubicación. No dispara On-Page de rivales para ahorrar saldo.
 *
 * @param list<array<string, mixed>> $jobs
 * @param array<string, array<string, mixed>> $localByUrl
 * @return array{byUrl: array<string, array<string, mixed>>, locationLabel: string}
 */
function ersGrowthProbe(DataForSeoService $service, string $projectId, string $host, array $jobs, bool $force, array $localByUrl): array
{
    $groups = [];
    foreach ($jobs as $job) {
        if (!is_array($job)) {
            continue;
        }
        $url = trim((string) ($job['url'] ?? ''));
        $keyword = trim(preg_replace('/\s+/', ' ', (string) ($job['keyword'] ?? '')) ?? '');
        $code = (int) ($job['location_code'] ?? 0);
        $locName = DataForSeoService::normalizeLocationName((string) ($job['location_name'] ?? ''));
        if ($url === '' || $keyword === '' || ($code <= 0 && $locName === '')) {
            continue;
        }
        $key = ersGrowthFold($keyword) . '|' . ($locName !== '' ? ersGrowthFold($locName) : (string) $code);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'keyword' => $keyword,
                'location_code' => $code,
                'location_name' => $locName,
                'location_label' => (string) ($job['location_label'] ?? ''),
                'urls' => [],
            ];
        }
        $groups[$key]['urls'][$url] = $url;
    }

    $byUrl = [];
    $labelOut = '';
    foreach ($groups as $group) {
        $code = (int) $group['location_code'];
        $name = (string) $group['location_name'];
        $label = (string) $group['location_label'];
        $place = $service->resolveLocation($projectId, $code, $name);
        $code = (int) ($place['location_code'] ?? $code);
        $name = (string) ($place['location_name'] ?? $name);
        $label = (string) ($place['label'] ?? ($label !== '' ? $label : $name));
        if ($labelOut === '') {
            $labelOut = $label;
        }
        $serp = $service->serp($projectId, $host, (string) $group['keyword'], $code, $force, $name);
        $rivalUrls = [];
        foreach (is_array($serp['competitors'] ?? null) ? $serp['competitors'] : [] as $comp) {
            if (!is_array($comp)) {
                continue;
            }
            $cUrl = trim((string) ($comp['url'] ?? ''));
            $cDom = trim((string) ($comp['domain'] ?? ''));
            if ($cUrl === '' || ($cDom !== '' && DataForSeoService::isAggregatorHost($cDom))) {
                continue;
            }
            $rivalUrls[] = $cUrl;
            if (count($rivalUrls) >= 3) {
                break;
            }
        }
        $onpagePages = [];
        if ($rivalUrls !== []) {
            try {
                $opPack = $service->onpage($projectId, $rivalUrls, $force);
                $onpagePages = is_array($opPack['pages'] ?? null) ? $opPack['pages'] : [];
            } catch (Throwable) {
                $onpagePages = [];
            }
        }
        foreach ($group['urls'] as $pageUrl) {
            $local = is_array($localByUrl[$pageUrl] ?? null) ? $localByUrl[$pageUrl] : [];
            $comparison = ersGrowthComparison($pageUrl, $serp, $onpagePages, $local);
            $byUrl[$pageUrl] = [
                'keyword' => (string) $group['keyword'],
                'locationCode' => $code,
                'locationName' => $name,
                'locationLabel' => $label,
                'position' => $serp['position'] ?? null,
                'localPack' => !empty($serp['local_pack']),
                'localPackOursRank' => $serp['local_pack_ours_rank'] ?? null,
                'localPackItems' => is_array($serp['local_pack_items'] ?? null) ? $serp['local_pack_items'] : [],
                'aiOverview' => is_array($serp['ai_overview'] ?? null) ? $serp['ai_overview'] : ['present' => false, 'excerpt' => '', 'cited' => false, 'references' => []],
                'peopleAlsoAsk' => array_values(array_slice(is_array($serp['people_also_ask'] ?? null) ? $serp['people_also_ask'] : [], 0, 8)),
                'paaDetails' => is_array($serp['paa_details'] ?? null) ? $serp['paa_details'] : [],
                'relatedSearches' => is_array($serp['related_searches'] ?? null) ? $serp['related_searches'] : [],
                'competitors' => is_array($serp['competitors'] ?? null) ? $serp['competitors'] : [],
                'organicTop' => is_array($serp['organic_top'] ?? null) ? $serp['organic_top'] : [],
                'our' => $serp['our'] ?? null,
                'leader' => $serp['leader'] ?? null,
                'comparison' => [
                    'own_score' => $comparison['own_score'],
                    'top3_avg_score' => $comparison['top3_avg_score'],
                    'top3_avg_words' => $comparison['top3_avg_words'] ?? null,
                    'rows' => $comparison['rows'],
                ],
                'fromCache' => !empty($serp['fromCache']),
            ];
        }
    }

    return ['byUrl' => $byUrl, 'locationLabel' => $labelOut];
}

function ersGrowthLocalSnapshot(string $dataDir, string $host, string $url): array
{
    $dom = dossierDomIndex($dataDir, $host);
    $row = $dom['pages'][dossierNormPath($url)] ?? [];
    return [
        'title' => (string) ($row['title'] ?? ''),
        'meta' => (string) ($row['meta'] ?? ''),
        'h1' => (string) ($row['h1'] ?? ''),
        'words' => (int) ($row['mainWordCount'] ?? $row['wordCount'] ?? 0),
        'schema' => is_array($row['schemas'] ?? null) ? $row['schemas'] : [],
    ];
}

function ersGrowthRun(DataForSeoService $service, string $dataDir, array $input): array
{
    $projectId = strtolower(trim((string) ($input['proyecto_id'] ?? '')));
    $client = ersGrowthClient($projectId);
    if ($client === null) {
        ersGrowthFail(404, 'Proyecto no encontrado.');
    }
    $url = trim((string) ($input['url_objetivo'] ?? ''));
    $host = ersGrowthAssertUrl($client, $url);
    $keyword = trim(preg_replace('/\s+/', ' ', (string) ($input['keyword'] ?? '')) ?? '');
    $len = function_exists('mb_strlen') ? mb_strlen($keyword) : strlen($keyword);
    if ($len < 2 || $len > 120) {
        throw new InvalidArgumentException('La keyword tiene que tener entre 2 y 120 caracteres.');
    }
    $locationCode = (int) ($input['location_code'] ?? 0);
    $locationName = DataForSeoService::normalizeLocationName((string) ($input['location_name'] ?? ''));
    $force = !empty($input['force']);
    $locKey = $locationName !== '' ? ersGrowthFold($locationName) : (string) $locationCode;
    $key = hash('sha256', $projectId . "\n" . ersGrowthNormUrl($url) . "\n" . ersGrowthFold($keyword) . "\n" . $locKey);
    $existing = ersGrowthReadPlan($dataDir, $projectId, $host);
    if (
        !$force
        && is_array($existing)
        && ($existing['key'] ?? '') === $key
        && (int) ($existing['expiresAt'] ?? 0) > time()
        && ($existing['geminiError'] ?? '') === ''
    ) {
        $existing['fromCache'] = true;
        return [
            'ok' => true,
            'fromCache' => true,
            'chargedUsd' => 0,
            'costs' => $service->costs($projectId),
            'plan' => $existing,
        ];
    }

    set_time_limit(180);
    $service->beginRun();
    $closed = false;
    $close = static function () use ($service, $projectId, &$closed): array {
        if ($closed) {
            return ['chargedUsd' => 0.0, 'live' => false];
        }
        $closed = true;
        return $service->finishRun($projectId);
    };
    try {
        $gsc = ersGrowthGsc($dataDir, $host, $url);
        $ga4 = ersGrowthGa4($dataDir, $host, $url);
        $probe = ersGrowthProbe($service, $projectId, $host, [[
            'url' => $url,
            'keyword' => $keyword,
            'location_code' => $locationCode,
            'location_name' => $locationName,
        ]], $force, [
            $url => ersGrowthLocalSnapshot($dataDir, $host, $url),
        ]);
        $hit = is_array($probe['byUrl'][$url] ?? null) ? $probe['byUrl'][$url] : null;
        if ($hit === null) {
            foreach ($probe['byUrl'] as $candidate) {
                if (is_array($candidate)) {
                    $hit = $candidate;
                    break;
                }
            }
        }
        if (!is_array($hit)) {
            throw new RuntimeException('DataForSEO no devolvió la comparativa.');
        }
        $kept = [];
        foreach (is_array($existing['tasks'] ?? null) ? $existing['tasks'] : [] as $task) {
            if (!is_array($task)) {
                continue;
            }
            $same = ($existing['key'] ?? '') === $key;
            if ($same || ($task['estado'] ?? '') === 'aplicado') {
                $kept[] = $task;
            }
        }
        $warnings = [];
        if (empty($gsc['ok'])) {
            $warnings[] = 'Search Console: ' . (string) $gsc['error'];
        }
        if (empty($ga4['ok'])) {
            $warnings[] = 'Analytics: ' . (string) $ga4['error'];
        }
        $run = $close();
        $now = time();
        $comparison = is_array($hit['comparison'] ?? null) ? $hit['comparison'] : ['own_score' => null, 'top3_avg_score' => null, 'rows' => []];
        $plan = [
            'proyecto_id' => $projectId,
            'host' => $host,
            'key' => $key,
            'url' => $url,
            'keyword' => $keyword,
            'location_code' => (int) ($hit['locationCode'] ?? $locationCode),
            'location_name' => (string) ($hit['locationName'] ?? ''),
            'location_label' => (string) ($hit['locationLabel'] ?? $probe['locationLabel'] ?? ''),
            'fetchedAt' => $now,
            'expiresAt' => $now + ERS_GROWTH_TTL,
            'fromCache' => false,
            'chargedUsd' => $run['chargedUsd'],
            'geminiError' => '',
            'warnings' => $warnings,
            'gsc_data' => $gsc,
            'ga4_data' => $ga4,
            'serp_local_data' => ersGrowthPublicSerp([
                'position' => $hit['position'] ?? null,
                'local_pack' => !empty($hit['localPack']),
                'ai_overview' => $hit['aiOverview'] ?? ['present' => false, 'excerpt' => ''],
                'people_also_ask' => $hit['peopleAlsoAsk'] ?? [],
                'our' => $hit['our'] ?? null,
                'leader' => $hit['leader'] ?? null,
                'competitors' => $hit['competitors'] ?? [],
                'fromCache' => !empty($hit['fromCache']),
            ]),
            'onpage_comparison' => [
                'own_score' => $comparison['own_score'] ?? null,
                'top3_avg_score' => $comparison['top3_avg_score'] ?? null,
                'rows' => is_array($comparison['rows'] ?? null) ? $comparison['rows'] : [],
                'fromCache' => !empty($hit['fromCache']),
            ],
            'tasks' => $kept,
        ];
        ersGrowthWritePlan($dataDir, $plan);
        return [
            'ok' => true,
            'fromCache' => false,
            'chargedUsd' => $run['chargedUsd'],
            'costs' => $service->costs($projectId),
            'plan' => $plan,
        ];
    } catch (Throwable $e) {
        $close();
        throw $e;
    }
}

function ersGrowthTask(string $dataDir, array $input): array
{
    $projectId = strtolower(trim((string) ($input['proyecto_id'] ?? '')));
    $client = ersGrowthClient($projectId);
    if ($client === null) {
        ersGrowthFail(404, 'Proyecto no encontrado.');
    }
    $host = gscSanitizeHost((string) ($input['host'] ?? ''));
    $allowed = false;
    foreach (ersClientHosts($client) as $candidate) {
        if (gscSanitizeHost($candidate) === $host) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        throw new InvalidArgumentException('El sitio no pertenece a este proyecto.');
    }
    $taskId = strtolower(trim((string) ($input['task_id'] ?? '')));
    $state = strtolower(trim((string) ($input['estado'] ?? '')));
    if (!preg_match('/^[a-f0-9]{16}$/', $taskId) || !in_array($state, ['pendiente', 'aplicado'], true)) {
        throw new InvalidArgumentException('No se pudo actualizar la tarea.');
    }
    $plan = ersGrowthReadPlan($dataDir, $projectId, $host);
    if ($plan === null || !is_array($plan['tasks'] ?? null)) {
        ersGrowthFail(404, 'No hay un diagnóstico guardado para este sitio.');
    }
    $found = false;
    $now = time();
    $day = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('America/Santiago'))->format('Y-m-d');
    foreach ($plan['tasks'] as $i => $task) {
        if (!is_array($task) || ($task['id'] ?? '') !== $taskId) {
            continue;
        }
        $found = true;
        $plan['tasks'][$i]['estado'] = $state;
        if ($state === 'aplicado') {
            $plan['tasks'][$i]['appliedAt'] = (int) ($task['appliedAt'] ?? 0) > 0 ? (int) $task['appliedAt'] : $now;
            $plan['tasks'][$i]['appliedOn'] = (string) ($task['appliedOn'] ?? '') !== '' ? (string) $task['appliedOn'] : $day;
        } else {
            $plan['tasks'][$i]['appliedAt'] = 0;
            $plan['tasks'][$i]['appliedOn'] = '';
        }
    }
    if (!$found) {
        ersGrowthFail(404, 'La tarea no está en el diagnóstico de este sitio.');
    }
    ersGrowthWritePlan($dataDir, $plan);
    return ['ok' => true, 'plan' => $plan];
}

if ($ersGrowthStandalone) {
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$dataDir = ersDataDir();
$service = new DataForSeoService($dataDir);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = [];
if ($method === 'POST') {
    $decoded = json_decode((string) file_get_contents('php://input'), true);
    $input = is_array($decoded) ? $decoded : [];
}
$action = (string) ($input['action'] ?? $_GET['action'] ?? '');

try {
    if ($method === 'GET' && $action === 'status') {
        $projectId = strtolower(trim((string) ($_GET['proyecto_id'] ?? '')));
        $client = ersGrowthClient($projectId);
        if ($client === null) {
            ersGrowthFail(404, 'Proyecto no encontrado.');
        }
        $host = gscSanitizeHost((string) ($_GET['host'] ?? ''));
        $allowed = false;
        foreach (ersClientHosts($client) as $candidate) {
            if (gscSanitizeHost($candidate) === $host) {
                $allowed = true;
                break;
            }
        }
        echo json_encode([
            'configured' => $service->isConfigured(),
            'costs' => $service->costs($projectId),
            'plan' => $allowed ? ersGrowthReadPlan($dataDir, $projectId, $host) : null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'GET' && $action === 'locations') {
        $projectId = strtolower(trim((string) ($_GET['proyecto_id'] ?? '')));
        if (!ersLooksLikeUuid($projectId)) {
            $hostArg = gscSanitizeHost((string) ($_GET['host'] ?? ''));
            if ($hostArg !== '') {
                require_once __DIR__ . '/dossier.php';
                $projectId = dossierProjectId($hostArg);
            }
        }
        if (!ersLooksLikeUuid($projectId)) {
            ersGrowthFail(404, 'Proyecto no encontrado.');
        }
        $pack = $service->searchLocations($projectId, (string) ($_GET['q'] ?? ''));
        echo json_encode([
            'ready' => $pack['ready'],
            'matches' => $pack['matches'],
            'costs' => $service->costs($projectId),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'POST' && $action === 'run') {
        echo json_encode(ersGrowthRun($service, $dataDir, $input), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'POST' && $action === 'task') {
        echo json_encode(ersGrowthTask($dataDir, $input), JSON_UNESCAPED_UNICODE);
        exit;
    }

    ersGrowthFail(405, 'Acción no disponible.');
} catch (InvalidArgumentException $e) {
    ersGrowthFail(400, $e->getMessage());
} catch (Throwable $e) {
    ersGrowthFail(502, $e->getMessage());
}
}
