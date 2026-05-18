<?php
/**
 * Grizmow API v2 — Router REST JSON (auth Bearer token)
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/db.php';

function jr(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function err(string $msg, int $status = 400): void { jr(['error' => $msg], $status); }

function body_json(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function bearer_token(): ?string {
    $h = null;
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) { $h = $v; break; }
        }
    }
    if (!$h && isset($_SERVER['HTTP_AUTHORIZATION'])) $h = $_SERVER['HTTP_AUTHORIZATION'];
    if (!$h && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) $h = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    if (!$h) return null;
    if (stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    return null;
}

function auth_user(): array {
    $tok = bearer_token();
    if (!$tok) err('Token manquant', 401);
    $stmt = db()->prepare('SELECT u.id, u.username, u.email, u.created_at
                           FROM api_tokens t JOIN users u ON u.id = t.user_id
                           WHERE t.token = ? LIMIT 1');
    $stmt->execute([$tok]);
    $row = $stmt->fetch();
    if (!$row) err('Token invalide', 401);
    db()->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE token = ?')->execute([$tok]);
    return $row;
}

function require_own_animal(int $animalId, int $userId): array {
    $stmt = db()->prepare('SELECT * FROM animals WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$animalId, $userId]);
    $row = $stmt->fetch();
    if (!$row) err('Animal introuvable', 404);
    return $row;
}

function require_own_row(string $table, int $rowId, int $userId): array {
    $stmt = db()->prepare("SELECT t.*, a.user_id AS owner
                           FROM `$table` t JOIN animals a ON a.id = t.animal_id
                           WHERE t.id = ? LIMIT 1");
    $stmt->execute([$rowId]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['owner'] !== $userId) err('Élément introuvable', 404);
    return $row;
}

function clean_date(?string $when, string $fallback = null): string {
    if (!$when) return $fallback ?? date('Y-m-d H:i:s');
    $ts = strtotime($when);
    if (!$ts) err('Date invalide');
    return date('Y-m-d H:i:s', $ts);
}

function animal_row_to_json(array $a): array {
    return [
        'id' => (int)$a['id'],
        'name' => $a['name'],
        'species' => $a['species'],
        'birth_date' => $a['birth_date'],
        'dry_brand' => $a['dry_brand'],
        'wet_brand' => $a['wet_brand'],
        'daily_dry_target_g' => (int)$a['daily_dry_target_g'],
        'daily_wet_target_g' => (int)$a['daily_wet_target_g'],
        'daily_water_target_ml' => (int)$a['daily_water_target_ml'],
        'water_enabled' => (bool)$a['water_enabled'],
        'wet_enabled' => (bool)$a['wet_enabled'],
        'avatar_emoji' => $a['avatar_emoji'],
        'created_at' => $a['created_at'],
    ];
}

function today_stats_for(int $animalId): array {
    $date = date('Y-m-d');
    $start = $date . ' 00:00:00';
    $end   = $date . ' 23:59:59';
    $pdo = db();
    $stmt = $pdo->prepare("SELECT type, COALESCE(SUM(amount_g),0) AS total, COUNT(*) AS n
                            FROM meals WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?
                            GROUP BY type");
    $stmt->execute([$animalId, $start, $end]);
    $dry = 0; $wet = 0; $dryN = 0; $wetN = 0;
    foreach ($stmt->fetchAll() as $r) {
        if ($r['type'] === 'dry') { $dry = (float)$r['total']; $dryN = (int)$r['n']; }
        else                      { $wet = (float)$r['total']; $wetN = (int)$r['n']; }
    }
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_ml),0) AS total
                            FROM water WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?");
    $stmt->execute([$animalId, $start, $end]);
    $water = (float)$stmt->fetch()['total'];
    $stmt = $pdo->prepare("SELECT occurred_at FROM meals
                            WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?
                            ORDER BY occurred_at DESC LIMIT 1");
    $stmt->execute([$animalId, $start, $end]);
    $last = $stmt->fetchColumn() ?: null;
    return [
        'dry_total' => $dry, 'dry_count' => $dryN,
        'wet_total' => $wet, 'wet_count' => $wetN,
        'meal_count' => $dryN + $wetN,
        'water_total' => $water,
        'last_meal' => $last,
    ];
}

function today_timeline_for(int $animalId, bool $waterEnabled, bool $wetEnabled): array {
    $date = date('Y-m-d');
    $start = $date . ' 00:00:00';
    $end   = $date . ' 23:59:59';
    $items = [];
    $stmt = db()->prepare("SELECT id, type, amount_g AS amount, occurred_at
                           FROM meals WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?");
    $stmt->execute([$animalId, $start, $end]);
    foreach ($stmt->fetchAll() as $r) {
        if (!$wetEnabled && $r['type'] === 'wet') continue;
        $items[] = ['kind' => 'meal', 'subtype' => $r['type'],
                    'id' => (int)$r['id'], 'amount' => (float)$r['amount'],
                    'unit' => 'g', 'when' => $r['occurred_at']];
    }
    if ($waterEnabled) {
        $stmt = db()->prepare("SELECT id, amount_ml AS amount, occurred_at
                               FROM water WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?");
        $stmt->execute([$animalId, $start, $end]);
        foreach ($stmt->fetchAll() as $r) {
            $items[] = ['kind' => 'water', 'subtype' => null,
                        'id' => (int)$r['id'], 'amount' => (float)$r['amount'],
                        'unit' => 'ml', 'when' => $r['occurred_at']];
        }
    }
    usort($items, fn($a, $b) => strcmp($b['when'], $a['when']));
    return $items;
}

function history_daily(int $animalId, int $days): array {
    $pdo = db();
    $today = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $stmt = $pdo->prepare("SELECT DATE(occurred_at) d, type, COALESCE(SUM(amount_g),0) total, COUNT(*) n
                           FROM meals WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?
                           GROUP BY DATE(occurred_at), type");
    $stmt->execute([$animalId, $startDate . ' 00:00:00', $today . ' 23:59:59']);
    $byDay = [];
    foreach ($stmt->fetchAll() as $r) {
        $d = $r['d'];
        if (!isset($byDay[$d])) $byDay[$d] = ['dry'=>0,'wet'=>0,'dryN'=>0,'wetN'=>0,'water'=>0];
        $byDay[$d][$r['type']] = (float)$r['total'];
        $byDay[$d][$r['type'].'N'] = (int)$r['n'];
    }
    $stmt = $pdo->prepare("SELECT DATE(occurred_at) d, COALESCE(SUM(amount_ml),0) total
                           FROM water WHERE animal_id = ? AND occurred_at BETWEEN ? AND ?
                           GROUP BY DATE(occurred_at)");
    $stmt->execute([$animalId, $startDate . ' 00:00:00', $today . ' 23:59:59']);
    foreach ($stmt->fetchAll() as $r) {
        $d = $r['d'];
        if (!isset($byDay[$d])) $byDay[$d] = ['dry'=>0,'wet'=>0,'dryN'=>0,'wetN'=>0,'water'=>0];
        $byDay[$d]['water'] = (float)$r['total'];
    }
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $r = $byDay[$d] ?? ['dry'=>0,'wet'=>0,'dryN'=>0,'wetN'=>0,'water'=>0];
        $out[] = [
            'date' => $d,
            'dry_total' => $r['dry'],
            'wet_total' => $r['wet'],
            'water_total' => $r['water'],
            'meal_count' => $r['dryN'] + $r['wetN'],
        ];
    }
    return $out;
}

// ---------- Router ----------
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'OPTIONS') jr(['ok' => true]);

$uri  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
$pos = strpos($uri, '/api/v2');
$path = $pos !== false ? substr($uri, $pos + strlen('/api/v2')) : $uri;
$path = trim($path, '/');
$seg  = $path === '' ? [] : explode('/', $path);

try {
    // ===== AUTH =====
    if (($seg[0] ?? '') === 'auth') {
        $action = $seg[1] ?? '';
        $b = body_json();
        if ($action === 'register' && $method === 'POST') {
            $username = trim((string)($b['username'] ?? ''));
            $email    = trim(strtolower((string)($b['email'] ?? '')));
            $password = (string)($b['password'] ?? '');
            if (mb_strlen($username) < 3 || mb_strlen($username) > 50) err('Nom invalide (3-50 caractères).');
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) err('Nom : lettres, chiffres, _ et - uniquement.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('E-mail invalide.');
            if (mb_strlen($password) < 6) err('Mot de passe : 6 caractères minimum.');
            $stmt = db()->prepare('SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1');
            $stmt->execute([$username, $email]);
            if ($stmt->fetch()) err('Nom ou e-mail déjà utilisé.', 409);
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = db()->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
            $stmt->execute([$username, $email, $hash]);
            $uid = (int)db()->lastInsertId();
            $token = bin2hex(random_bytes(32));
            db()->prepare('INSERT INTO api_tokens (user_id, token, device) VALUES (?, ?, ?)')
                ->execute([$uid, $token, $b['device'] ?? null]);
            jr(['token' => $token, 'user' => ['id' => $uid, 'username' => $username, 'email' => $email]]);
        }
        if ($action === 'login' && $method === 'POST') {
            $identifier = trim((string)($b['identifier'] ?? ''));
            $password = (string)($b['password'] ?? '');
            $stmt = db()->prepare('SELECT id, username, email, password_hash FROM users WHERE username = ? OR email = ? LIMIT 1');
            $stmt->execute([$identifier, strtolower($identifier)]);
            $row = $stmt->fetch();
            if (!$row || !password_verify($password, $row['password_hash'])) err('Identifiants incorrects.', 401);
            $token = bin2hex(random_bytes(32));
            db()->prepare('INSERT INTO api_tokens (user_id, token, device) VALUES (?, ?, ?)')
                ->execute([(int)$row['id'], $token, $b['device'] ?? null]);
            jr(['token' => $token, 'user' => ['id' => (int)$row['id'], 'username' => $row['username'], 'email' => $row['email']]]);
        }
        if ($action === 'logout' && $method === 'POST') {
            $tok = bearer_token();
            if ($tok) db()->prepare('DELETE FROM api_tokens WHERE token = ?')->execute([$tok]);
            jr(['ok' => true]);
        }
        if ($action === 'me' && $method === 'GET') {
            $u = auth_user();
            jr(['user' => ['id' => (int)$u['id'], 'username' => $u['username'], 'email' => $u['email']]]);
        }
        err('Route auth inconnue', 404);
    }

    // ===== ANIMALS collection =====
    if (($seg[0] ?? '') === 'animals' && !isset($seg[1])) {
        $u = auth_user();
        if ($method === 'GET') {
            $stmt = db()->prepare('SELECT * FROM animals WHERE user_id = ? ORDER BY id ASC');
            $stmt->execute([(int)$u['id']]);
            jr(['animals' => array_map('animal_row_to_json', $stmt->fetchAll())]);
        }
        if ($method === 'POST') {
            $b = body_json();
            $name = trim((string)($b['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) err('Nom requis (1-100).');
            $emoji = (string)($b['avatar_emoji'] ?? '🐱');
            $stmt = db()->prepare("INSERT INTO animals
                (user_id, name, avatar_emoji, birth_date, dry_brand, wet_brand,
                 daily_dry_target_g, daily_wet_target_g, daily_water_target_ml,
                 wet_enabled, water_enabled)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                (int)$u['id'], $name, $emoji,
                $b['birth_date'] ?? null,
                isset($b['dry_brand']) ? (trim($b['dry_brand']) ?: null) : null,
                isset($b['wet_brand']) ? (trim($b['wet_brand']) ?: null) : null,
                max(0, (int)($b['daily_dry_target_g'] ?? 60)),
                max(0, (int)($b['daily_wet_target_g'] ?? 0)),
                max(0, (int)($b['daily_water_target_ml'] ?? 200)),
                array_key_exists('wet_enabled', $b) ? ($b['wet_enabled'] ? 1 : 0) : 1,
                array_key_exists('water_enabled', $b) ? ($b['water_enabled'] ? 1 : 0) : 1,
            ]);
            $newId = (int)db()->lastInsertId();
            $stmt = db()->prepare('SELECT * FROM animals WHERE id = ?');
            $stmt->execute([$newId]);
            jr(['animal' => animal_row_to_json($stmt->fetch())], 201);
        }
        err('Méthode non supportée', 405);
    }

    // ===== ANIMAL by ID =====
    if (($seg[0] ?? '') === 'animals' && isset($seg[1]) && ctype_digit($seg[1])) {
        $u = auth_user();
        $animalId = (int)$seg[1];
        $animal = require_own_animal($animalId, (int)$u['id']);
        $sub = $seg[2] ?? null;

        if ($sub === null) {
            if ($method === 'PATCH' || $method === 'PUT') {
                $b = body_json();
                $fields = [];
                $vals = [];
                $map = [
                    'name' => 's', 'avatar_emoji' => 's', 'birth_date' => 's',
                    'dry_brand' => 's', 'wet_brand' => 's',
                    'daily_dry_target_g' => 'i', 'daily_wet_target_g' => 'i', 'daily_water_target_ml' => 'i',
                    'water_enabled' => 'b', 'wet_enabled' => 'b',
                ];
                foreach ($map as $k => $t) {
                    if (array_key_exists($k, $b)) {
                        $fields[] = "`$k` = ?";
                        if ($t === 'i') $vals[] = max(0, (int)$b[$k]);
                        elseif ($t === 'b') $vals[] = $b[$k] ? 1 : 0;
                        else {
                            $v = $b[$k];
                            if ($v === '' && in_array($k, ['birth_date','dry_brand','wet_brand'], true)) $v = null;
                            $vals[] = $v;
                        }
                    }
                }
                if (!$fields) err('Aucun champ à modifier.');
                $vals[] = $animalId;
                $vals[] = (int)$u['id'];
                $sql = 'UPDATE animals SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?';
                db()->prepare($sql)->execute($vals);
                $stmt = db()->prepare('SELECT * FROM animals WHERE id = ?');
                $stmt->execute([$animalId]);
                jr(['animal' => animal_row_to_json($stmt->fetch())]);
            }
            if ($method === 'DELETE') {
                db()->prepare('DELETE FROM animals WHERE id = ? AND user_id = ?')->execute([$animalId, (int)$u['id']]);
                jr(['ok' => true]);
            }
            err('Méthode non supportée', 405);
        }

        if ($sub === 'today' && $method === 'GET') {
            jr([
                'animal' => animal_row_to_json($animal),
                'stats' => today_stats_for($animalId),
                'timeline' => today_timeline_for($animalId, (bool)$animal['water_enabled'], (bool)$animal['wet_enabled']),
            ]);
        }
        if ($sub === 'history' && $method === 'GET') {
            $days = max(1, min(365, (int)($_GET['days'] ?? 7)));
            jr(['days' => $days, 'daily' => history_daily($animalId, $days)]);
        }

        if ($sub === 'meals' && $method === 'POST') {
            $b = body_json();
            $type = (($b['type'] ?? 'dry') === 'wet') ? 'wet' : 'dry';
            $amount = (float)($b['amount'] ?? 0);
            if ($amount <= 0 || $amount > 1000) err('Quantité invalide');
            $when = clean_date($b['occurred_at'] ?? null);
            $stmt = db()->prepare('INSERT INTO meals (animal_id, type, amount_g, occurred_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$animalId, $type, $amount, $when]);
            jr(['id' => (int)db()->lastInsertId(), 'type' => $type, 'amount' => $amount,
                'occurred_at' => $when, 'stats' => today_stats_for($animalId)], 201);
        }
        if ($sub === 'water' && $method === 'POST') {
            $b = body_json();
            $amount = (int)($b['amount'] ?? 0);
            if ($amount <= 0 || $amount > 5000) err('Quantité invalide');
            $when = clean_date($b['occurred_at'] ?? null);
            $stmt = db()->prepare('INSERT INTO water (animal_id, amount_ml, occurred_at) VALUES (?, ?, ?)');
            $stmt->execute([$animalId, $amount, $when]);
            jr(['id' => (int)db()->lastInsertId(), 'amount' => $amount,
                'occurred_at' => $when, 'stats' => today_stats_for($animalId)], 201);
        }
        if ($sub === 'weights') {
            if ($method === 'GET') {
                $stmt = db()->prepare('SELECT id, weight_kg, occurred_at FROM weights WHERE animal_id = ? ORDER BY occurred_at ASC');
                $stmt->execute([$animalId]);
                $rows = array_map(fn($r) => [
                    'id' => (int)$r['id'],
                    'weight_kg' => (float)$r['weight_kg'],
                    'occurred_at' => $r['occurred_at'],
                ], $stmt->fetchAll());
                jr(['weights' => $rows]);
            }
            if ($method === 'POST') {
                $b = body_json();
                $w = (float)($b['weight'] ?? 0);
                if ($w <= 0 || $w > 50) err('Poids invalide');
                $when = clean_date($b['occurred_at'] ?? null);
                $stmt = db()->prepare('INSERT INTO weights (animal_id, weight_kg, occurred_at) VALUES (?, ?, ?)');
                $stmt->execute([$animalId, $w, $when]);
                jr(['id' => (int)db()->lastInsertId(), 'weight_kg' => $w, 'occurred_at' => $when], 201);
            }
        }
        if ($sub === 'notes') {
            if ($method === 'GET') {
                $stmt = db()->prepare('SELECT id, body, occurred_at FROM notes WHERE animal_id = ? ORDER BY occurred_at DESC');
                $stmt->execute([$animalId]);
                $rows = array_map(fn($r) => [
                    'id' => (int)$r['id'],
                    'body' => $r['body'],
                    'occurred_at' => $r['occurred_at'],
                ], $stmt->fetchAll());
                jr(['notes' => $rows]);
            }
            if ($method === 'POST') {
                $b = body_json();
                $body = trim((string)($b['body'] ?? ''));
                if ($body === '') err('Note vide');
                if (mb_strlen($body) > 5000) err('Note trop longue');
                $when = clean_date($b['occurred_at'] ?? null);
                $stmt = db()->prepare('INSERT INTO notes (animal_id, body, occurred_at) VALUES (?, ?, ?)');
                $stmt->execute([$animalId, $body, $when]);
                jr(['id' => (int)db()->lastInsertId(), 'body' => $body, 'occurred_at' => $when], 201);
            }
        }
        err('Route animal inconnue', 404);
    }

    // ===== Items DELETE by ID =====
    $itemMap = ['meals' => 'meals', 'water' => 'water', 'weights' => 'weights', 'notes' => 'notes'];
    if (isset($itemMap[$seg[0] ?? '']) && isset($seg[1]) && ctype_digit($seg[1]) && $method === 'DELETE') {
        $u = auth_user();
        $table = $itemMap[$seg[0]];
        $rowId = (int)$seg[1];
        require_own_row($table, $rowId, (int)$u['id']);
        db()->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$rowId]);
        jr(['ok' => true]);
    }

    err('Route inconnue', 404);

} catch (Throwable $e) {
    if (defined('APP_DEBUG') && APP_DEBUG) err('Server error: ' . $e->getMessage(), 500);
    err('Erreur serveur', 500);
}
