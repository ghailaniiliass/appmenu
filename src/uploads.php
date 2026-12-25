<?php
declare(strict_types=1);
/**
 * Photos de plats. Elles sont enregistrées dans la base (product_images) en plus
 * du disque local : sur une plateforme sans disque persistant (Vercel), l'image
 * reste donc disponible pour toutes les instances, sans stockage externe.
 */
require_once __DIR__.'/db.php';

function stored_image_mime(string $filename): string
{
    if (str_ends_with($filename, '.png')) return 'image/png';
    if (str_ends_with($filename, '.jpg')) return 'image/jpeg';
    return 'image/webp';
}

function stored_image_save(PDO $p, string $filename, string $mime, string $bytes): void
{
    $sql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INSERT INTO product_images(filename,mime,data) VALUES(?,?,?) ON DUPLICATE KEY UPDATE mime=VALUES(mime),data=VALUES(data)'
        : 'INSERT INTO product_images(filename,mime,data) VALUES(?,?,?) ON CONFLICT (filename) DO UPDATE SET mime=excluded.mime,data=excluded.data';
    $p->prepare($sql)->execute([$filename, $mime, base64_encode($bytes)]);
}

function stored_image_serve(string $filename): never
{
    $mime = stored_image_mime($filename);
    $bytes = null;
    try {
        $s = db()->prepare('SELECT mime,data FROM product_images WHERE filename=?');
        $s->execute([$filename]);
        $row = $s->fetch();
        if ($row) {
            $mime = (string)$row['mime'];
            $decoded = base64_decode((string)$row['data'], true);
            if ($decoded !== false) $bytes = $decoded;
        }
    } catch (Throwable $e) {
        error_log('[omega3] stored image read: '.$e->getMessage());
    }
    if ($bytes === null) {
        $file = dirname(__DIR__).'/storage/uploads/'.$filename;
        if (is_file($file)) {
            $read = file_get_contents($file);
            if ($read !== false) $bytes = $read;
        }
    }
    if ($bytes === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Photo introuvable.';
        exit;
    }
    header('Content-Type: '.$mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=2592000, immutable');
    header('Content-Length: '.strlen($bytes));
    echo $bytes;
    exit;
}
