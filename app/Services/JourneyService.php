<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database, Env, Request};

/**
 * Parcours client : où les visiteurs avancent, où ils s'arrêtent. Mesure interne (première partie), sans cookie ni donnée personnelle :
 * un identifiant aléatoire par session, l'étape franchie, le service, l'origine (UTM) et le type d'appareil.
 * Les mêmes étapes sont remontées à Meta (pixel) et à Google Analytics par assets/js/journey.js, après accord du visiteur.
 */
final class JourneyService
{
    /** Étapes du formulaire de réservation, dans l'ordre. */
    public const FUNNEL = [
        'booking_opened' => 'Page de réservation ouverte', 'service_selected' => 'Service choisi', 'options_set' => 'Formule et options choisies',
        'location_set' => 'Quartier indiqué', 'slot_selected' => 'Créneau choisi', 'contact_step' => 'Étape coordonnées atteinte', 'booking_confirmed' => 'Réservation confirmée',
    ];
    /** Autres actions utiles à suivre (hors entonnoir). */
    public const ACTIONS = [
        'service_view' => 'Page service consultée', 'chatbot_open' => 'Assistant ouvert', 'whatsapp_click' => 'Clic WhatsApp / téléphone', 'payment_click' => 'Clic « Payer en ligne »',
        'subscription_request' => 'Demande d\'abonnement', 'job_application' => 'Candidature reçue',
    ];
    /** Étapes que le navigateur peut signaler. Les confirmations (réservation, abonnement, candidature) ne viennent que du serveur. */
    public const FROM_BROWSER = ['booking_opened', 'service_selected', 'options_set', 'location_set', 'slot_selected', 'contact_step', 'service_view', 'chatbot_open', 'whatsapp_click', 'payment_click'];

    public static function isBot(): bool { return (bool) preg_match('/bot|crawl|spider|slurp|facebookexternalhit|preview|monitor|headless|lighthouse/i', $_SERVER['HTTP_USER_AGENT'] ?? ''); }

    private static function sid(): string
    {
        if (empty($_SESSION['jid']) || !is_string($_SESSION['jid'])) $_SESSION['jid'] = bin2hex(random_bytes(12));
        return $_SESSION['jid'];
    }

    public static function record(string $step, ?int $serviceId = null): void
    {
        if (self::isBot() || (!isset(self::FUNNEL[$step]) && !isset(self::ACTIONS[$step]))) return;
        try {
            $sid = self::sid();
            // Une étape n'est comptée qu'une fois par session et par jour (retour arrière, rechargement de page).
            $dup = Database::val('SELECT id FROM journey_events WHERE sid = ? AND step = ? AND created_at >= ?', [$sid, $step, gmdate('Y-m-d H:i:s', time() - 86400)]);
            if ($dup) return;
            $a = TrackingService::attribution();
            $src = mb_strtolower((string) ($a['utm_source'] ?? '')) ?: (!empty($a['gclid']) ? 'google' : (!empty($a['fbclid']) ? 'facebook' : 'direct'));
            $mobile = preg_match('/Mobi|Android|iPhone|iPad/i', $_SERVER['HTTP_USER_AGENT'] ?? '') === 1;
            Database::insert('journey_events', ['company_id' => Env::companyId(), 'sid' => $sid, 'step' => $step, 'service_id' => $serviceId ?: null, 'source' => mb_substr($src, 0, 80),
                'device' => $mobile ? 'mobile' : 'desktop', 'created_at' => now()]);
        } catch (\Throwable) { /* une panne de mesure ne doit jamais gêner un client */ }
    }

    /** @return array<string,int> visiteurs distincts par étape sur la période */
    public static function counts(int $days, ?string $source = null, ?string $device = null): array
    {
        $w = 'company_id = ? AND created_at >= ?'; $p = [Env::companyId(), gmdate('Y-m-d H:i:s', time() - $days * 86400)];
        if ($source !== null && $source !== '') { $w .= ' AND source = ?'; $p[] = $source; }
        if ($device !== null && $device !== '') { $w .= ' AND device = ?'; $p[] = $device; }
        $o = [];
        foreach (Database::all("SELECT step, COUNT(DISTINCT sid) n FROM journey_events WHERE $w GROUP BY step", $p) as $r) $o[$r['step']] = (int) $r['n'];
        return $o;
    }

    /** Entonnoir : pour chaque étape, visiteurs, part du départ et part de l'étape précédente. */
    public static function funnel(int $days, ?string $source = null, ?string $device = null): array
    {
        $c = self::counts($days, $source, $device); $rows = []; $first = null; $prev = null;
        foreach (self::FUNNEL as $k => $label) {
            $n = $c[$k] ?? 0; $first ??= $n;
            $rows[] = ['step' => $k, 'label' => $label, 'n' => $n, 'of_start' => $first ? round($n * 100 / $first) : 0, 'of_prev' => $prev ? round($n * 100 / $prev) : ($first ? 100 : 0), 'lost' => $prev !== null && $prev > 0 ? $prev - $n : 0];
            $prev = $n;
        }
        return $rows;
    }

    /** Étape où l'on perd le plus de visiteurs (en nombre). */
    public static function biggestLoss(array $funnel): ?array
    {
        $best = null;
        foreach ($funnel as $r) if ($r['lost'] > 0 && ($best === null || $r['lost'] > $best['lost'])) $best = $r;
        return $best;
    }

    /** Origine des visiteurs : [source, ouverts, confirmés, taux]. */
    public static function bySource(int $days): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400); $out = [];
        foreach (Database::all("SELECT source, step, COUNT(DISTINCT sid) n FROM journey_events WHERE company_id = ? AND created_at >= ? AND step IN ('booking_opened','booking_confirmed') GROUP BY source, step", [Env::companyId(), $since]) as $r) {
            $out[$r['source']][$r['step']] = (int) $r['n'];
        }
        $rows = [];
        foreach ($out as $s => $d) { $o = $d['booking_opened'] ?? 0; $c = $d['booking_confirmed'] ?? 0; $rows[] = ['source' => $s, 'opened' => $o, 'confirmed' => $c, 'rate' => $o ? round($c * 100 / $o, 1) : 0.0]; }
        usort($rows, fn($a, $b) => $b['opened'] <=> $a['opened']);
        return $rows;
    }

    public static function purge(int $keepDays = 180): int
    {
        return Database::exec('DELETE FROM journey_events WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - $keepDays * 86400)]);
    }
}
