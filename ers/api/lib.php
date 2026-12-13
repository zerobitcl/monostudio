<?php
/**
 * Mono Studio OS — helpers compartidos (store, audit, acciones atómicas).
 */

declare(strict_types=1);

function ersDataDir(): string
{
    return dirname(__DIR__) . '/data';
}

function ersStorePath(): string
{
    return ersDataDir() . '/store.json';
}

function ersAuditPath(): string
{
    return ersDataDir() . '/audit.jsonl';
}

function ersClip(string $value, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

function ersUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function ersSanitizeNotes($notes): array
{
    if (!is_array($notes)) {
        return [];
    }

    $out = [];
    foreach (array_slice($notes, 0, 200) as $note) {
        if (!is_array($note)) {
            continue;
        }
        $body = trim((string) ($note['body'] ?? ''));
        if ($body === '') {
            continue;
        }
        $out[] = [
            'id' => ersClip((string) ($note['id'] ?? ''), 64),
            'body' => ersClip($body, 4000),
            'createdAt' => (int) ($note['createdAt'] ?? 0),
            'kind' => ersClip((string) ($note['kind'] ?? ''), 24),
            'by' => ersClip((string) ($note['by'] ?? ''), 24),
        ];
    }
    return $out;
}

function ersSanitizeCheckIn($raw): ?array
{
    if (!is_array($raw)) {
        return null;
    }
    $status = strtolower(trim((string) ($raw['status'] ?? '')));
    if (!in_array($status, ['ok', 'follow_up', 'blocked'], true)) {
        return null;
    }
    return [
        'status' => $status,
        'note' => ersClip(trim((string) ($raw['note'] ?? '')), 4000),
        'at' => (int) ($raw['at'] ?? 0),
        'by' => ersClip((string) ($raw['by'] ?? 'user'), 24),
    ];
}

function ersWatchTypes(): array
{
    return ['rank_rent_billing', 'billing_start', 'follow_up', 'content', 'seo', 'deadline', 'custom'];
}

function ersSanitizeWatches($watches): array
{
    if (!is_array($watches)) {
        return [];
    }

    $out = [];
    foreach (array_slice($watches, 0, 100) as $watch) {
        if (!is_array($watch)) {
            continue;
        }
        $title = trim((string) ($watch['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $type = strtolower(trim((string) ($watch['type'] ?? 'custom')));
        if (!in_array($type, ersWatchTypes(), true)) {
            $type = 'custom';
        }
        $status = strtolower(trim((string) ($watch['status'] ?? 'open')));
        if (!in_array($status, ['open', 'done'], true)) {
            $status = 'open';
        }
        $priority = (int) ($watch['priority'] ?? 2);
        if ($priority < 1) {
            $priority = 1;
        }
        if ($priority > 3) {
            $priority = 3;
        }
        $due = (string) ($watch['dueDate'] ?? '');
        if ($due !== '' && !preg_match('#^\d{4}-\d{2}-\d{2}$#', $due)) {
            $due = '';
        }
        $out[] = [
            'id' => ersClip((string) ($watch['id'] ?? ''), 64) ?: ersUuid(),
            'type' => $type,
            'title' => ersClip($title, 240),
            'detail' => ersClip(trim((string) ($watch['detail'] ?? '')), 2000),
            'url' => ersClip(trim((string) ($watch['url'] ?? '')), 500),
            'dueDate' => $due,
            'priority' => $priority,
            'status' => $status,
            'createdAt' => (int) ($watch['createdAt'] ?? 0),
            'doneAt' => (int) ($watch['doneAt'] ?? 0),
            'by' => ersClip((string) ($watch['by'] ?? 'user'), 24),
            'alarmedAt' => (int) ($watch['alarmedAt'] ?? 0),
        ];
    }
    return $out;
}

function ersSanitizeClients($clients): array
{
    if (!is_array($clients)) {
        return [];
    }

    $out = [];
    foreach ($clients as $client) {
        if (!is_array($client)) {
            continue;
        }
        $client['notes'] = ersSanitizeNotes($client['notes'] ?? []);
        $client['watches'] = ersSanitizeWatches($client['watches'] ?? []);
        $client['siteUrl'] = ersClip(trim((string) ($client['siteUrl'] ?? '')), 300);
        $primaryHost = ersHostOf((string) $client['siteUrl']);
        $aliases = [];
        $rawAliases = is_array($client['siteAliases'] ?? null) ? $client['siteAliases'] : [];
        foreach (array_slice($rawAliases, 0, 12) as $alias) {
            if (!is_string($alias)) {
                continue;
            }
            $alias = trim($alias);
            $host = ersHostOf(str_contains($alias, '://') ? $alias : 'https://' . $alias);
            if ($host === '' || $host === $primaryHost || isset($aliases[$host])) {
                continue;
            }
            $aliases[$host] = $host;
        }
        $client['siteAliases'] = array_values($aliases);
        // Normalizar a owner/repo si viene URL de GitHub (evita basura de paste).
        $gh = trim((string) ($client['githubRepo'] ?? ''));
        $gh = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00A0}]/u', '', $gh) ?? $gh;
        $gh = trim($gh, " \t\n\r\0\x0B\"'`“”‘’");
        if ($gh !== '' && preg_match('~(?:github\.com[/:]|git@github\.com:)([^/\s?#]+)/([^/\s?#]+)~i', $gh, $m)) {
            $repoName = preg_replace('~\.git$~i', '', $m[2]) ?? $m[2];
            $gh = $m[1] . '/' . rtrim((string) $repoName, '/');
        }
        $client['githubRepo'] = ersClip($gh, 300);
        $checkIn = ersSanitizeCheckIn($client['lastCheckIn'] ?? null);
        if ($checkIn) {
            $client['lastCheckIn'] = $checkIn;
        } else {
            unset($client['lastCheckIn']);
        }
        $out[] = $client;
    }
    return $out;
}

/** 3 = alta, 2 = media, 1 = baja (misma escala que los watches). */
function ersTaskPriority(mixed $value): int
{
    return max(1, min(3, (int) $value ?: 2));
}

function ersSanitizeTasks($tasks): array
{
    if (!is_array($tasks)) {
        return [];
    }

    $out = [];
    foreach (array_slice($tasks, 0, 1500) as $task) {
        if (!is_array($task)) {
            continue;
        }
        $title = trim((string) ($task['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $out[] = [
            'id' => ersClip((string) ($task['id'] ?? ''), 64),
            'title' => ersClip($title, 240),
            'clientId' => ersClip((string) ($task['clientId'] ?? ''), 64),
            'parentId' => ersClip((string) ($task['parentId'] ?? ''), 64),
            'area' => ersClip(trim((string) ($task['area'] ?? '')), 40),
            'priority' => ersTaskPriority($task['priority'] ?? 2),
            'status' => ($task['status'] ?? '') === 'someday' ? 'someday' : 'open',
            'notes' => ersClip(trim((string) ($task['notes'] ?? '')), 1000),
            'kind' => ersClip((string) ($task['kind'] ?? 'manual'), 24),
            'ref' => ersClip((string) ($task['ref'] ?? ''), 500),
            'dueDate' => preg_match('#^\d{4}-\d{2}-\d{2}$#', (string) ($task['dueDate'] ?? ''))
                ? (string) $task['dueDate']
                : '',
            'createdAt' => (int) ($task['createdAt'] ?? 0),
            'doneAt' => (int) ($task['doneAt'] ?? 0),
        ];
    }
    return $out;
}

/** Items de agenda descartados a mano (señales SEO que no aplican): [{id, at}]. */
function ersSanitizeDismissed($items): array
{
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach (array_slice($items, -500) as $item) {
        $id = is_array($item) ? ersClip(trim((string) ($item['id'] ?? '')), 700) : '';
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $out[] = ['id' => $id, 'at' => (int) ($item['at'] ?? 0)];
    }
    return $out;
}

/** Hosts de Search Console ocultados a propósito: [{host, at}]. */
function ersSanitizeIgnoredHosts($items): array
{
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach (array_slice($items, -500) as $item) {
        $host = is_array($item)
            ? strtolower(ersClip(trim((string) ($item['host'] ?? '')), 253))
            : '';
        $host = preg_replace('/^www\./i', '', $host) ?? $host;
        if ($host === '' || isset($seen[$host]) || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $host)) {
            continue;
        }
        $seen[$host] = true;
        $out[] = ['host' => $host, 'at' => (int) ($item['at'] ?? 0)];
    }
    return $out;
}

/** Items de Rank & Rent: activos SEO propios + pipeline de próximos proyectos. */
function ersSanitizeRankRent($items): array
{
    if (!is_array($items)) {
        return [];
    }

    $validStages = ['rented', 'trial', 'available', 'incubating', 'upcoming'];
    $validGmb = ['none', 'pending', 'active'];
    $validRoles = ['tenant', 'trial', 'lead'];

    $out = [];
    foreach (array_slice($items, 0, 500) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $title = trim((string) ($row['title'] ?? ''));
        $siteUrl = ersClip(trim((string) ($row['siteUrl'] ?? '')), 300);
        if ($title === '' && $siteUrl === '') {
            continue;
        }

        $stage = strtolower(trim((string) ($row['stage'] ?? 'available')));
        if (!in_array($stage, $validStages, true)) {
            $stage = 'available';
        }

        $gmbStatus = strtolower(trim((string) ($row['gmbStatus'] ?? 'none')));
        if (!in_array($gmbStatus, $validGmb, true)) {
            $gmbStatus = 'none';
        }

        $cycle = (int) ($row['reviewCycleDays'] ?? 45);
        if ($cycle < 7) {
            $cycle = 45;
        }
        if ($cycle > 180) {
            $cycle = 180;
        }

        $lastReviewedAt = (string) ($row['lastReviewedAt'] ?? '');
        if ($lastReviewedAt !== '' && !preg_match('#^\d{4}-\d{2}-\d{2}$#', $lastReviewedAt)) {
            $lastReviewedAt = '';
        }

        $trialEndsAt = (string) ($row['trialEndsAt'] ?? '');
        if ($trialEndsAt !== '' && !preg_match('#^\d{4}-\d{2}-\d{2}$#', $trialEndsAt)) {
            $trialEndsAt = '';
        }

        $billingDay = max(0, min(31, (int) ($row['billingDay'] ?? 0)));

        $contacts = [];
        if (is_array($row['contacts'] ?? null)) {
            foreach (array_slice($row['contacts'], 0, 30) as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $cName = trim((string) ($c['name'] ?? ''));
                $cPhone = ersClip(trim((string) ($c['phone'] ?? '')), 24);
                if ($cName === '' && $cPhone === '') {
                    continue;
                }
                $role = strtolower(trim((string) ($c['role'] ?? 'lead')));
                if (!in_array($role, $validRoles, true)) {
                    $role = 'lead';
                }
                $contacts[] = [
                    'id' => ersClip((string) ($c['id'] ?? ''), 64) ?: ersUuid(),
                    'name' => ersClip($cName !== '' ? $cName : $cPhone, 80),
                    'phone' => $cPhone,
                    'role' => $role,
                    'note' => ersClip(trim((string) ($c['note'] ?? '')), 240),
                ];
            }
        }

        $tasks = [];
        if (is_array($row['tasks'] ?? null)) {
            foreach (array_slice($row['tasks'], 0, 60) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $tTitle = trim((string) ($t['title'] ?? ''));
                if ($tTitle === '') {
                    continue;
                }
                $tasks[] = [
                    'id' => ersClip((string) ($t['id'] ?? ''), 64) ?: ersUuid(),
                    'title' => ersClip($tTitle, 240),
                    'done' => !empty($t['done']),
                    'createdAt' => (int) ($t['createdAt'] ?? 0),
                ];
            }
        }

        $out[] = [
            'id' => ersClip((string) ($row['id'] ?? ''), 64) ?: ersUuid(),
            'code' => ersClip(trim((string) ($row['code'] ?? '')), 16),
            'title' => ersClip($title !== '' ? $title : $siteUrl, 80),
            'siteUrl' => $siteUrl,
            // Vínculo espejo con Clientes: el cliente sigue cobrándose allí, la operación vive en Rank & Rent.
            'clientId' => ersClip(trim((string) ($row['clientId'] ?? '')), 64),
            'githubRepo' => ersClip(trim((string) ($row['githubRepo'] ?? '')), 140),
            'niche' => ersClip(trim((string) ($row['niche'] ?? '')), 40),
            'city' => ersClip(trim((string) ($row['city'] ?? '')), 60),
            'stage' => $stage,
            'priority' => ersTaskPriority($row['priority'] ?? 2),
            'flowOk' => !empty($row['flowOk']),
            'reviewCycleDays' => $cycle,
            'lastReviewedAt' => $lastReviewedAt,
            'gmbStatus' => $gmbStatus,
            'gmbUrl' => ersClip(trim((string) ($row['gmbUrl'] ?? '')), 500),
            'monthlyCLP' => max(0, (int) ($row['monthlyCLP'] ?? 0)),
            'billingDay' => $billingDay,
            'trialEndsAt' => $trialEndsAt,
            'contacts' => $contacts,
            'tasks' => $tasks,
            'notes' => ersClip(trim((string) ($row['notes'] ?? '')), 2000),
            'createdAt' => (int) ($row['createdAt'] ?? 0),
        ];
    }
    return $out;
}

function ersEmptyStore(): array
{
    return ['clients' => [], 'requests' => [], 'tasks' => [], 'dismissed' => [], 'ignoredHosts' => [], 'rankRent' => []];
}

function ersReadStore(?string $path = null): array
{
    $path = $path ?? ersStorePath();
    if (!file_exists($path)) {
        return ersEmptyStore();
    }

    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return ersEmptyStore();
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ersEmptyStore();
    }

    return [
        'clients' => ersSanitizeClients($data['clients'] ?? null),
        'requests' => is_array($data['requests'] ?? null) ? $data['requests'] : [],
        'tasks' => ersSanitizeTasks($data['tasks'] ?? null),
        'dismissed' => ersSanitizeDismissed($data['dismissed'] ?? null),
        'ignoredHosts' => ersSanitizeIgnoredHosts($data['ignoredHosts'] ?? null),
        'rankRent' => ersSanitizeRankRent($data['rankRent'] ?? null),
    ];
}

function ersWriteStore(array $data, ?string $path = null): bool
{
    $path = $path ?? ersStorePath();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        return false;
    }

    $payload = json_encode(
        [
            'clients' => $data['clients'] ?? [],
            'requests' => $data['requests'] ?? [],
            'tasks' => $data['tasks'] ?? [],
            'dismissed' => $data['dismissed'] ?? [],
            'ignoredHosts' => $data['ignoredHosts'] ?? [],
            'rankRent' => $data['rankRent'] ?? [],
            'updatedAt' => gmdate('c'),
        ],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
    );

    if ($payload === false) {
        return false;
    }

    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $payload, LOCK_EX) === false) {
        return false;
    }

    return rename($tmp, $path);
}

function ersAuditAppend(array $entry): void
{
    $dir = ersDataDir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        return;
    }

    $row = array_merge(
        [
            'id' => ersUuid(),
            'ts' => gmdate('c'),
        ],
        $entry
    );
    $line = json_encode($row, JSON_UNESCAPED_UNICODE);
    if ($line === false) {
        return;
    }
    file_put_contents(ersAuditPath(), $line . "\n", FILE_APPEND | LOCK_EX);
}

function ersAuditRecent(int $limit = 40, string $clientId = ''): array
{
    $path = ersAuditPath();
    if (!file_exists($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    $out = [];
    for ($i = count($lines) - 1; $i >= 0 && count($out) < $limit; $i--) {
        $row = json_decode($lines[$i], true);
        if (!is_array($row)) {
            continue;
        }
        if ($clientId !== '') {
            $argClient = (string) ($row['args']['clientId'] ?? '');
            $metaClient = (string) ($row['clientId'] ?? '');
            if ($argClient !== $clientId && $metaClient !== $clientId) {
                continue;
            }
        }
        $out[] = $row;
    }
    return $out;
}

function ersFindClientIndex(array $store, string $clientId): int
{
    foreach ($store['clients'] as $i => $client) {
        if (($client['id'] ?? '') === $clientId) {
            return (int) $i;
        }
    }
    return -1;
}

function ersHostOf(string $url): string
{
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return '';
    }
    return strtolower(preg_replace('/^www\./i', '', $host) ?? $host);
}

/** Dominio principal y alias (otro host que es el mismo cliente). */
function ersClientHosts(array $client): array
{
    $hosts = [];
    $push = static function (string $raw) use (&$hosts): void {
        $raw = trim($raw);
        if ($raw === '') {
            return;
        }
        $host = ersHostOf(str_contains($raw, '://') ? $raw : 'https://' . $raw);
        if ($host !== '' && !in_array($host, $hosts, true)) {
            $hosts[] = $host;
        }
    };
    $push((string) ($client['siteUrl'] ?? ''));
    foreach ($client['siteAliases'] ?? [] as $alias) {
        if (is_string($alias)) {
            $push($alias);
        }
    }
    return $hosts;
}

function ersClientPublic(array $client): array
{
    $notes = array_slice(array_reverse($client['notes'] ?? []), 0, 8);
    $watches = array_values(array_filter(
        $client['watches'] ?? [],
        static fn($w) => ($w['status'] ?? '') === 'open'
    ));
    return [
        'id' => $client['id'] ?? '',
        'name' => $client['name'] ?? '',
        'valueCLP' => $client['valueCLP'] ?? 0,
        'planType' => $client['planType'] ?? '',
        'nextBillingDate' => $client['nextBillingDate'] ?? '',
        'phone' => $client['phone'] ?? '',
        'siteUrl' => $client['siteUrl'] ?? '',
        'githubRepo' => (string) ($client['githubRepo'] ?? ''),
        'inDevelopment' => !empty($client['inDevelopment']),
        'lastCheckIn' => $client['lastCheckIn'] ?? null,
        'notes' => array_map(static function ($n) {
            return [
                'id' => $n['id'] ?? '',
                'body' => $n['body'] ?? '',
                'createdAt' => $n['createdAt'] ?? 0,
                'kind' => $n['kind'] ?? '',
                'by' => $n['by'] ?? '',
            ];
        }, $notes),
        'noteCount' => count($client['notes'] ?? []),
        'watches' => array_slice($watches, 0, 20),
        'watchCount' => count($watches),
    ];
}

function ersBuildAgenda(array $store): array
{
    $items = [];
    $now = new DateTimeImmutable('today');

    foreach ($store['clients'] as $client) {
        if (!empty($client['inDevelopment'])) {
            continue;
        }
        $date = (string) ($client['nextBillingDate'] ?? '');
        if (!preg_match('#^\d{4}-\d{2}-\d{2}$#', $date)) {
            continue;
        }
        $due = DateTimeImmutable::createFromFormat('Y-m-d', $date) ?: null;
        if (!$due) {
            continue;
        }
        $days = (int) $now->diff($due)->format('%r%a');
        if ($days > 7) {
            continue;
        }
        $items[] = [
            'type' => 'billing',
            'clientId' => $client['id'] ?? '',
            'clientName' => $client['name'] ?? '',
            'title' => 'Cobro · ' . ($client['name'] ?? ''),
            'dueDate' => $date,
            'daysUntil' => $days,
            'priority' => $days < 0 ? 5 : ($days <= 3 ? 4 : 2),
        ];
    }

    foreach ($store['requests'] as $req) {
        if (($req['status'] ?? '') !== 'activa') {
            continue;
        }
        $client = null;
        foreach ($store['clients'] as $c) {
            if (($c['id'] ?? '') === ($req['clientId'] ?? '')) {
                $client = $c;
                break;
            }
        }
        $items[] = [
            'type' => 'request',
            'id' => $req['id'] ?? '',
            'clientId' => $req['clientId'] ?? '',
            'clientName' => $client['name'] ?? '',
            'title' => $req['description'] ?? '',
            'createdAt' => $req['createdAt'] ?? 0,
            'priority' => 3,
        ];
    }

    $openSubtasks = [];
    foreach ($store['tasks'] as $task) {
        $parentId = (string) ($task['parentId'] ?? '');
        if ($parentId !== '' && empty($task['doneAt'])) {
            $openSubtasks[$parentId][] = (string) ($task['title'] ?? '');
        }
    }

    foreach ($store['tasks'] as $task) {
        if (!empty($task['doneAt']) || ($task['parentId'] ?? '') !== '' || ($task['status'] ?? '') === 'someday') {
            continue;
        }
        $clientName = '';
        foreach ($store['clients'] as $c) {
            if (($c['id'] ?? '') === ($task['clientId'] ?? '')) {
                $clientName = (string) ($c['name'] ?? '');
                break;
            }
        }
        $id = (string) ($task['id'] ?? '');
        $items[] = [
            'type' => 'task',
            'id' => $id,
            'clientId' => $task['clientId'] ?? '',
            'clientName' => $clientName,
            'area' => $task['area'] ?? '',
            'title' => $task['title'] ?? '',
            'dueDate' => $task['dueDate'] ?? '',
            'kind' => $task['kind'] ?? 'manual',
            'subtasks' => $openSubtasks[$id] ?? [],
            'priority' => (int) ($task['priority'] ?? 2) + 1,
        ];
    }

    usort($items, static fn($a, $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));
    return array_slice($items, 0, 40);
}

/** IDs descartados en la UI (formato seo:{host}:{signalId}). */
function ersDismissedSeoIds(string $host = ''): array
{
    $hidden = [];
    foreach (ersReadStore()['dismissed'] ?? [] as $item) {
        $id = (string) ($item['id'] ?? '');
        if ($id === '' || !str_starts_with($id, 'seo:')) {
            continue;
        }
        if ($host !== '' && !str_starts_with($id, 'seo:' . $host . ':')) {
            continue;
        }
        $hidden[$id] = true;
    }
    return $hidden;
}

function ersSeoSignalKey(string $host, array $signal): string
{
    $signalId = (string) ($signal['id'] ?? '');
    if ($signalId === '') {
        $url = (string) ($signal['url'] ?? '');
        $signalId = (string) ($signal['kind'] ?? 'signal') . '|' . ($url !== '' ? $url : 'site');
    }
    return 'seo:' . $host . ':' . $signalId;
}

/**
 * Recorte del dossier en caché (sin red): contactos, PSI, Maps y conteo de hallazgos.
 * La cartera pregunta esto muchas veces en el mismo request.
 */
function ersDossierBrief(string $host): array
{
    static $memo = [];
    $host = strtolower(preg_replace('/^www\./i', '', trim($host)) ?? $host);
    if ($host === '') {
        return [];
    }
    if (array_key_exists($host, $memo)) {
        return $memo[$host];
    }
    if (!function_exists('dossierRead')) {
        require_once __DIR__ . '/dossier.php';
    }
    if (!function_exists('findingsDetect')) {
        require_once __DIR__ . '/findings.php';
    }
    try {
        $dossier = dossierRead(ersDataDir(), $host);
    } catch (Throwable) {
        return $memo[$host] = [];
    }
    if (empty($dossier['ok'])) {
        return $memo[$host] = [];
    }

    $findings = findingsDetect($dossier);
    $counts = ['total' => count($findings), 'critical' => 0, 'local' => 0, 'leak' => 0];
    $top = '';
    foreach ($findings as $finding) {
        $sev = (int) ($finding['severity'] ?? 0);
        if ($sev >= 3) {
            $counts['critical']++;
        }
        if (($finding['category'] ?? '') === 'local') {
            $counts['local']++;
        }
        if (($finding['kind'] ?? '') === 'leak') {
            $counts['leak']++;
        }
        if ($top === '' && $sev >= 2) {
            $top = (string) ($finding['lines']['es']['title'] ?? $finding['kind'] ?? '');
        }
    }
    $ga = is_array($dossier['ga'] ?? null) ? $dossier['ga'] : [];
    $psi = is_array($dossier['psi']['home'] ?? null) ? $dossier['psi']['home'] : [];
    $gbp = is_array($dossier['gbp'] ?? null) ? $dossier['gbp'] : [];

    return $memo[$host] = [
        'contacts' => (int) ($ga['contacts'] ?? 0),
        'hasKeyEvents' => !empty($ga['hasKeyEvents']),
        'sessions' => (int) ($ga['current']['sessions'] ?? 0),
        'psiMobile' => isset($psi['score']) ? (int) $psi['score'] : null,
        'maps' => empty($gbp['ok']) ? null : [
            'name' => (string) ($gbp['displayName'] ?? ''),
            'rating' => $gbp['rating'] ?? null,
            'reviews' => (int) ($gbp['userRatingCount'] ?? 0),
            'reviewsDelta' => (int) ($gbp['reviewsDelta'] ?? 0),
            'status' => (string) ($gbp['businessStatus'] ?? ''),
            'type' => (string) ($gbp['primaryTypeDisplayName'] ?? ''),
        ],
        'findings' => $counts,
        'topFinding' => $top,
    ];
}

function ersSeoSummary(string $host): array
{
    $host = strtolower(trim($host));
    $host = preg_replace('/^www\./i', '', $host) ?? $host;
    if ($host === '') {
        return ['error' => 'Host vacío'];
    }

    $cacheFile = ersDataDir() . '/gsc-cache-' . md5($host) . '.json';
    if (!file_exists($cacheFile)) {
        return [
            'host' => $host,
            'available' => false,
            'message' => 'Sin caché SEO. Abrí el módulo SEO y pulsá Actualizar para este sitio.',
        ];
    }

    $raw = file_get_contents($cacheFile);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return ['host' => $host, 'available' => false, 'message' => 'Caché SEO corrupta'];
    }

    $periods = is_array($data['periods'] ?? null) ? $data['periods'] : [];
    $period28 = null;
    foreach ($periods as $p) {
        if (($p['id'] ?? '') === '28d') {
            $period28 = $p;
            break;
        }
    }
    if (!$period28 && $periods) {
        $period28 = $periods[0];
    }

    $pages = [];
    foreach (array_slice($data['pages'] ?? [], 0, 12) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $pages[] = [
            'url' => $row['url'] ?? '',
            'clicks' => $row['current']['clicks'] ?? 0,
            'impressions' => $row['current']['impressions'] ?? 0,
            'ctr' => $row['current']['ctr'] ?? 0,
            'position' => $row['current']['position'] ?? 0,
            'deltaClicks' => $row['delta']['clicks'] ?? 0,
            'deltaCtr' => $row['delta']['ctr'] ?? 0,
            'deltaPosition' => $row['delta']['position'] ?? 0,
            'index' => $row['indexStatus']['label'] ?? '',
            'thermometer' => $row['thermometer']['label'] ?? '',
        ];
    }

    $hidden = ersDismissedSeoIds($host);
    $signals = [];
    foreach ($data['signals'] ?? [] as $s) {
        if (!is_array($s) || count($signals) >= 10) {
            continue;
        }
        if (isset($hidden[ersSeoSignalKey($host, $s)])) {
            continue;
        }
        $signals[] = [
            'id' => $s['id'] ?? '',
            'kind' => $s['kind'] ?? '',
            'title' => $s['title'] ?? '',
            'detail' => $s['detail'] ?? '',
            'severity' => $s['severity'] ?? 0,
            'url' => $s['url'] ?? '',
            'metric' => $s['metric'] ?? '',
        ];
    }

    $analysis = [];
    foreach (array_slice($data['analysis'] ?? [], 0, 6) as $a) {
        if (!is_array($a)) {
            continue;
        }
        $analysis[] = [
            'tone' => $a['tone'] ?? '',
            'title' => $a['title'] ?? '',
            'body' => $a['body'] ?? '',
        ];
    }

    return [
        'host' => $host,
        'available' => true,
        'fetchedAt' => $data['fetchedAt'] ?? null,
        'period28' => $period28,
        'inventory' => $data['inventory'] ?? null,
        'signals' => $signals,
        'analysis' => $analysis,
        'topPages' => $pages,
        'dossier' => ersDossierBrief($host),
    ];
}

/** Lee la caché de keywords que arma gsc.php (action=keywords) sin tocar Google. */
function ersKeywordSummary(string $host, int $perBucket = 8): array
{
    $host = strtolower(preg_replace('/^www\./i', '', trim($host)) ?? $host);
    if ($host === '') {
        return ['error' => 'Host vacío'];
    }
    $read = static function (string $file): array {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    };
    $kw = $read(ersDataDir() . '/gsc-kw-' . md5($host) . '.json');
    if (!isset($kw['buckets'])) {
        return [
            'host' => $host,
            'available' => false,
            'message' => 'Sin caché de keywords. Abrí SEO → Keywords para este sitio.',
        ];
    }

    $slim = static fn (array $r) => [
        'query' => $r['q'] ?? '',
        'clicks' => $r['clicks'] ?? 0,
        'impressions' => $r['impressions'] ?? 0,
        'ctr' => $r['ctr'] ?? 0,
        'position' => $r['position'] ?? 0,
        'deltaClicks' => $r['dClicks'] ?? 0,
        'potentialClicks' => max((int) ($r['gain'] ?? 0), (int) ($r['ctrGain'] ?? 0)),
        'page' => $r['page'] ?? '',
        'brand' => !empty($r['brand']),
    ];
    $buckets = [];
    foreach (['top', 'striking', 'lowCtr', 'rising', 'falling'] as $key) {
        $buckets[$key] = array_map($slim, array_slice($kw['buckets'][$key] ?? [], 0, $perBucket));
    }
    $buckets['cannibal'] = array_slice($kw['buckets']['cannibal'] ?? [], 0, 5);

    $ai = $read(ersDataDir() . '/gsc-kw-ai-' . md5($host) . '.json');
    return [
        'host' => $host,
        'available' => true,
        'fetchedAt' => $kw['fetchedAt'] ?? null,
        'range' => $kw['range'] ?? null,
        'summary' => $kw['summary'] ?? null,
        'buckets' => $buckets,
        'ai' => is_array($ai['insights'] ?? null) ? $ai['insights'] : null,
    ];
}

function ersFmtSigned(float $n, int $decimals = 0): string
{
    if (abs($n) < ($decimals > 0 ? 0.05 : 1)) {
        return 'sin cambio';
    }
    $sign = $n > 0 ? '+' : '−';
    return $sign . number_format(abs($n), $decimals, '.', '');
}

/** Posición: positivo = mejoró (subió puestos). */
function ersFmtPosDelta(float $n): string
{
    if (abs($n) < 0.05) {
        return 'sin cambio';
    }
    return ($n > 0 ? '↑ ' : '↓ ') . number_format(abs($n), 1, '.', '') . ' puestos';
}

function ersReadJsonCache(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function ersBuildSeoReportMarkdown(string $host, array $summary, ?array $client): string
{
    require_once __DIR__ . '/dossier.php';
    require_once __DIR__ . '/findings.php';

    $safeHost = gscSanitizeHost($host);
    $name = $client['name'] ?? ($safeHost !== '' ? $safeHost : 'Cliente');
    $dossier = $safeHost !== '' ? dossierRead(ersDataDir(), $safeHost) : ['ok' => false];
    if (empty($dossier['ok'])) {
        $why = $summary['message'] ?? 'Sin datos SEO. Abrí el módulo SEO y pulsá Actualizar.';
        return "# Informe SEO — {$name}\n\n{$why}\n";
    }

    $findings = findingsDetect($dossier);
    $search = $dossier['search'] ?? [];
    $ga = is_array($dossier['ga'] ?? null) ? $dossier['ga'] : null;
    $sources = $dossier['sources'] ?? [];
    $flags = [];
    foreach (['gsc' => 'Search Console', 'ga4' => 'Analytics', 'keyEvents' => 'Contactos', 'psi' => 'PageSpeed', 'gbp' => 'Google Maps', 'dom' => 'HTML', 'repo' => 'Repo', 'keywords' => 'Keywords'] as $key => $label) {
        $flags[] = (!empty($sources[$key]) ? 'sí' : 'no') . ' ' . $label;
    }

    $lines = [
        '# Informe SEO — ' . $name,
        '',
        'Host: `' . $safeHost . '`',
        'Generado: ' . gmdate('Y-m-d H:i') . ' UTC',
        'Fuentes: ' . implode(' · ', $flags),
        '',
        '## 28 días',
        '- Clics: ' . (int) ($search['clicks'] ?? 0) . ' (' . ersFmtSigned((float) ($search['clicksDelta'] ?? 0)) . ')',
        '- Impresiones: ' . (int) ($search['impressions'] ?? 0) . ' (' . ersFmtSigned((float) ($search['impressionsDelta'] ?? 0)) . ')',
        '- Posición: ' . number_format((float) ($search['position'] ?? 0), 1) . ' (' . ersFmtPosDelta((float) ($search['positionDelta'] ?? 0)) . ')',
    ];
    if ($ga) {
        $lines[] = '- Personas: ' . (int) ($ga['current']['users'] ?? 0)
            . ' · Visitas: ' . (int) ($ga['current']['sessions'] ?? 0)
            . ' · Desde Google: ' . (int) ($ga['organic']['sessions'] ?? 0);
        $lines[] = '- Contactos (key events): ' . (int) ($ga['contacts'] ?? 0)
            . (!empty($ga['hasKeyEvents']) ? '' : ' — sin medición de WhatsApp, llamadas o formularios');
    }
    $home = $dossier['psi']['home'] ?? null;
    if (is_array($home) && ($home['score'] ?? null) !== null) {
        $lines[] = '- Velocidad celular: ' . (int) $home['score']
            . (($home['field'] ?? '') !== '' ? ' · ' . $home['field'] : '');
    }
    $gbp = is_array($dossier['gbp'] ?? null) ? $dossier['gbp'] : [];
    if (!empty($gbp['ok'])) {
        $lines[] = '- Google Maps: ' . ($gbp['displayName'] ?? $safeHost)
            . (($gbp['rating'] ?? null) !== null ? ' · ' . $gbp['rating'] . '★ (' . (int) ($gbp['userRatingCount'] ?? 0) . ' reseñas)' : '')
            . ((int) ($gbp['reviewsDelta'] ?? 0) !== 0 ? ' · ' . ersFmtSigned((float) $gbp['reviewsDelta']) . ' reseñas 28d' : '');
    }
    $lines[] = '';
    $lines[] = '## Hallazgos';
    if ($findings === []) {
        $lines[] = '- Sin hallazgos con los datos que hay.';
    }
    $labels = [
        'index' => 'Indexación',
        'demand' => 'Demanda',
        'onpage' => 'Página',
        'conversion' => 'Contactos',
        'speed' => 'Velocidad',
        'local' => 'Local / Google Maps',
        'code' => 'Código',
    ];
    $grouped = [];
    foreach ($findings as $f) {
        $grouped[(string) ($f['category'] ?? 'demand')][] = $f;
    }
    foreach ($labels as $key => $label) {
        if (($grouped[$key] ?? []) === []) {
            continue;
        }
        $lines[] = '';
        $lines[] = '### ' . $label;
        foreach ($grouped[$key] as $f) {
            $file = ($f['file'] ?? '') !== '' ? ' · `' . $f['file'] . '`' : '';
            $lines[] = '- **' . ($f['lines']['es']['title'] ?? $f['kind']) . '** — ' . ($f['techText'] ?? '')
                . ' (`' . $f['path'] . '`)' . $file;
        }
    }
    $tasks = array_slice($dossier['tasks'] ?? [], 0, 6);
    if ($tasks !== []) {
        $lines[] = '';
        $lines[] = '## Hecho en el período';
        foreach ($tasks as $task) {
            $lines[] = '- ' . $task['title'];
        }
    }

    $opp = [];
    foreach ($dossier['keywords']['buckets']['striking'] ?? [] as $row) {
        if (!is_array($row) || count($opp) >= 6) {
            continue;
        }
        $q = trim((string) ($row['q'] ?? ''));
        if ($q === '') {
            continue;
        }
        $opp[] = '- «' . $q . '» → `' . dossierNormPath((string) ($row['page'] ?? ''))
            . '` · pos ' . round((float) ($row['position'] ?? 0), 1)
            . ' · +' . (int) ($row['gain'] ?? 0) . ' clics pot.';
    }
    if ($opp !== []) {
        $lines[] = '';
        $lines[] = '## Oportunidades por página';
        $lines = array_merge($lines, $opp);
    }

    $gscMeta = is_array($dossier['gscMeta'] ?? null) ? $dossier['gscMeta'] : [];
    $freshBits = [];
    if ((int) ($gscMeta['fullFetchedAt'] ?? 0) > 0) {
        $freshBits[] = 'GSC completo ' . gmdate('Y-m-d H:i', (int) $gscMeta['fullFetchedAt']) . ' UTC';
    }
    if (!empty($gscMeta['isPartialRadar']) && (int) ($gscMeta['radarRefreshedAt'] ?? 0) > 0) {
        $freshBits[] = 'radar ' . gmdate('Y-m-d H:i', (int) $gscMeta['radarRefreshedAt']) . ' UTC';
    }
    if ((int) ($dossier['domProgress']['updatedAt'] ?? 0) > 0) {
        $freshBits[] = 'HTML ' . gmdate('Y-m-d H:i', (int) $dossier['domProgress']['updatedAt']) . ' UTC';
    }
    if ($freshBits !== []) {
        $lines[] = '';
        $lines[] = '## Frescura de datos';
        $lines[] = '- ' . implode(' · ', $freshBits);
    }

    if (is_file(__DIR__ . '/seo-audit.php')) {
        require_once __DIR__ . '/seo-audit.php';
        if (function_exists('seoAuditReadApplied')) {
            $done = [];
            foreach (seoAuditReadApplied(ersDataDir(), $safeHost)['items'] ?? [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $st = (string) ($item['status'] ?? '');
                if (!in_array($st, ['applied', 'verified'], true)) {
                    continue;
                }
                $done[] = '- [' . $st . '] ' . (string) ($item['titulo'] ?? $item['title'] ?? '');
                if (count($done) >= 8) {
                    break;
                }
            }
            if ($done !== []) {
                $lines[] = '';
                $lines[] = '## Mejoras aplicadas / verificadas';
                $lines = array_merge($lines, $done);
            }
        }
    }

    $lines[] = '';
    $lines[] = '_Mono Studio OS · mismo dossier que el informe cliente y el prompt de Cursor_';
    return implode("\n", $lines);
}
function ersSensitiveTools(): array
{
    return ['updateBillingDate', 'updatePlanValue', 'completeRequest'];
}

/**
 * Ejecuta una tool del copiloto.
 * @return array{ok:bool, pending?:bool, result?:mixed, error?:string, label?:string, undo?:mixed}
 */
function ersRunAction(string $tool, array $args, string $actor = 'user', bool $confirmed = false): array
{
    $tool = trim($tool);
    $sensitive = in_array($tool, ersSensitiveTools(), true);
    if ($sensitive && !$confirmed && $actor === 'gemini') {
        return [
            'ok' => true,
            'pending' => true,
            'tool' => $tool,
            'args' => $args,
            'label' => ersActionLabel($tool, $args),
        ];
    }

    try {
        $result = match ($tool) {
            'listClients' => ersActionListClients(),
            'getClient' => ersActionGetClient($args),
            'listNotes' => ersActionListNotes($args),
            'listAgenda' => ersActionListAgenda(),
            'getSeoSummary' => ersActionGetSeoSummary($args),
            'getPortfolioSeo' => ersActionGetPortfolioSeo($args),
            'getKeywordOpportunities' => ersActionGetKeywordOpportunities($args),
            'generarInformeSeo' => ersActionGenerarInformeSeo($args, $actor),
            'addNote' => ersActionAddNote($args, $actor),
            'setCheckIn' => ersActionSetCheckIn($args, $actor),
            'addWatch' => ersActionAddWatch($args, $actor),
            'completeWatch' => ersActionCompleteWatch($args, $actor),
            'listWatches' => ersActionListWatches($args),
            'addTask' => ersActionAddTask($args, $actor),
            'completeTask' => ersActionCompleteTask($args, $actor),
            'updateBillingDate' => ersActionUpdateBillingDate($args, $actor),
            'updatePlanValue' => ersActionUpdatePlanValue($args, $actor),
            'completeRequest' => ersActionCompleteRequest($args, $actor),
            'auditRecent' => ['entries' => ersAuditRecent((int) ($args['limit'] ?? 20), (string) ($args['clientId'] ?? ''))],
            default => throw new InvalidArgumentException('Tool desconocida: ' . $tool),
        };

        return ['ok' => true, 'pending' => false, 'result' => $result];
    } catch (Throwable $e) {
        ersAuditAppend([
            'actor' => $actor,
            'tool' => $tool,
            'args' => $args,
            'ok' => false,
            'error' => $e->getMessage(),
        ]);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function ersActionLabel(string $tool, array $args): string
{
    return match ($tool) {
        'updateBillingDate' => 'Cambiar cobro de cliente a ' . ($args['nextBillingDate'] ?? '—'),
        'updatePlanValue' => 'Cambiar valor de plan a ' . ($args['valueCLP'] ?? '—'),
        'completeRequest' => 'Marcar solicitud como hecha',
        default => $tool,
    };
}

function ersActionListClients(): array
{
    $store = ersReadStore();
    return array_map('ersClientPublic', $store['clients']);
}

function ersLooksLikeUuid(string $value): bool
{
    return (bool) preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
        $value
    );
}

function ersActionGetClient(array $args): array
{
    $id = trim((string) ($args['clientId'] ?? $args['id'] ?? $args['client_id'] ?? ''));
    $name = trim((string) ($args['name'] ?? $args['clientName'] ?? $args['cliente'] ?? ''));
    if ($name === '' && $id !== '' && !ersLooksLikeUuid($id)) {
        $name = $id;
        $id = '';
    }
    if ($id === '' && $name === '') {
        throw new InvalidArgumentException('Falta el cliente (id o nombre)');
    }

    $store = ersReadStore();
    $partial = null;

    foreach ($store['clients'] as $client) {
        if ($id !== '' && ($client['id'] ?? '') === $id) {
            return ersClientPublic($client);
        }
        if ($name === '') {
            continue;
        }
        $clientName = (string) ($client['name'] ?? '');
        if ($clientName !== '' && strcasecmp($clientName, $name) === 0) {
            return ersClientPublic($client);
        }
        if ($partial === null && $clientName !== '' && stripos($clientName, $name) !== false) {
            $partial = $client;
        }
    }
    if ($partial !== null) {
        return ersClientPublic($partial);
    }
    throw new RuntimeException('Cliente no encontrado: ' . ($name !== '' ? $name : $id));
}

function ersActionListNotes(array $args): array
{
    $client = ersActionGetClient($args);
    return [
        'clientId' => $client['id'],
        'name' => $client['name'],
        'notes' => $client['notes'],
        'lastCheckIn' => $client['lastCheckIn'],
    ];
}

function ersActionListAgenda(): array
{
    return ['items' => ersBuildAgenda(ersReadStore())];
}

function ersActionGetSeoSummary(array $args): array
{
    $host = trim((string) ($args['host'] ?? ''));
    if ($host === '') {
        $client = ersActionGetClient($args);
        $host = ersHostOf((string) ($client['siteUrl'] ?? ''));
    }
    return ersSeoSummary($host);
}

function ersActionGetKeywordOpportunities(array $args): array
{
    $host = trim((string) ($args['host'] ?? ''));
    if ($host === '') {
        $client = ersActionGetClient($args);
        $host = ersHostOf((string) ($client['siteUrl'] ?? ''));
    }
    return ersKeywordSummary($host);
}

/**
 * Pantallazo SEO de toda la cartera (caché GSC por host).
 * Ideal para "cómo va el SEO en general" sin estar parado en un cliente.
 */
function ersActionGetPortfolioSeo(array $args = []): array
{
    $store = ersReadStore();
    $limit = max(1, min(40, (int) ($args['limit'] ?? 25)));
    $sites = [];
    $seen = [];

    foreach ($store['clients'] as $client) {
        $host = ersHostOf((string) ($client['siteUrl'] ?? ''));
        if ($host === '' || isset($seen[$host])) {
            continue;
        }
        $seen[$host] = true;

        $summary = ersSeoSummary($host);
        $row = [
            'clientId' => $client['id'] ?? '',
            'name' => $client['name'] ?? '',
            'host' => $host,
            'available' => !empty($summary['available']),
        ];

        if (empty($summary['available'])) {
            $row['message'] = $summary['message'] ?? 'Sin caché';
            $row['severity'] = 1;
            $sites[] = $row;
            continue;
        }

        $t = $summary['period28']['totals'] ?? [];
        $d = $summary['period28']['delta'] ?? [];
        $signals = is_array($summary['signals'] ?? null) ? $summary['signals'] : [];
        $critical = 0;
        $topSignal = '';
        foreach ($signals as $s) {
            $sev = (int) ($s['severity'] ?? 0);
            if ($sev >= 3) {
                $critical++;
            }
            if ($topSignal === '' && ($s['title'] ?? '') !== '') {
                $topSignal = (string) $s['title'];
            }
        }

        $clicksDelta = (float) ($d['clicks'] ?? 0);
        $priority = $critical * 3;
        if ($clicksDelta <= -3) {
            $priority += 2;
        } elseif ($clicksDelta < 0) {
            $priority += 1;
        }
        $brief = is_array($summary['dossier'] ?? null) ? $summary['dossier'] : [];
        if (($brief['findings']['leak'] ?? 0) > 0) {
            $priority += 2;
        }
        if (($brief['maps']['reviewsDelta'] ?? 0) < 0) {
            $priority += 2;
        }
        if (($brief['psiMobile'] ?? null) !== null && (int) $brief['psiMobile'] < 50) {
            $priority += 1;
        }

        $inv = $summary['inventory'] ?? [];
        $row += [
            'clicks28' => (int) ($t['clicks'] ?? 0),
            'clicksDelta' => $clicksDelta,
            'impressions28' => (int) ($t['impressions'] ?? 0),
            'position28' => isset($t['position']) ? round((float) $t['position'], 1) : null,
            'signals' => count($signals),
            'critical' => $critical,
            'topSignal' => $topSignal,
            'notIndexed' => (int) ($inv['notIndexed'] ?? 0),
            'contacts' => (int) ($brief['contacts'] ?? 0),
            'hasKeyEvents' => !empty($brief['hasKeyEvents']),
            'psiMobile' => $brief['psiMobile'] ?? null,
            'mapsRating' => $brief['maps']['rating'] ?? null,
            'mapsReviewsDelta' => $brief['maps']['reviewsDelta'] ?? null,
            'findingCount' => (int) ($brief['findings']['total'] ?? 0),
            'topFinding' => (string) ($brief['topFinding'] ?? ''),
            'priority' => $priority,
        ];
        $sites[] = $row;
    }

    usort($sites, static function ($a, $b) {
        $pa = (int) ($a['priority'] ?? 0);
        $pb = (int) ($b['priority'] ?? 0);
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        return ((int) ($b['clicks28'] ?? 0)) <=> ((int) ($a['clicks28'] ?? 0));
    });

    $withData = array_values(array_filter($sites, static fn($s) => !empty($s['available'])));
    $without = array_values(array_filter($sites, static fn($s) => empty($s['available'])));
    $attention = array_values(array_filter(
        $withData,
        static fn($s) => ((int) ($s['critical'] ?? 0)) > 0 || ((float) ($s['clicksDelta'] ?? 0)) < 0
    ));

    $totalClicks = 0;
    $totalDelta = 0;
    foreach ($withData as $s) {
        $totalClicks += (int) ($s['clicks28'] ?? 0);
        $totalDelta += (float) ($s['clicksDelta'] ?? 0);
    }

    return [
        'siteCount' => count($sites),
        'withCache' => count($withData),
        'withoutCache' => count($without),
        'totals28' => [
            'clicks' => $totalClicks,
            'clicksDelta' => $totalDelta,
        ],
        'needsAttention' => array_slice($attention, 0, 8),
        'sites' => array_slice($sites, 0, $limit),
        'hint' => count($without)
            ? 'Algunos sitios no tienen caché: abrí SEO y pulsá Actualizar en esos hosts.'
            : '',
    ];
}

function ersActionGenerarInformeSeo(array $args, string $actor): array
{
    $client = null;
    try {
        $client = ersActionGetClient($args);
    } catch (Throwable) {
        /* host-only report */
    }

    $host = trim((string) ($args['host'] ?? ''));
    if ($host === '' && $client) {
        $host = ersHostOf((string) ($client['siteUrl'] ?? ''));
    }
    $summary = ersSeoSummary($host);
    $markdown = ersBuildSeoReportMarkdown($host, $summary, $client);

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'generarInformeSeo',
        'args' => ['host' => $host, 'clientId' => $client['id'] ?? ''],
        'clientId' => $client['id'] ?? '',
        'ok' => true,
        'result' => ['chars' => strlen($markdown)],
    ]);

    return [
        'host' => $host,
        'clientId' => $client['id'] ?? '',
        'clientName' => $client['name'] ?? '',
        'markdown' => $markdown,
        'summary' => $summary,
    ];
}

function ersActionAddNote(array $args, string $actor): array
{
    $body = trim((string) ($args['body'] ?? $args['note'] ?? $args['text'] ?? ''));
    if ($body === '') {
        throw new InvalidArgumentException('body es obligatorio');
    }
    $client = ersActionGetClient($args);
    $clientId = (string) $client['id'];

    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $note = [
        'id' => ersUuid(),
        'body' => ersClip($body, 4000),
        'createdAt' => (int) round(microtime(true) * 1000),
        'kind' => 'note',
        'by' => $actor,
    ];
    $store['clients'][$idx]['notes'] = $store['clients'][$idx]['notes'] ?? [];
    $store['clients'][$idx]['notes'][] = $note;

    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'addNote',
        'args' => ['clientId' => $clientId, 'body' => ersClip($body, 200)],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'deleteNote', 'clientId' => $clientId, 'noteId' => $note['id']],
        'result' => ['noteId' => $note['id']],
    ]);

    return ['note' => $note, 'client' => ersClientPublic($store['clients'][$idx])];
}

function ersActionSetCheckIn(array $args, string $actor): array
{
    $status = strtolower(trim((string) ($args['status'] ?? 'ok')));
    $note = trim((string) ($args['note'] ?? ''));
    if (!in_array($status, ['ok', 'follow_up', 'blocked'], true)) {
        throw new InvalidArgumentException('status inválido (ok|follow_up|blocked)');
    }
    $client = ersActionGetClient($args);
    $clientId = (string) $client['id'];

    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $prev = $store['clients'][$idx]['lastCheckIn'] ?? null;
    $checkIn = [
        'status' => $status,
        'note' => ersClip($note, 4000),
        'at' => (int) round(microtime(true) * 1000),
        'by' => $actor,
    ];
    $store['clients'][$idx]['lastCheckIn'] = $checkIn;

    $labels = ['ok' => 'OK', 'follow_up' => 'Seguimiento', 'blocked' => 'Bloqueado'];
    $body = '[check-in:' . $status . '] ' . ($labels[$status] ?? $status);
    if ($note !== '') {
        $body .= ' — ' . $note;
    }
    $noteRow = [
        'id' => ersUuid(),
        'body' => ersClip($body, 4000),
        'createdAt' => $checkIn['at'],
        'kind' => 'checkin',
        'by' => $actor,
    ];
    $store['clients'][$idx]['notes'] = $store['clients'][$idx]['notes'] ?? [];
    $store['clients'][$idx]['notes'][] = $noteRow;

    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'setCheckIn',
        'args' => ['clientId' => $clientId, 'status' => $status, 'note' => ersClip($note, 200)],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'restoreCheckIn', 'clientId' => $clientId, 'prev' => $prev, 'noteId' => $noteRow['id']],
        'result' => $checkIn,
    ]);

    return [
        'checkIn' => $checkIn,
        'note' => $noteRow,
        'client' => ersClientPublic($store['clients'][$idx]),
    ];
}

function ersActionAddTask(array $args, string $actor): array
{
    $title = trim((string) ($args['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('title obligatorio');
    }
    $clientId = trim((string) ($args['clientId'] ?? ''));
    $name = trim((string) ($args['name'] ?? ''));
    if ($clientId !== '' || $name !== '') {
        $clientId = (string) ersActionGetClient($args)['id'];
    }
    $dueDate = (string) ($args['dueDate'] ?? '');
    if ($dueDate !== '' && !preg_match('#^\d{4}-\d{2}-\d{2}$#', $dueDate)) {
        throw new InvalidArgumentException('dueDate inválida');
    }

    $store = ersReadStore();
    if ($clientId !== '' && ersFindClientIndex($store, $clientId) < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $task = [
        'id' => ersUuid(),
        'title' => ersClip($title, 240),
        'clientId' => $clientId,
        'parentId' => '',
        'area' => ersClip(trim((string) ($args['area'] ?? '')), 40),
        'priority' => ersTaskPriority($args['priority'] ?? 2),
        'status' => ($args['someday'] ?? false) ? 'someday' : 'open',
        'notes' => ersClip(trim((string) ($args['notes'] ?? '')), 1000),
        'kind' => 'manual',
        'ref' => '',
        'dueDate' => $dueDate,
        'createdAt' => (int) round(microtime(true) * 1000),
        'doneAt' => 0,
    ];
    $store['tasks'][] = $task;
    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'addTask',
        'args' => ['title' => $task['title'], 'clientId' => $clientId, 'dueDate' => $dueDate, 'priority' => $task['priority'], 'area' => $task['area']],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'deleteTask', 'taskId' => $task['id']],
        'result' => ['taskId' => $task['id']],
    ]);

    return ['task' => $task];
}

function ersActionCompleteTask(array $args, string $actor): array
{
    $taskId = trim((string) ($args['taskId'] ?? ''));
    if ($taskId === '') {
        throw new InvalidArgumentException('taskId obligatorio');
    }

    $store = ersReadStore();
    foreach ($store['tasks'] as $i => $task) {
        if (($task['id'] ?? '') !== $taskId) {
            continue;
        }
        $prev = $task['doneAt'] ?? 0;
        $store['tasks'][$i]['doneAt'] = (int) round(microtime(true) * 1000);
        if (!ersWriteStore($store)) {
            throw new RuntimeException('No se pudo guardar');
        }
        ersAuditAppend([
            'actor' => $actor,
            'tool' => 'completeTask',
            'args' => ['taskId' => $taskId],
            'clientId' => $task['clientId'] ?? '',
            'ok' => true,
            'undo' => ['type' => 'restoreTaskDone', 'taskId' => $taskId, 'prevDoneAt' => $prev],
        ]);
        return ['task' => $store['tasks'][$i]];
    }
    throw new RuntimeException('Tarea no encontrada');
}

function ersActionUpdateBillingDate(array $args, string $actor): array
{
    $clientId = trim((string) ($args['clientId'] ?? ''));
    $date = trim((string) ($args['nextBillingDate'] ?? ''));
    if ($clientId === '' || !preg_match('#^\d{4}-\d{2}-\d{2}$#', $date)) {
        throw new InvalidArgumentException('clientId y nextBillingDate (YYYY-MM-DD) obligatorios');
    }

    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $prev = $store['clients'][$idx]['nextBillingDate'] ?? '';
    $store['clients'][$idx]['nextBillingDate'] = $date;
    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'updateBillingDate',
        'args' => ['clientId' => $clientId, 'nextBillingDate' => $date],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'restoreBillingDate', 'clientId' => $clientId, 'prev' => $prev],
        'result' => ['prev' => $prev, 'next' => $date],
    ]);

    return ['client' => ersClientPublic($store['clients'][$idx]), 'prev' => $prev];
}

function ersActionUpdatePlanValue(array $args, string $actor): array
{
    $clientId = trim((string) ($args['clientId'] ?? ''));
    $value = (int) ($args['valueCLP'] ?? 0);
    if ($clientId === '' || $value < 1) {
        throw new InvalidArgumentException('clientId y valueCLP (>0) obligatorios');
    }

    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $prev = $store['clients'][$idx]['valueCLP'] ?? 0;
    $store['clients'][$idx]['valueCLP'] = $value;
    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'updatePlanValue',
        'args' => ['clientId' => $clientId, 'valueCLP' => $value],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'restorePlanValue', 'clientId' => $clientId, 'prev' => $prev],
        'result' => ['prev' => $prev, 'next' => $value],
    ]);

    return ['client' => ersClientPublic($store['clients'][$idx]), 'prev' => $prev];
}

function ersActionCompleteRequest(array $args, string $actor): array
{
    $requestId = trim((string) ($args['requestId'] ?? ''));
    if ($requestId === '') {
        throw new InvalidArgumentException('requestId obligatorio');
    }

    $store = ersReadStore();
    foreach ($store['requests'] as $i => $req) {
        if (($req['id'] ?? '') !== $requestId) {
            continue;
        }
        $prev = $req['status'] ?? '';
        $store['requests'][$i]['status'] = 'hecha';
        if (!ersWriteStore($store)) {
            throw new RuntimeException('No se pudo guardar');
        }
        ersAuditAppend([
            'actor' => $actor,
            'tool' => 'completeRequest',
            'args' => ['requestId' => $requestId],
            'clientId' => $req['clientId'] ?? '',
            'ok' => true,
            'undo' => ['type' => 'restoreRequestStatus', 'requestId' => $requestId, 'prev' => $prev],
        ]);
        return ['request' => $store['requests'][$i]];
    }
    throw new RuntimeException('Solicitud no encontrada');
}


function ersActionListWatches(array $args): array
{
    $client = ersActionGetClient($args);
    $store = ersReadStore();
    $idx = ersFindClientIndex($store, (string) $client['id']);
    $all = $idx >= 0 ? ($store['clients'][$idx]['watches'] ?? []) : [];
    $includeDone = !empty($args['includeDone']);
    $list = [];
    foreach ($all as $w) {
        if (!$includeDone && ($w['status'] ?? '') !== 'open') {
            continue;
        }
        $list[] = $w;
    }
    return [
        'clientId' => $client['id'],
        'name' => $client['name'],
        'watches' => $list,
    ];
}

function ersActionAddWatch(array $args, string $actor): array
{
    $title = trim((string) ($args['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('title es obligatorio');
    }
    $client = ersActionGetClient($args);
    $clientId = (string) $client['id'];

    $store = ersReadStore();
    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $type = strtolower(trim((string) ($args['type'] ?? 'custom')));
    if (!in_array($type, ersWatchTypes(), true)) {
        $type = 'custom';
    }
    $due = trim((string) ($args['dueDate'] ?? ''));
    if ($due !== '' && !preg_match('#^\d{4}-\d{2}-\d{2}$#', $due)) {
        throw new InvalidArgumentException('dueDate inválida (YYYY-MM-DD)');
    }
    $priority = (int) ($args['priority'] ?? 2);
    if ($priority < 1) {
        $priority = 1;
    }
    if ($priority > 3) {
        $priority = 3;
    }

    $watch = [
        'id' => ersUuid(),
        'type' => $type,
        'title' => ersClip($title, 240),
        'detail' => ersClip(trim((string) ($args['detail'] ?? '')), 2000),
        'url' => ersClip(trim((string) ($args['url'] ?? '')), 500),
        'dueDate' => $due,
        'priority' => $priority,
        'status' => 'open',
        'createdAt' => (int) round(microtime(true) * 1000),
        'doneAt' => 0,
        'by' => $actor,
        'alarmedAt' => 0,
    ];

    $store['clients'][$idx]['watches'] = $store['clients'][$idx]['watches'] ?? [];
    $store['clients'][$idx]['watches'][] = $watch;

    // Nota corta en cuaderno para trazabilidad humana
    $noteBody = '[watch:' . $type . '] ' . $watch['title'];
    if ($due !== '') {
        $noteBody .= ' · vence ' . $due;
    }
    if ($watch['detail'] !== '') {
        $noteBody .= ' — ' . $watch['detail'];
    }
    $store['clients'][$idx]['notes'] = $store['clients'][$idx]['notes'] ?? [];
    $store['clients'][$idx]['notes'][] = [
        'id' => ersUuid(),
        'body' => ersClip($noteBody, 4000),
        'createdAt' => $watch['createdAt'],
        'kind' => 'watch',
        'by' => $actor,
    ];

    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'addWatch',
        'args' => [
            'clientId' => $clientId,
            'type' => $type,
            'title' => $watch['title'],
            'dueDate' => $due,
            'priority' => $priority,
        ],
        'clientId' => $clientId,
        'ok' => true,
        'undo' => ['type' => 'deleteWatch', 'clientId' => $clientId, 'watchId' => $watch['id']],
        'result' => ['watchId' => $watch['id']],
    ]);

    return ['watch' => $watch, 'client' => ersClientPublic($store['clients'][$idx])];
}

function ersActionCompleteWatch(array $args, string $actor): array
{
    $clientId = trim((string) ($args['clientId'] ?? ''));
    $watchId = trim((string) ($args['watchId'] ?? ''));
    if ($watchId === '') {
        throw new InvalidArgumentException('watchId obligatorio');
    }

    $store = ersReadStore();
    if ($clientId === '') {
        foreach ($store['clients'] as $c) {
            foreach ($c['watches'] ?? [] as $w) {
                if (($w['id'] ?? '') === $watchId) {
                    $clientId = (string) ($c['id'] ?? '');
                    break 2;
                }
            }
        }
    }
    if ($clientId === '') {
        throw new RuntimeException('Watch no encontrado');
    }

    $idx = ersFindClientIndex($store, $clientId);
    if ($idx < 0) {
        throw new RuntimeException('Cliente no encontrado');
    }

    $found = false;
    foreach ($store['clients'][$idx]['watches'] as $i => $w) {
        if (($w['id'] ?? '') !== $watchId) {
            continue;
        }
        $store['clients'][$idx]['watches'][$i]['status'] = 'done';
        $store['clients'][$idx]['watches'][$i]['doneAt'] = (int) round(microtime(true) * 1000);
        $found = true;
        $watch = $store['clients'][$idx]['watches'][$i];
        break;
    }
    if (!$found) {
        throw new RuntimeException('Watch no encontrado');
    }

    // Cierra tareas-alarma ligadas
    foreach ($store['tasks'] as $ti => $task) {
        if (($task['ref'] ?? '') === 'watch:' . $watchId && empty($task['doneAt'])) {
            $store['tasks'][$ti]['doneAt'] = (int) round(microtime(true) * 1000);
        }
    }

    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar');
    }

    ersAuditAppend([
        'actor' => $actor,
        'tool' => 'completeWatch',
        'args' => ['clientId' => $clientId, 'watchId' => $watchId],
        'clientId' => $clientId,
        'ok' => true,
        'result' => ['watchId' => $watchId],
    ]);

    return ['watch' => $watch, 'client' => ersClientPublic($store['clients'][$idx])];
}

function ersDailyStatePath(): string
{
    return ersDataDir() . '/daily-state.json';
}

function ersLoadDailySecret(): string
{
    foreach (['gemini.json', 'daily.json'] as $name) {
        $path = ersDataDir() . '/' . $name;
        if (!file_exists($path)) {
            continue;
        }
        $raw = file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            continue;
        }
        $secret = trim((string) ($data['dailySecret'] ?? $data['secret'] ?? ''));
        if ($secret !== '') {
            return $secret;
        }
    }
    return '';
}

const ERS_GEMINI_DEFAULT_MODEL = 'gemini-3.8-flash';
const ERS_GEMINI_DEFAULT_THINKING = 'medium';

/** 2.5 ya no responde en la API. Un gemini.json viejo se sube solo a 3.8. */
function ersGeminiInvalidModels(): array
{
    return ['gemini-2.5-flash', 'gemini-2.5-flash-preview'];
}

function ersNormalizeGeminiModel(string $model): string
{
    $model = trim($model);
    if ($model === '' || in_array($model, ersGeminiInvalidModels(), true)) {
        return ERS_GEMINI_DEFAULT_MODEL;
    }
    return $model;
}

function ersLoadGeminiConfig(): array
{
    $path = ersDataDir() . '/gemini.json';
    $fallback = [
        'apiKey' => '',
        'model' => ERS_GEMINI_DEFAULT_MODEL,
        'thinkingLevel' => ERS_GEMINI_DEFAULT_THINKING,
    ];
    if (!file_exists($path)) {
        return $fallback;
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return $fallback;
    }
    $level = strtolower(trim((string) ($data['thinkingLevel'] ?? $data['thinking_level'] ?? ERS_GEMINI_DEFAULT_THINKING)));
    if (!in_array($level, ['low', 'medium', 'high'], true)) {
        $level = ERS_GEMINI_DEFAULT_THINKING;
    }
    return [
        'apiKey' => trim((string) ($data['apiKey'] ?? $data['api_key'] ?? '')),
        'model' => ersNormalizeGeminiModel((string) ($data['model'] ?? '')),
        'thinkingLevel' => $level,
    ];
}

const ERS_GEMINI_PRO_MODEL = 'gemini-4-carbon';

/**
 * Config del modelo avanzado (Prompt de Oro, informes, radiografía).
 * Misma apiKey que el modelo liviano; `proModel` en gemini.json permite cambiarlo.
 */
function ersLoadGeminiProConfig(): array
{
    $cfg = ersLoadGeminiConfig();
    $raw = is_file(ersDataDir() . '/gemini.json') ? file_get_contents(ersDataDir() . '/gemini.json') : '';
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $model = is_array($data) ? trim((string) ($data['proModel'] ?? $data['pro_model'] ?? '')) : '';
    $cfg['model'] = ersNormalizeGeminiModel($model !== '' ? $model : ERS_GEMINI_PRO_MODEL);
    // Gemini 4 no soporta minimal/xhigh; "high" es el techo útil.
    $cfg['thinkingLevel'] = 'high';
    return $cfg;
}

/**
 * thinkingConfig según la familia del modelo.
 * Gemini 3 usa thinkingLevel. Gemini 2.5 usa thinkingBudget.
 * El resto no lo manda: ersGeminiHttp reintenta sin thinking si la API responde 400.
 */
function ersGeminiThinkingConfig(?array $cfg = null, ?string $level = null): array
{
    $cfg = $cfg ?? ersLoadGeminiConfig();
    $value = strtolower(trim((string) ($level ?? $cfg['thinkingLevel'] ?? ERS_GEMINI_DEFAULT_THINKING)));
    if (!in_array($value, ['low', 'medium', 'high'], true)) {
        $value = ERS_GEMINI_DEFAULT_THINKING;
    }
    $model = strtolower((string) ($cfg['model'] ?? ''));
    if (preg_match('/gemini-[34](?:[.\-]|$)/', $model)) {
        return ['thinkingConfig' => ['thinkingLevel' => $value]];
    }
    if (str_contains($model, '2.5') || str_contains($model, '2-5')) {
        $budget = match ($value) {
            'low' => 1024,
            'high' => 8192,
            default => 4096,
        };
        return ['thinkingConfig' => ['thinkingBudget' => $budget]];
    }
    return [];
}

function ersGeminiThinkingRejected(string $message): bool
{
    $message = strtolower($message);
    return str_contains($message, 'thinking');
}

function ersGeminiUrl(array $cfg): string
{
    return 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($cfg['model'])
        . ':generateContent?key=' . rawurlencode($cfg['apiKey']);
}

function ersGeminiHttp(string $url, array $payload, int $timeout = 60, ?float $deadline = null): array
{
    $encode = static function (array $payload): string {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new RuntimeException('No se pudo serializar el request a Gemini');
        }
        return $body;
    };

    $attempt = static function (string $body) use ($url, $timeout, $deadline): array {
        $attemptTimeout = $timeout;
        if ($deadline !== null) {
            $attemptTimeout = min($timeout, (int) floor($deadline - microtime(true)));
            if ($attemptTimeout < 1) {
                throw new RuntimeException('Se agotó el tiempo disponible para Gemini.');
            }
        }
        $fail = static function (int $code, string $msg, bool $transport = false): array {
            $retry = $transport || in_array($code, [429, 500, 502, 503, 504], true)
                || stripos($msg, 'overload') !== false
                || stripos($msg, 'unavailable') !== false;
            $thinking = $code === 400 && ersGeminiThinkingRejected($msg);
            return [
                'ok' => false,
                'retry' => $retry,
                'retryThinking' => $thinking,
                'error' => 'Gemini' . ($code > 0 ? ' HTTP ' . $code : '') . ': ' . ersClip($msg, 400),
            ];
        };

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $attemptTimeout,
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                return $fail(0, $err ?: 'sin respuesta', true);
            }
            $data = json_decode($raw, true);
            if ($code >= 400) {
                $msg = is_array($data) ? ($data['error']['message'] ?? $raw) : $raw;
                return $fail($code, (string) $msg);
            }
            if (!is_array($data)) {
                return ['ok' => false, 'retry' => false, 'retryThinking' => false, 'error' => 'Respuesta Gemini inválida'];
            }
            return ['ok' => true, 'data' => $data];
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $body,
                'timeout' => $attemptTimeout,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return $fail(0, 'sin respuesta', true);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'retry' => false, 'retryThinking' => false, 'error' => 'Respuesta Gemini inválida'];
        }
        if (isset($data['error'])) {
            $msg = (string) ($data['error']['message'] ?? 'error');
            $code = (int) ($data['error']['code'] ?? 0);
            return $fail($code, $msg);
        }
        return ['ok' => true, 'data' => $data];
    };

    $first = $attempt($encode($payload));
    if (!empty($first['ok'])) {
        return $first['data'];
    }
    // Un 400 de thinkingConfig no es un fallo del prompt: se reintenta sin razonamiento.
    if (!empty($first['retryThinking']) && isset($payload['generationConfig']['thinkingConfig'])) {
        unset($payload['generationConfig']['thinkingConfig']);
        $stripped = $attempt($encode($payload));
        if (!empty($stripped['ok'])) {
            return $stripped['data'];
        }
        if (empty($stripped['retry'])) {
            throw new RuntimeException((string) ($stripped['error'] ?? $first['error']));
        }
        $first = $stripped;
    }
    if (!empty($first['retry']) && ($deadline === null || $deadline - microtime(true) >= 2.5)) {
        usleep(1500000);
        $second = $attempt($encode($payload));
        if (!empty($second['ok'])) {
            return $second['data'];
        }
        throw new RuntimeException((string) ($second['error'] ?? $first['error']));
    }
    throw new RuntimeException((string) $first['error']);
}

/** Sitios activos de la cartera, sin los que siguen en desarrollo. */
function ersSeoRadarHosts(array $store): array
{
    $hosts = [];
    foreach ($store['clients'] ?? [] as $client) {
        if (!is_array($client) || !empty($client['inDevelopment'])) {
            continue;
        }
        foreach (ersClientHosts($client) as $index => $rawHost) {
            $host = $rawHost;
            if (function_exists('gscSanitizeHost')) {
                $host = gscSanitizeHost($host);
            }
            if ($host === '' || isset($hosts[$host])) {
                continue;
            }
            $hosts[$host] = [
                'host' => $host,
                'clientId' => (string) ($client['id'] ?? ''),
                'name' => (string) ($client['name'] ?? $host),
                'alias' => $index > 0,
            ];
        }
    }
    foreach ($store['rankRent'] ?? [] as $item) {
        $raw = trim((string) ($item['siteUrl'] ?? ''));
        if ($raw === '') {
            continue;
        }
        $host = (string) parse_url(str_contains($raw, '://') ? $raw : 'https://' . $raw, PHP_URL_HOST);
        $host = strtolower(preg_replace('/^www\./i', '', $host) ?? $host);
        if (function_exists('gscSanitizeHost')) {
            $host = gscSanitizeHost($host);
        }
        if ($host === '' || isset($hosts[$host])) {
            continue;
        }
        $hosts[$host] = [
            'host' => $host,
            'clientId' => '',
            'name' => (string) ($item['title'] ?? $host),
            'alias' => false,
        ];
    }
    return array_values($hosts);
}

function ersRadarWorthTask(array $finding): bool
{
    $kind = (string) ($finding['kind'] ?? '');
    $sev = (int) ($finding['severity'] ?? 0);
    if (in_array($kind, ['noindex', 'blocked'], true)) {
        return !findingsIsPrivatePath((string) ($finding['path'] ?? '/'));
    }
    if ($kind === 'falling') {
        return $sev >= 3;
    }
    if ($kind === 'gbpNegativeReview' || $kind === 'leak') {
        return true;
    }
    if ($kind === 'striking') {
        $gain = (int) ($finding['evidence']['gain'] ?? $finding['impact'] ?? 0);
        return $gain >= 8 && findingsIsTransactional((string) ($finding['query'] ?? ''));
    }
    return false;
}

function ersRadarTaskTitle(array $finding, string $name): string
{
    $kind = (string) ($finding['kind'] ?? '');
    $path = (string) ($finding['path'] ?? '/');
    $query = trim((string) ($finding['query'] ?? ''));
    return match ($kind) {
        'noindex' => 'Quitar noindex de ' . $path . ' en ' . $name,
        'blocked' => 'Desbloquear ' . $path . ' en ' . $name,
        'falling' => 'Recuperar los clics de ' . $path . ' en ' . $name,
        'gbpNegativeReview' => 'Revisar la reseña negativa de ' . $name . ' en Maps',
        'leak' => 'Cerrar la fuga de contactos en ' . $name,
        'striking' => 'Empujar «' . ($query !== '' ? $query : $path) . '» en ' . $name,
        default => 'Revisar ' . $path . ' en ' . $name,
    };
}

function ersRadarSumRows(array $payload): array
{
    $clicks = 0;
    $impr = 0;
    $weight = 0.0;
    foreach ($payload['rows'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $metric = gscMetricRow($row);
        $clicks += $metric['clicks'];
        $impr += $metric['impressions'];
        $weight += $metric['impressions'] * $metric['position'];
    }
    return [
        'clicks' => $clicks,
        'impressions' => $impr,
        'ctr' => $impr > 0 ? $clicks / $impr : 0,
        'position' => $impr > 0 ? $weight / $impr : 0,
    ];
}

/** Dos consultas de páginas. No crea caché si el sitio nunca se abrió en SEO. */
function ersRadarRefreshGsc(string $dataDir, string $host, array $cache): array
{
    $property = trim((string) ($cache['diagnostics']['property'] ?? ''));
    if ($property === '') {
        return $cache;
    }
    $sa = gscLoadServiceAccount($dataDir, $dataDir . '/gsc-service-account.json');
    if ($sa === []) {
        return $cache;
    }
    $token = gscAccessToken($sa, $dataDir . '/gsc-token.json');
    $end = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-3 days');
    $start = $end->modify('-27 days');
    $prevEnd = $start->modify('-1 day');
    $prevStart = $prevEnd->modify('-27 days');
    $nowPayload = gscQueryAnalytics($token, $property, $start->format('Y-m-d'), $end->format('Y-m-d'), [
        'dimensions' => ['page'],
        'rowLimit' => 1000,
    ]);
    $prevPayload = gscQueryAnalytics($token, $property, $prevStart->format('Y-m-d'), $prevEnd->format('Y-m-d'), [
        'dimensions' => ['page'],
        'rowLimit' => 1000,
    ]);
    $nowMap = gscIndexRows($nowPayload);
    $prevMap = gscIndexRows($prevPayload);
    $totals = ersRadarSumRows($nowPayload);
    $previous = ersRadarSumRows($prevPayload);
    $pages = is_array($cache['pages'] ?? null) ? $cache['pages'] : [];
    foreach ($pages as $i => $page) {
        if (!is_array($page)) {
            continue;
        }
        $url = (string) ($page['url'] ?? '');
        $key = rtrim($url, '/');
        $now = gscMetricRow($nowMap[$url] ?? $nowMap[$key] ?? null);
        $prev = gscMetricRow($prevMap[$url] ?? $prevMap[$key] ?? null);
        $delta = gscDelta($now, $prev);
        $pages[$i]['current'] = $now;
        $pages[$i]['previous'] = $prev;
        $pages[$i]['delta'] = $delta;
        $pages[$i]['thermometer'] = gscThermometer($now, $delta, (float) $totals['ctr']);
    }
    $cache['pages'] = $pages;
    $cache['totals'] = $totals;
    $cache['totalsDelta'] = gscDelta($totals, $previous);
    $cache['range'] = ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
    if (is_array($cache['periods'] ?? null)) {
        foreach ($cache['periods'] as $i => $period) {
            if (($period['id'] ?? '') === '28d') {
                $cache['periods'][$i]['totals'] = $totals;
                $cache['periods'][$i]['previous'] = $previous;
                $cache['periods'][$i]['delta'] = $cache['totalsDelta'];
                $cache['periods'][$i]['start'] = $start->format('Y-m-d');
                $cache['periods'][$i]['end'] = $end->format('Y-m-d');
            }
        }
    }
    $cache['signals'] = gscMergeLocalSignals($dataDir, $host, gscBuildSignals($pages));
    // Solo métricas 28d: no mentir con fetchedAt/fullFetchedAt del barrido completo.
    $cache['radarRefreshedAt'] = time();
    $cache['radarRefresh'] = true;
    if (!isset($cache['fullFetchedAt']) && isset($cache['fetchedAt'])) {
        $cache['fullFetchedAt'] = (int) $cache['fetchedAt'];
    }
    gscWriteJson(gscHostCacheFile($dataDir, $host), $cache);
    return $cache;
}

/** Unas pocas URLs del inventario. El lote completo se deja al botón del panel. */
function ersRadarDomMicro(string $dataDir, string $host, array $site, float $deadline): void
{
    $urls = seoAuditInventoryUrls($site, $host);
    if ($urls === []) {
        return;
    }
    $cache = seoAuditDomCache($dataDir, $host);
    $pending = array_slice(seoAuditDomProgress($cache, $urls)['pending'] ?? [], 0, 4);
    if ($pending === []) {
        return;
    }
    $scraped = 0;
    foreach ($pending as $url) {
        if (microtime(true) > $deadline || $scraped >= 4) {
            break;
        }
        $cache['pages'][$url] = seoAuditFetchDom($url);
        $scraped++;
    }
    if ($scraped === 0) {
        return;
    }
    $cache['host'] = $host;
    $cache['version'] = SEO_AUDIT_VERSION;
    $cache['updatedAt'] = time();
    gscWriteJson(seoAuditDomFile($dataDir, $host), $cache);
}

/**
 * Barrido corto: 2 sitios, solo eventos nuevos de alto valor, tope de 3 tareas.
 * La primera pasada de un sitio guarda la foto y no llena Hoy con lo que ya estaba.
 *
 * @param array<string, true> $existingRefs
 * @return array{ok:bool, scanned:array, created:int, notes:array}
 */
function ersRunSeoRadar(array &$store, array &$existingRefs, string $today, int &$created): array
{
    if (!defined('ERS_LIBRARY')) {
        define('ERS_LIBRARY', true);
    }
    require_once __DIR__ . '/gsc.php';
    require_once __DIR__ . '/dossier.php';
    require_once __DIR__ . '/findings.php';
    require_once __DIR__ . '/gbp.php';
    require_once __DIR__ . '/seo-audit.php';

    $dataDir = ersDataDir();
    $stateFile = $dataDir . '/seo-radar-state.json';
    $state = gscReadJson($stateFile, []);
    $known = is_array($state['hosts'] ?? null) ? $state['hosts'] : [];
    $catalog = ersSeoRadarHosts($store);
    usort($catalog, static function ($a, $b) use ($known) {
        return ((int) ($known[$a['host']]['lastScannedAt'] ?? 0)) <=> ((int) ($known[$b['host']]['lastScannedAt'] ?? 0));
    });

    $deadline = microtime(true) + 35;
    $made = 0;
    $scanned = [];
    $notes = [];

    foreach (array_slice($catalog, 0, 2) as $i => $row) {
        if (microtime(true) > $deadline) {
            $notes[] = 'Tiempo agotado antes de cubrir la rotación.';
            break;
        }
        $host = $row['host'];
        try {
            $cache = gscReadJson(gscHostCacheFile($dataDir, $host), []);
            $hasCache = ($cache['host'] ?? '') === $host && is_array($cache['pages'] ?? null);
            if (!$hasCache) {
                $notes[] = $host . ' sin caché. No se inventa un análisis parcial.';
                if (!is_array($known[$host] ?? null)) {
                    $known[$host] = [];
                }
                $known[$host]['lastScannedAt'] = time();
                $scanned[] = $host;
                continue;
            }
            if ((time() - (int) ($cache['fetchedAt'] ?? 0)) > 20 * 3600 && (microtime(true) + 12) < $deadline) {
                try {
                    $cache = ersRadarRefreshGsc($dataDir, $host, $cache);
                } catch (Throwable $e) {
                    $notes[] = $host . ' Search Console: ' . ersClip($e->getMessage(), 80);
                }
            }
            if ((microtime(true) + 6) < $deadline) {
                try {
                    gbpEnsure($dataDir, $host, false);
                } catch (Throwable) {
                }
            }
            if ($i === 0 && (microtime(true) + 8) < $deadline) {
                ersRadarDomMicro($dataDir, $host, $cache, microtime(true) + 8);
            }

            $findings = findingsDetect(dossierRead($dataDir, $host));
            $ids = [];
            foreach ($findings as $finding) {
                $id = (string) ($finding['id'] ?? '');
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
            // El trabajo SEO vive en el plan del sitio, no en una agenda de tareas.
            $known[$host] = ['lastScannedAt' => time(), 'findingIds' => $ids];
            $scanned[] = $host;
        } catch (Throwable $e) {
            $notes[] = $host . ': ' . ersClip($e->getMessage(), 120);
            if (!is_array($known[$host] ?? null)) {
                $known[$host] = [];
            }
            $known[$host]['lastScannedAt'] = time();
        }
    }

    gscWriteJson($stateFile, ['updatedAt' => time(), 'hosts' => $known]);
    return ['ok' => true, 'scanned' => $scanned, 'created' => $made, 'notes' => $notes];
}

/**
 * Salud 1–5 estrellas, determinista. Espejo de SeoStars.compute() en app.js.
 * 5 = andando bien, no tocar. Sin datos => 0 (sin calificar).
 *
 * @param array<string,mixed> $m clicks, deltaClicks, critical, notIndexed, potentialClicks, clickLoss, mapsDown
 * @return array{stars:int, label:string, advice:string, doNotTouch:bool}
 */
function ersComputeSeoStars(array $m): array
{
    if (empty($m['available'])) {
        return ['stars' => 0, 'label' => 'Sin calificar', 'advice' => 'Sincronizá el sitio', 'doNotTouch' => false];
    }
    $clicks = (int) ($m['clicks'] ?? 0);
    $delta = (int) ($m['deltaClicks'] ?? 0);
    $critical = (int) ($m['critical'] ?? 0);
    $notIndexed = (int) ($m['notIndexed'] ?? 0);
    $potential = (int) ($m['potentialClicks'] ?? 0);
    $mapsDown = !empty($m['mapsDown']);
    $dropPct = $clicks > 0 && $delta < 0 ? abs($delta) / max(1, $clicks - $delta) : 0;

    $stars = 5;
    if ($critical >= 3 || $dropPct >= 0.35 || $mapsDown) {
        $stars = 1;
    } elseif ($critical >= 1 || $dropPct >= 0.15 || $notIndexed >= 5) {
        $stars = 2;
    } elseif ($potential >= max(15, (int) round($clicks * 0.25)) || $dropPct > 0 || $notIndexed > 0) {
        $stars = 3;
    } elseif ($potential > 0) {
        $stars = 4;
    }
    $copy = [
        1 => ['Intervención urgente', 'Corregir ya'],
        2 => ['Atención prioritaria', 'Correr Prompt de Oro'],
        3 => ['Oportunidad abierta', 'Prompt de Oro con foco'],
        4 => ['Sólida', 'Pulido puntual'],
        5 => ['Andando bien', 'Mejor no tocar'],
    ];
    return ['stars' => $stars, 'label' => $copy[$stars][0], 'advice' => $copy[$stars][1], 'doNotTouch' => $stars === 5];
}

/** Ranking de solo lectura para el panel. No llama a Google. */
function ersSeoOpportunityRank(): array
{
    $store = ersReadStore();
    $dataDir = ersDataDir();
    $rows = [];
    foreach (ersSeoRadarHosts($store) as $row) {
        $host = $row['host'];
        $gsc = ersReadJsonCache($dataDir . '/gsc-cache-' . md5($host) . '.json');
        if (($gsc['host'] ?? '') !== $host) {
            $rows[] = [
                'host' => $host,
                'clientId' => $row['clientId'],
                'name' => $row['name'],
                'available' => false,
                'score' => 0,
                'reason' => 'Sin datos. Actualizá el sitio.',
            ];
            continue;
        }
        $kw = ersReadJsonCache($dataDir . '/gsc-kw-' . md5($host) . '.json');
        $potential = (int) ($kw['summary']['potentialClicks'] ?? 0);
        $critical = 0;
        foreach ($gsc['signals'] ?? [] as $signal) {
            if (is_array($signal) && (int) ($signal['severity'] ?? 0) >= 3) {
                $critical++;
            }
        }
        $totals = is_array($gsc['totals'] ?? null) ? $gsc['totals'] : [];
        $totalsDelta = is_array($gsc['totalsDelta'] ?? null) ? $gsc['totalsDelta'] : [];
        $loss = 0;
        $worstDelta = 0;
        $worstPath = '';
        $moveDelta = 0;
        $movePath = '';
        foreach ($gsc['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            $delta = (int) ($page['delta']['clicks'] ?? 0);
            $path = (string) (parse_url((string) ($page['url'] ?? ''), PHP_URL_PATH) ?: '/');
            if ($path === '') {
                $path = '/';
            }
            if ($delta < 0) {
                $loss += abs($delta);
                if ($delta < $worstDelta) {
                    $worstDelta = $delta;
                    $worstPath = $path;
                }
            }
            if (abs($delta) > abs($moveDelta)) {
                $moveDelta = $delta;
                $movePath = $path;
            }
        }
        $gbp = ersReadJsonCache($dataDir . '/gbp-cache-' . md5($host) . '.json');
        $ga = ersReadJsonCache($dataDir . '/ga4-cache-' . md5($host) . '.json');
        $mapsNote = '';
        $maps = 0;
        $reviewsDelta = (int) ($gbp['reviewsDelta'] ?? 0);
        $status = (string) ($gbp['place']['businessStatus'] ?? '');
        if ($status !== '' && $status !== 'OPERATIONAL') {
            $maps += 20;
            $mapsNote = 'ficha de Maps no operativa';
        } elseif ($reviewsDelta < 0) {
            $maps += 12;
            $mapsNote = 'reseñas a la baja';
        }
        $score = $potential + ($critical * 8) + min(40, $loss) + $maps;
        $reason = [];
        if ($potential > 0) {
            $reason[] = $potential . ' clics en puestos 4–20';
        }
        if ($critical > 0) {
            $reason[] = $critical . ($critical === 1 ? ' alerta crítica' : ' alertas críticas');
        }
        if ($worstDelta <= -5 && $worstPath !== '') {
            $reason[] = 'cayó ' . abs($worstDelta) . ' clics en ' . $worstPath;
        }
        if ($mapsNote !== '') {
            $reason[] = $mapsNote;
        }
        if ($reason === []) {
            $reason[] = 'Sin urgencia hoy';
        }
        $rows[] = [
            'host' => $host,
            'clientId' => $row['clientId'],
            'name' => $row['name'],
            'available' => true,
            'score' => $score,
            'potentialClicks' => $potential,
            'critical' => $critical,
            'clickLoss' => $loss,
            'clicks' => (int) ($totals['clicks'] ?? 0),
            'impressions' => (int) ($totals['impressions'] ?? 0),
            'ctr' => (float) ($totals['ctr'] ?? 0),
            'position' => (float) ($totals['position'] ?? 0),
            'deltaClicks' => (int) ($totalsDelta['clicks'] ?? 0),
            'notIndexed' => (int) ($gsc['inventory']['notIndexed'] ?? 0),
            'worstPath' => $worstPath,
            'worstDelta' => $worstDelta,
            'movePath' => $movePath,
            'moveDelta' => $moveDelta,
            'reviewsDelta' => $reviewsDelta,
            'rating' => (float) ($gbp['place']['rating'] ?? 0),
            'mapsLinked' => !empty($gbp['linked']) || !empty($gbp['ok']),
            'keyEvents' => (int) ($ga['current']['keyEvents'] ?? 0),
            'reason' => implode(' · ', $reason),
            'health' => ersComputeSeoStars([
                'available' => true,
                'clicks' => (int) ($totals['clicks'] ?? 0),
                'deltaClicks' => (int) ($totalsDelta['clicks'] ?? 0),
                'critical' => $critical,
                'notIndexed' => (int) ($gsc['inventory']['notIndexed'] ?? 0),
                'potentialClicks' => $potential,
                'mapsDown' => $maps >= 20,
            ]),
        ];
    }
    usort($rows, static function ($a, $b) {
        return ((int) $b['score'] <=> (int) $a['score']) ?: strcmp((string) $a['name'], (string) $b['name']);
    });
    return [
        'ok' => true,
        // Todos los sitios: el front pinta estrellas por host, no solo del top 12.
        'sites' => $rows,
        'kpis' => ersSeoBoard($rows),
    ];
}

/** Tablero de cartera. Lee solo caché. Cada tarjeta abre un sitio. */
function ersSeoBoard(array $rows): array
{
    $ready = array_values(array_filter($rows, static fn ($row) => !empty($row['available'])));
    if ($ready === []) {
        return [];
    }
    $fmt = static fn (int $n): string => number_format($n, 0, ',', '.');
    $best = static function (array $list, callable $score): ?array {
        $win = null;
        foreach ($list as $row) {
            $value = $score($row);
            if ($value === null) {
                continue;
            }
            if ($win === null || $value > $win['score']) {
                $win = ['score' => $value, 'row' => $row];
            }
        }
        return $win;
    };
    $card = static function (string $id, string $label, string $value, string $detail, array $row, string $tone = ''): array {
        if ($tone === '') {
            $tone = match ($id) {
                'clicks', 'rise', 'impressions', 'ctr', 'contacts' => 'positive',
                'drop', 'position', 'index' => 'alert',
                default => 'opportunity',
            };
        }
        return [
            'id' => $id,
            'label' => $label,
            'value' => $value,
            'detail' => $detail,
            'host' => (string) ($row['host'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'tone' => $tone,
        ];
    };
    $out = [];
    if ($hit = $best($ready, static fn ($r) => (int) $r['clicks'] > 0 ? (int) $r['clicks'] : null)) {
        $out[] = $card('clicks', 'Más clics', $fmt((int) $hit['row']['clicks']), (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['deltaClicks'] > 0 ? (int) $r['deltaClicks'] : null)) {
        $out[] = $card('rise', 'Mayor subida', '+' . $fmt((int) $hit['row']['deltaClicks']) . ' clics', (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['worstDelta'] < 0 ? abs((int) $r['worstDelta']) : null)) {
        $path = (string) ($hit['row']['worstPath'] ?: '/');
        $out[] = $card('drop', 'Mayor caída', '−' . $fmt(abs((int) $hit['row']['worstDelta'])) . ' clics', $hit['row']['name'] . ' · ' . $path, $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['impressions'] > 0 ? (int) $r['impressions'] : null)) {
        $out[] = $card('impressions', 'Más impresiones', $fmt((int) $hit['row']['impressions']), (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['impressions'] >= 20 ? (float) $r['ctr'] : null)) {
        $out[] = $card('ctr', 'Mejor CTR', number_format(((float) $hit['row']['ctr']) * 100, 1, ',', '.') . '%', (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['impressions'] >= 20 && (float) $r['position'] > 0 ? (float) $r['position'] : null)) {
        $out[] = $card('position', 'Peor posición', number_format((float) $hit['row']['position'], 1, ',', '.'), (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['potentialClicks'] > 0 ? (int) $r['potentialClicks'] : null)) {
        $out[] = $card('recover', 'Puestos 4–20', $fmt((int) $hit['row']['potentialClicks']) . ' clics', 'Ya aparece, casi no se clickea · ' . $hit['row']['name'], $hit['row']);
    }
    $outside = 0;
    foreach ($ready as $row) {
        $outside += (int) ($row['notIndexed'] ?? 0);
    }
    if ($outside > 0 && ($hit = $best($ready, static fn ($r) => (int) $r['notIndexed'] > 0 ? (int) $r['notIndexed'] : null))) {
        $out[] = $card('index', 'Fuera del índice', $fmt($outside), $hit['row']['name'] . ' tiene ' . (int) $hit['row']['notIndexed'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => abs((int) $r['moveDelta']) > 0 ? abs((int) $r['moveDelta']) : null)) {
        $sign = (int) $hit['row']['moveDelta'] > 0 ? '+' : '−';
        $path = (string) ($hit['row']['movePath'] ?: '/');
        $out[] = $card('page', 'Página que más cambió', $sign . $fmt(abs((int) $hit['row']['moveDelta'])) . ' clics', $hit['row']['name'] . ' · ' . $path, $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => !empty($r['mapsLinked']) && (int) $r['reviewsDelta'] !== 0 ? abs((int) $r['reviewsDelta']) : null)) {
        $delta = (int) $hit['row']['reviewsDelta'];
        $out[] = $card('maps', 'Maps que más se movió', ($delta > 0 ? '+' : '−') . $fmt(abs($delta)) . ' reseñas', (string) $hit['row']['name'], $hit['row']);
    }
    if ($hit = $best($ready, static fn ($r) => (int) $r['keyEvents'] > 0 ? (int) $r['keyEvents'] : null)) {
        $out[] = $card('contacts', 'Más contactos', $fmt((int) $hit['row']['keyEvents']), 'Analytics · ' . $hit['row']['name'], $hit['row']);
    }
    return $out;
}

/**
 * Cron diario: watches vencidos → alarma; due hoy/próximos → tarea en Hoy.
 * @return array{ok:bool, date:string, createdTasks:int, alarms:int, items:array}
 */
function ersRunDailyBriefing(?string $tz = null): array
{
    $tzName = $tz ?: 'America/Santiago';
    try {
        $zone = new DateTimeZone($tzName);
    } catch (Throwable) {
        $zone = new DateTimeZone('America/Santiago');
    }
    $now = new DateTimeImmutable('now', $zone);
    $today = $now->format('Y-m-d');
    $yesterday = $now->modify('-1 day')->format('Y-m-d');
    $lookahead = $now->modify('+2 days')->format('Y-m-d');

    $store = ersReadStore();
    $created = 0;
    $alarms = 0;
    $items = [];
    $existingRefs = [];
    foreach ($store['tasks'] as $task) {
        if (!empty($task['doneAt'])) {
            continue;
        }
        $ref = (string) ($task['ref'] ?? '');
        if ($ref !== '') {
            $existingRefs[$ref] = true;
        }
    }

    $addTask = static function (array &$store, array &$existingRefs, string $title, string $clientId, string $kind, string $ref, string $dueDate, int $priority = 3) use (&$created): bool {
        if (isset($existingRefs[$ref])) {
            return false;
        }
        $task = [
            'id' => ersUuid(),
            'title' => ersClip($title, 240),
            'clientId' => $clientId,
            'parentId' => '',
            'area' => '',
            'priority' => ersTaskPriority($priority),
            'status' => 'open',
            'notes' => '',
            'kind' => ersClip($kind, 24),
            'ref' => ersClip($ref, 500),
            'dueDate' => $dueDate,
            'createdAt' => (int) round(microtime(true) * 1000),
            'doneAt' => 0,
        ];
        $store['tasks'][] = $task;
        $existingRefs[$ref] = true;
        $created++;
        return true;
    };

    foreach ($store['clients'] as $ci => $client) {
        $clientId = (string) ($client['id'] ?? '');
        $name = (string) ($client['name'] ?? 'Cliente');
        foreach ($client['watches'] ?? [] as $wi => $watch) {
            if (($watch['status'] ?? '') !== 'open') {
                continue;
            }
            $due = (string) ($watch['dueDate'] ?? '');
            $watchId = (string) ($watch['id'] ?? '');
            $title = (string) ($watch['title'] ?? 'Watch');
            $prio = (int) ($watch['priority'] ?? 2);
            $type = (string) ($watch['type'] ?? 'custom');

            if ($due === '') {
                continue;
            }

            // Alarma: venció ayer o antes y sigue abierto
            if ($due <= $yesterday) {
                $alarmRef = 'watch-alarm:' . $watchId;
                $alarmTitle = 'ALARMA · no se cerró: ' . $title . ' (' . $name . ')';
                if ($addTask($store, $existingRefs, $alarmTitle, $clientId, 'watch-alarm', $alarmRef, $today, 3)) {
                    $alarms++;
                    $store['clients'][$ci]['watches'][$wi]['alarmedAt'] = (int) round(microtime(true) * 1000);
                    $items[] = ['kind' => 'alarm', 'client' => $name, 'title' => $title, 'dueDate' => $due, 'type' => $type];
                }
                continue;
            }

            // Due hoy o en 2 días → tarea operativa
            if ($due >= $today && $due <= $lookahead) {
                $ref = 'watch:' . $watchId;
                $prefix = in_array($type, ['rank_rent_billing', 'billing_start'], true) ? 'Cobro/watch' : 'Watch';
                $taskTitle = $prefix . ': ' . $title . ' (' . $name . ')';
                if ($addTask($store, $existingRefs, $taskTitle, $clientId, 'watch', $ref, $due, $prio)) {
                    $items[] = ['kind' => 'due', 'client' => $name, 'title' => $title, 'dueDate' => $due, 'type' => $type];
                }
            }
        }
    }

    // Tareas manuales vencidas ayer sin cerrar → alarma (una vez)
    foreach ($store['tasks'] as $task) {
        if (!empty($task['doneAt'])) {
            continue;
        }
        $due = (string) ($task['dueDate'] ?? '');
        $kind = (string) ($task['kind'] ?? '');
        if ($due !== $yesterday) {
            continue;
        }
        if (str_starts_with($kind, 'watch')) {
            continue;
        }
        $taskId = (string) ($task['id'] ?? '');
        $alarmRef = 'task-alarm:' . $taskId;
        $clientId = (string) ($task['clientId'] ?? '');
        $clientName = '';
        foreach ($store['clients'] as $c) {
            if (($c['id'] ?? '') === $clientId) {
                $clientName = (string) ($c['name'] ?? '');
                break;
            }
        }
        $alarmTitle = 'ALARMA · tarea de ayer: ' . ($task['title'] ?? '') . ($clientName !== '' ? ' (' . $clientName . ')' : '');
        if ($addTask($store, $existingRefs, $alarmTitle, $clientId, 'task-alarm', $alarmRef, $today, 3)) {
            $alarms++;
            $items[] = [
                'kind' => 'task-alarm',
                'client' => $clientName,
                'title' => (string) ($task['title'] ?? ''),
                'dueDate' => $due,
            ];
        }
    }

    $radar = ['ok' => true, 'scanned' => [], 'created' => 0];
    try {
        $radar = ersRunSeoRadar($store, $existingRefs, $today, $created);
    } catch (Throwable $e) {
        $radar = ['ok' => false, 'error' => ersClip($e->getMessage(), 200), 'scanned' => [], 'created' => 0];
    }

    if (!ersWriteStore($store)) {
        throw new RuntimeException('No se pudo guardar el briefing diario');
    }

    $state = [
        'lastRun' => $today,
        'lastRunAt' => $now->format(DateTimeInterface::ATOM),
        'timezone' => $zone->getName(),
        'createdTasks' => $created,
        'alarms' => $alarms,
        'items' => $items,
    ];
    @file_put_contents(
        ersDailyStatePath(),
        json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );

    ersAuditAppend([
        'actor' => 'cron',
        'tool' => 'dailyBriefing',
        'args' => ['date' => $today],
        'ok' => true,
        'result' => ['createdTasks' => $created, 'alarms' => $alarms, 'radar' => $radar['scanned'] ?? []],
    ]);

    return [
        'ok' => true,
        'radar' => $radar,
        'date' => $today,
        'createdTasks' => $created,
        'alarms' => $alarms,
        'items' => $items,
    ];
}

function ersGeminiToolDeclarations(): array
{
    $str = static fn(string $desc) => ['type' => 'string', 'description' => $desc];
    $num = static fn(string $desc) => ['type' => 'number', 'description' => $desc];

    return [
        [
            'name' => 'listClients',
            'description' => 'Lista clientes de la cartera con check-in y datos básicos',
            'parameters' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'getClient',
            'description' => 'Obtiene un cliente por id o nombre (parcial)',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID del cliente'),
                    'name' => $str('Nombre o fragmento del nombre'),
                ],
            ],
        ],
        [
            'name' => 'listNotes',
            'description' => 'Notas recientes y último check-in del cliente',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID'),
                    'name' => $str('Nombre si no hay id'),
                ],
            ],
        ],
        [
            'name' => 'listAgenda',
            'description' => 'Pendientes de Hoy: cobros cercanos, solicitudes y tareas',
            'parameters' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'getSeoSummary',
            'description' => 'Resumen SEO de UN sitio (host o cliente): Search Console, y si hay caché también contactos GA4, PageSpeed móvil, ficha de Google Maps y hallazgos. Usá esto solo cuando nombran un cliente/sitio concreto.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'host' => $str('Hostname sin www'),
                    'clientId' => $str('UUID del cliente'),
                    'name' => $str('Nombre del cliente'),
                ],
            ],
        ],
        [
            'name' => 'getPortfolioSeo',
            'description' => 'Pantallazo SEO de TODA la cartera. Cruza clics, hallazgos, fugas de contacto, PageSpeed móvil y Google Maps. Usá esto para cómo va el SEO, alertas o a qué sitio dedicarle tiempo hoy.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'limit' => $num('Máximo de sitios a listar (default 25)'),
                ],
            ],
        ],
        [
            'name' => 'getKeywordOpportunities',
            'description' => 'Keywords de UN sitio desde GSC: más buscadas, oportunidades en posición 4-20 con clics recuperables, CTR bajo, en alza, cayendo y canibalización, más el último análisis IA si existe. Usá esto para preguntas de palabras clave, queries, oportunidades de crecimiento o qué contenido crear.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'host' => $str('Hostname sin www'),
                    'clientId' => $str('UUID del cliente'),
                    'name' => $str('Nombre del cliente'),
                ],
            ],
        ],
        [
            'name' => 'generarInformeSeo',
            'description' => 'Genera un informe SEO en markdown a partir de la caché GSC',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'host' => $str('Hostname'),
                    'clientId' => $str('UUID'),
                    'name' => $str('Nombre'),
                ],
            ],
        ],
        [
            'name' => 'addWatch',
            'description' => 'Guarda un recordatorio/hecho operativo del cliente (rank&rent a cobro, deadline, follow-up). Usá esto cuando el usuario TE CUENTA algo para que después el sistema lo apriete. Podés pasar name en vez de UUID.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID del cliente si lo tenés'),
                    'name' => $str('Nombre del cliente si no hay UUID'),
                    'title' => $str('Qué hay que vigilar'),
                    'type' => $str('rank_rent_billing | billing_start | follow_up | content | seo | deadline | custom'),
                    'detail' => $str('Contexto breve'),
                    'url' => $str('URL opcional de la página'),
                    'dueDate' => $str('YYYY-MM-DD cuando hay que actuar'),
                    'priority' => $num('1-3, default 2'),
                ],
                'required' => ['title'],
            ],
        ],
        [
            'name' => 'completeWatch',
            'description' => 'Marca un watch como hecho',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'watchId' => $str('UUID del watch'),
                    'clientId' => $str('UUID del cliente (opcional)'),
                ],
                'required' => ['watchId'],
            ],
        ],
        [
            'name' => 'listWatches',
            'description' => 'Lista watches abiertos de un cliente',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID'),
                    'name' => $str('Nombre'),
                    'includeDone' => $str('true para incluir cerrados'),
                ],
            ],
        ],
        [
            'name' => 'addNote',
            'description' => 'Agrega una nota al cuaderno del cliente. Pasá name o clientId.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID del cliente si lo tenés'),
                    'name' => $str('Nombre del cliente si no hay UUID'),
                    'body' => $str('Texto de la nota'),
                ],
                'required' => ['body'],
            ],
        ],
        [
            'name' => 'setCheckIn',
            'description' => 'Deja check-in del cliente: ok, follow_up o blocked, con nota opcional. Pasá name o clientId.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID del cliente si lo tenés'),
                    'name' => $str('Nombre del cliente si no hay UUID'),
                    'status' => $str('ok | follow_up | blocked'),
                    'note' => $str('Contexto breve'),
                ],
                'required' => ['status'],
            ],
        ],
        [
            'name' => 'addTask',
            'description' => 'Crea una tarea en la agenda Hoy',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'title' => $str('Qué hay que hacer, empezando con verbo'),
                    'clientId' => $str('UUID opcional'),
                    'name' => $str('Nombre del cliente si no hay UUID'),
                    'dueDate' => $str('YYYY-MM-DD opcional'),
                    'priority' => $num('3 alta, 2 media (default), 1 baja'),
                    'area' => $str('Área: Personal, Mono Studio, Casa, etc. Vacío si es de un cliente'),
                ],
                'required' => ['title'],
            ],
        ],
        [
            'name' => 'completeTask',
            'description' => 'Marca una tarea como hecha',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'taskId' => $str('UUID de la tarea'),
                ],
                'required' => ['taskId'],
            ],
        ],
        [
            'name' => 'updateBillingDate',
            'description' => 'Cambia la fecha de próximo cobro (requiere confirmación del usuario)',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID'),
                    'nextBillingDate' => $str('YYYY-MM-DD'),
                ],
                'required' => ['clientId', 'nextBillingDate'],
            ],
        ],
        [
            'name' => 'updatePlanValue',
            'description' => 'Cambia el valor del plan en CLP (requiere confirmación)',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'clientId' => $str('UUID'),
                    'valueCLP' => $num('Monto entero CLP'),
                ],
                'required' => ['clientId', 'valueCLP'],
            ],
        ],
        [
            'name' => 'completeRequest',
            'description' => 'Marca una solicitud de cliente como hecha (requiere confirmación)',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'requestId' => $str('UUID de la solicitud'),
                ],
                'required' => ['requestId'],
            ],
        ],
        [
            'name' => 'auditRecent',
            'description' => 'Últimas acciones del audit log (por si algo salió mal)',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'limit' => $num('Cantidad (máx 40)'),
                    'clientId' => $str('Filtrar por cliente'),
                ],
            ],
        ],
    ];
}
