<?php
declare(strict_types=1);
/**
 * Point d'entrée Vercel (runtime vercel-php, cf. vercel.json).
 * Il délègue au même contrôleur que PHP-FPM/Apache en production
 * (src/api.php) afin de garder un seul code pour tous les hébergements.
 */
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?? '/');

// Selon la plateforme, la réécriture peut livrer le chemin du point d'entrée :
// on reconstruit alors la route publique réellement demandée.
if ($path === '/api/index.php' || $path === '/api' || $path === '/index.php') {
    $candidates = [
        $_SERVER['HTTP_X_ORIGINAL_URI'] ?? '',
        $_SERVER['HTTP_X_REWRITE_URL'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_URI'] ?? '',
        isset($_GET['__path']) ? '/'.ltrim((string)$_GET['__path'], '/') : '',
    ];
    foreach ($candidates as $candidate) {
        if ($candidate !== '' && preg_match('#^/(api|uploads)/#', $candidate) === 1) {
            $query = (string)($_SERVER['QUERY_STRING'] ?? '');
            $_SERVER['REQUEST_URI'] = $candidate.($query !== '' ? '?'.$query : '');
            break;
        }
    }
}

require __DIR__.'/../src/api.php';
