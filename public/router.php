<?php
// Rewrites propres sans dépendance à Apache. Serveur PHP de développement seulement.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if ($path === '/') { http_response_code(200); header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/index.html'); exit; }
$static = __DIR__ . $path;
if (preg_match('#^/uploads/([a-f0-9]{40}\.(?:jpg|png|webp))$#', $path, $m)) {
    $upload = __DIR__ . '/../storage/uploads/' . $m[1];
    // Hors disque local (Vercel/Supabase), les photos vivent dans la base.
    if (!is_file($upload)) { require __DIR__ . '/../src/uploads.php'; stored_image_serve($m[1]); }
    header('Content-Type: ' . (str_ends_with($m[1], '.jpg') ? 'image/jpeg' : (str_ends_with($m[1], '.png') ? 'image/png' : 'image/webp')));
    header('Cache-Control: public, max-age=2592000, immutable'); readfile($upload); exit;
}
if (is_file($static)) return false;
if ($path === '/caisse') $path = '/caisse.html';
if ($path === '/admin') $path = '/admin.html';
if ($path === '/menu') $path = '/index.html';
if (preg_match('/^\/api\//', $path)) require __DIR__ . '/../src/api.php';
else {
    $file = __DIR__ . $path;
    if (!is_file($file)) { http_response_code(404); require __DIR__ . '/404.html'; exit; }
    $type = str_ends_with($file,'.js') ? 'text/javascript; charset=utf-8' : (str_ends_with($file,'.css') ? 'text/css; charset=utf-8' : 'text/html; charset=utf-8');
    header('Content-Type: '.$type); readfile($file);
}
