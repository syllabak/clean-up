<?php
declare(strict_types=1);

use App\Core\{Csrf, Database, Env, Session};

function e(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function now(): string { return gmdate('Y-m-d H:i:s'); }          // stockage en UTC
/** Préfixe d'installation sans slash final ("" à la racine, "/cleanup" en sous-dossier). APP_BASE_PATH l'emporte, sinon détection via SCRIPT_NAME. */
function base_path(): string
{
    static $base = null;
    if ($base === null) {
        $b = Env::get('APP_BASE_PATH');
        if ($b === null || $b === '') {
            $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
            $b = preg_replace('#/public$#', '', $dir) ?? '';
        }
        $b = trim($b, '/');
        $base = ($b === '' || $b === '.') ? '' : '/' . $b;
    }
    return $base;
}
/** Préfixe un chemin interne (« /services ») avec le sous-dossier d'installation. */
function with_base(string $path): string
{
    return ($path !== '' && $path[0] === '/' && !str_starts_with($path, '//')) ? base_path() . $path : $path;
}
/**
 * Adresse publique du site, sans slash final. C'est APP_URL, sauf si APP_URL est encore la valeur locale (localhost, 127.0.0.1) alors que le site est visité
 * sous un vrai nom de domaine : on prend alors l'adresse de la requête, pour ne jamais publier « http://localhost:8000 » (plan du site, JSON-LD, webhooks, liens).
 */
function app_origin(): string
{
    $cfg = rtrim((string) Env::get('APP_URL', ''), '/');
    $cfgHost = strtolower((string) parse_url($cfg, PHP_URL_HOST));
    $local = static fn(string $h): bool => $h === '' || $h === 'localhost' || $h === '127.0.0.1' || $h === '::1' || $h === '[::1]' || str_ends_with($h, '.localhost');
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($local($cfgHost) && $host !== '' && !$local($host) && preg_match('/^[a-z0-9.\-]+$/', $host)) return (\App\Core\Request::isHttps() ? 'https' : 'http') . '://' . $host;
    return $cfg;
}
function url(string $path = ''): string { return app_origin() . '/' . ltrim($path, '/'); }
function asset(string $path): string
{
    $f = BASE_PATH . '/public/assets/' . $path;
    return '/assets/' . $path . (is_file($f) ? '?v=' . filemtime($f) : '');
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">'; }
function old(string $k, mixed $d = ''): string { return e($_SESSION['_old'][$k] ?? $d); }
function flash(string $k): mixed { return Session::pull($k); }

function money(int|float|null $n): string { return number_format((float) $n, 0, ',', ' ') . ' ' . setting('currency', 'FCFA'); }
function fmt_date(?string $d): string
{
    if (!$d) return '';
    $days = ['', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    $months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    $t = strtotime($d);
    return $days[(int) date('N', $t)] . ' ' . date('j', $t) . ' ' . $months[(int) date('n', $t)] . ' ' . date('Y', $t);
}
function fmt_duration(int $min): string
{
    $h = intdiv($min, 60); $m = $min % 60;
    return $h > 0 ? ($m ? "{$h} h " . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : "{$h} h") : "{$m} min";
}

function setting(string $key, ?string $default = null): ?string
{
    static $cache = null;
    if ($cache === null || !empty($GLOBALS['__settings_dirty'])) {
        $cache = [];
        $GLOBALS['__settings_dirty'] = false;
        try {
            foreach (Database::all('SELECT skey, svalue FROM settings WHERE company_id = ?', [Env::companyId()]) as $r) $cache[$r['skey']] = $r['svalue'];
        } catch (\Throwable) {}
    }
    return $cache[$key] ?? $default;
}
function setting_set(string $key, string $value): void
{
    $cid = Env::companyId();
    $exists = Database::val('SELECT id FROM settings WHERE company_id = ? AND skey = ?', [$cid, $key]);
    $exists ? Database::exec('UPDATE settings SET svalue = ? WHERE id = ?', [$value, $exists])
            : Database::insert('settings', ['company_id' => $cid, 'skey' => $key, 'svalue' => $value]);
    $GLOBALS['__settings_dirty'] = true;
}

function normalize_phone(string $p): string
{
    $d = preg_replace('/\D+/', '', $p) ?? '';
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (strlen($d) === 9) $d = '221' . $d;   // numéro sénégalais sans indicatif
    return $d;
}

function slugify(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','œ'=>'oe','&'=>'et']);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s) ?? '', '-') ?: 'item';
}

/** Redirection vers la page de paiement d'un prestataire : adresse https vers un domaine de la liste blanche seulement (jamais de redirection libre). */
function redirect_away(string $url): never
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $ok = parse_url($url, PHP_URL_SCHEME) === 'https' && (bool) preg_match('/(^|\.)(paytech\.sn|paydunya\.com)$/', $host);
    if (!$ok) abort(502, 'Adresse de paiement non reconnue.');
    header('Location: ' . $url, true, 303);
    exit;
}
function redirect(string $to, int $code = 302): never
{
    header('Location: ' . with_base($to), true, $code);
    exit;
}
function json_response(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function abort(int $code, string $msg = ''): never
{
    http_response_code($code);
    if (\App\Core\Request::isJson()) json_response(['error' => $msg ?: "Erreur $code"], $code);
    $titles = [403 => 'Accès refusé', 404 => 'Page introuvable', 419 => 'Session expirée', 429 => 'Trop de requêtes', 500 => 'Erreur serveur'];
    echo \App\Core\View::render('public/error', ['code' => $code, 'title' => $titles[$code] ?? 'Erreur', 'message' => $msg]);
    exit;
}

const DAYS_FR = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

const BOOKING_STATUSES = [   // cinq statuts seulement : l'équipe affectée se voit à part, ce n'est pas une étape
    'pending' => ['Nouvelle', 'warning'],
    'confirmed' => ['Confirmée', 'primary'],
    'in_progress' => ['En cours', 'dark'],
    'completed' => ['Terminée', 'success'],
    'cancelled' => ['Annulée', 'danger'],
];
function status_label(string $s): string { return BOOKING_STATUSES[$s][0] ?? $s; }
function status_badge(string $s): string
{
    [$l, $c] = BOOKING_STATUSES[$s] ?? [$s, 'light'];
    return '<span class="badge text-bg-' . $c . '">' . e($l) . '</span>';
}
function hm_to_min(string $hm): int { [$h, $m] = array_map('intval', explode(':', $hm)); return $h * 60 + $m; }
function min_to_hm(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function can(string $perm): bool { return \App\Core\Auth::can($perm); }

function View_flash(?string $ok, ?string $err): string
{
    return \App\Core\View::partial('partials/flash', ['ok' => $ok, 'err' => $err]);
}

/** Prix « dès » avec son unité : 300 FCFA /m² pour les services facturés à la surface. */
function from_label(array $service, int $price): string
{
    return money($price) . (($service['billing_unit'] ?? '') === 'per_sqm' ? ' /m²' : '');
}

/** +221 77 123 45 67 pour un numéro sénégalais normalisé ; sinon +chiffres. */
function phone_fmt(?string $p): string
{
    $d = preg_replace('/\D/', '', (string) $p) ?? '';
    if (strlen($d) === 12 && str_starts_with($d, '221')) return '+221 ' . substr($d, 3, 2) . ' ' . substr($d, 5, 3) . ' ' . substr($d, 8, 2) . ' ' . substr($d, 10, 2);
    return $d === '' ? '' : '+' . $d;
}

/** Lien WhatsApp « cliquer pour écrire », message prérempli facultatif. */
function wa_link(string $phone, string $text = ''): string
{
    return 'https://wa.me/' . preg_replace('/\D/', '', $phone) . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}
/** Boutons Appeler et WhatsApp pour joindre un client en un geste. */
function contact_buttons(string $phone, string $text = ''): string
{
    return '<a class="btn btn-sm btn-outline-secondary" href="tel:+' . e(preg_replace('/\D/', '', $phone)) . '">Appeler</a> '
        . '<a class="btn btn-sm btn-outline-success" target="_blank" rel="noopener" href="' . e(wa_link($phone, $text)) . '">WhatsApp</a>';
}
/** Message WhatsApp prérempli au sujet d'une réservation. */
function booking_message(array $b): string
{
    return 'Bonjour ' . $b['customer_first_name'] . ', ici ' . setting('company_name', '') . ' au sujet de votre réservation ' . $b['reference']
        . ' du ' . fmt_date($b['scheduled_date']) . ' à ' . $b['start_time'] . '. ';
}

/** Statut d'une commande avec, en un clic, le passage à un autre statut (liste, tableau de bord, recherche). */
function status_menu(array $b): string
{
    $to = \App\Services\BookingService::TRANSITIONS[$b['status']] ?? [];
    if (!$to || !can('bookings.manage')) return status_badge($b['status']);
    $h = '<details class="stmenu"><summary>' . status_badge($b['status']) . ' <span class="caret" aria-hidden="true">▾</span></summary><div class="stmenu-list">';
    foreach ($to as $s) {
        $confirm = $s === 'cancelled' ? ' data-confirm="Annuler cette commande ? Cette action est définitive."' : '';
        $h .= '<form method="post" action="/admin/reservations/' . (int) $b['id'] . '/statut"' . $confirm . '>' . csrf_field() . '<input type="hidden" name="to" value="' . e($s) . '"><input type="hidden" name="back" value="1"><button>' . e(status_label($s)) . '</button></form>';
    }
    return $h . '</div></details>';
}
