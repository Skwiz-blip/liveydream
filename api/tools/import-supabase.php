<?php
/* Reprise des données de Supabase dans la base MySQL. À lancer en ligne de commande (SSH), jamais depuis le web :
     php api/tools/import-supabase.php --export=export-supabase.csv --supabase-url=https://xxxx.supabase.co --supabase-key=sb_publishable_xxx [--fresh]
   - export-supabase.csv : résultat de database/mysql/export-supabase.sql (Supabase > SQL Editor > Export > CSV) :
     comptes et mots de passe (chiffrés), commentaires, messages, candidatures, liste des articles, blocs privés.
   - Les blocs publics et les images sont lus directement sur Supabase avec la clé publique.
   - Les images de la Médiathèque sont copiées dans media_dir et leurs adresses remplacées par celles de l'API.
   --fresh : vide d'abord les tables (sinon refus si la base contient déjà des données).
   Tout est fait dans une seule transaction : en cas d'erreur, rien n'est enregistré (sauf les images copiées). */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/inc/core.php';

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): void { fwrite(STDERR, 'ERREUR : ' . $s . PHP_EOL); exit(1); }

$opt = getopt('', ['export:', 'supabase-url:', 'supabase-key:', 'fresh']);
$exportFile = $opt['export'] ?? '';
$sbUrl = rtrim((string) ($opt['supabase-url'] ?? ''), '/');
$sbKey = (string) ($opt['supabase-key'] ?? '');
if (!$exportFile || !is_file($exportFile)) fail('fichier --export introuvable.');
if (!preg_match('#^https://[a-z0-9]+\.supabase\.co$#', $sbUrl)) fail('--supabase-url doit ressembler à https://xxxx.supabase.co');
if ($sbKey === '' || preg_match('/^sb_secret_/', $sbKey)) fail('--supabase-key : mettez la clé publique (sb_publishable_…).');

/* ---------- Lecture de l'export (JSON brut ou CSV d'une colonne) ---------- */
$raw = file_get_contents($exportFile);
$raw = preg_replace('/^\xEF\xBB\xBF/', '', (string) $raw);
if (ltrim($raw)[0] !== '{') {
    $h = fopen('php://memory', 'r+');
    fwrite($h, $raw);
    rewind($h);
    $head = fgetcsv($h, 0, ',', '"', '');
    $row = fgetcsv($h, 0, ',', '"', '');
    fclose($h);
    if (!$head || !$row) fail("export illisible (CSV d'une colonne attendu).");
    $raw = (string) $row[0];
}
$ex = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
if (!is_array($ex) || !isset($ex['users'], $ex['profiles'], $ex['articles'], $ex['comments'])) fail("export illisible : lancez database/mysql/export-supabase.sql tel quel.");
out('Export du ' . ($ex['exported_at'] ?? '?') . ' : ' . count($ex['users']) . ' comptes, ' . count($ex['articles']) . ' articles, ' . count($ex['comments']) . ' commentaires, '
    . count($ex['contact_messages'] ?? []) . ' messages, ' . count($ex['job_applications'] ?? []) . ' candidatures.');

/* ---------- Base MySQL vide (ou --fresh) ---------- */
$pdo = db();
$tables = ['comments', 'contact_messages', 'job_applications', 'site_content', 'articles', 'auth_sessions', 'profiles', 'auth_users'];
$count = 0;
foreach ($tables as $t) $count += (int) q("SELECT COUNT(*) FROM `$t`" . ($t === 'site_content' ? " WHERE `key` <> 'discussion'" : ''))->fetchColumn();
if ($count > 0 && !isset($opt['fresh'])) fail("la base MySQL contient déjà des données ($count lignes). Relancez avec --fresh pour tout remplacer.");

/* ---------- Données publiques lues sur Supabase ---------- */
function sb_get(string $url, string $key): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['apikey: ' . $key, 'Accept: application/json']]);
    $body = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    if ($code !== 200) fail("Supabase répond $code pour " . preg_replace('/\?.*/', '', $url));
    $d = json_decode((string) $body, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($d)) fail('réponse illisible de Supabase.');
    return $d;
}

$public = sb_get($sbUrl . '/rest/v1/site_content?select=key,value,is_public,updated_at&is_public=eq.true', $sbKey);
$contents = sb_get($sbUrl . '/rest/v1/articles?select=slug,excerpt,content_html&status=eq.published', $sbKey);
out(count($public) . ' blocs publics lus.');
$bySlug = [];
foreach ($contents as $a) $bySlug[$a['slug']] = $a;

$blocks = [];
foreach ($public as $b) $blocks[$b['key']] = $b;
foreach ($ex['site_content_private'] ?? [] as $b) $blocks[$b['key']] = $b;

/* ---------- Images ---------- */
$old = $sbUrl . '/storage/v1/object/public/media/';
$new = cfg('api_url') . '/storage/v1/object/public/media/';
$dir = rtrim((string) cfg('media_dir'), '/\\');
if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail("dossier des images impossible à créer : $dir");
$names = [];
foreach ($blocks as $b) {
    $txt = json_encode($b['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (preg_match_all('#' . preg_quote($old, '#') . '([A-Za-z0-9._%-]+)#', $txt, $m)) foreach ($m[1] as $n) $names[rawurldecode($n)] = 1;
}
$copied = 0; $kept = 0; $missing = [];
foreach (array_keys($names) as $n) {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/', $n)) { $missing[] = $n; continue; }
    $dest = $dir . '/' . $n;
    if (is_file($dest) && filesize($dest) > 0) { $kept++; continue; }
    $c = curl_init($old . rawurlencode($n));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => true]);
    $data = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    if ($code !== 200 || !is_string($data) || $data === '') { $missing[] = $n; continue; }
    file_put_contents($dest . '.part', $data);
    rename($dest . '.part', $dest);
    @chmod($dest, 0644);
    $copied++;
}
out("Images : $copied copiées, $kept déjà là" . ($missing ? ', ' . count($missing) . ' introuvables sur Supabase : ' . implode(', ', $missing) : '') . '.');

/* ---------- Écriture dans MySQL ---------- */
function t(?string $v): ?string { return $v === null || $v === '' ? null : iso_in($v); }
function ins(string $table, array $row): void
{
    $cols = array_keys($row);
    q('INSERT INTO `' . $table . '` (' . implode(', ', array_map(function ($c) { return '`' . $c . '`'; }, $cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
}
function ip(?string $v): ?string { return $v === null ? null : substr(preg_replace('#/\d+$#', '', $v), 0, 45); }
function b($v): int { return $v === true || $v === 1 || $v === 'true' || $v === 't' ? 1 : 0; }

$pdo->beginTransaction();
try {
    if (isset($opt['fresh'])) foreach ($tables as $t) q("DELETE FROM `$t`");
    if (isset($opt['fresh'])) q('DELETE FROM rate_limits');

    $users = 0;
    foreach ($ex['users'] as $u) {
        $hash = (string) ($u['password_hash'] ?? '');
        if (!preg_match('/^\$2[aby]\$\d\d\$/', $hash)) $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT); // pas de mot de passe : « mot de passe oublié » obligatoire
        ins('auth_users', ['id' => strtolower($u['id']), 'email' => mb_strtolower(trim($u['email'])), 'password_hash' => $hash,
            'email_confirmed_at' => t($u['email_confirmed_at'] ?? null), 'last_sign_in_at' => t($u['last_sign_in_at'] ?? null), 'created_at' => t($u['created_at'] ?? null) ?? now_db()]);
        $users++;
    }
    foreach ($ex['profiles'] as $p) {
        ins('profiles', ['id' => strtolower($p['id']), 'email' => mb_strtolower(trim($p['email'])), 'display_name' => mb_substr((string) $p['display_name'], 0, 120),
            'role' => $p['role'], 'is_active' => b($p['is_active']), 'must_change_password' => b($p['must_change_password'] ?? false),
            'last_sign_in_at' => t($p['last_sign_in_at'] ?? null), 'created_at' => t($p['created_at']) ?? now_db(), 'updated_at' => t($p['updated_at'] ?? null) ?? now_db()]);
    }
    $profileIds = array_flip(array_map(function ($p) { return strtolower($p['id']); }, $ex['profiles']));

    foreach ($ex['articles'] as $a) {
        $c = $bySlug[$a['slug']] ?? [];
        ins('articles', ['id' => strtolower($a['id']), 'wp_id' => $a['wp_id'] ?? null, 'slug' => $a['slug'], 'title' => $a['title'], 'excerpt' => (string) ($c['excerpt'] ?? ''),
            'content_html' => (string) ($c['content_html'] ?? ''), 'status' => $a['status'], 'is_featured' => b($a['is_featured']), 'allow_comments' => b($a['allow_comments']),
            'author_id' => isset($a['author_id'], $profileIds[strtolower((string) $a['author_id'])]) ? strtolower($a['author_id']) : null,
            'author_name' => (string) ($a['author_name'] ?? ''), 'reading_minutes' => max(1, (int) ($a['reading_minutes'] ?? 1)),
            'seo_title' => (string) ($a['seo_title'] ?? ''), 'seo_description' => (string) ($a['seo_description'] ?? ''),
            'published_at' => t($a['published_at']) ?? now_db(), 'created_at' => t($a['created_at']) ?? now_db(), 'updated_at' => t($a['updated_at'] ?? null) ?? now_db()]);
    }

    // Commentaires : d'abord sans parent, puis les liens de réponse (l'ordre de l'export importe peu)
    foreach ($ex['comments'] as $c) {
        ins('comments', ['id' => strtolower($c['id']), 'wp_id' => $c['wp_id'] ?? null, 'article_id' => strtolower($c['article_id']), 'parent_id' => null,
            'author_name' => $c['author_name'], 'author_email' => $c['author_email'],
            'author_user_id' => isset($c['author_user_id'], $profileIds[strtolower((string) $c['author_user_id'])]) ? strtolower($c['author_user_id']) : null,
            'content' => $c['content'], 'status' => $c['status'], 'previous_status' => $c['previous_status'] ?? null, 'sender_ip' => ip($c['sender_ip'] ?? null),
            'trashed_at' => t($c['trashed_at'] ?? null), 'created_at' => t($c['created_at']) ?? now_db(), 'updated_at' => t($c['updated_at'] ?? null) ?? now_db()]);
    }
    foreach ($ex['comments'] as $c) {
        if (!empty($c['parent_id'])) q('UPDATE comments SET parent_id = ?, updated_at = updated_at WHERE id = ?', [strtolower($c['parent_id']), strtolower($c['id'])]);
    }

    $req = ['name', 'company', 'email', 'whatsapp', 'need', 'budget', 'message', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer'];
    foreach (['contact_messages' => [], 'job_applications' => ['applied_for', 'cv_url']] as $table => $extra) {
        foreach ($ex[$table] ?? [] as $m) {
            $row = ['id' => strtolower($m['id'])];
            foreach (array_merge($req, $extra) as $k) if (array_key_exists($k, $m) && !($table === 'contact_messages' && in_array($k, ['applied_for', 'cv_url'], true))) $row[$k] = $m[$k] ?? ($k === 'cv_url' ? null : '');
            foreach (['company', 'need', 'budget', 'message', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer'] as $k) if (array_key_exists($k, $row) && $row[$k] === null) $row[$k] = '';
            $row['status'] = $m['status'];
            $row['sender_ip'] = ip($m['sender_ip'] ?? null);
            $row['created_at'] = t($m['created_at']) ?? now_db();
            $row['updated_at'] = t($m['updated_at'] ?? null) ?? now_db();
            ins($table, $row);
        }
    }

    // Blocs du site, avec les nouvelles adresses des images
    q("DELETE FROM site_content WHERE `key` = 'discussion'");
    $nBlocks = 0;
    foreach ($blocks as $k => $b) {
        $json = json_encode($b['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $json = str_replace($old, $new, $json);
        ins('site_content', ['key' => $k, 'value' => $json, 'is_public' => b($b['is_public']), 'updated_at' => t($b['updated_at'] ?? null) ?? now_db()]);
        $nBlocks++;
    }
    if (!isset($blocks['discussion'])) ins('site_content', ['key' => 'discussion', 'value' => '{"enabled": true, "moderate": true}', 'is_public' => 0]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fail('rien n\'a été enregistré : ' . $e->getMessage());
}
out("Base MySQL remplie : $users comptes, " . count($ex['articles']) . ' articles, ' . count($ex['comments']) . " commentaires, $nBlocks blocs.");
out('Les mots de passe de l\'admin restent les mêmes.');
