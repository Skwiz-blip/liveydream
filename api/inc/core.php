<?php
/* Socle de l'API : configuration, connexion à la base, réponses JSON, erreurs, CORS, anti-abus.
   Compatible PHP 8.0 (serveur Afrique.host). */
declare(strict_types=1);

final class ApiError extends Exception
{
    public int $status;
    public string $errCode;
    public array $extra;

    public function __construct(int $status, string $code, string $message, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errCode = $code;
        $this->extra = $extra;
    }
}

/* Réglages et secrets : fichier lyd-config.php HORS du dossier public (jamais dans Git).
   Ordre de recherche : variable LYD_CONFIG, puis le dossier qui contient public_html. */
function cfg(?string $key = null)
{
    static $c = null;
    if ($c === null) {
        $paths = [];
        if (getenv('LYD_CONFIG')) $paths[] = getenv('LYD_CONFIG');
        if (!empty($_SERVER['LYD_CONFIG'])) $paths[] = $_SERVER['LYD_CONFIG'];
        if (!empty($_SERVER['REDIRECT_LYD_CONFIG'])) $paths[] = $_SERVER['REDIRECT_LYD_CONFIG'];
        $paths[] = dirname(__DIR__, 3) . '/lyd-config.php';
        foreach ($paths as $p) {
            if ($p && is_file($p)) { $c = require $p; break; }
        }
        if (!is_array($c)) throw new ApiError(500, 'config', "Configuration du serveur absente (lyd-config.php).");
        foreach (['db_host', 'db_name', 'db_user', 'db_pass', 'secret', 'site_url', 'api_url', 'media_dir'] as $k) {
            if (!isset($c[$k]) || $c[$k] === '') throw new ApiError(500, 'config', "Configuration du serveur incomplète ($k).");
        }
        if (strlen((string) $c['secret']) < 32) throw new ApiError(500, 'config', 'Configuration du serveur : secret trop court.');
        $c['site_url'] = rtrim((string) $c['site_url'], '/');
        $c['api_url'] = rtrim((string) $c['api_url'], '/');
        $c['origins'] = array_values(array_unique(array_map(function ($o) { return rtrim((string) $o, '/'); }, array_merge([$c['site_url']], $c['origins'] ?? []))));
        $c['admin_url'] = $c['admin_url'] ?? ($c['origins'][1] ?? $c['site_url']) . '/';
        $c['signup'] = $c['signup'] ?? true;
        $c['mail_from'] = $c['mail_from'] ?? 'contact@liveydream.com';
        $c['mail_name'] = $c['mail_name'] ?? 'Live Y Dream';
    }
    return $key === null ? $c : ($c[$key] ?? null);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    try {
        $pdo = new PDO('mysql:host=' . cfg('db_host') . ';port=' . (cfg('db_port') ?: 3306) . ';dbname=' . cfg('db_name') . ';charset=utf8mb4',
            (string) cfg('db_user'), (string) cfg('db_pass'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_TIMEOUT => 10,
            ]);
    } catch (PDOException $e) {
        error_log('[LYD] connexion à la base impossible : ' . $e->getMessage());
        throw new ApiError(503, 'db_unavailable', 'La base de données ne répond pas : réessayez dans un instant.');
    }
    $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/* ---------- Valeurs ---------- */

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

function is_uuid($v): bool
{
    return is_string($v) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
}

/* Date de la base (UTC) → texte ISO 8601, comme Supabase */
function iso_out(?string $v): ?string
{
    if ($v === null) return null;
    $d = DateTime::createFromFormat('Y-m-d H:i:s.u', $v, new DateTimeZone('UTC')) ?: DateTime::createFromFormat('Y-m-d H:i:s', $v, new DateTimeZone('UTC'));
    return $d ? $d->format('Y-m-d\TH:i:s.uP') : $v;
}

/* Texte de date envoyé par le navigateur → valeur de la base (UTC) */
function iso_in($v): ?string
{
    if ($v === null || $v === '') return null;
    if (!is_string($v)) throw new ApiError(400, '22007', 'Date illisible.');
    try {
        $d = new DateTime($v, new DateTimeZone('UTC'));
    } catch (Exception $e) {
        throw new ApiError(400, '22007', 'Date illisible : ' . mb_substr($v, 0, 40));
    }
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s.u');
}

function now_db(): string
{
    return (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
}

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_dec(string $s): string
{
    $r = base64_decode(strtr($s, '-_', '+/'), true);
    return $r === false ? '' : $r;
}

/* ---------- Requête et réponse ---------- */

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function header_value(string $name): string
{
    $k = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$k])) return (string) $_SERVER[$k];
    if ($name === 'Authorization' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) return (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    if ($name === 'Content-Type' && isset($_SERVER['CONTENT_TYPE'])) return (string) $_SERVER['CONTENT_TYPE'];
    return '';
}

const MAX_JSON_BODY = 25 * 1024 * 1024;

function json_body()
{
    $raw = file_get_contents('php://input', false, null, 0, MAX_JSON_BODY + 1);
    if ($raw === false || $raw === '') return null;
    if (strlen($raw) > MAX_JSON_BODY) throw new ApiError(413, 'too_large', 'Envoi trop volumineux.');
    $d = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) throw new ApiError(400, 'PGRST102', 'Données JSON illisibles.');
    return $d;
}

function send_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if ($status !== 204) echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

function send_error(ApiError $e): void
{
    send_json(array_merge(['code' => $e->errCode, 'error_code' => $e->errCode, 'message' => $e->getMessage(), 'msg' => $e->getMessage()], $e->extra), $e->status);
}

/* Le site et l'admin (autre adresse) peuvent appeler l'API depuis le navigateur ; aucune autre adresse */
function cors(): void
{
    $origin = rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
    header('Vary: Origin');
    if ($origin !== '' && in_array($origin, cfg('origins'), true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Expose-Headers: Content-Range');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: apikey, authorization, content-type, accept, prefer, x-upsert, cache-control, x-client-info');
        header('Access-Control-Max-Age: 86400');
        http_response_code(204);
        exit;
    }
}

/* ---------- Anti-abus ---------- */

/* Vrai si moins de $max essais dans la fenêtre ; enregistre l'essai si $record */
function rate_ok(string $bucket, int $max, int $seconds, bool $record = true): bool
{
    $bucket = substr($bucket, 0, 190);
    $since = (new DateTime('now', new DateTimeZone('UTC')))->modify('-' . $seconds . ' seconds')->format('Y-m-d H:i:s.u');
    $n = (int) q('SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND created_at > ?', [$bucket, $since])->fetchColumn();
    if ($n >= $max) return false;
    if ($record) q('INSERT INTO rate_limits (bucket) VALUES (?)', [$bucket]);
    if (random_int(1, 200) === 1) q('DELETE FROM rate_limits WHERE created_at < ?', [(new DateTime('now', new DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d H:i:s.u')]);
    return true;
}

function rate_record(string $bucket): void
{
    q('INSERT INTO rate_limits (bucket) VALUES (?)', [substr($bucket, 0, 190)]);
}

/* ---------- Emails (Stackmail du serveur) ---------- */

function send_mail(string $to, string $subject, string $text): bool
{
    $from = (string) cfg('mail_from');
    $name = (string) cfg('mail_name');
    if (cfg('mail_log')) {
        file_put_contents((string) cfg('mail_log'), "To: $to\nSubject: $subject\n\n$text\n-----\n", FILE_APPEND | LOCK_EX);
        return true;
    }
    $headers = [
        'From: ' . mb_encode_mimeheader($name, 'UTF-8') . ' <' . $from . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    return mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $text, implode("\r\n", $headers), '-f' . $from);
}
