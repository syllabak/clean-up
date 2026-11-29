<?php
declare(strict_types=1);

// Serveur PHP intégré (dev) : sert les fichiers statiques existants (en sous-dossier, il faut les envoyer soi-même).
if (PHP_SAPI === 'cli-server') {
    $base = rtrim(getenv('APP_BASE_PATH') ?: '', '/');
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($base !== '' && str_starts_with($uri, $base . '/')) $uri = substr($uri, strlen($base));
    $f = __DIR__ . $uri;
    if (is_file($f) && !str_ends_with($f, '.php')) {
        if ($base === '') return false;
        $types = ['css' => 'text/css', 'js' => 'text/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'webmanifest' => 'application/manifest+json', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];
        header('Content-Type: ' . ($types[pathinfo($f, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        readfile($f);
        return true;
    }
}

require dirname(__DIR__) . '/bootstrap.php';

use App\Core\{Request, Session, ValidationException};

Session::start();
\App\Services\TrackingService::capture();
header_remove('X-Powered-By');
// Site déclaré en https (APP_URL) mais visité en http : redirection permanente. Jamais en local, ni pour les rappels des prestataires (POST).
if (PHP_SAPI !== 'cli-server' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && !Request::isHttps() && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {   // jamais de boucle derrière un proxy qui annonce déjà https
    $appUrl = (string) \App\Core\Env::get('APP_URL', '');
    $host = (string) parse_url($appUrl, PHP_URL_HOST);
    if (str_starts_with($appUrl, 'https://') && $host !== '' && strcasecmp($host, (string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) === 0) { header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301); exit; }
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
$csp = ['default-src' => ["'self'"], 'img-src' => ["'self'", 'data:', 'blob:', 'https://*.tile.openstreetmap.org'], 'style-src' => ["'self'", "'unsafe-inline'"], 'script-src' => ["'self'"], 'connect-src' => ["'self'"],
    'frame-ancestors' => ["'self'"], 'frame-src' => ["'self'", 'https://www.youtube-nocookie.com'], 'form-action' => ["'self'", 'https://paytech.sn', 'https://*.paytech.sn', 'https://app.paydunya.com', 'https://*.paydunya.com'],   // le bouton « Payer » redirige vers la page sécurisée du prestataire
     'base-uri' => ["'self'"]];
try { foreach (\App\Services\TrackingService::cspExtra() as $dir => $hosts) $csp[$dir] = array_merge($csp[$dir], $hosts); } catch (Throwable) {}   // base non migrée : politique de base
header('Content-Security-Policy: ' . implode('; ', array_map(fn($d, $v) => $d . ' ' . implode(' ', $v), array_keys($csp), $csp)));
header('Permissions-Policy: geolocation=(self), camera=(self), microphone=()');
if (Request::isHttps()) header('Strict-Transport-Security: max-age=31536000');

try {
    $router = require BASE_PATH . '/routes/web.php';
    $router->dispatch(Request::method(), Request::path());
} catch (ValidationException $e) {
    if (Request::isJson()) json_response(['error' => $e->getMessage(), 'errors' => $e->errors], 422);
    abort(422, $e->getMessage());
} catch (Throwable $e) {
    error_log(sprintf("[%s] %s in %s:%d\n%s", date('c'), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()));
    @file_put_contents(BASE_PATH . '/storage/logs/app.log', sprintf("[%s] %s in %s:%d\n", date('c'), $e->getMessage(), $e->getFile(), $e->getLine()), FILE_APPEND | LOCK_EX);
    // Base absente ou non migrée : le diagnostic est connu, on le dit au lieu d'un 500 opaque.
    if ($e instanceof PDOException && (str_contains($e->getMessage(), 'no such table') || str_contains($e->getMessage(), 'no such column') || in_array($e->getCode(), ['42S02', '42S22'], true))) abort(503, "La base de données n'est pas à jour. Lancez « php bin/migrate.php » sur le serveur.");
    if (filter_var(\App\Core\Env::get('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN)) {
        http_response_code(500); echo '<pre>' . e($e) . '</pre>'; exit;
    }
    abort(500, 'Une erreur est survenue. Notre équipe a été informée.');
}
