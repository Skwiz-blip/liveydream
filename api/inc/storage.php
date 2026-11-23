<?php
/* Images de la Médiathèque : remplace Supabase Storage (espace « media »).
     POST /storage/v1/object/media/<nom>          dépôt par un membre de l'équipe (jamais de remplacement)
     GET  /storage/v1/object/public/media/<nom>   lecture publique, gardée un an par les navigateurs
   Les fichiers sont dans media_dir (lyd-config.php), hors du dossier public : les envois du site ne les touchent pas. */
declare(strict_types=1);

const MEDIA_MAX = 10 * 1024 * 1024;
const MEDIA_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml'];

function media_path(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/', $name) || strpos($name, '..') !== false) {
        throw new ApiError(400, 'invalid_name', 'Nom de fichier invalide.');
    }
    return rtrim((string) cfg('media_dir'), '/\\') . '/' . $name;
}

function media_ext(string $name): string
{
    return strtolower(pathinfo($name, PATHINFO_EXTENSION));
}

function storage_route(array $parts, string $method, ?array $u): void
{
    // parts : ['object', 'public', 'media', nom] ou ['object', 'media', nom]
    if (($parts[0] ?? '') !== 'object') throw new ApiError(404, 'not_found', 'Adresse inconnue.');
    if (($parts[1] ?? '') === 'public' && ($parts[2] ?? '') === 'media' && count($parts) === 4 && in_array($method, ['GET', 'HEAD'], true)) {
        media_serve(rawurldecode($parts[3]), $method === 'HEAD');
        return;
    }
    if (($parts[1] ?? '') === 'media' && count($parts) === 3 && $method === 'POST') {
        media_upload(rawurldecode($parts[2]), $u);
        return;
    }
    throw new ApiError(404, 'not_found', 'Espace de fichiers inconnu.');
}

function media_upload(string $name, ?array $u): void
{
    if (!is_staff($u)) throw new ApiError(403, 'Unauthorized', 'Unauthorized : connectez-vous avec un compte de l\'équipe.');
    $path = media_path($name);
    $ext = media_ext($name);
    if (!isset(MEDIA_TYPES[$ext])) throw new ApiError(415, 'invalid_mime_type', 'mime type not supported');
    $data = file_get_contents('php://input', false, null, 0, MEDIA_MAX + 1);
    if ($data === false || $data === '') throw new ApiError(400, 'empty', 'Fichier vide.');
    if (strlen($data) > MEDIA_MAX) throw new ApiError(413, 'too_large', 'The object exceeded the maximum allowed size');
    // Le contenu doit vraiment être une image du type annoncé par son extension
    $real = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
    $ok = $real === MEDIA_TYPES[$ext] || ($ext === 'svg' && in_array($real, ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain', 'text/html'], true) && stripos($data, '<svg') !== false);
    if (!$ok) throw new ApiError(415, 'invalid_mime_type', 'mime type not supported');
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new ApiError(500, 'storage', 'Dossier des images introuvable.');
    if (file_exists($path)) throw new ApiError(409, 'Duplicate', 'The resource already exists');
    $tmp = $dir . '/.envoi-' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) { @unlink($tmp); throw new ApiError(500, 'storage', 'Enregistrement du fichier impossible.'); }
    @chmod($tmp, 0644);
    // link() échoue si le nom existe déjà : deux envois simultanés ne s'écrasent pas
    if (!@link($tmp, $path)) {
        if (file_exists($path)) { @unlink($tmp); throw new ApiError(409, 'Duplicate', 'The resource already exists'); }
        if (!@rename($tmp, $path)) { @unlink($tmp); throw new ApiError(500, 'storage', 'Enregistrement du fichier impossible.'); }
    } else {
        @unlink($tmp);
    }
    send_json(['Key' => 'media/' . $name, 'Id' => $name]);
}

function media_serve(string $name, bool $head): void
{
    try { $path = media_path($name); } catch (ApiError $e) { http_response_code(404); exit; }
    $ext = media_ext($name);
    if (!isset(MEDIA_TYPES[$ext]) || !is_file($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Image introuvable.';
        return;
    }
    $size = filesize($path);
    $mtime = filemtime($path);
    $etag = '"' . dechex((int) $mtime) . '-' . dechex((int) $size) . '"';
    header('Cache-Control: public, max-age=31536000, immutable');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) $mtime) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    header('Cross-Origin-Resource-Policy: cross-origin');
    // Une image SVG ouverte seule ne peut exécuter aucun script
    if ($ext === 'svg') header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); return; }
    header('Content-Type: ' . MEDIA_TYPES[$ext]);
    header('Content-Length: ' . $size);
    if (!$head) readfile($path);
}
