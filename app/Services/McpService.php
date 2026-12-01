<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database as DB, Env};

/**
 * Serveur MCP (Model Context Protocol) de Clean Up : permet à Claude de consulter l'activité de l'entreprise.
 * LECTURE SEULE : aucun outil ne modifie quoi que ce soit. Aucune donnée personnelle de client n'est exposée (ni nom, ni téléphone, ni email, ni adresse).
 * Transport : HTTP « streamable », JSON-RPC 2.0, POST /mcp avec « Authorization: Bearer <jeton> ».
 */
final class McpService
{
    public const VERSION = '1.0.0';
    private const PROTOCOLS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    // ------------------------------------------------------------------ Jeton d'accès
    public static function enabled(): bool { return setting('mcp_enabled', '0') === '1' && (string) setting('mcp_token_hash', '') !== ''; }

    /** Crée un nouveau jeton (l'ancien cesse de fonctionner). Retourné une seule fois : seule son empreinte est conservée. */
    public static function generateToken(): string
    {
        $token = 'cu_mcp_' . bin2hex(random_bytes(24));
        setting_set('mcp_token_hash', hash('sha256', $token)); setting_set('mcp_token_hint', substr($token, -4)); setting_set('mcp_enabled', '1');
        return $token;
    }

    public static function revoke(): void { setting_set('mcp_token_hash', ''); setting_set('mcp_token_hint', ''); setting_set('mcp_enabled', '0'); }

    public static function validToken(string $given): bool
    {
        $hash = (string) setting('mcp_token_hash', '');
        return $hash !== '' && $given !== '' && hash_equals($hash, hash('sha256', $given));
    }

    // ------------------------------------------------------------------ Protocole JSON-RPC
    /** @return array|null réponse JSON-RPC, ou null pour une notification (aucune réponse) */
    public static function handle(array $req): ?array
    {
        $id = $req['id'] ?? null; $method = (string) ($req['method'] ?? '');
        if (!array_key_exists('id', $req)) return null;   // notification (ex. notifications/initialized)
        $ok = fn(array $result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        $err = fn(int $code, string $msg) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]];
        return match ($method) {
            'initialize' => $ok(['protocolVersion' => in_array($req['params']['protocolVersion'] ?? '', self::PROTOCOLS, true) ? $req['params']['protocolVersion'] : self::PROTOCOLS[1],
                'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'clean-up', 'title' => (string) setting('company_name', 'Clean Up'), 'version' => self::VERSION],
                'instructions' => 'Clean Up (nettoyage à domicile, Dakar, montants en FCFA). Outils en lecture seule. Aucune donnée personnelle de client n\'est disponible : n\'essayez pas d\'en déduire.']),
            'ping' => $ok([]),
            'tools/list' => $ok(['tools' => array_map(fn($t) => ['name' => $t['name'], 'title' => $t['title'], 'description' => $t['description'], 'inputSchema' => $t['schema'],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]], self::tools())]),
            'tools/call' => self::call($req['params'] ?? [], $ok, $err),
            default => $err(-32601, 'Méthode inconnue : ' . $method),
        };
    }

    private static function call(array $p, callable $ok, callable $err): array
    {
        $name = (string) ($p['name'] ?? ''); $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        foreach (self::tools() as $t) {
            if ($t['name'] !== $name) continue;
            try { $data = ($t['run'])($args); }
            catch (\InvalidArgumentException $e) { return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]); }
            catch (\Throwable $e) { return $ok(['content' => [['type' => 'text', 'text' => 'Erreur interne : la demande n\'a pas pu être traitée.']], 'isError' => true]); }
            return $ok(['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]], 'structuredContent' => is_array($data) ? $data : ['valeur' => $data], 'isError' => false]);
        }
        return $err(-32602, 'Outil inconnu : ' . $name);
    }

    // ------------------------------------------------------------------ Outils (tous en lecture seule)
    private static function days(array $a, int $def = 30): int { $d = (int) ($a['jours'] ?? $def); return max(1, min(365, $d)); }
    private static function date(mixed $v, string $label): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) throw new \InvalidArgumentException("« $label » doit être une date au format AAAA-MM-JJ.");
        return $v;
    }
    private static function statusLabel(string $s): string { return BOOKING_STATUSES[$s][0] ?? $s; }
    private static function row(array $b): array
    {
        return ['reference' => $b['reference'], 'date' => $b['scheduled_date'], 'heure' => $b['start_time'] . '–' . $b['end_time'], 'service' => $b['service'], 'quartier' => $b['quartier'], 'equipe' => $b['equipe'] ?: null,
            'statut' => $b['status'], 'statut_libelle' => self::statusLabel((string) $b['status']), 'total_fcfa' => (int) $b['total'], 'origine' => $b['source'], 'abonnement' => !empty($b['subscription_id']), 'paye_en_ligne' => !empty($b['paid_at'])];
    }
    private const SELECT = 'SELECT b.reference, b.scheduled_date, b.start_time, b.end_time, b.status, b.total, b.source, b.subscription_id, b.paid_at, s.name service, n.name quartier, t.name equipe
        FROM bookings b JOIN services s ON s.id = b.service_id JOIN neighborhoods n ON n.id = b.neighborhood_id LEFT JOIN teams t ON t.id = b.team_id';

    /** @return list<array{name:string,title:string,description:string,schema:array,run:callable}> */
    public static function tools(): array
    {
        $cid = Env::companyId();
        $none = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        $period = ['type' => 'object', 'properties' => ['jours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 30, 'description' => 'Période en jours, jusqu\'à aujourd\'hui.']], 'additionalProperties' => false];
        return [
            ['name' => 'resume_activite', 'title' => 'Résumé de l\'activité', 'description' => 'Réservations par statut, chiffre d\'affaires des prestations terminées, paiements en ligne, abonnements, candidatures, sur une période.', 'schema' => $period,
             'run' => function (array $a) use ($cid) {
                 $d = self::days($a); $from = date('Y-m-d', strtotime("-$d days")); $to = date('Y-m-d');
                 $by = []; foreach (DB::all('SELECT status, COUNT(*) n, COALESCE(SUM(total),0) t FROM bookings WHERE company_id = ? AND scheduled_date BETWEEN ? AND ? GROUP BY status', [$cid, $from, $to]) as $r) $by[$r['status']] = ['libelle' => self::statusLabel((string) $r['status']), 'nombre' => (int) $r['n'], 'montant_fcfa' => (int) $r['t']];
                 $ca = (int) DB::val("SELECT COALESCE(SUM(total),0) FROM bookings WHERE company_id = ? AND status = 'completed' AND scheduled_date BETWEEN ? AND ?", [$cid, $from, $to]);
                 return ['periode' => ['du' => $from, 'au' => $to], 'reservations_par_statut' => $by, 'chiffre_affaires_prestations_terminees_fcfa' => $ca,
                     'payees_en_ligne' => (int) DB::val('SELECT COUNT(*) FROM bookings WHERE company_id = ? AND paid_at IS NOT NULL AND scheduled_date BETWEEN ? AND ?', [$cid, $from, $to]),
                     'a_venir_7_jours' => (int) DB::val("SELECT COUNT(*) FROM bookings WHERE company_id = ? AND status IN ('pending','confirmed') AND scheduled_date BETWEEN ? AND ?", [$cid, date('Y-m-d'), date('Y-m-d', strtotime('+7 days'))]),
                     'nouvelles_a_traiter' => (int) DB::val("SELECT COUNT(*) FROM bookings WHERE company_id = ? AND status = 'pending'", [$cid]),
                     'abonnements' => array_column(DB::all('SELECT status, COUNT(*) n FROM subscriptions WHERE company_id = ? GROUP BY status', [$cid]), 'n', 'status'),
                     'candidatures_nouvelles' => (int) DB::val("SELECT COUNT(*) FROM job_applications WHERE company_id = ? AND status = 'new'", [$cid])];
             }],
            ['name' => 'reservations', 'title' => 'Liste des réservations', 'description' => 'Réservations filtrées par statut et dates (sans aucune donnée personnelle). Statuts : pending, confirmed, in_progress, completed, cancelled.',
             'schema' => ['type' => 'object', 'properties' => ['statut' => ['type' => 'string', 'enum' => array_keys(BOOKING_STATUSES)], 'du' => ['type' => 'string', 'description' => 'AAAA-MM-JJ'], 'au' => ['type' => 'string', 'description' => 'AAAA-MM-JJ'],
                 'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20]], 'additionalProperties' => false],
             'run' => function (array $a) use ($cid) {
                 $w = 'b.company_id = ?'; $p = [$cid];
                 if (!empty($a['statut'])) { if (!isset(BOOKING_STATUSES[$a['statut']])) throw new \InvalidArgumentException('Statut inconnu.'); $w .= ' AND b.status = ?'; $p[] = $a['statut']; }
                 if ($du = self::date($a['du'] ?? null, 'du')) { $w .= ' AND b.scheduled_date >= ?'; $p[] = $du; }
                 if ($au = self::date($a['au'] ?? null, 'au')) { $w .= ' AND b.scheduled_date <= ?'; $p[] = $au; }
                 $lim = max(1, min(50, (int) ($a['limite'] ?? 20)));
                 $rows = DB::all(self::SELECT . " WHERE $w ORDER BY b.scheduled_date DESC, b.start_time DESC LIMIT $lim", $p);
                 return ['nombre' => count($rows), 'reservations' => array_map([self::class, 'row'], $rows)];
             }],
            ['name' => 'reservation', 'title' => 'Détail d\'une réservation', 'description' => 'Détail d\'une réservation à partir de sa référence (prestations, durée, frais, remise, équipe). Sans nom, téléphone ni adresse du client.',
             'schema' => ['type' => 'object', 'properties' => ['reference' => ['type' => 'string', 'description' => 'ex. CU-261121-ZQ9Z']], 'required' => ['reference'], 'additionalProperties' => false],
             'run' => function (array $a) use ($cid) {
                 $ref = strtoupper(trim((string) ($a['reference'] ?? '')));
                 $b = DB::one(self::SELECT . ' WHERE b.company_id = ? AND b.reference = ?', [$cid, $ref]) ?? throw new \InvalidArgumentException('Réservation introuvable.');
                 $x = DB::one('SELECT id, duration_minutes, subtotal, travel_fee, discount, cancel_reason, created_at FROM bookings WHERE company_id = ? AND reference = ?', [$cid, $ref]);
                 $items = DB::all('SELECT name, formula_name, details FROM booking_items WHERE booking_id = ?', [(int) $x['id']]);
                 return self::row($b) + ['duree_minutes' => (int) $x['duration_minutes'], 'sous_total_fcfa' => (int) $x['subtotal'], 'deplacement_fcfa' => (int) $x['travel_fee'], 'remise_fcfa' => (int) $x['discount'],
                     'motif_annulation' => $x['cancel_reason'] ?: null, 'creee_le_utc' => $x['created_at'], 'prestations' => $items];
             }],
            ['name' => 'planning', 'title' => 'Planning d\'une journée', 'description' => 'Interventions d\'un jour donné, groupées par équipe (non annulées).',
             'schema' => ['type' => 'object', 'properties' => ['date' => ['type' => 'string', 'description' => 'AAAA-MM-JJ (aujourd\'hui par défaut)']], 'additionalProperties' => false],
             'run' => function (array $a) use ($cid) {
                 $d = self::date($a['date'] ?? null, 'date') ?? date('Y-m-d');
                 $rows = DB::all(self::SELECT . " WHERE b.company_id = ? AND b.scheduled_date = ? AND b.status <> 'cancelled' ORDER BY b.start_time", [$cid, $d]); $g = [];
                 foreach ($rows as $r) $g[$r['equipe'] ?: 'Sans équipe'][] = self::row($r);
                 return ['date' => $d, 'interventions' => count($rows), 'par_equipe' => $g];
             }],
            ['name' => 'services_et_prix', 'title' => 'Services et prix', 'description' => 'Catalogue des services actifs : prix de départ et formules.', 'schema' => $none,
             'run' => function () use ($cid) {
                 $out = [];
                 foreach (DB::all('SELECT * FROM services WHERE company_id = ? AND active = 1 AND deleted_at IS NULL ORDER BY sort', [$cid]) as $s) {
                     $out[] = ['id' => (int) $s['id'], 'nom' => $s['name'], 'prix_de_depart_fcfa' => \App\Controllers\ServiceController::fromPrice($s), 'unite' => $s['billing_unit'] ?? null,
                         'formules' => array_map(fn($f) => ['nom' => $f['name'], 'montant_fcfa' => (int) ($f['amount'] ?? 0)], DB::all('SELECT name, amount FROM service_prices WHERE service_id = ? AND active = 1 AND deleted_at IS NULL ORDER BY sort', [$s['id']]))];
                 }
                 return ['devise' => 'FCFA', 'services' => $out];
             }],
            ['name' => 'parcours_client', 'title' => 'Parcours client (entonnoir)', 'description' => 'Entonnoir de réservation : visiteurs à chaque étape, pertes, étape la plus pénalisante, origine des visiteurs.', 'schema' => $period,
             'run' => function (array $a) {
                 $d = self::days($a); $f = JourneyService::funnel($d);
                 return ['jours' => $d, 'entonnoir' => array_map(fn($r) => ['etape' => $r['label'], 'visiteurs' => $r['n'], 'part_du_depart_pct' => $r['of_start'], 'perdus_depuis_etape_precedente' => $r['lost']], $f),
                     'plus_forte_perte' => ($l = JourneyService::biggestLoss($f)) ? ['etape' => $l['label'], 'perdus' => $l['lost']] : null, 'origine' => JourneyService::bySource($d)];
             }],
            ['name' => 'canaux_acquisition', 'title' => 'Canaux d\'acquisition', 'description' => 'Réservations et chiffre d\'affaires par canal d\'acquisition (Facebook, Google, bouche-à-oreille…), sur une période.', 'schema' => $period,
             'run' => function (array $a) use ($cid) {
                 $d = self::days($a, 90); $from = date('Y-m-d', strtotime("-$d days"));
                 $rows = DB::all("SELECT COALESCE(c.name, 'Sans canal') canal, COUNT(*) n, COALESCE(SUM(CASE WHEN b.status = 'completed' THEN b.total ELSE 0 END),0) ca
                    FROM bookings b LEFT JOIN acquisition_channels c ON c.id = b.channel_id WHERE b.company_id = ? AND b.status <> 'cancelled' AND b.scheduled_date >= ? GROUP BY canal ORDER BY n DESC", [$cid, $from]);
                 return ['jours' => $d, 'canaux' => array_map(fn($r) => ['canal' => $r['canal'], 'reservations' => (int) $r['n'], 'chiffre_affaires_termine_fcfa' => (int) $r['ca']], $rows)];
             }],
            ['name' => 'abonnements', 'title' => 'Abonnements', 'description' => 'Offres d\'abonnement et nombre d\'abonnés par statut (requested, active, paused, cancelled). Sans coordonnées.', 'schema' => $none,
             'run' => function () use ($cid) {
                 return ['par_statut' => array_column(DB::all('SELECT status, COUNT(*) n FROM subscriptions WHERE company_id = ? GROUP BY status', [$cid]), 'n', 'status'),
                     'offres' => array_map(fn($p) => ['nom' => $p['name'], 'public' => $p['audience'], 'rythme' => $p['frequency'], 'remise_pct' => (int) $p['discount_percent'], 'active' => (bool) $p['active']],
                         DB::all('SELECT name, audience, frequency, discount_percent, active FROM subscription_plans WHERE company_id = ? AND deleted_at IS NULL ORDER BY sort', [$cid]))];
             }],
            ['name' => 'referencement_et_suivi', 'title' => 'Référencement et suivi publicitaire', 'description' => 'État du référencement (Google, Bing), de Google Analytics, du pixel Meta et de YouTube.', 'schema' => $none,
             'run' => fn() => ['adresse_du_site' => SeoService::origin(), 'controles' => array_map(fn($c) => ['controle' => $c[0], 'ok' => $c[1], 'detail' => $c[2]], SeoService::checklist()),
                 'pixel_meta' => TrackingService::metaPixel() !== null, 'google_analytics' => TrackingService::google()['ga4'] !== null],
            ],
        ];
    }
}
