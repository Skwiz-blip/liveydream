<?php
/* API de Live Y Dream (PHP + MySQL), à l'adresse <site>/api/ : remplace Supabase.
   Mêmes adresses que Supabase, pour que js/db.js, js/cms.js et l'admin n'aient presque rien à changer :
     /rest/v1/<table>      tables (api/inc/rest.php, droits dans api/inc/tables.php)
     /auth/v1/<action>     comptes de l'admin (api/inc/auth.php)
     /storage/v1/object/…  images de la Médiathèque (api/inc/storage.php)
   Réglages et secrets : lyd-config.php, hors du dossier public (modèle : api/lyd-config.example.php). */
declare(strict_types=1);

require __DIR__ . '/inc/core.php';
require __DIR__ . '/inc/auth.php';
require __DIR__ . '/inc/tables.php';
require __DIR__ . '/inc/rest.php';
require __DIR__ . '/inc/storage.php';

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

try {
    cors();
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))), '/');
    if ($base !== '' && strpos($path, $base . '/') === 0) $path = substr($path, strlen($base));
    $parts = array_values(array_filter(explode('/', $path), function ($p) { return $p !== ''; }));

    if (!$parts || $parts[0] === 'health') {
        header('Cache-Control: no-store');
        q('SELECT 1');
        send_json(['ok' => true]);
        exit;
    }
    if (count($parts) >= 3 && $parts[1] === 'v1') {
        if ($parts[0] === 'rest' && count($parts) === 3) { rest_route($parts[2], $method, current_user()); exit; }
        if ($parts[0] === 'auth' && count($parts) === 3) {
            header('Cache-Control: no-store');
            $query = [];
            foreach (query_pairs() as [$k, $v]) $query[$k] = $v;
            auth_route($parts[2], $method, $query);
            exit;
        }
        if ($parts[0] === 'storage') {
            $u = $method === 'POST' ? current_user() : null;
            storage_route(array_slice($parts, 2), $method, $u);
            exit;
        }
    }
    throw new ApiError(404, 'not_found', 'Adresse inconnue.');
} catch (ApiError $e) {
    send_error($e);
} catch (PDOException $e) {
    send_error(db_error($e));
} catch (Throwable $e) {
    error_log('[LYD] ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    send_error(new ApiError(500, 'server_error', 'Erreur du serveur : réessayez dans un instant.'));
}
