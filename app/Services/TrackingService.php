<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database, Env, Request};
use App\Services\Channels\Http;

/**
 * Publicité en ligne : origine des visiteurs (UTM, clics Facebook et Google), balises Meta et Google, API Conversions de Meta.
 * Les balises ne se chargent qu'après accord du visiteur (bandeau). Le suivi de l'origine d'une réservation, lui, ne dépose aucun cookie.
 */
final class TrackingService
{
    private const KEYS = ['utm_source' => 80, 'utm_medium' => 80, 'utm_campaign' => 120, 'fbclid' => 255, 'gclid' => 255];

    /** Retient l'origine du visiteur (paramètres de l'adresse) pour la durée de sa session. */
    public static function capture(): void
    {
        if (Request::method() !== 'GET') return;
        $attr = [];
        foreach (self::KEYS as $k => $max) {
            $v = $_GET[$k] ?? null;
            if (!is_string($v) || $v === '') continue;
            $v = mb_substr(preg_replace('/[^\p{L}\p{N}_\-\.\s:+~=]/u', '', $v) ?? '', 0, $max);
            if ($v !== '') $attr[$k] = $v;
        }
        if ($attr) $_SESSION['attr'] = $attr;
    }

    public static function attribution(): array { return is_array($_SESSION['attr'] ?? null) ? $_SESSION['attr'] : []; }

    /** Colonnes à enregistrer avec une réservation ou un prospect. */
    public static function columns(array $attr): array
    {
        $out = [];
        foreach (array_keys(self::KEYS) as $k) $out[$k] = isset($attr[$k]) && $attr[$k] !== '' ? $attr[$k] : null;
        return $out;
    }

    /** Canal d'acquisition déduit de l'origine publicitaire ; null si le visiteur est arrivé sans repère. */
    public static function channelId(?array $attr = null): ?int
    {
        $attr ??= self::attribution();
        $src = mb_strtolower((string) ($attr['utm_source'] ?? ''));
        $medium = mb_strtolower((string) ($attr['utm_medium'] ?? ''));
        $code = match (true) {
            !empty($attr['gclid']) || in_array($src, ['google', 'googleads', 'google_ads', 'adwords'], true) => 'google',
            in_array($src, ['instagram', 'ig'], true) => 'instagram',
            !empty($attr['fbclid']) || in_array($src, ['facebook', 'fb', 'meta'], true) => 'facebook',
            $src === 'tiktok' => 'tiktok', $src === 'flyers' => 'flyers', $src === 'whatsapp' => 'whatsapp', $src === 'sms' => 'sms', $src === 'email' => 'email',
            in_array($medium, ['cpc', 'ppc', 'paid', 'paidsocial', 'display'], true) => 'ads',
            default => null,
        };
        return $code ? (new CrmService())->channelByCode($code) : null;
    }

    // ------------------------------------------------------------------ Configuration des balises
    public static function metaPixel(): ?string
    {
        $id = ChannelConfig::get('meta_pixel_id');
        return ChannelConfig::flag('meta_enabled') && preg_match('/^\d{5,20}$/', $id) ? $id : null;
    }

    /** @return array{ads:?string,ga4:?string,label_booking:?string,label_lead:?string} */
    public static function google(): array
    {
        $none = ['ads' => null, 'ga4' => null, 'label_booking' => null, 'label_lead' => null];
        if (!ChannelConfig::flag('google_enabled')) return $none;
        $ads = ChannelConfig::get('google_ads_id'); $ga4 = ChannelConfig::get('google_ga4_id');
        $label = fn(string $l) => preg_match('/^[A-Za-z0-9_\-]{4,60}$/', $l) ? $l : null;
        $ads = preg_match('/^AW-\d{5,15}$/', $ads) ? $ads : null;
        return ['ads' => $ads, 'ga4' => preg_match('/^G-[A-Z0-9]{4,15}$/', $ga4) ? $ga4 : null,
            'label_booking' => $ads ? $label(ChannelConfig::get('google_label_booking')) : null, 'label_lead' => $ads ? $label(ChannelConfig::get('google_label_lead')) : null];
    }

    public static function enabled(): bool { $g = self::google(); return self::metaPixel() !== null || $g['ads'] !== null || $g['ga4'] !== null; }

    /** Données lues par assets/js/marketing.js (balises du <head>). */
    public static function publicConfig(): array
    {
        $g = self::google();
        return ['meta' => self::metaPixel(), 'gads' => $g['ads'], 'ga4' => $g['ga4'], 'labelBooking' => $g['label_booking'], 'labelLead' => $g['label_lead'], 'currency' => 'XOF'];
    }

    /** Domaines à autoriser dans la politique de sécurité (CSP), seulement quand le suivi est actif. @return array<string,string[]> */
    public static function cspExtra(): array
    {
        $x = ['script-src' => [], 'connect-src' => [], 'img-src' => []];
        if (self::metaPixel()) {
            $x['script-src'][] = 'https://connect.facebook.net';
            array_push($x['connect-src'], 'https://www.facebook.com', 'https://connect.facebook.net');
            $x['img-src'][] = 'https://www.facebook.com';
        }
        $g = self::google();
        if ($g['ads'] || $g['ga4']) {
            $x['script-src'][] = 'https://www.googletagmanager.com';
            array_push($x['connect-src'], 'https://www.googletagmanager.com', 'https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://*.g.doubleclick.net', 'https://www.google.com');
            array_push($x['img-src'], 'https://www.googletagmanager.com', 'https://*.g.doubleclick.net', 'https://www.google.com', 'https://*.google-analytics.com');
        }
        return $x;
    }

    // ------------------------------------------------------------------ API Conversions (Meta), côté serveur
    /** Charge utile envoyée à Meta. Les coordonnées sont hachées (SHA-256) avant tout envoi. */
    public static function metaPayload(string $event, string $eventId, array $user, int $value, array $attr, string $sourceUrl, ?string $testCode = null, array $custom = [], ?int $eventTime = null): array
    {
        $h = fn(string $s) => hash('sha256', mb_strtolower(trim($s)));
        $u = [];
        if (!empty($user['phone'])) $u['ph'] = [$h(normalize_phone((string) $user['phone']))];
        if (!empty($user['email'])) $u['em'] = [$h((string) $user['email'])];
        if (!empty($user['first_name'])) $u['fn'] = [$h((string) $user['first_name'])];
        if (!empty($user['last_name'])) $u['ln'] = [$h((string) $user['last_name'])];
        if (!empty($user['ip'])) $u['client_ip_address'] = $user['ip'];
        if (!empty($user['ua'])) $u['client_user_agent'] = $user['ua'];
        if (!empty($attr['fbclid'])) $u['fbc'] = 'fb.1.' . time() . '000.' . $attr['fbclid'];
        $payload = ['data' => [['event_name' => $event, 'event_time' => $eventTime ?? time(), 'event_id' => $eventId, 'action_source' => 'website', 'event_source_url' => $sourceUrl,
            'user_data' => $u, 'custom_data' => ['value' => $value, 'currency' => 'XOF'] + $custom]]];
        if ($testCode) $payload['test_event_code'] = $testCode;
        return $payload;
    }

    /**
     * Remonte un événement à Meta. Ne lève jamais d'exception : une panne publicitaire ne doit pas gêner une réservation.
     * N'envoie rien sans l'accord du visiteur (cookie du bandeau) ni sans jeton configuré.
     */
    public static function sendMeta(string $event, string $eventId, array $user, int $value = 0): void
    {
        $pixel = self::metaPixel(); $token = ChannelConfig::get('meta_capi_token');
        if (!$pixel || $token === '' || ($_COOKIE['mk_consent'] ?? '') !== '1') return;
        try {
            $version = 'v21.0';
            $payload = self::metaPayload($event, $eventId, $user + ['ip' => Request::ip(), 'ua' => $_SERVER['HTTP_USER_AGENT'] ?? ''], $value, self::attribution(),
                app_origin() . '/', ChannelConfig::get('meta_test_code') ?: null);
            [$status, $body] = self::post("https://graph.facebook.com/$version/$pixel/events", json_encode($payload, JSON_UNESCAPED_UNICODE), ['Authorization: Bearer ' . $token]);
            $ok = $status >= 200 && $status < 300;
            self::log('meta', $event, $eventId, $ok, $ok ? null : Http::errorText($status, $body));
        } catch (\Throwable $e) {
            self::log('meta', $event, $eventId, false, $e->getMessage());
        }
    }


    /** Pour les tests : callable(string $url, string $json, array $headers): array{0:int,1:string}. */
    public static $transport = null;

    private static function post(string $url, string $json, array $headers): array
    {
        return self::$transport !== null ? (self::$transport)($url, $json, $headers) : Http::postJson($url, $json, $headers, 4);
    }

    // ------------------------------------------------------------------ Ventes encaissées : événement Purchase
    /**
     * Règle : « Purchase » ne part que pour de l'argent réellement encaissé.
     *  - paiement en ligne : seulement une fois « paid » (statut confirmé côté serveur après vérification de la signature du prestataire ; jamais l'adresse de retour) ;
     *    les paiements de test (bac à sable PayTech / PayDunya) ne comptent pas ;
     *  - paiement à l'équipe : seulement quand la prestation est terminée ET que le montant encaissé a été saisi ;
     *  - réservation annulée, commande créée, paiement en attente, échoué ou annulé : jamais.
     * @return array{0:int,1:string,2:?string} [montant encaissé en FCFA, origine « online » ou « cash », date de confirmation UTC]
     */
    public static function collected(array $b): array
    {
        if (($b['status'] ?? '') === 'cancelled') return [0, '', null];
        $paid = Database::all("SELECT amount, env, paid_at FROM payments WHERE booking_id = ? AND status = 'paid' ORDER BY id", [(int) $b['id']]);
        if ($paid) {   // un paiement en ligne existe : c'est lui qui fait foi (declared_amount n'en est que la copie)
            $live = array_values(array_filter($paid, fn($p) => ($p['env'] ?? '') !== 'test'));
            $sum = (int) array_sum(array_column($live, 'amount'));
            return [min($sum, (int) $b['total']), 'online', $live ? (string) end($live)['paid_at'] : null];
        }
        if (($b['status'] ?? '') === 'completed' && (int) ($b['declared_amount'] ?? 0) > 0) return [min((int) $b['declared_amount'], (int) $b['total']), 'cash', (string) ($b['updated_at'] ?? now())];
        return [0, '', null];
    }

    /** Dernière décision de consentement du visiteur (commande, puis départ vers le paiement) : la plus récente l'emporte. */
    private static function consentRow(int $bookingId): ?array
    {
        return Database::one("SELECT * FROM tracking_events WHERE booking_id = ? AND event IN ('Lead','PaymentStart') ORDER BY id DESC LIMIT 1", [$bookingId]);
    }

    /** Enregistre le consentement du visiteur au moment d'une commande ou d'un départ vers le paiement (adresse IP et navigateur gardés seulement s'il a accepté). */
    public static function recordConsent(string $event, array $b): void
    {
        try {
            $ok = ($_COOKIE['mk_consent'] ?? '') === '1';
            Database::insert('tracking_events', ['company_id' => Env::companyId(), 'booking_id' => (int) $b['id'], 'event' => $event, 'event_id' => ($event === 'Lead' ? $b['reference'] : 'ps-' . $b['reference'] . '-' . bin2hex(random_bytes(3))),
                'source' => null, 'value' => 0, 'consent' => $ok ? 1 : 0, 'ip' => $ok ? mb_substr(Request::ip(), 0, 45) : null, 'ua' => $ok ? mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) : null,
                'status' => 'logged', 'reason' => $ok ? 'consentement donné' : 'sans consentement', 'created_at' => now()]);
        } catch (\Throwable) { /* le suivi ne doit jamais gêner une commande */ }
    }

    /**
     * À appeler après tout changement d'état financier (paiement confirmé, prestation terminée, montant encaissé saisi, annulation). Idempotent :
     * on compare ce qui est encaissé à ce qui a déjà été transmis, et on n'envoie que la différence positive (paiement partiel, complément).
     * @return string issue : none, sent, skipped, failed, duplicate, adjusted
     */
    public static function syncPurchase(int $bookingId): string
    {
        try {
            $b = Database::one('SELECT * FROM bookings WHERE id = ?', [$bookingId]);
            if (!$b) return 'none';
            [$collected, $source, $at] = self::collected($b);
            $sent = (int) Database::val("SELECT COALESCE(SUM(value),0) FROM tracking_events WHERE booking_id = ? AND event = 'Purchase' AND status = 'sent'", [$bookingId]);
            if ($collected < $sent) {   // remboursement, annulation ou correction de montant après transmission : Meta ne permet pas de retirer un achat ; on garde la trace, on n'envoie rien
                $adj = 'adj-' . $b['reference'] . '-' . $collected;
                if (!Database::val("SELECT id FROM tracking_events WHERE event = 'PurchaseAdjustment' AND event_id = ?", [$adj])) {
                    Database::insert('tracking_events', ['company_id' => Env::companyId(), 'booking_id' => $bookingId, 'event' => 'PurchaseAdjustment', 'event_id' => $adj, 'source' => $source ?: null, 'value' => $collected - $sent, 'consent' => 0,
                        'status' => 'logged', 'reason' => "Encaissé " . $collected . " < déjà transmis " . $sent . " : aucun nouvel achat envoyé, à corriger dans Events Manager si besoin", 'created_at' => now()]);
                }
                return 'adjusted';
            }
            $delta = $collected - $sent;
            if ($delta <= 0) return 'none';
            $eventId = 'pur-' . $b['reference'] . '-' . $collected;   // un identifiant par palier encaissé : le même palier ne part jamais deux fois
            $c = self::consentRow($bookingId); $consent = $c && (int) $c['consent'] === 1;
            $reason = null; $status = 'pending';
            if (!self::metaPixel() || ChannelConfig::get('meta_capi_token') === '') { $status = 'skipped'; $reason = 'Meta (pixel ou jeton API) non configuré'; }
            elseif (!$consent) { $status = 'skipped'; $reason = $c ? 'visiteur sans consentement' : 'consentement inconnu (aucune commande suivie dans un navigateur)'; }
            elseif (strtotime((string) $at . ' UTC') < time() - 6 * 86400) { $status = 'skipped'; $reason = 'plus de 6 jours : refusé par Meta'; }
            try {
                $id = Database::insert('tracking_events', ['company_id' => Env::companyId(), 'booking_id' => $bookingId, 'event' => 'Purchase', 'event_id' => $eventId, 'source' => $source, 'value' => $delta, 'currency' => 'XOF', 'consent' => $consent ? 1 : 0,
                    'ip' => $consent ? $c['ip'] : null, 'ua' => $consent ? $c['ua'] : null, 'status' => $status, 'reason' => $reason, 'event_time' => $at ? gmdate('Y-m-d H:i:s', strtotime($at . ' UTC')) : now(), 'created_at' => now()]);
            } catch (\PDOException) { return 'duplicate'; }   // clé unique : ce palier a déjà été traité (webhook reçu plusieurs fois, double clic…)
            if ($status !== 'pending') return 'skipped';
            return self::sendPurchaseRow((int) $id) ? 'sent' : 'failed';
        } catch (\Throwable $e) { error_log('Suivi Purchase : ' . $e->getMessage()); return 'failed'; }
    }

    /** Contenu commercial de l'achat : services, catégorie, quantité. @return array{ids:list<string>,name:string,category:string,num:int} */
    public static function contents(int $bookingId): array
    {
        $items = Database::all('SELECT i.service_id, i.name, i.quantity FROM booking_items i WHERE i.booking_id = ? ORDER BY i.id', [$bookingId]);
        $cat = (string) Database::val('SELECT c.name FROM bookings b JOIN services s ON s.id = b.service_id LEFT JOIN service_categories c ON c.id = s.category_id WHERE b.id = ?', [$bookingId]);
        if (!$items) { $s = Database::one('SELECT s.id, s.name FROM bookings b JOIN services s ON s.id = b.service_id WHERE b.id = ?', [$bookingId]); $items = $s ? [['service_id' => $s['id'], 'name' => $s['name'], 'quantity' => 1]] : []; }
        return ['ids' => array_values(array_unique(array_map(fn($i) => (string) $i['service_id'], $items))), 'name' => mb_substr(implode(' + ', array_unique(array_column($items, 'name'))), 0, 100),
            'category' => $cat !== '' ? $cat : 'Nettoyage', 'num' => max(1, (int) array_sum(array_column($items, 'quantity')))];
    }

    /** Envoie (ou renvoie) une ligne « Purchase » à l'API Conversions de Meta. */
    public static function sendPurchaseRow(int $id): bool
    {
        $r = Database::one("SELECT * FROM tracking_events WHERE id = ? AND event = 'Purchase'", [$id]);
        if (!$r || $r['status'] === 'sent' || (int) $r['value'] <= 0) return false;
        $b = Database::one('SELECT b.*, c.first_name, c.last_name, c.phone, c.email FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = ?', [(int) $r['booking_id']]);
        $pixel = self::metaPixel(); $token = ChannelConfig::get('meta_capi_token');
        if (!$b || !$pixel || $token === '') return false;
        $k = self::contents((int) $b['id']);
        $payload = self::metaPayload('Purchase', (string) $r['event_id'], ['phone' => $b['phone'], 'email' => $b['email'] ?? '', 'first_name' => $b['first_name'], 'last_name' => $b['last_name'], 'ip' => $r['ip'], 'ua' => $r['ua']],
            (int) $r['value'], ['fbclid' => $b['fbclid'] ?? null], app_origin() . '/', ChannelConfig::get('meta_test_code') ?: null,
            ['content_ids' => $k['ids'], 'content_type' => 'product', 'content_name' => $k['name'], 'content_category' => $k['category'], 'num_items' => $k['num'], 'order_id' => (string) $b['reference']],
            strtotime((string) $r['event_time'] . ' UTC') ?: time());
        $attempts = (int) $r['attempts'] + 1;
        try {
            [$status, $res] = self::post('https://graph.facebook.com/v21.0/' . $pixel . '/events', json_encode($payload, JSON_UNESCAPED_UNICODE), ['Authorization: Bearer ' . $token]);
            $ok = $status >= 200 && $status < 300;
            Database::update('tracking_events', $id, ['status' => $ok ? 'sent' : 'failed', 'attempts' => $attempts, 'reason' => $ok ? null : mb_substr(Http::errorText($status, $res), 0, 255), 'sent_at' => $ok ? now() : null]);
            self::log('meta', 'Purchase', (string) $r['event_id'], $ok, $ok ? null : Http::errorText($status, $res));
            return $ok;
        } catch (\Throwable $e) {
            Database::update('tracking_events', $id, ['status' => 'failed', 'attempts' => $attempts, 'reason' => mb_substr($e->getMessage(), 0, 255)]);
            return false;
        }
    }

    /** Reprise des envois échoués (panne de Meta) : trois jours, cinq essais. Appelé par la tâche planifiée. */
    public static function retryPurchases(): int
    {
        $n = 0;
        if (!Database::tableExists('tracking_events')) return 0;
        foreach (Database::all("SELECT id FROM tracking_events WHERE event = 'Purchase' AND status = 'failed' AND attempts < 5 AND created_at >= ? ORDER BY id LIMIT 50", [gmdate('Y-m-d H:i:s', time() - 3 * 86400)]) as $r) if (self::sendPurchaseRow((int) $r['id'])) $n++;
        return $n;
    }

    /** Historique des événements transmis pour une réservation (affiché dans l'administration). */
    public static function history(int $bookingId): array
    {
        try { return Database::all("SELECT event, event_id, source, value, status, reason, created_at FROM tracking_events WHERE booking_id = ? AND event IN ('Purchase','PurchaseAdjustment') ORDER BY id", [$bookingId]); }
        catch (\Throwable) { return []; }   // base pas encore mise à jour : la fiche réservation reste utilisable
    }

    /** Achat à signaler au navigateur (pixel + GA4) sur la page de retour de paiement : seulement s'il existe côté serveur, donc après confirmation réelle. */
    public static function browserPurchase(int $bookingId): ?array
    {
        try { $r = Database::one("SELECT * FROM tracking_events WHERE booking_id = ? AND event = 'Purchase' AND source = 'online' AND value > 0 ORDER BY id DESC LIMIT 1", [$bookingId]); }
        catch (\Throwable) { return null; }
        if (!$r) return null;
        $k = self::contents($bookingId);
        return ['name' => 'purchase', 'id' => $r['event_id'], 'value' => (int) $r['value'], 'content_ids' => $k['ids'], 'content_name' => $k['name'], 'content_category' => $k['category'], 'num_items' => $k['num']];
    }

    private static function log(string $provider, string $event, string $ref, bool $ok, ?string $error): void
    {
        try {
            Database::insert('marketing_events', ['company_id' => Env::companyId(), 'provider' => $provider, 'event' => $event, 'ref' => mb_substr($ref, 0, 60),
                'status' => $ok ? 'ok' : 'failed', 'error' => $error ? mb_substr($error, 0, 500) : null, 'created_at' => now()]);
        } catch (\Throwable) {}
    }

    // ------------------------------------------------------------------ Liens suivis
    /** Adresse de la boutique ou d'une page, étiquetée pour qu'une réservation soit rattachée à la bonne publicité. */
    public static function link(string $path, string $source, string $medium, string $campaign): string
    {
        $q = http_build_query(array_filter(['utm_source' => $source, 'utm_medium' => $medium, 'utm_campaign' => $campaign !== '' ? slugify($campaign) : '']), '', '&', PHP_QUERY_RFC3986);
        return app_origin() . '/' . ltrim($path, '/') . ($q !== '' ? '?' . $q : '');
    }
}
