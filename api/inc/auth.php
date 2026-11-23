<?php
/* Comptes de l'admin : remplace Supabase Auth (mêmes adresses et mêmes réponses, lues par js/db.js).
   - Jeton d'accès signé (1 h), jeton de renouvellement gardé en base sous forme d'empreinte (30 jours).
   - Mots de passe en bcrypt : ceux repris de Supabase restent valables.
   - Liens par email (confirmation, mot de passe oublié) : à usage unique, seule leur empreinte est gardée. */
declare(strict_types=1);

const ACCESS_TTL = 3600;
const SESSION_DAYS = 30;
const MIN_PASSWORD = 10; // même règle que l'admin (MIN_PW)

/* ---------- Jetons ---------- */

function sign_token(array $payload): string
{
    $p = b64url(json_encode($payload));
    return $p . '.' . b64url(hash_hmac('sha256', 'lyd.' . $p, (string) cfg('secret'), true));
}

function read_token(string $tok): ?array
{
    $parts = explode('.', $tok);
    if (count($parts) !== 2) return null;
    $good = b64url(hash_hmac('sha256', 'lyd.' . $parts[0], (string) cfg('secret'), true));
    if (!hash_equals($good, $parts[1])) return null;
    $p = json_decode(b64url_dec($parts[0]), true);
    if (!is_array($p) || empty($p['sub']) || empty($p['sid']) || (int) ($p['exp'] ?? 0) < time()) return null;
    return $p;
}

function token_hash(string $t): string
{
    return hash('sha256', $t);
}

/* Utilisateur de la requête (en-tête Authorization) ; null pour un visiteur.
   level : 'none' (compte non activé), 'staff' (Éditeur), 'manager' (Admin), 'super' (Super Admin). */
function current_user(): ?array
{
    static $done = false, $u = null;
    if ($done) return $u;
    $done = true;
    $h = header_value('Authorization');
    if (!preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) return null;
    $p = read_token($m[1]);
    if (!$p) throw new ApiError(401, 'bad_jwt', 'Votre session a expiré : reconnectez-vous.');
    $row = q('SELECT p.id, p.email, p.role, p.is_active, p.display_name FROM auth_sessions s JOIN auth_users a ON a.id = s.user_id
              LEFT JOIN profiles p ON p.id = a.id WHERE s.id = ? AND s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > ?',
        [$p['sid'], $p['sub'], now_db()])->fetch();
    if (!$row) throw new ApiError(401, 'session_not_found', 'Votre session a expiré : reconnectez-vous.');
    $level = 'none';
    if ((int) $row['is_active'] === 1) {
        $level = ['super_admin' => 'super', 'admin' => 'manager', 'editor' => 'staff'][$row['role']] ?? 'none';
    }
    $u = ['id' => $p['sub'], 'sid' => $p['sid'], 'email' => $row['email'], 'level' => $level, 'name' => $row['display_name']];
    return $u;
}

function is_staff(?array $u): bool { return $u !== null && in_array($u['level'], ['staff', 'manager', 'super'], true); }
function is_manager(?array $u): bool { return $u !== null && in_array($u['level'], ['manager', 'super'], true); }
function is_super(?array $u): bool { return $u !== null && $u['level'] === 'super'; }

function user_json(array $a): array
{
    $p = q('SELECT display_name FROM profiles WHERE id = ?', [$a['id']])->fetch();
    return [
        'id' => $a['id'],
        'aud' => 'authenticated',
        'role' => 'authenticated',
        'email' => $a['email'],
        'email_confirmed_at' => iso_out($a['email_confirmed_at'] ?? null),
        'last_sign_in_at' => iso_out($a['last_sign_in_at'] ?? null),
        'created_at' => iso_out($a['created_at'] ?? null),
        'user_metadata' => ['display_name' => $p['display_name'] ?? ''],
    ];
}

function new_session(array $a): array
{
    $sid = uuid4();
    $refresh = bin2hex(random_bytes(32));
    $exp = (new DateTime('now', new DateTimeZone('UTC')))->modify('+' . SESSION_DAYS . ' days')->format('Y-m-d H:i:s.u');
    q('INSERT INTO auth_sessions (id, user_id, refresh_hash, expires_at) VALUES (?, ?, ?, ?)', [$sid, $a['id'], token_hash($refresh), $exp]);
    $now = now_db();
    q('UPDATE auth_users SET last_sign_in_at = ? WHERE id = ?', [$now, $a['id']]);
    q('UPDATE profiles SET last_sign_in_at = ? WHERE id = ?', [$now, $a['id']]);
    $a['last_sign_in_at'] = $now;
    if (random_int(1, 50) === 1) q('DELETE FROM auth_sessions WHERE expires_at < ? OR revoked_at < ?', [$now, (new DateTime('-7 days', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u')]);
    return session_json($a, $sid, $refresh);
}

function session_json(array $a, string $sid, string $refresh): array
{
    $exp = time() + ACCESS_TTL;
    return [
        'access_token' => sign_token(['sub' => $a['id'], 'sid' => $sid, 'exp' => $exp, 'iat' => time()]),
        'token_type' => 'bearer',
        'expires_in' => ACCESS_TTL,
        'expires_at' => $exp,
        'refresh_token' => $refresh,
        'user' => user_json($a),
    ];
}

function find_user_by_email(string $email): ?array
{
    $r = q('SELECT * FROM auth_users WHERE email = ?', [mb_strtolower(trim($email))])->fetch();
    return $r ?: null;
}

function valid_email(string $e): bool
{
    return strlen($e) <= 254 && (bool) preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/u', $e);
}

/* Adresse de retour après un lien reçu par email : seulement le site ou l'admin */
function safe_redirect(?string $to): string
{
    $to = (string) $to;
    foreach (cfg('origins') as $o) {
        if ($to === $o || strpos($to, $o . '/') === 0) return $to;
    }
    return (string) cfg('admin_url');
}

function email_link(string $type, string $token, string $redirect): string
{
    return cfg('api_url') . '/auth/v1/verify?type=' . $type . '&token=' . $token . '&redirect_to=' . rawurlencode($redirect);
}

/* ---------- Adresses /auth/v1/... ---------- */

function auth_route(string $action, string $method, array $query): void
{
    if ($action === 'token' && $method === 'POST') { auth_token($query['grant_type'] ?? ''); return; }
    if ($action === 'logout' && $method === 'POST') { auth_logout(); return; }
    if ($action === 'user' && $method === 'GET') { auth_get_user(); return; }
    if ($action === 'user' && $method === 'PUT') { auth_put_user(); return; }
    if ($action === 'signup' && $method === 'POST') { auth_signup($query['redirect_to'] ?? null); return; }
    if ($action === 'recover' && $method === 'POST') { auth_recover($query['redirect_to'] ?? null); return; }
    if ($action === 'verify' && $method === 'GET') { auth_verify($query); return; }
    throw new ApiError(404, 'not_found', 'Adresse inconnue.');
}

function auth_token(string $grant): void
{
    $b = json_body();
    if (!is_array($b)) $b = [];
    $ip = client_ip();
    if ($grant === 'password') {
        $email = mb_strtolower(trim((string) ($b['email'] ?? '')));
        $pw = (string) ($b['password'] ?? '');
        if (!rate_ok('login-ip:' . $ip, 20, 900, false) || !rate_ok('login-mail:' . $email, 8, 900, false)) {
            throw new ApiError(429, 'over_request_rate_limit', 'Trop de tentatives : réessayez dans quelques minutes.');
        }
        $a = $email !== '' ? find_user_by_email($email) : null;
        // Même durée de calcul qu'il existe ou non un compte à cette adresse
        $ok = password_verify($pw, $a['password_hash'] ?? password_hash('compte-inexistant', PASSWORD_BCRYPT));
        if (!$a || !$ok) {
            rate_record('login-ip:' . $ip);
            rate_record('login-mail:' . $email);
            throw new ApiError(400, 'invalid_credentials', 'Invalid login credentials');
        }
        if (!$a['email_confirmed_at']) throw new ApiError(400, 'email_not_confirmed', 'Email not confirmed');
        if (password_needs_rehash($a['password_hash'], PASSWORD_BCRYPT)) {
            q('UPDATE auth_users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $a['id']]);
        }
        send_json(new_session($a));
        return;
    }
    if ($grant === 'refresh_token') {
        $rt = (string) ($b['refresh_token'] ?? '');
        $s = $rt === '' ? null : q('SELECT * FROM auth_sessions WHERE refresh_hash = ? AND revoked_at IS NULL AND expires_at > ?', [token_hash($rt), now_db()])->fetch();
        if (!$s) throw new ApiError(400, 'refresh_token_not_found', 'Invalid Refresh Token');
        $a = q('SELECT * FROM auth_users WHERE id = ?', [$s['user_id']])->fetch();
        if (!$a) throw new ApiError(400, 'refresh_token_not_found', 'Invalid Refresh Token');
        q('UPDATE auth_sessions SET refreshed_at = ? WHERE id = ?', [now_db(), $s['id']]);
        send_json(session_json($a, $s['id'], $rt));
        return;
    }
    throw new ApiError(400, 'unsupported_grant_type', 'Demande de connexion inconnue.');
}

function auth_logout(): void
{
    $u = current_user();
    if ($u) q('UPDATE auth_sessions SET revoked_at = ? WHERE id = ?', [now_db(), $u['sid']]);
    send_json(null, 204);
}

function auth_get_user(): void
{
    $u = current_user();
    if (!$u) throw new ApiError(401, 'no_authorization', 'Connectez-vous.');
    send_json(user_json(q('SELECT * FROM auth_users WHERE id = ?', [$u['id']])->fetch()));
}

function auth_put_user(): void
{
    $u = current_user();
    if (!$u) throw new ApiError(401, 'no_authorization', 'Connectez-vous.');
    $b = json_body();
    if (!is_array($b)) $b = [];
    $a = q('SELECT * FROM auth_users WHERE id = ?', [$u['id']])->fetch();
    if (array_key_exists('password', $b)) {
        $pw = (string) $b['password'];
        if (mb_strlen($pw) < MIN_PASSWORD) throw new ApiError(422, 'weak_password', 'Mot de passe trop faible.');
        if (password_verify($pw, $a['password_hash'])) throw new ApiError(422, 'same_password', 'Same password.');
        q('UPDATE auth_users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $u['id']]);
        q('UPDATE profiles SET must_change_password = 0 WHERE id = ?', [$u['id']]);
        // Les autres appareils sont déconnectés ; celui-ci garde sa session
        q('UPDATE auth_sessions SET revoked_at = ? WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [now_db(), $u['id'], $u['sid']]);
    }
    if (isset($b['data']['display_name']) && is_string($b['data']['display_name']) && trim($b['data']['display_name']) !== '') {
        q('UPDATE profiles SET display_name = ? WHERE id = ?', [mb_substr(trim($b['data']['display_name']), 0, 120), $u['id']]);
    }
    send_json(user_json(q('SELECT * FROM auth_users WHERE id = ?', [$u['id']])->fetch()));
}

/* Inscription : le tout premier compte devient Super Admin (actif tout de suite) ;
   les suivants confirment leur adresse par email, puis attendent qu'un Super Admin les active. */
function auth_signup(?string $redirect): void
{
    if (!cfg('signup')) throw new ApiError(422, 'signup_disabled', 'Signups not allowed');
    $b = json_body();
    if (!is_array($b)) $b = [];
    $email = mb_strtolower(trim((string) ($b['email'] ?? '')));
    $pw = (string) ($b['password'] ?? '');
    $name = trim((string) ($b['data']['display_name'] ?? ''));
    if (!valid_email($email)) throw new ApiError(400, 'email_address_invalid', "Adresse email invalide.");
    if (mb_strlen($pw) < MIN_PASSWORD) throw new ApiError(422, 'weak_password', 'Mot de passe trop faible.');
    if (!rate_ok('signup-ip:' . client_ip(), 5, 3600)) throw new ApiError(429, 'over_request_rate_limit', 'Trop de tentatives.');
    $name = mb_substr($name !== '' ? $name : explode('@', $email)[0], 0, 120);

    $pdo = db();
    $pdo->exec('LOCK TABLES auth_users WRITE, profiles WRITE');
    try {
        $old = q('SELECT * FROM auth_users WHERE email = ?', [$email])->fetch();
        if ($old && $old['email_confirmed_at']) throw new ApiError(422, 'user_already_exists', 'User already registered');
        $first = (int) q('SELECT COUNT(*) FROM profiles')->fetchColumn() === 0;
        $id = $old ? $old['id'] : uuid4();
        $confirm = $first ? null : bin2hex(random_bytes(32));
        $now = now_db();
        if ($old) {
            // Inscription jamais confirmée : on repart de zéro (nouveau mot de passe, nouveau lien)
            q('UPDATE auth_users SET password_hash = ?, confirm_token_hash = ?, confirm_sent_at = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), token_hash((string) $confirm), $now, $id]);
            q('UPDATE profiles SET display_name = ? WHERE id = ?', [$name, $id]);
        } else {
            q('INSERT INTO auth_users (id, email, password_hash, email_confirmed_at, confirm_token_hash, confirm_sent_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $email, password_hash($pw, PASSWORD_BCRYPT), $first ? $now : null, $confirm ? token_hash($confirm) : null, $confirm ? $now : null]);
            q('INSERT INTO profiles (id, email, display_name, role, is_active) VALUES (?, ?, ?, ?, ?)',
                [$id, $email, $name, $first ? 'super_admin' : 'editor', $first ? 1 : 0]);
        }
    } finally {
        $pdo->exec('UNLOCK TABLES');
    }
    $a = q('SELECT * FROM auth_users WHERE id = ?', [$id])->fetch();
    if ($first) { send_json(new_session($a)); return; }
    send_mail($email, 'Confirmez votre adresse - Live Y Dream',
        "Bonjour $name,\n\nPour confirmer votre adresse et terminer la création de votre compte d'administration Live Y Dream, ouvrez ce lien (valable 24 heures) :\n\n"
        . email_link('signup', (string) $confirm, safe_redirect($redirect))
        . "\n\nVotre compte devra ensuite être activé par un Super Admin.\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n");
    send_json(user_json($a));
}

function auth_recover(?string $redirect): void
{
    $b = json_body();
    $email = mb_strtolower(trim((string) (is_array($b) ? ($b['email'] ?? '') : '')));
    if (!rate_ok('recover-ip:' . client_ip(), 10, 3600)) throw new ApiError(429, 'over_email_send_rate_limit', 'Email rate limit exceeded');
    $a = valid_email($email) ? find_user_by_email($email) : null;
    // Réponse identique qu'un compte existe ou non : l'adresse n'est pas révélée
    if ($a && $a['email_confirmed_at'] && rate_ok('recover-mail:' . $email, 1, 60)) {
        $t = bin2hex(random_bytes(32));
        q('UPDATE auth_users SET recovery_token_hash = ?, recovery_sent_at = ? WHERE id = ?', [token_hash($t), now_db(), $a['id']]);
        send_mail($email, 'Nouveau mot de passe - Live Y Dream',
            "Bonjour,\n\nPour choisir un nouveau mot de passe pour l'administration Live Y Dream, ouvrez ce lien (valable 1 heure, une seule fois) :\n\n"
            . email_link('recovery', $t, safe_redirect($redirect))
            . "\n\nSi vous n'avez rien demandé, ignorez ce message : votre mot de passe actuel reste valable.\n");
    }
    send_json(new stdClass());
}

/* Lien reçu par email : ouvre une session et renvoie vers l'admin, comme Supabase (#access_token=…&type=…) */
function auth_verify(array $query): void
{
    $type = (string) ($query['type'] ?? '');
    $token = (string) ($query['token'] ?? '');
    $to = safe_redirect($query['redirect_to'] ?? null);
    $to = explode('#', $to)[0];
    $fail = function (string $code, string $text) use ($to) {
        header('Location: ' . $to . '#error=access_denied&error_code=' . $code . '&error_description=' . rawurlencode($text), true, 303);
        exit;
    };
    if (!preg_match('/^[0-9a-f]{64}$/', $token) || !in_array($type, ['signup', 'recovery'], true)) $fail('otp_expired', 'Ce lien ne fonctionne pas.');
    if (!rate_ok('verify-ip:' . client_ip(), 30, 3600)) $fail('over_request_rate_limit', 'Trop de tentatives.');
    $col = $type === 'signup' ? 'confirm' : 'recovery';
    $ttl = $type === 'signup' ? 86400 : 3600;
    $a = q("SELECT * FROM auth_users WHERE {$col}_token_hash = ?", [token_hash($token)])->fetch();
    if (!$a || !$a[$col . '_sent_at'] || strtotime($a[$col . '_sent_at'] . ' UTC') + $ttl < time()) $fail('otp_expired', 'Ce lien a expiré ou a déjà servi.');
    q("UPDATE auth_users SET {$col}_token_hash = NULL" . ($type === 'signup' ? ', email_confirmed_at = COALESCE(email_confirmed_at, ?)' : '') . ' WHERE id = ?',
        $type === 'signup' ? [now_db(), $a['id']] : [$a['id']]);
    $a = q('SELECT * FROM auth_users WHERE id = ?', [$a['id']])->fetch();
    $s = new_session($a);
    header('Cache-Control: no-store');
    header('Location: ' . $to . '#access_token=' . $s['access_token'] . '&refresh_token=' . $s['refresh_token'] . '&expires_in=' . $s['expires_in']
        . '&expires_at=' . $s['expires_at'] . '&token_type=bearer&type=' . $type, true, 303);
    exit;
}
