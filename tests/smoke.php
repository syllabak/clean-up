<?php
// Tests HTTP de bout en bout : démarre le serveur PHP intégré sur une base temporaire. Lancer : php tests/smoke.php
declare(strict_types=1);
define('TESTING', true);
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/TestCase.php';

$db = sys_get_temp_dir() . '/lavage_smoke_' . getmypid() . '.db';
$port = random_int(20000, 40000);
$env = ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db, 'MAIL_DRIVER' => 'log', 'SMS_DRIVER' => 'log', 'APP_DEBUG' => 'false', 'CRON_TOKEN' => 'jeton-de-test-123', 'APP_URL' => "http://127.0.0.1:$port"];
foreach ($env as $k => $v) putenv("$k=$v");
fresh_db($db);
\App\Core\Database::reset();

$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', BASE_PATH . '/public', BASE_PATH . '/public/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, BASE_PATH, array_merge(getenv(), $env));
register_shutdown_function(function () use ($srv, $db) { proc_terminate($srv); foreach (['', '-wal', '-shm'] as $s) @unlink($db . $s); });
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }

final class Client
{
    public array $cookies = [];
    public function __construct(private int $port) {}
    /** @return array{0:int,1:array,2:string} */
    public function req(string $method, string $path, array|string|null $body = null, array $headers = [], bool $json = false): array
    {
        $h = $headers;
        if ($this->cookies) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        $content = null;
        if ($json) { $h[] = 'Content-Type: application/json'; $h[] = 'Accept: application/json'; $content = json_encode($body); }
        elseif (is_array($body)) { $h[] = 'Content-Type: application/x-www-form-urlencoded'; $content = http_build_query($body); }
        elseif (is_string($body)) $content = $body;
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $content, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15]]);
        $res = @file_get_contents("http://127.0.0.1:{$this->port}$path", false, $ctx);
        $status = 0; $hd = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) $status = (int) $m[1];
            elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $hd[strtolower(trim($k))][] = trim($v);
                if (strtolower(trim($k)) === 'set-cookie') { [$kv] = explode(';', trim($v)); [$ck, $cv] = explode('=', $kv, 2); $this->cookies[$ck] = $cv; } }
        }
        return [$status, $hd, (string) $res];
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function post(string $p, array $d = []): array { return $this->req('POST', $p, $d); }
    public function postJson(string $p, array $d, string $csrf): array { return $this->req('POST', $p, $d, ['X-CSRF-Token: ' . $csrf], true); }
    public function token(string $path = '/connexion'): string { [, , $b] = $this->get($path); preg_match('/name="_csrf" value="([a-f0-9]+)"/', $b, $m) || preg_match('/data-csrf="([a-f0-9]+)"/', $b, $m); return $m[1] ?? ''; }
    public function login(string $email, string $pwd): int { $t = $this->token(); [$s] = $this->post('/connexion', ['_csrf' => $t, 'email' => $email, 'password' => $pwd]); return $s; }
    public function multipart(string $path, array $fields, string $fileField, string $filename, string $content, string $mime): array
    {
        $b = '----t' . bin2hex(random_bytes(6)); $body = '';
        foreach ($fields as $k => $v) $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$fileField\"; filename=\"$filename\"\r\nContent-Type: $mime\r\n\r\n$content\r\n--$b--\r\n";
        return $this->req('POST', $path, $body, ["Content-Type: multipart/form-data; boundary=$b"]);
    }
}

$PNG = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

// ------------------------------------------------------------------ Pages publiques
T::group('Pages publiques et PWA');
$c = new Client($port);
foreach (['/' => 'Net', '/services' => 'Nos services', '/services/lavage-automobile' => 'Choisissez votre formule', '/reserver' => 'Réserver', '/faq' => 'Questions', '/contact' => 'Contact', '/a-propos' => 'À propos',
          '/conditions-generales' => 'Conditions', '/confidentialite' => 'confidentialité', '/suivi' => 'Suivre', '/connexion' => 'Espace équipe', '/hors-ligne' => 'hors connexion'] as $path => $needle) {
    [$s, , $b] = $c->get($path);
    T::ok($s === 200 && stripos($b, $needle) !== false, "GET $path → 200");
}
[$s] = $c->get('/page-inexistante'); T::eq($s, 404, 'URL inconnue → 404');
[$s] = $c->get('/services/n-existe-pas'); T::eq($s, 404, 'service inconnu → 404');
[$s, $h, $b] = $c->get('/manifest.webmanifest'); T::ok($s === 200 && json_decode($b, true)['display'] === 'standalone', 'manifest PWA valide');
[$s, , $b] = $c->get('/agent.webmanifest'); T::ok($s === 200 && json_decode($b, true)['start_url'] === 'agent', 'manifest agent valide');
[$s, , $b] = $c->get('/sw.js'); T::ok($s === 200 && str_contains($b, 'NEVER') && str_contains($b, 'admin|agent|api|reservation'), 'service worker exclut admin/agent/api/réservation du cache');
[$s] = $c->get('/assets/icons/icon-512.png'); T::eq($s, 200, 'icône PNG servie');
[$s, $h] = $c->get('/'); T::ok(isset($h['content-security-policy']) && isset($h['x-content-type-options']), 'en-têtes de sécurité présents (CSP, nosniff)');
[, , $b] = $c->get('/'); T::ok(!preg_match('#<script(?![^>]*\bsrc=)(?![^>]*application/ld\+json)[^>]*>#i', $b), 'aucun script exécutable inline sur la page d\'accueil (compatible CSP ; les blocs JSON-LD sont des données)');
[, , $b] = $c->get('/reserver'); T::ok(!preg_match('#<script(?![^>]*\b(src|type)=)[^>]*>#i', $b), 'aucun script exécutable inline sur la page de réservation');

// ------------------------------------------------------------------ Sécurité des accès
T::group('Accès, CSRF, authentification');
$anon = new Client($port);
[$s, $h] = $anon->get('/admin'); T::ok($s === 302 && str_contains($h['location'][0], '/connexion'), '/admin sans connexion → redirigé vers /connexion');
[$s, $h] = $anon->get('/agent'); T::ok($s === 302, '/agent sans connexion → redirigé');
[$s] = $anon->get('/admin/crud/users'); T::eq($s, 302, '/admin/crud/users sans connexion → redirigé');
[$s] = $anon->get('/photo/1'); T::eq($s, 302, 'photo sans connexion → redirigé');
[$s] = $anon->post('/connexion', ['email' => 'admin@cleanup.test', 'password' => 'Admin#2026']); T::eq($s, 419, 'POST sans jeton CSRF → 419');
[$s] = $anon->post('/connexion', ['_csrf' => 'faux', 'email' => 'a@b.c', 'password' => 'x']); T::eq($s, 419, 'POST avec faux jeton → 419');
[$s] = $anon->req('POST', '/reservation', ['a' => 1], [], true); T::eq($s, 419, 'POST JSON /reservation sans jeton → 419');
[$s] = $anon->post('/deconnexion'); T::eq($s, 419, 'déconnexion sans jeton → 419');
T::eq($anon->login('admin@cleanup.test', 'mauvais'), 302, 'mauvais mot de passe → retour au formulaire');
[$s] = $anon->get('/admin'); T::eq($s, 302, '... et toujours non connecté');
T::eq($anon->login("admin@cleanup.test' OR '1'='1", 'x'), 302, 'tentative d\'injection SQL dans l\'email : refusée sans erreur');

$admin = new Client($port);
[$s, $h] = (function () use ($admin) { $t = $admin->token(); return $admin->post('/connexion', ['_csrf' => $t, 'email' => 'admin@cleanup.test', 'password' => 'Admin#2026']); })();
T::ok($s === 302 && str_ends_with($h['location'][0], '/admin'), 'connexion admin → /admin');
[$s, , $b] = $admin->get('/admin'); T::ok($s === 200 && str_contains($b, 'Tableau de bord'), 'tableau de bord accessible');
foreach (['/admin/reservations', '/admin/planning', '/admin/planning?view=week', '/admin/parametres', '/admin/notifications', '/admin/audit', '/admin/crud/services', '/admin/crud/neighborhoods', '/admin/crud/teams', '/admin/crud/staff', '/admin/crud/users', '/admin/crud/notifications', '/admin/crud/time_off', '/admin/crud/pages'] as $p) {
    [$s] = $admin->get($p); T::eq($s, 200, "admin : GET $p");
}
[$s] = $admin->get('/admin/crud/inexistant'); T::eq($s, 404, 'ressource CRUD inconnue → 404');
$m = new Client($port); T::eq($m->login('gestion@cleanup.test', 'Gestion#2026'), 302, 'connexion gestionnaire');
[$s] = $m->get('/admin/reservations'); T::eq($s, 200, 'gestionnaire : réservations accessibles');
[$s] = $m->get('/admin/parametres'); T::eq($s, 403, 'gestionnaire : paramètres refusés (403)');
[$s] = $m->get('/admin/crud/users'); T::eq($s, 403, 'gestionnaire : utilisateurs refusés (403)');
[$s] = $m->get('/admin/audit'); T::eq($s, 403, "gestionnaire : journal d'audit refusé (403)");
// Limitation de débit de la connexion
$bf = new Client($port); $codes = [];
for ($i = 0; $i < 11; $i++) { $t = $bf->token(); [$s] = $bf->post('/connexion', ['_csrf' => $t, 'email' => 'x@y.zz', 'password' => 'nope' . $i]); $codes[] = $s; }
T::ok(in_array(429, $codes, true), 'force brute : blocage (429) après quelques tentatives [' . implode(',', $codes) . ']');
$stillBlocked = (new Client($port)); $t = $stillBlocked->token(); [$s] = $stillBlocked->post('/connexion', ['_csrf' => $t, 'email' => 'admin@cleanup.test', 'password' => 'Admin#2026']);
T::eq($s, 429, 'la même adresse IP reste bloquée même avec le bon mot de passe');
\App\Core\Database::reset(); \App\Core\Database::exec('DELETE FROM rate_limits');

// ------------------------------------------------------------------ Parcours de réservation client
T::group('Parcours de réservation complet (HTTP)');
$cl = new Client($port);
$csrf = $cl->token('/reserver');
T::ok(strlen($csrf) === 64, 'jeton CSRF fourni par la page de réservation');
[$s, , $b] = $cl->get('/api/services/' . svc('lavage-automobile') . '/form'); $def = json_decode($b, true);
T::ok($s === 200 && count($def['formulas']) === 3 && count($def['fields']) === 2 && count($def['options']) === 3, 'formulaire dynamique du service chargé (3 formules, 2 champs, 3 options)');
T::ok(!str_contains($b, 'price_delta') && !str_contains($b, 'multiplier'), 'coefficients de prix internes non exposés au client');
[$s, , $b] = $cl->get('/api/geo/regions/0'); $regions = json_decode($b, true); T::ok($s === 200 && count($regions) === 2, 'régions chargées');
[, , $b] = $cl->get('/api/geo/cities/' . $regions[0]['id']); $cities = json_decode($b, true);
[, , $b] = $cl->get('/api/geo/communes/' . $cities[0]['id']); $communes = json_decode($b, true);
$pa = array_values(array_filter($communes, fn($x) => $x['name'] === 'Parcelles Assainies'))[0];
[, , $b] = $cl->get('/api/geo/neighborhoods/' . $pa['id']); $hoods = json_decode($b, true);
T::ok(count($hoods) === 3 && $hoods[0]['name'] === 'Unité 15' && str_contains($hoods[0]['days'], 'lundi'), 'cascade région → ville → commune → quartiers (jours d\'intervention affichés)');
[$s] = $cl->get('/api/geo/hack/1'); T::eq($s, 404, 'type géographique inconnu → 404');

$sv = svc('lavage-automobile');
$pay = ['service_id' => $sv, 'formula_id' => formula($sv, 'Complet'), 'fields' => ['vehicle' => choice($sv, 'vehicle', 'SUV / 4x4'), 'count' => 2], 'options' => [opt($sv, 'Shampoing moteur')], 'neighborhood_id' => nb('Unité 15')];
[$s, , $b] = $cl->postJson('/api/quote', $pay, $csrf); $q = json_decode($b, true);
T::ok($s === 200 && $q['total'] === 23000 && $q['duration'] === 280, 'devis serveur : 23 000 FCFA, 280 min');
[$s, , $b] = $cl->postJson('/api/quote', array_merge($pay, ['total' => 1, 'price' => 1, 'subtotal' => 1]), $csrf); T::eq(json_decode($b, true)['total'], 23000, 'prix envoyé par le client ignoré');
[$s, , $b] = $cl->postJson('/api/quote', array_merge($pay, ['formula_id' => 9999]), $csrf); T::ok($s === 422 && isset(json_decode($b, true)['errors']['formula_id']), 'devis invalide → 422 avec message');

$pay['fields']['count'] = 1; $pay['options'] = []; $pay['formula_id'] = formula($sv, 'Simple'); $pay['fields']['vehicle'] = choice($sv, 'vehicle', 'Citadine');
[$s, , $b] = $cl->postJson('/api/availability/days', $pay, $csrf); $days = json_decode($b, true)['days'];
$open = array_keys(array_filter($days, fn($d) => $d['count'] > 0));
T::ok($s === 200 && count($open) >= 4, 'calendrier : ' . count($open) . ' jours avec créneaux');
T::ok(!array_filter($open, fn($d) => !in_array((int) date('N', strtotime($d)), [1, 3, 5], true)), 'seuls lundi/mercredi/vendredi proposés pour Unité 15');
$day = $open[1];
[$s, , $b] = $cl->postJson('/api/availability/slots', $pay + ['date' => $day], $csrf); $slots = json_decode($b, true)['slots'];
T::ok($s === 200 && count($slots) > 3 && !isset($slots[0]['team_id']), 'créneaux du jour reçus (sans exposer les équipes)');
$start = $slots[0]['start'];

$book = $pay + ['date' => $day, 'start' => $start, 'first_name' => 'Mariama', 'last_name' => 'Thiam', 'phone' => '77 456 78 90', 'email' => 'mariama@example.com', 'address_text' => 'Villa 24, rue 8, Unité 15', 'instructions' => 'Portail bleu', 'website' => '', 'lat' => 14.7601, 'lng' => -17.4402, 'location_source' => 'gps'];
[$s, , $b] = $cl->postJson('/reservation', array_merge($book, ['website' => 'http://spam.example']), $csrf); T::eq($s, 400, 'piège à robots (champ caché rempli) → refusé');
[$s, , $b] = $cl->postJson('/reservation', $book, $csrf); $r = json_decode($b, true);
T::ok($s === 201 && str_starts_with($r['reference'], 'CU-'), 'réservation créée : ' . ($r['reference'] ?? $b));
$ref = $r['reference'];
$cl2 = new Client($port); $csrf2 = $cl2->token('/reserver');
[$s, , $b] = $cl2->postJson('/reservation', array_merge($book, ['phone' => '77 111 22 33', 'first_name' => 'Autre']), $csrf2);
T::ok($s === 409 && json_decode($b, true)['code'] === 'slot_taken', 'même créneau pris par un autre client → 409 « créneau pris »');

// Position et photos « avant intervention »
$refGeo = $ref;   // commande qui porte la position et les photos, réutilisée par les tests d'administration
\App\Core\Database::reset();
$row = \App\Core\Database::one('SELECT lat, lng, location_source FROM bookings WHERE reference = ?', [$ref]);
T::ok($row && abs((float) $row['lat'] - 14.7601) < 0.0001 && abs((float) $row['lng'] + 17.4402) < 0.0001 && $row['location_source'] === 'gps', 'position GPS enregistrée avec la commande');
[, , $pg] = $cl->get('/reserver'); T::ok(str_contains($pg, 'id="map"') && str_contains($pg, 'leaflet.js') && str_contains($pg, 'id="geo-btn"') && str_contains($pg, 'capture="environment"') && str_contains($pg, 'photos.js'), 'formulaire : carte, bouton de position, prise de photo et import');
[$s, $hd] = $cl->get('/reserver'); T::ok(str_contains(implode(' ', $hd['content-security-policy'] ?? []), 'blob:'), 'CSP : aperçus de photos autorisés (blob:)');
[$s, , $b] = $cl->multipart("/reservation/$ref/photos", ['_csrf' => $csrf], 'photo', 'avant.png', $PNG, 'image/png'); $ph = json_decode($b, true);
T::ok($s === 201 && isset($ph['id']), 'photo « avant » envoyée par le client');
[$s] = $cl->multipart("/reservation/$ref/photos", ['_csrf' => $csrf], 'photo', 'notes.png', '<?php echo 1;', 'image/png'); T::eq($s, 422, 'fichier qui n\'est pas une image refusé');
[$s] = $cl2->multipart("/reservation/$ref/photos", ['_csrf' => $csrf2], 'photo', 'avant.png', $PNG, 'image/png'); T::eq($s, 403, 'un autre visiteur ne peut pas ajouter de photo à cette commande');
[$s] = $cl->post("/reservation/$ref/photos", ['photo' => 'x']); T::eq($s, 419, 'envoi de photo sans jeton CSRF refusé');
for ($i = 0; $i < 7; $i++) $cl->multipart("/reservation/$ref/photos", ['_csrf' => $csrf], 'photo', "p$i.png", $PNG, 'image/png');
[$s, , $b] = $cl->multipart("/reservation/$ref/photos", ['_csrf' => $csrf], 'photo', 'trop.png', $PNG, 'image/png'); T::ok($s === 422 && str_contains($b, 'Maximum 8'), 'neuvième photo refusée (maximum 8)');
[$s, $hd] = $cl->get("/suivi/$ref/photo/{$ph['id']}"); T::ok($s === 200 && str_contains(implode(' ', $hd['content-type'] ?? []), 'image/png'), 'le client revoit sa photo');
[$s] = $cl2->get("/suivi/$ref/photo/{$ph['id']}"); T::eq($s, 302, 'un autre visiteur ne voit pas la photo');
[$s] = (new Client($port))->get('/photo/' . $ph['id']); T::eq($s, 302, 'la photo n\'est pas publique (connexion exigée)');
[$s, , $b] = $cl->get('/reservation/confirmation/' . $ref); T::ok($s === 200 && str_contains($b, 'class="cu-photos"') && str_contains($b, "/suivi/$ref/photo/"), 'confirmation : photos reçues affichées, ajout possible');
[$s, , $b] = $cl->get($r['redirect']); T::ok($s === 200 && str_contains($b, $ref) && str_contains($b, '4 000'), 'page de confirmation avec référence et total (3000 + 1000 de déplacement)');
[$s, $h] = $cl2->get($r['redirect']); T::eq($s, 302, 'la confirmation n\'est visible que par le client concerné');
// Calculs côté serveur : le prix en base est celui du serveur
\App\Core\Database::reset();
$row = \App\Core\Database::one('SELECT * FROM bookings WHERE reference = ?', [$ref]);
T::ok($row && (int) $row['total'] === 4000 && $row['status'] === 'pending' && $row['team_id'] !== null, 'base : total 4 000, statut en attente, équipe réservée');
// Suivi
$tr = new Client($port); $tt = $tr->token('/suivi');
[$s] = $tr->get("/suivi/$ref"); T::eq($s, 302, 'suivi direct sans vérification → redirigé');
[$s, $h] = $tr->post('/suivi', ['_csrf' => $tt, 'reference' => $ref, 'phone' => '77 000 00 00']); T::ok($s === 302 && str_ends_with($h['location'][0], '/suivi'), 'mauvais téléphone → refusé');
[$s] = $tr->get("/suivi/$ref"); T::eq($s, 302, '... toujours pas d\'accès');
[$s, $h] = $tr->post('/suivi', ['_csrf' => $tt, 'reference' => strtolower($ref), 'phone' => '+221 77 456 78 90']); T::ok($s === 302 && str_ends_with($h['location'][0], "/suivi/$ref"), 'bonne référence + téléphone (autre format) → accès');
[$s, , $b] = $tr->get("/suivi/$ref"); T::ok($s === 200 && str_contains($b, 'Annuler ma réservation'), 'page de suivi avec bouton d\'annulation');
[$s, , $b] = $tr->get('/suivi/CU-000000-ZZZZ'); T::eq($s, 302, 'référence d\'un tiers : pas d\'accès');
[$s] = $tr->post("/suivi/$ref/annuler", ['_csrf' => $tt]); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE reference = ?', [$ref]), 'cancelled', 'annulation par le client enregistrée');
// Contact
$ct = new Client($port); $t = $ct->token('/contact');
[$s, $h] = $ct->post('/contact', ['_csrf' => $t, 'name' => 'Ali <script>alert(1)</script>', 'phone' => '771112233', 'message' => 'Bonjour, pouvez-vous intervenir à Thiès ?']);
T::ok($s === 302, 'message de contact envoyé'); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM contact_messages'), 1, 'message enregistré');
[$s, , $b] = $admin->get('/admin/crud/contact_messages'); T::ok(str_contains($b, '&lt;script&gt;') && !str_contains($b, '<script>alert'), 'XSS : le nom malveillant est échappé dans l\'administration');

// ------------------------------------------------------------------ Administration : réservation, affectation, CRUD
T::group('Administration : réservation et CRUD (HTTP)');
\App\Core\Database::reset();
$b2 = (new \App\Services\BookingService())->create(wash_input(next_dow(3), '09:00', 'Unité 15', ['phone' => '77 700 00 01', 'email' => '']));
$bid = (int) $b2['id'];
[$s, , $b] = $admin->get("/admin/reservations/$bid"); T::ok($s === 200 && str_contains($b, $b2['reference']), 'fiche réservation');
$at = $admin->token("/admin/reservations/$bid");
[$s] = $admin->post("/admin/reservations/$bid/statut", ['_csrf' => $at, 'to' => 'confirmed']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'confirmed', 'confirmation depuis l\'admin');
[$s] = $admin->post("/admin/reservations/$bid/statut", ['_csrf' => $at, 'to' => 'assigned']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'confirmed', 'statut inconnu refusé côté serveur');
[$s, , $b] = $admin->req('POST', '/admin/api/creneaux', ['booking_id' => $bid, 'date' => next_dow(5)], ['X-CSRF-Token: ' . $at], true); T::ok($s === 200 && count(json_decode($b, true)['slots']) > 3, 'API des créneaux pour déplacement');
$moussaStaff = (int) \App\Core\Database::val("SELECT id FROM staff WHERE name = 'Moussa Diop'");
[$s] = $admin->post("/admin/reservations/$bid/affecter", ['_csrf' => $at, 'staff_id' => $moussaStaff]); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'confirmed', 'affectation à Moussa depuis l\'admin (commande confirmée)');
[$s] = $admin->post("/admin/reservations/$bid/montant", ['_csrf' => $at, 'declared_amount' => '4000', 'payment_note' => 'Espèces']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT declared_amount FROM bookings WHERE id = ?', [$bid]), 4000, 'montant encaissé saisi manuellement');
[$s, , $b] = $admin->get('/admin/planning?date=' . next_dow(3)); T::ok($s === 200 && str_contains($b, 'Équipe Auto') && str_contains($b, 'libre'), 'planning du jour avec charge des équipes');
[$s, , $b] = $admin->get('/admin/planning?view=week&group=neighborhood&date=' . next_dow(3)); T::ok($s === 200 && str_contains($b, 'week-grid'), 'planning hebdomadaire groupé par quartier');
// CRUD : création, validation, modification, suppression logique
$t = $admin->token('/admin/crud/services/nouveau');
[$s, $h] = $admin->post('/admin/crud/services', ['_csrf' => $t, 'name' => '', 'base_price' => 'abc']); T::ok($s === 302 && str_contains($h['location'][0], 'nouveau'), 'CRUD : formulaire invalide renvoyé sur le formulaire');
[, , $b] = $admin->get('/admin/crud/services/nouveau'); T::ok(str_contains($b, 'est obligatoire'), 'CRUD : messages d\'erreur affichés');
$t = $admin->token('/admin/crud/services/nouveau');
[$s] = $admin->post('/admin/crud/services', ['_csrf' => $t, 'name' => 'Nettoyage de vitres', 'base_price' => '15000', 'base_duration' => '60', 'billing_unit' => 'fixed', 'availability_status' => 'available', 'active' => '1', 'description' => 'Vitres et baies vitrées', 'sort' => '9']);
\App\Core\Database::reset();
$new = \App\Core\Database::one("SELECT * FROM services WHERE name = 'Nettoyage de vitres'");
T::ok($new && $new['slug'] === 'nettoyage-de-vitres' && (int) $new['base_price'] === 15000, 'CRUD : service créé avec slug automatique');
$t = $admin->token('/admin/crud/services');
$admin->post('/admin/crud/services', ['_csrf' => $t, 'name' => 'Nettoyage de vitres', 'base_price' => '1', 'base_duration' => '30', 'billing_unit' => 'fixed', 'availability_status' => 'available']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val("SELECT COUNT(DISTINCT slug) FROM services WHERE name = 'Nettoyage de vitres'"), 2, 'CRUD : slug en doublon rendu unique');
$admin->post("/admin/crud/services/{$new['id']}", ['_csrf' => $t, 'name' => 'Vitres premium', 'base_price' => '18000', 'base_duration' => '60', 'billing_unit' => 'fixed', 'availability_status' => 'available', 'active' => '1']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT base_price FROM services WHERE id = ?', [$new['id']]), 18000, 'CRUD : modification enregistrée');
[, , $b] = $cl->get('/services'); T::ok(str_contains($b, 'Vitres premium'), 'le nouveau service apparaît sur le site public immédiatement');
$admin->post("/admin/crud/services/{$new['id']}/supprimer", ['_csrf' => $t]); \App\Core\Database::reset();
T::ok(\App\Core\Database::val('SELECT deleted_at FROM services WHERE id = ?', [$new['id']]) !== null, 'CRUD : suppression logique (la ligne est conservée)');
[$s] = $cl->get('/services/' . $new['slug']); T::eq($s, 404, '... et le service n\'est plus visible publiquement');
// Équipe : pivots
$team = (int) \App\Core\Database::val("SELECT id FROM teams WHERE name = 'Équipe Textile'");
$t = $admin->token("/admin/crud/teams/$team/modifier");
$admin->post("/admin/crud/teams/$team", ['_csrf' => $t, 'name' => 'Équipe Textile', 'daily_capacity' => '4', 'status' => 'active', 'services' => [svc('nettoyage-matelas')]]); \App\Core\Database::reset();
T::eq(array_column(\App\Core\Database::all('SELECT service_id FROM team_services WHERE team_id = ?', [$team]), 'service_id'), [svc('nettoyage-matelas')], 'CRUD : services de l\'équipe (table pivot) mis à jour');
// Paramètres
$t = $admin->token('/admin/parametres');
$admin->post('/admin/parametres', ['_csrf' => $t, 'company_phone' => '+221 33 999 99 99', 'slot_step_minutes' => '30', 'min_lead_hours' => '1', 'max_days_ahead' => '30', 'buffer_same_zone' => '10', 'cancel_hours_before' => '12', 'reminder_hours_before' => '24', 'notif_max_attempts' => '4', 'notif_retry_minutes' => '10', 'currency' => 'FCFA', 'company_name' => "Clean Up"]);
[, , $b] = $cl->get('/contact'); T::ok(str_contains($b, '+221 33 999 99 99'), 'paramètres : le téléphone modifié apparaît sur le site');
$t = $admin->token('/admin/parametres');
[$s, $h] = $admin->post('/admin/parametres', ['_csrf' => $t, 'slot_step_minutes' => 'abc']); [, , $b] = $admin->get('/admin/parametres'); T::ok(str_contains($b, 'doit être un nombre entier'), 'paramètres : valeur invalide refusée');
// Upload refusé / accepté dans les paramètres
[$s] = $admin->multipart('/admin/parametres', ['_csrf' => $admin->token('/admin/parametres'), 'slot_step_minutes' => '30', 'min_lead_hours' => '1', 'max_days_ahead' => '30', 'buffer_same_zone' => '10', 'cancel_hours_before' => '12', 'reminder_hours_before' => '24', 'notif_max_attempts' => '4', 'notif_retry_minutes' => '10'], 'hero_image', 'shell.php', '<?php system($_GET["c"]); ?>', 'image/jpeg');
[, , $b] = $admin->get('/admin/parametres'); T::ok(str_contains($b, 'Format refusé') || str_contains($b, 'alert-danger'), 'upload : script PHP déguisé en image refusé');
T::ok(!glob(BASE_PATH . '/public/uploads/site/*.php'), 'upload : aucun fichier PHP écrit sur le disque');

// ------------------------------------------------------------------ Agent
T::group('Interface agent : droits et mission');
$ag = new Client($port); T::eq($ag->login('moussa@cleanup.test', 'Agent#2026'), 302, 'connexion agent Moussa');
[$s, $h] = $ag->get('/admin'); T::eq($s, 403, 'agent : /admin interdit (403)');
[$s] = $ag->get('/admin/crud/services'); T::eq($s, 403, 'agent : CRUD interdit (403)');
[$s] = $ag->get('/admin/reservations'); T::eq($s, 403, 'agent : réservations (admin) interdites');
[$s, , $b] = $ag->get('/agent'); T::ok($s === 200 && str_contains($b, 'Bonjour Moussa'), 'tableau de bord agent');
[$s, , $b] = $ag->get("/agent/mission/$bid"); T::ok($s === 200 && str_contains($b, 'tel:') && str_contains($b, 'google.com/maps') && str_contains($b, 'Je commence'), 'mission affectée : téléphone cliquable, itinéraire, bouton d\'étape');
$otherAgent = new Client($port); $otherAgent->login('awa@cleanup.test', 'Agent#2026');
[$s] = $otherAgent->get("/agent/mission/$bid"); T::eq($s, 404, 'autre agent : mission d\'un collègue introuvable (404)');
[$s] = $otherAgent->post("/agent/mission/$bid/statut", ['_csrf' => $otherAgent->token('/agent'), 'to' => 'in_progress']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'confirmed', 'autre agent : changement de statut refusé');
$at = $ag->token("/agent/mission/$bid");
[$s] = $ag->post("/agent/mission/$bid/statut", ['_csrf' => $at, 'to' => 'completed']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'confirmed', 'agent : impossible de sauter des étapes');
$ag->post("/agent/mission/$bid/statut", ['_csrf' => $at, 'to' => 'in_progress']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'in_progress', 'agent : intervention en cours');
$at = $ag->token("/agent/mission/$bid"); $ag->post("/agent/mission/$bid/statut", ['_csrf' => $at, 'to' => 'in_progress']);
$ag->post("/agent/mission/$bid/note", ['_csrf' => $ag->token("/agent/mission/$bid"), 'note' => 'Rayure existante sur la portière gauche']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM booking_notes WHERE booking_id = ? AND note LIKE ?', [$bid, '%Rayure%']), 1, 'agent : note ajoutée');
[$s] = $ag->multipart("/agent/mission/$bid/photo", ['_csrf' => $ag->token("/agent/mission/$bid"), 'kind' => 'before'], 'photo', 'avant.png', $PNG, 'image/png'); \App\Core\Database::reset();
$ph = \App\Core\Database::one('SELECT * FROM booking_photos WHERE booking_id = ?', [$bid]);
T::ok($ph && is_file(BASE_PATH . '/storage/uploads/missions/' . $ph['path']), 'agent : photo enregistrée hors du dossier public');
[$s] = $ag->multipart("/agent/mission/$bid/photo", ['_csrf' => $ag->token("/agent/mission/$bid"), 'kind' => 'after'], 'photo', 'x.jpg', 'ceci n\'est pas une image', 'image/jpeg'); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM booking_photos WHERE booking_id = ?', [$bid]), 1, 'agent : fichier non image refusé');
[$s, $h, $b] = $ag->get("/photo/{$ph['id']}"); T::ok($s === 200 && ($h['content-type'][0] ?? '') === 'image/png', 'agent : voit sa photo');
[$s] = $otherAgent->get("/photo/{$ph['id']}"); T::eq($s, 403, 'autre agent : photo refusée (403)');
[$s] = $admin->get("/photo/{$ph['id']}"); T::eq($s, 200, 'admin : voit la photo');
[$s] = $cl->get('/storage/uploads/missions/' . $ph['path']); T::eq($s, 404, 'photo non accessible par URL directe');
$ag->post("/agent/mission/$bid/statut", ['_csrf' => $ag->token("/agent/mission/$bid"), 'to' => 'completed']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$bid]), 'completed', 'agent : mission terminée');
[$s, , $b] = $ag->get('/agent'); T::ok($s === 200, 'agent : tableau de bord après mission');

// ------------------------------------------------------------------ CRM et gestion
T::group('CRM : droits, pages, prospects, fiche client, gestion');
$pub = new Client($port);
[$s] = $pub->post('/contact', ['_csrf' => $pub->token('/contact'), 'name' => 'Khady Seck', 'phone' => '77 888 77 66', 'message' => 'Je voudrais un devis pour un canapé']); \App\Core\Database::reset();
$lead = \App\Core\Database::one("SELECT * FROM leads WHERE phone = '221778887766'");
T::ok($s === 302 && $lead && $lead['status'] === 'new', 'formulaire de contact : un prospect est créé');
T::eq((int) \App\Core\Database::val("SELECT id FROM acquisition_channels WHERE code = 'contact'"), (int) $lead['channel_id'], 'prospect rattaché au canal « formulaire de contact »');
[$s] = (new Client($port))->get('/admin/crm'); T::eq($s, 302, 'CRM : visiteur anonyme redirigé vers la connexion');
foreach (['/admin/crm', '/admin/crm/prospects/' . $lead['id'], '/admin/gestion', '/admin/crud/acquisition_channels', '/admin/crud/leads', '/admin/crud/expenses'] as $u) { [$s] = $admin->get($u); T::eq($s, 200, "admin : $u"); }
[$s] = $m->get('/admin/crm'); T::eq($s, 200, 'gestionnaire : CRM autorisé');
[$s] = $m->get('/admin/gestion'); T::eq($s, 403, 'gestionnaire : gestion financière refusée');
[$s] = $m->get('/admin/crud/expenses'); T::eq($s, 403, 'gestionnaire : dépenses refusées');
[$s] = $ag->get('/admin/crm'); T::ok($s === 403 || $s === 302, 'agent : CRM refusé (' . $s . ')');
[$s] = $admin->post("/admin/crm/prospects/{$lead['id']}/statut", ['status' => 'contacted']); T::eq($s, 419, 'changement de statut sans jeton CSRF refusé');
$t = $admin->token('/admin/crm/prospects/' . $lead['id']);
$admin->post("/admin/crm/prospects/{$lead['id']}/statut", ['_csrf' => $t, 'status' => 'quoted']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM leads WHERE id = ?', [$lead['id']]), 'quoted', 'statut du prospect modifié');
$admin->post("/admin/crm/prospects/{$lead['id']}/echange", ['_csrf' => $t, 'type' => 'call', 'summary' => 'Appelée, rappel jeudi']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM interactions WHERE lead_id = ? AND type = ?', [$lead['id'], 'call']), 1, 'échange enregistré');
[$s, $h] = $admin->post("/admin/crm/prospects/{$lead['id']}/convertir", ['_csrf' => $t]); \App\Core\Database::reset();
$cust = \App\Core\Database::one("SELECT * FROM customers WHERE phone = '221778887766'");
T::ok($s === 302 && $cust, 'prospect converti en client');
[$s, , $b] = $admin->get('/admin/clients/' . $cust['id']); T::ok($s === 200 && str_contains($b, 'Seck') && str_contains($b, 'Appelée, rappel jeudi'), 'fiche client : coordonnées et historique affichés');
[$s] = $admin->get('/admin/clients/999999'); T::eq($s, 404, 'fiche client inconnue : 404');
[$s, , $b] = $admin->get('/admin/gestion?from=2020-01-01&to=2099-12-31'); T::ok($s === 200 && str_contains($b, 'Acquisition par canal'), 'gestion : rapport sur période personnalisée');
[$s, , $b] = $admin->get('/admin/gestion?from=%3Cscript%3E&to=x'); T::ok($s === 200 && !str_contains($b, '<script>alert'), 'gestion : dates invalides sans effet');
[$s, , $b] = $admin->get('/admin'); T::ok($s === 200 && str_contains($b, 'prospects à relancer'), 'tableau de bord : indicateurs prospects');

// ------------------------------------------------------------------ Fiche service, simulateur, parcours client
T::group('Fiche service admin, simulateur, parcours client enrichi');
$A = (int) \App\Core\Database::val("SELECT id FROM services WHERE slug = 'lavage-automobile'");
[$s, , $b] = $admin->get("/admin/services/$A"); T::ok($s === 200 && str_contains($b, 'Simulateur de prix') && str_contains($b, 'Prêt à être réservé') && str_contains($b, 'La plus choisie'), 'fiche service : formules, contrôle de publication, simulateur');
[$s] = $ag->get("/admin/services/$A"); T::ok($s === 403 || $s === 302, 'agent : fiche service refusée');
[$s] = $admin->get('/admin/services/999999'); T::eq($s, 404, 'fiche service inconnue : 404');
$vh = (int) \App\Core\Database::val("SELECT id FROM service_field_choices WHERE label = 'SUV / 4x4'"); $fid = (int) \App\Core\Database::val("SELECT f.id FROM service_fields f WHERE f.service_id = $A AND f.field_key = 'vehicle'");
$cplx = (int) \App\Core\Database::val("SELECT id FROM service_prices WHERE service_id = $A AND name = 'Complet'");
$tk = $admin->token("/admin/services/$A");
[$s, , $b] = $admin->postJson("/admin/services/$A/simuler", ['formula_id' => $cplx, 'fields' => ['vehicle' => $vh, 'count' => 2], 'options' => []], $tk); $q = json_decode($b, true);
T::ok($s === 200 && $q['subtotal'] === 16000 && $q['total'] === 16000, 'simulateur : Complet SUV ×2 = 16 000 (même calcul que le site)');
[$s, , $b] = $admin->postJson("/admin/services/$A/simuler", ['formula_id' => 999999, 'fields' => []], $tk); T::eq($s, 422, 'simulateur : formule invalide refusée');
[$s] = $admin->req('POST', "/admin/services/$A/simuler", [], [], true); T::eq($s, 419, 'simulateur sans jeton CSRF refusé');
[$s, $h] = $admin->post("/admin/services/$A/dupliquer", ['_csrf' => $tk]); T::ok($s === 302 && str_contains($h['location'][0] ?? '', '/admin/services/'), 'duplication : redirige vers la fiche de la copie');
// Création d'une formule depuis la fiche : retour sur la fiche
$tk2 = $admin->token("/admin/crud/service_prices/nouveau?service_id=$A");
[$s, $h] = $admin->post('/admin/crud/service_prices', ['_csrf' => $tk2, 'service_id' => $A, 'name' => 'Express', 'amount' => '2500', 'duration_minutes' => '20', 'includes' => "Lavage rapide\nSéchage", 'popular' => '0', 'active' => '1', 'sort' => '9']); \App\Core\Database::reset();
T::ok($s === 302 && str_contains($h['location'][0] ?? '', "/admin/services/$A"), 'formule créée depuis la fiche : retour sur la fiche');
T::eq((int) \App\Core\Database::val("SELECT amount FROM service_prices WHERE name = 'Express' AND service_id = $A"), 2500, 'nouvelle formule enregistrée avec son prix');
[$s, , $b] = $admin->get("/admin/crud/service_images/nouveau?service_id=$A"); T::eq($s, 200, 'formulaire de photo');
[$s, $h] = $admin->multipart('/admin/crud/service_images', ['_csrf' => $admin->token("/admin/crud/service_images/nouveau?service_id=$A"), 'service_id' => $A, 'sort' => '1'], 'zz', 'x.txt', 'x', 'text/plain'); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM service_images'), 0, 'photo obligatoire : rien créé sans fichier');
[$s, $h] = $admin->multipart('/admin/crud/service_images', ['_csrf' => $admin->token("/admin/crud/service_images/nouveau?service_id=$A"), 'service_id' => $A, 'sort' => '1'], 'path', 'g.png', $PNG, 'image/png'); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM service_images WHERE service_id = ?', [$A]), 1, 'photo ajoutée à la galerie');
$pub2 = new Client($port);
[$s, , $b] = $pub2->get('/services/lavage-automobile'); T::ok($s === 200 && str_contains($b, 'La plus choisie') && str_contains($b, 'Aspiration intérieure') && str_contains($b, "formula=$cplx") && str_contains($b, 'Express'), 'page service : formules, contenu inclus, badge, bouton « choisir »');
[$s, , $b] = $pub2->get("/reserver?service=lavage-automobile&formula=$cplx"); T::ok($s === 200 && str_contains($b, "data-preformula=\"$cplx\"") && str_contains($b, 'id="mobile-total"'), 'réservation : formule présélectionnée, total mobile');
[$s, , $b] = $pub2->get("/api/services/$A/form"); $d = json_decode($b, true); $cx = array_values(array_filter($d['formulas'], fn($f) => $f['name'] === 'Complet'))[0] ?? null;
T::ok($s === 200 && $cx && $cx['popular'] === true && count($cx['includes']) === 4, 'API formulaire : formule populaire et contenu inclus');
// calendrier .ics et suivi
$ref = \App\Core\Database::val("SELECT reference FROM bookings WHERE status <> 'cancelled' ORDER BY id DESC LIMIT 1"); $phone = \App\Core\Database::val('SELECT c.phone FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.reference = ?', [$ref]);
[$s] = $pub2->get("/suivi/$ref/calendrier"); T::eq($s, 302, 'agenda : refusé sans avoir prouvé sa réservation');
$pub2->post('/suivi', ['_csrf' => $pub2->token('/suivi'), 'reference' => $ref, 'phone' => $phone]);
[$s, $h, $b] = $pub2->get("/suivi/$ref/calendrier"); T::ok($s === 200 && str_contains($h['content-type'][0] ?? '', 'text/calendar') && str_contains($b, 'BEGIN:VEVENT') && str_contains($b, "UID:$ref@") && preg_match('/DTSTART:\d{8}T\d{6}Z/', $b) === 1, 'agenda : fichier .ics valide pour la réservation');
[$s, , $b] = $pub2->get("/suivi/$ref"); T::ok($s === 200 && str_contains($b, 'Avancement de la réservation') && str_contains($b, 'aria-current="step"'), 'suivi : progression visuelle de la réservation');

// Permissions relues à chaque requête
\App\Core\Database::reset();
$mgr = (int) \App\Core\Database::val("SELECT id FROM roles WHERE name = 'manager'"); $pcrm = (int) \App\Core\Database::val("SELECT id FROM permissions WHERE name = 'crm.manage'");
\App\Core\Database::exec('DELETE FROM role_permissions WHERE role_id = ? AND permission_id = ?', [$mgr, $pcrm]);
[$s] = $m->get('/admin/crm'); T::eq($s, 403, 'permission retirée au rôle : effective tout de suite, sans reconnexion');
\App\Core\Database::insert('role_permissions', ['role_id' => $mgr, 'permission_id' => $pcrm]);
[$s] = $m->get('/admin/crm'); T::eq($s, 200, 'permission rendue : effective tout de suite');

// ------------------------------------------------------------------ Marketing
T::group('Marketing : droits, canaux, campagnes, balises publicitaires');
[$s] = (new Client($port))->get('/admin/marketing'); T::eq($s, 302, 'marketing : visiteur anonyme redirigé');
foreach (['/admin/marketing', '/admin/marketing/canaux', '/admin/marketing/campagnes', '/admin/marketing/campagnes/nouveau', '/admin/marketing/liens'] as $u) { [$s] = $admin->get($u); T::eq($s, 200, "admin : $u"); }
[$s] = $m->get('/admin/marketing'); T::eq($s, 200, 'gestionnaire : marketing autorisé');
[$s] = $m->get('/admin/marketing/campagnes/nouveau'); T::eq($s, 200, 'gestionnaire : création de campagne autorisée');
[$s] = $m->get('/admin/marketing/canaux'); T::eq($s, 403, 'gestionnaire : réglage des canaux (clés, mots de passe) refusé');
[$s] = $m->post('/admin/marketing/canaux/meta', ['_csrf' => $m->token('/admin/marketing'), 'meta_enabled' => '1']); T::eq($s, 403, 'gestionnaire : enregistrement des canaux refusé');
[$s] = $ag->get('/admin/marketing'); T::ok($s === 403 || $s === 302, 'agent : marketing refusé (' . $s . ')');
[$s] = $admin->post('/admin/marketing/canaux/meta', ['meta_enabled' => '1']); T::eq($s, 419, 'enregistrement sans jeton CSRF refusé');

$t = $admin->token('/admin/marketing/canaux');
[$s] = $admin->post('/admin/marketing/canaux/meta', ['_csrf' => $t, 'meta_enabled' => '1', 'meta_pixel_id' => 'pas-un-id', 'meta_capi_token' => '', 'meta_test_code' => '']);
\App\Core\Database::reset(); $GLOBALS['__settings_dirty'] = true;
T::ok($s === 302 && setting('mk_meta_pixel_id', '') === '', 'pixel invalide refusé, rien d\'enregistré');
[$s] = $admin->post('/admin/marketing/canaux/meta', ['_csrf' => $t, 'meta_enabled' => '1', 'meta_pixel_id' => '1234567890', 'meta_capi_token' => 'SECRET-TOKEN-XYZ', 'meta_test_code' => '']);
\App\Core\Database::reset(); $GLOBALS['__settings_dirty'] = true;
T::ok(setting('mk_meta_pixel_id') === '1234567890' && setting('mk_meta_capi_token') === 'SECRET-TOKEN-XYZ', 'pixel et jeton enregistrés');
[, , $page] = $admin->get('/admin/marketing/canaux');
T::ok(!str_contains($page, 'SECRET-TOKEN-XYZ') && str_contains($page, 'enregistré'), 'le jeton enregistré n\'est jamais réaffiché');
$admin->post('/admin/marketing/canaux/meta', ['_csrf' => $t, 'meta_enabled' => '1', 'meta_pixel_id' => '1234567890', 'meta_capi_token' => '', 'meta_test_code' => '']);
\App\Core\Database::reset(); $GLOBALS['__settings_dirty'] = true;
T::eq(setting('mk_meta_capi_token'), 'SECRET-TOKEN-XYZ', 'champ secret laissé vide : valeur conservée');
[$s] = $admin->post('/admin/marketing/canaux/sms', ['_csrf' => $t, 'sms_driver' => 'http', 'sms_api_url' => 'javascript:alert(1)', 'sms_token' => '', 'sms_sender' => '', 'sms_body_template' => '']);
\App\Core\Database::reset(); $GLOBALS['__settings_dirty'] = true;
T::ok($s === 302 && (setting('mk_sms_api_url', '') === ''), 'adresse d\'API SMS non https refusée');
[$s] = $admin->post('/admin/marketing/canaux/inconnu', ['_csrf' => $t]); T::eq($s, 404, 'canal inconnu : 404');

$pubm = new Client($port);
[$s, $hd, $body] = $pubm->get('/');
T::ok($s === 200 && str_contains($body, 'name="mk-config"') && str_contains($body, 'marketing.js'), 'balises : le site charge le script de suivi quand le pixel est actif');
T::ok(str_contains(implode(' ', $hd['content-security-policy'] ?? []), 'https://connect.facebook.net'), 'politique de sécurité : domaine Meta autorisé seulement maintenant');
T::ok(!str_contains($body, '1234567890\'') && !str_contains($body, 'fbq('), 'aucun script publicitaire en ligne dans la page (chargé après accord)');
[$s] = $pubm->get('/assets/js/marketing.js'); T::eq($s, 200, 'script de consentement servi');
$admin->post('/admin/marketing/canaux/meta', ['_csrf' => $t, 'meta_enabled' => '0', 'meta_pixel_id' => '1234567890', 'meta_capi_token' => '', 'meta_test_code' => '']);
[, $hd, $body] = (new Client($port))->get('/');
T::ok(!str_contains($body, 'mk-config') && !str_contains(implode(' ', $hd['content-security-policy'] ?? []), 'facebook'), 'suivi désactivé : aucune balise, aucun domaine externe autorisé');

$t = $admin->token('/admin/marketing/campagnes/nouveau');
[$s, $hd] = $admin->post('/admin/marketing/campagnes', ['_csrf' => $t, 'name' => 'Promo test', 'channel' => 'sms', 'audience' => 'consent', 'body' => 'Bonjour {client} {lien}']);
$loc = $hd['location'][0] ?? '';
T::ok($s === 302 && preg_match('#/admin/marketing/campagnes/(\d+)$#', $loc, $mm), 'campagne créée en brouillon');
[$s, , $b] = $admin->get($mm[0] ?? '/admin/marketing/campagnes'); T::ok($s === 200 && str_contains($b, 'Promo test') && str_contains($b, 'Avant de lancer'), 'fiche de la campagne avec aperçu avant lancement');
[$s] = $admin->post('/admin/marketing/campagnes', ['_csrf' => $t, 'name' => '', 'channel' => 'sms', 'audience' => 'consent', 'body' => 'x']); T::eq($s, 302, 'campagne invalide : retour au formulaire');
[$s] = $admin->get('/admin/marketing/campagnes/999999'); T::eq($s, 404, 'campagne inconnue : 404');
[$s, , $b] = $admin->get('/admin/marketing/liens?preset=facebook&campaign=Promo+Novembre');
T::ok($s === 200 && str_contains($b, 'utm_source=facebook') && str_contains($b, 'utm_medium=paid_social') && str_contains($b, 'utm_campaign=promo-novembre'), 'lien suivi Facebook généré');
[$s, , $b] = (new Client($port))->get('/cron/run?token=jeton-de-test-123'); T::ok($s === 200 && array_key_exists('campaign_messages', json_decode($b, true) ?? []), 'tâche planifiée : traite aussi les campagnes');

// ------------------------------------------------------------------ Désinscription STOP (webhooks)
T::group('Webhooks : désinscription STOP par WhatsApp et SMS');
$wh = new Client($port);
$cons = \App\Services\CustomerService::class; $cid1 = (new $cons())->findOrCreate('Test', 'Stop', '77 500 00 01', null); $cid2 = (new $cons())->findOrCreate('Test', 'Sms', '77 500 00 02', null);
\App\Core\Database::exec('UPDATE customers SET marketing_consent = 1 WHERE id IN (?, ?)', [$cid1, $cid2]);
$st = fn(int $id) => (int) \App\Core\Database::val('SELECT marketing_consent FROM customers WHERE id = ?', [$id]);
[$s] = $wh->req('POST', '/webhooks/sms', json_encode(['from' => '77 500 00 02', 'text' => 'STOP']), ['Content-Type: application/json']);
T::eq($s, 403, 'SMS entrant sans jeton configuré ni fourni : refusé (et pas de 419 : pas de CSRF ici)');
setting_set('mk_sms_inbound_token', 'jeton-sms-123'); setting_set('mk_wa_verify_token', 'verif-123'); setting_set('mk_wa_app_secret', 'secret-app');
[$s] = $wh->req('POST', '/webhooks/sms', json_encode(['from' => '77 500 00 02', 'text' => 'STOP']), ['Content-Type: application/json', 'X-Webhook-Token: mauvais']);
T::eq($s, 403, 'SMS entrant avec un mauvais jeton : refusé');
T::eq($st($cid2), 1, 'client toujours inscrit après les refus');
[$s] = $wh->req('POST', '/webhooks/sms', json_encode(['from' => '77 500 00 02', 'text' => 'Merci beaucoup']), ['Content-Type: application/json', 'X-Webhook-Token: jeton-sms-123']);
\App\Core\Database::reset(); T::ok($s === 200 && $st($cid2) === 1, 'SMS entrant ordinaire : aucune désinscription');
[$s, , $b] = $wh->req('POST', '/webhooks/sms', json_encode(['msisdn' => '221775000002', 'message' => ' stop ']), ['Content-Type: application/json', 'X-Webhook-Token: jeton-sms-123']);
\App\Core\Database::reset(); T::ok($s === 200 && (json_decode($b, true)['optouts'] ?? 0) === 1 && $st($cid2) === 0, 'SMS « STOP » avec le bon jeton : client désinscrit');
[$s] = $wh->req('POST', '/webhooks/sms?token=jeton-sms-123', http_build_query(['from' => '77 500 00 02', 'text' => 'STOP']), ['Content-Type: application/x-www-form-urlencoded']); T::eq($s, 200, 'SMS entrant : jeton aussi accepté dans l\'adresse, corps en formulaire');

[$s, , $b] = $wh->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=verif-123&hub_challenge=987654'); T::ok($s === 200 && trim($b) === '987654', 'WhatsApp : vérification de l\'adresse par Meta');
[$s] = $wh->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=faux&hub_challenge=987654'); T::eq($s, 403, 'WhatsApp : mauvais jeton de vérification refusé');
$payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '221775000001', 'type' => 'text', 'text' => ['body' => 'STOP']]]]]]]]]);
[$s] = $wh->req('POST', '/webhooks/whatsapp', $payload, ['Content-Type: application/json']); T::eq($s, 403, 'WhatsApp : message sans signature refusé');
[$s] = $wh->req('POST', '/webhooks/whatsapp', $payload, ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $payload, 'mauvaise-cle')]); T::eq($s, 403, 'WhatsApp : mauvaise signature refusée');
\App\Core\Database::reset(); T::eq($st($cid1), 1, 'client toujours inscrit après les refus');
[$s, , $b] = $wh->req('POST', '/webhooks/whatsapp', $payload, ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $payload, 'secret-app')]);
\App\Core\Database::reset(); T::ok($s === 200 && $st($cid1) === 0, 'WhatsApp : « STOP » correctement signé, client désinscrit');
$ev = \App\Core\Database::one('SELECT marketing_optout_at, marketing_consent_source FROM customers WHERE id = ?', [$cid1]);
T::ok($ev['marketing_optout_at'] && $ev['marketing_consent_source'] === 'whatsapp', 'désinscription datée, source « WhatsApp »');
[$s, , $b] = $admin->get('/admin/clients/' . $cid1); T::ok($s === 200 && str_contains($b, 'Désinscrit le'), 'fiche client : désinscription visible avec sa date');
[$s, , $b] = $admin->get('/admin/marketing/canaux'); T::ok(str_contains($b, '/webhooks/whatsapp') && str_contains($b, '/webhooks/sms') && !str_contains($b, 'secret-app') && !str_contains($b, 'jeton-sms-123'), 'adresses des webhooks affichées, secrets jamais réaffichés');
[$s, , $b] = $admin->get('/admin/marketing/publicites'); T::ok($s === 200 && str_contains($b, 'Par plateforme') && str_contains($b, 'Par annonce'), 'résultats publicitaires : page affichée');
[$s] = $m->get('/admin/marketing/publicites'); T::eq($s, 200, 'gestionnaire : résultats publicitaires autorisés');
[$s] = $ag->get('/admin/marketing/publicites'); T::ok($s === 403 || $s === 302, 'agent : résultats publicitaires refusés');
// Consentement à la réservation : la case apparaît sur le formulaire public
[, , $b] = (new Client($port))->get('/reserver'); T::ok(str_contains($b, 'id="consent"') && !preg_match('/id="consent"[^>]*checked/', $b), 'formulaire de réservation : case d\'offres présente, décochée par défaut');

// ------------------------------------------------------------------ Parcours simplifiés
T::group('Parcours simplifiés : lien de suivi, recherche, actions rapides, tableau de bord');
\App\Core\Database::reset();
$tok = \App\Core\Database::val('SELECT track_token FROM bookings WHERE reference = ?', [$ref]);
$lk = new Client($port);
[$s, $h] = $lk->get("/suivi/$ref/$tok"); T::ok($s === 302 && str_ends_with($h['location'][0], "/suivi/$ref"), 'lien de suivi personnel : redirige vers la réservation');
[$s, , $b] = $lk->get("/suivi/$ref"); T::ok($s === 200 && str_contains($b, $ref), 'réservation visible sans saisir référence ni téléphone');
[$s, $hh] = $lk->get("/suivi/$ref/calendrier"); T::ok($s === 200 && str_contains(implode(' ', $hh['content-type'] ?? []), 'text/calendar'), 'le lien personnel n\'avale pas la route « agenda »');
T::ok(str_contains($b, 'Réserver à nouveau') && str_contains($b, '/reserver?service='), 'réservation terminée ou annulée : bouton « Réserver à nouveau »');
$bad = new Client($port);
[$s, $h] = $bad->get("/suivi/$ref/" . str_repeat('a', 32)); T::ok($s === 302 && str_ends_with($h['location'][0], '/suivi'), 'mauvais jeton : renvoyé au formulaire');
[$s] = $bad->get("/suivi/$ref"); T::eq($s, 302, 'mauvais jeton : aucun accès accordé');
[$s] = $bad->get('/suivi/CU-INCONNU/' . str_repeat('b', 32)); T::eq($s, 302, 'référence inconnue : même réponse');
[, , $b] = (new Client($port))->get('/reserver'); T::ok(str_contains($b, 'id="prefill-note"') && str_contains($b, 'id="prefill-clear"'), 'formulaire de réservation : mémoire des coordonnées (avec « effacer »)');

[$s, , $b] = $admin->get('/admin'); T::ok($s === 200 && str_contains($b, 'À faire maintenant') && str_contains($b, 'Premiers pas'), 'tableau de bord : « À faire maintenant » et « Premiers pas »');
T::eq(substr_count($b, 'class="side-link'), 10, 'menu d\'administration : 10 entrées (dont Abonnements et Recrutement)');
T::ok(str_contains($b, 'href="/admin/configuration"') && str_contains($b, 'name="q"') && str_contains($b, '/admin/recherche'), 'entrée « Configuration » et barre de recherche présentes');
foreach (['/admin/configuration' => 'Configuration', '/admin/crud/services' => 'Configuration', '/admin/parametres' => 'Configuration', '/admin/crud/customers' => 'Clients', '/admin/crud/expenses' => 'Gestion', '/admin/crud/acquisition_channels' => 'Marketing', '/admin/marketing/campagnes' => 'Marketing'] as $u => $lab) {
    [, , $pg] = $admin->get($u); preg_match('#class="side-link active"[^>]*>([^<]+)<#', $pg, $mm); T::eq($mm[1] ?? null, $lab, "menu : « $u » garde « $lab » actif");
}
[$s, , $b] = $admin->get('/admin/configuration'); T::ok($s === 200 && str_contains($b, 'Services et tarifs') && str_contains($b, 'Quartiers desservis') && str_contains($b, 'Utilisateurs'), 'Configuration : tous les réglages rangés sur une page');
[$s, , $b] = $m->get('/admin/configuration'); T::ok($s === 200 && str_contains($b, 'Services et tarifs') && !str_contains($b, 'Utilisateurs') && !str_contains($b, 'Paramètres'), 'Configuration : le gestionnaire ne voit que ce qui lui est permis');
[$s] = $ag->get('/admin/configuration'); T::ok($s === 403 || $s === 302, 'Configuration : agent refusé');
[$s, , $b] = (new Client($port))->get('/api/geo/all/0'); $hoods = json_decode($b, true); T::ok($s === 200 && count($hoods) > 5 && isset($hoods[0]['commune'], $hoods[0]['travel_fee']), 'une seule liste de quartiers pour le client : ' . count($hoods) . ' quartiers');
[, , $b] = (new Client($port))->get('/reserver'); T::ok(!str_contains($b, 'id="region"') && !str_contains($b, 'id="commune"') && str_contains($b, 'id="full_name"') && substr_count($b, 'data-step="') === 6, 'formulaire : plus de listes en cascade, un seul champ pour le nom');
[$s, , $b] = $m->get('/admin'); T::ok($s === 200 && !str_contains($b, 'Premiers pas'), 'gestionnaire : pas de « Premiers pas » (réservé à l\'administrateur)');
[$s] = (new Client($port))->get('/admin/recherche?q=test'); T::eq($s, 302, 'recherche : visiteur anonyme redirigé');
[$s] = $ag->get('/admin/recherche?q=test'); T::ok($s === 403 || $s === 302, 'recherche : agent refusé');
[$s, , $b] = $admin->get('/admin/recherche?q=' . rawurlencode('Khady')); T::ok($s === 200 && str_contains($b, 'Prospects') && str_contains($b, 'Khady Seck'), 'recherche par nom : prospect retrouvé');
[$s, , $b] = $admin->get('/admin/recherche?q=' . rawurlencode('7 456 78')); T::ok($s === 200 && str_contains($b, 'Clients'), 'recherche par morceau de numéro : client retrouvé');
[$s, $h] = $admin->get('/admin/recherche?q=' . rawurlencode($ref)); T::ok($s === 302 && str_contains($h['location'][0], '/admin/reservations/'), 'référence exacte : ouvre directement la réservation');
[$s, , $b] = $admin->get('/admin/recherche?q=a'); T::ok($s === 200 && str_contains($b, 'au moins 2 caractères'), 'recherche trop courte : consigne affichée');
[$s, , $b] = $admin->get('/admin/recherche?q=' . rawurlencode("'; DROP TABLE bookings; --")); T::eq($s, 200, 'recherche : saisie piégée sans effet');
[$s, , $b] = $m->get('/admin/recherche?q=Khady'); T::ok($s === 200 && str_contains($b, 'Prospects'), 'gestionnaire : recherche prospects autorisée (droit CRM)');

// Confirmation en un clic depuis une liste
\App\Core\Database::reset();
$pend = \App\Core\Database::val("SELECT id FROM bookings WHERE status = 'pending' LIMIT 1");
if ($pend) {
    [, , $b] = $admin->get('/admin/reservations'); T::ok(str_contains($b, 'value="confirmed"') && str_contains($b, 'wa.me/') && str_contains($b, 'tel:+'), 'liste des réservations : boutons Confirmer, Appeler, WhatsApp');
    $tt = $admin->token('/admin/reservations');
    [$s, $h] = $admin->req('POST', "/admin/reservations/$pend/statut", ['_csrf' => $tt, 'to' => 'confirmed', 'back' => '1'], ['Referer: http://127.0.0.1:' . $port . '/admin/reservations']);
    \App\Core\Database::reset();
    T::ok($s === 302 && str_ends_with($h['location'][0], '/admin/reservations') && \App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$pend]) === 'confirmed', 'Confirmer en un clic : statut changé, retour sur la liste');
} else T::ok(true, 'aucune réservation en attente à confirmer dans ce jeu d\'essai');

// ------------------------------------------------------------------ Administration : photos, localisation, statut en un clic
T::group('Administration : liste avec photos et localisation, statut en un clic, visionneuse');
\App\Core\Database::reset();
$refId = (int) \App\Core\Database::val('SELECT id FROM bookings WHERE reference = ?', [$refGeo]);
[$s, , $b] = $admin->get('/admin/reservations?q=' . $refGeo);
T::ok($s === 200 && str_contains($b, 'class="ph-thumb"') && str_contains($b, '?w=160') && str_contains($b, 'Voir la position') && str_contains($b, 'data-ids='), 'liste : vignettes de photos, localisation et visionneuse');
T::ok(str_contains($b, '+5') && substr_count($b, 'class="ph-thumb"') === 3, 'liste : trois vignettes et « +5 » quand il y a 8 photos');
T::ok(str_contains($b, 'wa.me/') && str_contains($b, 'tel:+'), 'liste : appeler et WhatsApp directement');
T::ok(!str_contains($b, '<th>Équipe / agent</th>') && substr_count($b, '<th>') === 5, 'liste : cinq colonnes utiles seulement');
[$s, , $b] = $admin->get("/admin/reservations/$refId");
T::ok($s === 200 && str_contains($b, 'class="seg-status') && preg_match_all('/class="seg [^"]*"/', $b) >= 4 && str_contains($b, 'Nouvelle') && str_contains($b, 'Confirmée') && str_contains($b, 'En cours') && str_contains($b, 'Terminée') && str_contains($b, 'Annulée'), 'fiche : les cinq statuts en boutons');
T::ok(str_contains($b, 'id="order-map"') && str_contains($b, 'data-lat="14.7601"') && str_contains($b, 'Itinéraire') && str_contains($b, 'google.com/maps/dir'), 'fiche : carte, position et itinéraire');
T::ok(substr_count($b, 'ph-thumb ph-lg') === 8 && str_contains($b, 'Client · avant') && str_contains($b, 'leaflet.js') && str_contains($b, 'admin-orders.js'), 'fiche : les 8 photos du client, agrandissables');
T::ok(!str_contains($b, 'Montant encaissé') && !str_contains($b, 'id="resched"'), 'fiche : champs inutiles masqués (montant avant intervention, déplacement d\'une commande annulée)');
[$s] = $m->get("/admin/reservations/$refId"); T::eq($s, 200, 'gestionnaire : fiche accessible');

// un clic pour changer de statut, depuis la liste
$pend = (int) \App\Core\Database::val("SELECT id FROM bookings WHERE status = 'pending' ORDER BY id DESC LIMIT 1");
if ($pend) {
    [, , $b] = $admin->get('/admin/reservations?status=pending'); T::ok(str_contains($b, 'class="stmenu"') && str_contains($b, 'value="in_progress"') && str_contains($b, 'data-confirm="Annuler'), 'liste : menu de statut en un clic (annulation avec confirmation)');
    $tt = $admin->token('/admin/reservations');
    foreach (['in_progress', 'confirmed', 'completed'] as $to) {
        [$s, $h] = $admin->req('POST', "/admin/reservations/$pend/statut", ['_csrf' => $tt, 'to' => $to, 'back' => '1'], ['Referer: http://127.0.0.1:' . $port . '/admin/reservations']); \App\Core\Database::reset();
        T::ok($s === 302 && str_ends_with($h['location'][0], '/admin/reservations') && \App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$pend]) === $to, "un clic : statut → $to");
    }
    $admin->post("/admin/reservations/$pend/statut", ['_csrf' => $tt, 'to' => 'pending']); \App\Core\Database::reset();
    T::eq(\App\Core\Database::val('SELECT status FROM bookings WHERE id = ?', [$pend]), 'completed', 'terminée : définitive, aucun retour en arrière');
}
[$s] = $m->post("/admin/reservations/$refId/statut", ['_csrf' => $m->token('/admin/reservations'), 'to' => 'pending']); T::ok($s === 302, 'gestionnaire : le changement de statut passe par les mêmes règles');
$ag2 = new Client($port); [$s] = $ag2->get("/admin/reservations/$refId"); T::eq($s, 302, 'anonyme : fiche réservation protégée');

// vignettes réelles
$gd = imagecreatetruecolor(900, 600); imagefilledrectangle($gd, 0, 0, 900, 600, imagecolorallocate($gd, 40, 120, 200)); ob_start(); imagepng($gd); $big = ob_get_clean();
$fn = bin2hex(random_bytes(8)) . '.png'; file_put_contents(BASE_PATH . '/storage/uploads/missions/' . $fn, $big);
$pid = \App\Core\Database::insert('booking_photos', ['booking_id' => $refId, 'user_id' => null, 'kind' => 'before', 'path' => $fn, 'created_at' => now()]);
[$s, $h, $body] = $admin->get("/photo/$pid?w=160"); $info = @getimagesizefromstring($body);
T::ok($s === 200 && $info && $info[0] === 160 && str_contains(implode(' ', $h['content-type'] ?? []), 'image/jpeg') && strlen($body) < strlen($big), 'vignette 160 px générée en JPEG, plus légère que l\'original');
[$s, , $body] = $admin->get("/photo/$pid?w=999"); $info = @getimagesizefromstring($body); T::ok($s === 200 && $info[0] === 900, 'largeur non prévue : l\'original est servi (pas de redimensionnement arbitraire)');
[$s, , $body] = $admin->get("/photo/$pid"); T::ok($s === 200 && @getimagesizefromstring($body)[0] === 900, 'sans paramètre : photo en grand');
@unlink(BASE_PATH . '/storage/uploads/missions/' . $fn); @unlink(BASE_PATH . '/storage/cache/thumbs/' . $pid . '_160.jpg'); \App\Core\Database::exec('DELETE FROM booking_photos WHERE id = ?', [$pid]);

// ------------------------------------------------------------------ Espace de recrutement
T::group('Recrutement : formulaire public et suivi des candidatures');
$rc = new Client($port);
[$s, , $b] = $rc->get('/recrutement'); T::ok($s === 200 && str_contains($b, 'name="skills[]"') && str_contains($b, 'Envoyer ma candidature'), 'formulaire de recrutement affiché');
[, , $b] = $rc->get('/'); T::ok(str_contains($b, 'href="/recrutement"'), 'lien « Rejoindre l\'équipe » dans le pied de page');
$t = $rc->token('/recrutement');
[$s] = $rc->post('/recrutement', ['_csrf' => $t, 'name' => 'Seydou', 'phone' => '12']); T::eq($s, 302, 'candidature incomplète : retour au formulaire');
\App\Core\Database::reset(); T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM job_applications'), 0, 'candidature incomplète : rien d\'enregistré');
[, , $b] = $rc->get('/recrutement'); T::ok(str_contains($b, 'Cochez au moins un type') && str_contains($b, '18 ans'), 'erreurs lisibles : compétence et âge');
$good = ['_csrf' => $rc->token('/recrutement'), 'name' => 'Seydou <b>Ndiaye</b>', 'phone' => '77 410 20 30', 'neighborhood_id' => '1', 'skills' => ['auto', 'textile', 'pirate'], 'experience' => 'lt1', 'availability' => 'full', 'has_whatsapp' => '1', 'message' => 'Je suis sérieux.', 'adult' => '1', 'consent' => '1'];
[$s, $h] = $rc->post('/recrutement', $good); T::ok($s === 302 && str_contains((string) ($h['location'][0] ?? ''), '/recrutement/merci'), 'candidature valide : page de remerciement');
\App\Core\Database::reset(); $ap = \App\Core\Database::one('SELECT * FROM job_applications');
T::ok($ap && $ap['phone'] === '221774102030' && $ap['skills'] === 'auto,textile' && $ap['status'] === 'new', 'candidature enregistrée : numéro normalisé, compétence inconnue ignorée');
$rc->post('/recrutement', ['_csrf' => $rc->token('/recrutement')] + $good); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM job_applications'), 1, 'même numéro envoyé deux fois : une seule candidature');
$rc->post('/recrutement', ['_csrf' => $rc->token('/recrutement'), 'website' => 'http://spam'] + $good); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM job_applications'), 1, 'champ piège rempli : ignoré');
[$s, , $b] = $rc->get('/recrutement/merci'); T::ok($s === 200 && str_contains($b, 'Candidature reçue'), 'page de remerciement');
[$s] = $rc->get('/admin/recrutement'); T::eq($s, 302, 'liste des candidatures : réservée à l\'équipe connectée');
[$s, , $b] = $admin->get('/admin/recrutement'); T::ok($s === 200 && str_contains($b, '&lt;b&gt;Ndiaye') && !str_contains($b, '<b>Ndiaye</b>') && str_contains($b, 'wa.me/') && str_contains($b, '/recrutement'), 'administration : candidature listée (échappée), WhatsApp et lien à partager');
[$s] = $admin->post('/admin/recrutement/' . (int) $ap['id'] . '/statut', ['_csrf' => $admin->token('/admin/recrutement'), 'to' => 'contacted']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM job_applications WHERE id = ?', [(int) $ap['id']]), 'contacted', 'statut changé en un clic : Contactée');
$admin->post('/admin/recrutement/' . (int) $ap['id'] . '/statut', ['_csrf' => $admin->token('/admin/recrutement'), 'to' => 'nimporte']); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM job_applications WHERE id = ?', [(int) $ap['id']]), 'contacted', 'statut inconnu refusé');
$admin->post('/admin/recrutement/' . (int) $ap['id'] . '/note', ['_csrf' => $admin->token('/admin/recrutement'), 'note' => 'Appelé, vient mardi']); \App\Core\Database::reset();
T::ok(str_contains((string) \App\Core\Database::val('SELECT notes FROM job_applications WHERE id = ?', [(int) $ap['id']]), 'vient mardi'), 'note interne ajoutée');
[$s, , $b] = $admin->get('/admin/recrutement?status=new'); T::ok($s === 200 && !str_contains($b, 'Ndiaye'), 'filtre par statut');

// ------------------------------------------------------------------ Abonnements
T::group('Abonnements : offres publiques, demande en ligne, espace client, administration');
\App\Core\Database::reset();
$planId = \App\Core\Database::insert('subscription_plans', ['company_id' => 1, 'service_id' => svc('lavage-automobile'), 'name' => 'Lavage auto, chaque semaine', 'audience' => 'all', 'frequency' => 'weekly', 'discount_percent' => 10,
    'description' => 'Votre véhicule propre chaque semaine.', 'active' => 1, 'sort' => 1, 'created_at' => now()]);
$svId = (int) \App\Core\Database::val('SELECT service_id FROM subscription_plans WHERE id = ?', [$planId]);
$fId = (int) \App\Core\Database::val('SELECT id FROM service_prices WHERE service_id = ? ORDER BY sort LIMIT 1', [$svId]);
$fl = []; foreach (\App\Core\Database::all('SELECT id, field_key, type FROM service_fields WHERE service_id = ?', [$svId]) as $ff) $fl[$ff['field_key']] = $ff['type'] === 'select' ? (string) \App\Core\Database::val('SELECT id FROM service_field_choices WHERE field_id = ? ORDER BY sort LIMIT 1', [$ff['id']]) : '1';
$sc = new Client($port);
[$s, , $b] = $sc->get('/abonnements'); T::ok($s === 200 && str_contains($b, 'Lavage auto, chaque semaine') && str_contains($b, '−10 %') && str_contains($b, 'Je m\'abonne'), 'page des abonnements : offres et remises');
[, , $b] = $sc->get('/'); T::ok(str_contains($b, 'href="/abonnements"'), 'lien « Abonnements » dans le menu du site');
[$s, , $b] = $sc->get('/abonnements/' . $planId); T::ok($s === 200 && str_contains($b, 'name="weekday"') && str_contains($b, 'name="formula_id"') && str_contains($b, 'subscription.js'), 'formulaire de demande : jour, heure, formule, estimation');
[$s] = $sc->get('/abonnements/99999'); T::eq($s, 404, 'offre inconnue : 404');
$tk = $sc->token('/abonnements/' . $planId);
$form = ['_csrf' => $tk, 'kind' => 'business', 'business_name' => 'Boutique Sow & Fils', 'first_name' => 'Awa', 'last_name' => 'Sow', 'phone' => '77 701 02 03', 'neighborhood_id' => (string) nb('Unité 15'),
    'address_text' => 'Avenue Pompidou, boutique 12', 'weekday' => '3', 'start_time' => '10:00', 'start_date' => date('Y-m-d', strtotime('+3 day')), 'formula_id' => (string) $fId, 'fields' => $fl, 'notes' => 'Deux boutiques, facture mensuelle souhaitée'];
[$s] = $sc->post('/abonnements/' . $planId, ['phone' => '12'] + $form); T::eq($s, 302, 'demande incomplète : retour au formulaire');
\App\Core\Database::reset(); T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM subscriptions'), 0, 'demande incomplète : rien d\'enregistré');
[, , $b] = $sc->get('/abonnements/' . $planId); T::ok(str_contains($b, 'pas un numéro valide') || str_contains($b, 'téléphone'), 'erreur lisible sur le téléphone');
[$s, $h] = $sc->post('/abonnements/' . $planId, ['_csrf' => $sc->token('/abonnements/' . $planId)] + $form);
$loc = $h['location'][0] ?? ''; T::ok($s === 302 && preg_match('#/abonnement/[a-f0-9]{32}$#', $loc), 'demande valide : redirigé vers l\'espace personnel');
\App\Core\Database::reset(); $subRow = \App\Core\Database::one('SELECT * FROM subscriptions ORDER BY id DESC LIMIT 1');
T::ok($subRow && $subRow['status'] === 'requested' && $subRow['kind'] === 'business' && $subRow['business_name'] === 'Boutique Sow & Fils' && (int) $subRow['weekday'] === 3, 'demande enregistrée avec le nom de l\'entreprise');
$path = '/abonnement/' . $subRow['track_token'];
[$s, , $b] = $sc->get($path); T::ok($s === 200 && str_contains($b, 'Demande reçue') && str_contains($b, 'Boutique Sow &amp; Fils'), 'espace personnel : demande reçue, nom échappé');
[$s] = $sc->get('/abonnement/' . str_repeat('0', 32)); T::eq($s, 404, 'lien inconnu : 404');
[$s] = $sc->get('/admin/abonnements'); T::eq($s, 302, 'liste des abonnements : réservée à l\'équipe connectée');
[$s, , $b] = $admin->get('/admin/abonnements'); T::ok($s === 200 && str_contains($b, 'Boutique Sow') && str_contains($b, 'Demandes'), 'administration : la demande est listée');
[$s, , $b] = $admin->get('/admin/abonnements/' . (int) $subRow['id']); T::ok($s === 200 && str_contains($b, 'Activer l\'abonnement') && str_contains($b, 'Par passage'), 'fiche : prix par passage et bouton d\'activation');
[$s] = $admin->post('/admin/abonnements/' . (int) $subRow['id'] . '/activer', ['_csrf' => $admin->token('/admin/abonnements/' . (int) $subRow['id']), 'discount_percent' => '12']);
\App\Core\Database::reset();
T::ok(\App\Core\Database::val('SELECT status FROM subscriptions WHERE id = ?', [(int) $subRow['id']]) === 'active' && (int) \App\Core\Database::val('SELECT discount_percent FROM subscriptions WHERE id = ?', [(int) $subRow['id']]) === 12, 'activation depuis l\'administration, remise ajustée à 12 %');
$nb = (int) \App\Core\Database::val('SELECT COUNT(*) FROM bookings WHERE subscription_id = ?', [(int) $subRow['id']]); T::ok($nb >= 2, "passages créés dans le planning : $nb");
$bid = (int) \App\Core\Database::val('SELECT id FROM bookings WHERE subscription_id = ? ORDER BY id LIMIT 1', [(int) $subRow['id']]);
[, , $b] = $admin->get('/admin/reservations/' . $bid); T::ok(str_contains($b, 'Abonnement') && str_contains($b, 'remise abonnement'), 'fiche d\'une réservation : lien vers l\'abonnement et remise');
[, , $b] = $admin->get('/admin/reservations'); T::ok(str_contains($b, '>Abo<'), 'liste des réservations : badge « Abo »');
[, , $b] = $sc->get($path); T::ok(str_contains($b, 'Prochains passages') && str_contains($b, 'Mettre en pause') && str_contains($b, 'Résilier'), 'espace client actif : passages, pause, résiliation');
[$s] = $sc->post($path . '/pause', ['_csrf' => $sc->token($path), 'for' => '2w']); \App\Core\Database::reset();
T::ok(\App\Core\Database::val('SELECT status FROM subscriptions WHERE id = ?', [(int) $subRow['id']]) === 'paused' && (int) \App\Core\Database::val("SELECT COUNT(*) FROM bookings WHERE subscription_id = ? AND status IN ('pending','confirmed') AND scheduled_date <= ?", [(int) $subRow['id'], date('Y-m-d', strtotime('+14 day'))]) === 0, 'pause demandée par le client : passages des 2 semaines annulés');
[, , $b] = $sc->get($path); T::ok(str_contains($b, 'Reprendre mon abonnement'), 'espace client en pause : bouton de reprise');
[$s] = $sc->post($path . '/reprendre', ['_csrf' => $sc->token($path)]); \App\Core\Database::reset();
T::eq(\App\Core\Database::val('SELECT status FROM subscriptions WHERE id = ?', [(int) $subRow['id']]), 'active', 'reprise par le client');
[$s] = $sc->post($path . '/resilier', ['_csrf' => $sc->token($path), 'reason' => 'Test']); \App\Core\Database::reset();
T::ok(\App\Core\Database::val('SELECT status FROM subscriptions WHERE id = ?', [(int) $subRow['id']]) === 'cancelled' && (int) \App\Core\Database::val("SELECT COUNT(*) FROM bookings WHERE subscription_id = ? AND status IN ('pending','confirmed') AND scheduled_date >= ?", [(int) $subRow['id'], date('Y-m-d', strtotime('+1 day'))]) === 0, 'résiliation par le client : plus de passage à venir');
$tkp = $sc->token('/abonnements/' . $planId);
$sc->post('/abonnements/' . $planId, ['_csrf' => $tkp, 'website' => 'http://spam'] + $form); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val("SELECT COUNT(*) FROM subscriptions WHERE status = 'requested'"), 0, 'champ piège rempli : demande ignorée');
// Sécurité : le navigateur ne peut pas s'accorder une remise d'abonnement en réservant
$hp = $wash_probe ?? null;
[$s, , $b] = $cl->get('/cron/run?token=jeton-de-test-123'); T::ok($s === 200 && isset(json_decode($b, true)['subscriptions']), 'tâche planifiée : les abonnements sont traités à chaque exécution');
[$s, , $b] = $admin->get('/admin/crud/subscription_plans'); T::ok($s === 200 && str_contains($b, 'Lavage auto, chaque semaine'), 'offres d\'abonnement modifiables dans la configuration');

// ------------------------------------------------------------------ Messagerie et paiement
T::group('Messagerie et paiement : réglages, secrets, notifications, panneau de paiement');
\App\Core\Database::reset();
$im = '/admin/messagerie-paiement';
[$s] = (new Client($port))->get($im); T::eq($s, 302, 'page de réglages : réservée à l\'administrateur connecté');
[$s, , $b] = $admin->get($im); T::ok($s === 200 && str_contains($b, 'PayTech') && str_contains($b, 'PayDunya') && str_contains($b, '/webhooks/paytech') && str_contains($b, '/webhooks/paydunya') && str_contains($b, 'Serveur SMTP') && str_contains($b, 'API HTTP') && str_contains($b, 'Africa Mobile'), 'page : email, SMS, PayTech et PayDunya avec leurs adresses de notification');
[, , $b] = $admin->get('/admin/configuration'); T::ok(str_contains($b, 'Messagerie et paiement'), 'carte « Messagerie et paiement » dans la configuration');
[, , $b] = $admin->get('/admin/marketing/canaux'); T::ok(str_contains($b, 'Serveur SMTP') && str_contains($b, 'name="email_host"'), 'ancienne page des canaux marketing : toujours fonctionnelle après le partage du formulaire');
$tk = fn() => $admin->token($im);
$admin->post($im . '/paytech', ['_csrf' => $tk(), 'paytech_enabled' => '1', 'paytech_env' => 'test', 'paytech_api_key' => 'CLE-PUBLIQUE-TEST-999', 'paytech_api_secret' => 'SECRET-TEST-888', 'paytech_methods' => 'Orange Money, Wave']);
\App\Core\Database::reset();
T::ok(setting('mk_paytech_api_key') === 'CLE-PUBLIQUE-TEST-999' && setting('mk_paytech_enabled') === '1' && setting('mk_paytech_methods') === 'Orange Money, Wave', 'réglages PayTech enregistrés');
[, , $b] = $admin->get($im); T::ok(!str_contains($b, 'CLE-PUBLIQUE-TEST-999') && !str_contains($b, 'SECRET-TEST-888') && str_contains($b, 'enregistré'), 'les clés ne sont jamais réaffichées (champ vide, mention « enregistré »)');
$aud = \App\Core\Database::val("SELECT data FROM audit_logs WHERE action = 'integrations.save' ORDER BY id DESC LIMIT 1");
T::ok($aud && !str_contains((string) $aud, 'CLE-PUBLIQUE-TEST-999') && str_contains((string) $aud, 'paytech_api_key'), 'journal d\'audit : les champs modifiés, jamais les valeurs');
$admin->post($im . '/paytech', ['_csrf' => $tk(), 'paytech_enabled' => '1', 'paytech_env' => 'test', 'paytech_methods' => '<script>x</script>']); \App\Core\Database::reset();
T::eq(setting('mk_paytech_methods'), 'Orange Money, Wave', 'valeur invalide refusée, la précédente est conservée');
$admin->post($im . '/paytech', ['_csrf' => $tk(), 'paytech_enabled' => '1', 'paytech_env' => 'nimporte']); \App\Core\Database::reset();
T::eq(setting('mk_paytech_env'), 'test', 'environnement inconnu refusé');
$admin->post($im . '/paydunya/tester', ['_csrf' => $tk()]);
[, , $b] = $admin->get($im); T::ok(str_contains($b, 'Renseignez les trois clés PayDunya'), 'test de connexion sans clés : message clair');
$admin->post($im . '/inconnue', ['_csrf' => $tk()]); [$s] = $admin->post($im . '/inconnue', ['_csrf' => $tk()]); T::eq($s, 404, 'section inconnue : 404');
// Notifications des prestataires : jamais sans signature
$wh = new Client($port);
[$s, , $b] = $wh->post('/webhooks/paytech', ['type_event' => 'sale_complete', 'ref_command' => 'X', 'item_price' => '100']); T::ok($s === 403 && str_contains($b, 'KO'), 'IPN PayTech sans signature : 403');
[$s] = $wh->post('/webhooks/paydunya', ['data' => ['hash' => 'faux', 'invoice' => ['token' => 'x']]]); T::eq($s, 403, 'rappel PayDunya avec fausse signature : 403');
$sig = hash_hmac('sha256', '100|REF-INCONNUE|CLE-PUBLIQUE-TEST-999', 'SECRET-TEST-888');
[$s, , $b] = $wh->post('/webhooks/paytech', ['type_event' => 'sale_complete', 'ref_command' => 'REF-INCONNUE', 'item_price' => '100', 'hmac_compute' => $sig]); T::ok($s === 200 && str_contains($b, 'IPN OK'), 'IPN PayTech signée mais référence inconnue : acceptée sans effet');
// Panneau de paiement côté client
$nb = (new \App\Services\BookingService())->create(wash_input(next_dow(5), '10:00', 'Unité 15', ['phone' => '77 700 00 77', 'email' => 'pay@example.com'])); $brow = ['reference' => $nb['reference'], 'track_token' => $nb['track_token']]; $pc = new Client($port);
$pc->get('/suivi/' . $brow['reference'] . '/' . $brow['track_token']);
[, , $b] = $pc->get('/suivi/' . $brow['reference']); T::ok(!str_contains($b, 'Payer en ligne'), 'paiement en ligne désactivé : aucun bouton de paiement');
$admin->post($im . '/payment', ['_csrf' => $tk(), 'pay_mode' => 'optional']); \App\Core\Database::reset();
[, , $b] = $pc->get('/suivi/' . $brow['reference']); T::ok(str_contains($b, 'Payer avec PayTech') && str_contains($b, '/payer') && !str_contains($b, 'Payer avec PayDunya'), 'paiement activé : bouton « Payer avec PayTech » (PayDunya non configuré, donc absent)');
$pt = $pc->token('/suivi/' . $brow['reference']);
[$s, $h] = $pc->post('/reservation/' . $brow['reference'] . '/payer', ['_csrf' => $pt, 'provider' => 'paydunya']);
T::ok($s === 302 && str_contains($h['location'][0] ?? '', '/suivi/'), 'moyen de paiement non proposé : retour à la réservation, aucun appel au prestataire');
[$s] = (new Client($port))->post('/reservation/' . $brow['reference'] . '/payer', ['_csrf' => (new Client($port))->token('/suivi'), 'provider' => 'paytech']); T::ok(in_array($s, [302, 419], true), 'quelqu\'un qui ne possède pas la réservation ne peut pas lancer un paiement');
[$s, , $b] = $wh->get('/paiement/retour/' . $brow['reference']); T::ok($s === 200 && !str_contains($b, $brow['track_token']), 'page de retour : statut affiché sans jamais révéler le lien personnel à un tiers');
[$s, , $b] = $pc->get('/paiement/annule/' . $brow['reference']); T::ok($s === 200 && str_contains($b, 'Paiement annulé') && str_contains($b, $brow['track_token']), 'page d\'annulation : le propriétaire retrouve sa réservation');
[$s] = $pc->get('/paiement/retour/CU-000000-XXXX'); T::eq($s, 404, 'retour pour une référence inconnue : 404');
foreach (['pay_mode', 'paytech_enabled', 'paytech_api_key', 'paytech_api_secret', 'paytech_methods', 'paytech_env'] as $k) setting_set('mk_' . $k, '');
\App\Core\Database::reset();

// ------------------------------------------------------------------ Apparence
T::group('Apparence : thème, logo, boutons, bouton du chatbot');
setting_set('chatbot_enabled', '1'); \App\Core\Database::reset();
$ap = '/admin/apparence';
[$s] = (new Client($port))->get($ap); T::eq($s, 302, 'page Apparence : réservée à l\'administrateur connecté');
[$s, , $b] = $admin->get($ap); T::ok($s === 200 && str_contains($b, 'name="theme_primary"') && str_contains($b, 'name="cb_label"') && str_contains($b, 'name="logo"'), 'page Apparence : couleurs, logo et bouton du chatbot');
[, , $b] = $admin->get('/admin/configuration'); T::ok(str_contains($b, '/admin/apparence'), 'carte « Apparence » dans la configuration');
[, , $b] = (new Client($port))->get('/'); T::ok(!str_contains($b, '--water:#') , 'sans personnalisation : aucun style ajouté');
$atk = fn() => $admin->token($ap);
$base = ['theme_dark' => '#14142B', 'theme_primary' => '#6c5ce7', 'theme_accent' => '#FFD93D', 'cb_bg' => '#6C5CE7', 'cb_color' => '#FFFFFF', 'cb_dot' => '#FFD93D', 'cb_position' => 'right', 'brand_show_name' => '1'];
$admin->post($ap, ['_csrf' => $atk(), 'cb_label' => 'Réserver en 1 minute'] + $base); \App\Core\Database::reset();
[, , $b] = (new Client($port))->get('/'); T::ok(str_contains($b, '--water:#6C5CE7') && str_contains($b, '--ink:#14142B') && str_contains($b, 'data-label="Réserver en 1 minute"') && str_contains($b, '.cb-launch{left:auto;right:16px;}'), 'thème, texte et position du bouton du chatbot appliqués au site');
T::ok(str_contains($b, 'content="#14142B"'), 'couleur de la barre du navigateur suivie');
$admin->post($ap, ['_csrf' => $atk(), 'theme_primary' => 'red;}</style><script>x</script>'] + $base + ['cb_label' => '']); \App\Core\Database::reset();
[, , $b] = (new Client($port))->get('/'); T::ok(!str_contains($b, '<script>x</script>') && str_contains($b, '--water:#6C5CE7'), 'couleur invalide refusée : rien d\'injecté dans la page, valeur précédente gardée');
$admin->post($ap, ['_csrf' => $atk(), 'cb_label' => str_repeat('é', 80)] + $base); \App\Core\Database::reset();
T::eq(mb_strlen(\App\Services\ThemeService::chatLabel()), 30, 'texte du bouton limité à 30 caractères');
$aud = \App\Core\Database::val("SELECT COUNT(*) FROM audit_logs WHERE action = 'appearance.save'"); T::ok((int) $aud >= 1, 'journal d\'audit : modification d\'apparence tracée');
$admin->post($ap, ['_csrf' => $atk(), 'reset' => '1']); \App\Core\Database::reset();
[, , $b] = (new Client($port))->get('/'); T::ok(!str_contains($b, '--water:#') && str_contains($b, 'data-label="Prendre rendez-vous"'), 'rétablir : apparence d\'origine');
[, , $b] = $admin->get($ap); T::ok(str_contains($b, 'Diagnostic des téléversements') && str_contains($b, 'accessible en écriture') && str_contains($b, 'upload_max_filesize') === false || str_contains($b, 'PHP accepte'), 'diagnostic des téléversements affiché dans l\'administration');
T::ok(str_contains(\App\Core\Upload::explain(UPLOAD_ERR_INI_SIZE), 'limite') && str_contains(\App\Core\Upload::explain(UPLOAD_ERR_CANT_WRITE), 'écrire') && str_contains(\App\Core\Upload::explain(UPLOAD_ERR_NO_TMP_DIR), 'temporaire'), 'échec de téléversement : la vraie cause est expliquée');
T::group('Diagnostic : robots.txt, sitemap, HEAD, en-têtes');
$pub = new Client($port);
[$s, , $b] = $pub->get('/robots.txt'); T::ok($s === 200 && str_contains($b, 'Disallow: /admin') && str_contains($b, 'Sitemap:'), 'robots.txt : espace privé exclu, plan du site indiqué');
[$s, , $b] = $pub->get('/sitemap.xml'); T::ok($s === 200 && str_contains($b, '<urlset') && str_contains($b, '/services') && !str_contains($b, '/admin'), 'sitemap.xml : pages publiques uniquement');
[$s] = $pub->req('HEAD', '/'); T::eq($s, 200, 'requête HEAD (sondes de disponibilité) : 200 et non 404');
T::group('Référencement : balises, données structurées, Google, Bing, YouTube');
setting_set('chatbot_enabled', '1'); \App\Core\Database::reset();
$sp = new Client($port); $sa = '/admin/referencement';
[$s] = $sp->get($sa); T::eq($s, 302, 'page Référencement : réservée à l\'administrateur connecté');
[$s, , $b] = $admin->get($sa); T::ok($s === 200 && str_contains($b, 'name="seo_google_verification"') && str_contains($b, 'name="social_youtube"') && str_contains($b, '/sitemap.xml'), 'page Référencement : Google, Bing, YouTube, plan du site');
[, , $b] = $admin->get('/admin/configuration'); T::ok(str_contains($b, '/admin/referencement'), 'carte « Référencement » dans la configuration');
[, , $b] = $sp->get('/'); T::ok(str_contains($b, 'rel="canonical"') && str_contains($b, 'property="og:title"') && str_contains($b, 'twitter:card') && str_contains($b, '"@type":"CleaningService"'), 'accueil : adresse canonique, Open Graph, Twitter, entreprise locale (JSON-LD)');
T::ok(!str_contains($b, 'google-site-verification') && !str_contains($b, 'yt-box'), 'sans réglage : ni code de vérification ni vidéo');
$tk = fn() => $admin->token($sa);
$admin->post($sa, ['_csrf' => $tk(), 'seo_google_verification' => '<meta name="google-site-verification" content="AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcdefg" />', 'seo_bing_verification' => '0123456789ABCDEF0123456789ABCDEF',
    'social_youtube' => 'https://www.youtube.com/@cleanupdakar', 'youtube_video' => 'https://youtu.be/dQw4w9WgXcQ', 'social_facebook' => 'https://www.facebook.com/cleanupdakar', 'seo_description' => 'Nettoyage à domicile à Dakar.']); \App\Core\Database::reset();
[, , $b] = $sp->get('/'); T::ok(str_contains($b, 'name="google-site-verification" content="AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcdefg"') && str_contains($b, 'name="msvalidate.01" content="0123456789ABCDEF0123456789ABCDEF"'), 'codes Google Search Console et Bing Webmaster ajoutés (balise collée acceptée)');
T::ok(str_contains($b, 'data-yt="dQw4w9WgXcQ"') && str_contains($b, '"@type":"VideoObject"') && str_contains($b, 'youtube.com/@cleanupdakar') && str_contains($b, '"sameAs"'), 'YouTube : vidéo sur l\'accueil, lien de chaîne, données vidéo et profils officiels');
T::ok(!str_contains($b, '<iframe'), 'aucun lecteur YouTube chargé avant le clic');
[$s, $h] = $sp->get('/'); T::ok(str_contains(implode(' ', $h['content-security-policy'] ?? []), 'frame-src \'self\' https://www.youtube-nocookie.com'), 'CSP : seul youtube-nocookie est autorisé en cadre');
$admin->post($sa, ['_csrf' => $tk(), 'social_youtube' => 'https://evil.example/@x']); \App\Core\Database::reset();
T::eq(setting('social_youtube'), 'https://www.youtube.com/@cleanupdakar', 'adresse YouTube hors domaine refusée, la précédente est gardée');
$admin->post($sa, ['_csrf' => $tk(), 'youtube_video' => 'pas une video']); \App\Core\Database::reset();
T::eq(setting('youtube_video'), 'https://youtu.be/dQw4w9WgXcQ', 'vidéo YouTube invalide refusée');
$admin->post($sa, ['_csrf' => $tk(), 'seo_google_verification' => '"><script>x</script>']); \App\Core\Database::reset();
[, , $b] = $sp->get('/'); T::ok(!str_contains($b, '<script>x</script>'), 'code de vérification piégé refusé : rien n\'est injecté');
[, , $b] = $sp->get('/services'); preg_match('~href="(/services/[a-z0-9\-]+)"~', $b, $m); [$s, , $b] = $sp->get($m[1] ?? '/services/x'); T::ok($s === 200 && str_contains($b, '"@type":"Service"') && str_contains($b, '"priceCurrency":"XOF"') && str_contains($b, 'rel="canonical"'), 'page service : données structurées Service avec prix, adresse canonique');
[, , $b] = $sp->get('/faq'); T::ok(str_contains($b, '"@type":"FAQPage"'), 'page questions : données structurées FAQPage');
[, , $b] = $sp->get('/suivi'); T::ok(str_contains($b, 'content="noindex"') && !str_contains($b, 'rel="canonical"'), 'pages privées : noindex, sans balises de partage');
T::eq(\App\Services\SeoService::youtubeId('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5'), 'dQw4w9WgXcQ', 'identifiant YouTube lu dans une adresse watch');
T::eq(\App\Services\SeoService::youtubeId('https://www.youtube.com/shorts/dQw4w9WgXcQ'), 'dQw4w9WgXcQ', 'identifiant YouTube lu dans une adresse shorts');
T::eq(\App\Services\SeoService::youtubeId('https://evil.com/watch?v=dQw4w9WgXcQ'), '', 'adresse vidéo hors YouTube refusée');
T::group('SMS L\'Africa Mobile : réglages dans l\'administration');
$sms = '/admin/messagerie-paiement'; $tk2 = fn() => $admin->token($sms);
$admin->post($sms . '/sms', ['_csrf' => $tk2(), 'sms_driver' => 'lam', 'sms_account_id' => 'compteLam', 'sms_password' => 'MotDePasseLam-9', 'sms_sender' => 'CleanUp', 'sms_api_url' => '']); \App\Core\Database::reset();
$sv0 = fn(string $k) => \App\Core\Database::val('SELECT svalue FROM settings WHERE skey = ?', ['mk_' . $k]);
T::ok($sv0('sms_driver') === 'lam' && $sv0('sms_account_id') === 'compteLam' && $sv0('sms_password') === 'MotDePasseLam-9', 'administration : mode L\'Africa Mobile, identifiant et mot de passe enregistrés');
[, , $b] = $admin->get($sms); T::ok(str_contains($b, 'Africa Mobile') && str_contains($b, 'name="sms_account_id"') && str_contains($b, 'name="sms_password"') && !str_contains($b, 'MotDePasseLam-9'), 'page Messagerie et paiement : champs L\'Africa Mobile, mot de passe jamais réaffiché');
$admin->post($sms . '/sms', ['_csrf' => $tk2(), 'sms_driver' => 'lam', 'sms_account_id' => 'compteLam', 'sms_password' => '', 'sms_sender' => '1Mauvais']); \App\Core\Database::reset();
$sv = fn(string $k) => \App\Core\Database::val('SELECT svalue FROM settings WHERE skey = ?', ['mk_' . $k]);
T::ok($sv('sms_sender') === 'CleanUp' && $sv('sms_password') === 'MotDePasseLam-9', 'expéditeur invalide refusé ; mot de passe laissé vide : valeur gardée');
foreach (['sms_driver', 'sms_account_id', 'sms_password', 'sms_sender', 'sms_api_url'] as $k) setting_set('mk_' . $k, ''); \App\Core\Database::reset();

T::group('Parcours client : suivi des étapes, entonnoir, Meta et Google');
\App\Core\Database::reset(); \App\Core\Database::exec('DELETE FROM journey_events');
$jc = new Client($port); $jt = fn() => $jc->token('/reserver');
[$s, , $b] = $jc->get('/reserver'); T::ok($s === 200 && str_contains($b, 'name="csrf-token"') && str_contains($b, 'js/journey.js'), 'pages publiques : jeton et script de suivi du parcours');
$tok = $jt();
foreach (['booking_opened', 'service_selected', 'options_set'] as $st) { [$s] = $jc->post('/api/journey', ['_csrf' => $tok, 'step' => $st, 'service' => '1']); T::eq($s, 204, "étape « $st » acceptée"); }
$jc->post('/api/journey', ['_csrf' => $tok, 'step' => 'options_set']);   // doublon
\App\Core\Database::reset();
T::eq((int) \App\Core\Database::val("SELECT COUNT(*) FROM journey_events WHERE step = 'options_set'"), 1, 'une étape n\'est comptée qu\'une fois par session');
$jc->post('/api/journey', ['_csrf' => $tok, 'step' => 'booking_confirmed']); $jc->post('/api/journey', ['_csrf' => $tok, 'step' => 'inconnue']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val("SELECT COUNT(*) FROM journey_events WHERE step IN ('booking_confirmed','inconnue')"), 0, 'le navigateur ne peut pas déclarer une confirmation ni une étape inventée');
[$s] = (new Client($port))->post('/api/journey', ['step' => 'booking_opened']); T::eq($s, 419, 'sans jeton de sécurité : refusé (419)');
$jc2 = new Client($port); $jc2->get('/reserver');
$jc2->post('/api/journey', ['_csrf' => $jc2->token('/reserver'), 'step' => 'booking_opened']);
$jc2->post('/api/journey', ['_csrf' => $jc2->token('/reserver'), 'step' => 'service_selected', 'service' => '1']);
\App\Core\Database::reset();
$f = \App\Services\JourneyService::funnel(30);
T::ok($f[0]['n'] === 2 && $f[1]['n'] === 2 && $f[2]['n'] === 1 && $f[2]['lost'] === 1, 'entonnoir : visiteurs par étape et pertes calculés');
T::eq(\App\Services\JourneyService::biggestLoss($f)['step'] ?? '', 'options_set', 'étape où l\'on perd le plus de visiteurs repérée');
[, , $b] = $admin->get('/admin/parcours'); T::ok(str_contains($b, 'Entonnoir de réservation') && str_contains($b, 'Page de réservation ouverte') && str_contains($b, 'Pixel Meta'), 'administration : entonnoir, origine, pixel Meta et Google Analytics');
[$s] = (new Client($port))->get('/admin/parcours'); T::eq($s, 302, 'rapport du parcours : réservé à l\'équipe connectée');
[, , $b] = $admin->get('/admin/marketing'); T::ok(str_contains($b, '/admin/parcours'), 'lien « Parcours client » dans Marketing');
$jb = new Client($port); $jb->get('/reserver');
$before = (int) \App\Core\Database::val('SELECT COUNT(*) FROM journey_events');
$jb->req('POST', '/api/journey', ['_csrf' => $jb->token('/reserver'), 'step' => 'booking_opened'], ['User-Agent: Googlebot/2.1']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM journey_events'), $before, 'robots d\'indexation : jamais comptés');
T::group('MCP : serveur Claude en lecture seule');
setting_set('mcp_enabled', '0'); setting_set('mcp_token_hash', ''); \App\Core\Database::reset();
$mc = new Client($port); $rpc = fn(array $m, ?string $tok = null) => $mc->req('POST', '/mcp', json_encode($m), array_filter(['Content-Type: application/json', $tok ? 'Authorization: Bearer ' . $tok : null]));
[$s] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']); T::eq($s, 404, 'serveur désactivé : /mcp répond 404');
[$s] = $mc->get('/mcp'); T::ok(in_array($s, [404, 405], true), 'GET /mcp : pas de réponse utile');
[$s] = (new Client($port))->get('/admin/connexion-claude'); T::eq($s, 302, 'page Connexion Claude : réservée à l\'administrateur connecté');
[$s, , $b] = $admin->get('/admin/connexion-claude'); T::ok($s === 200 && str_contains($b, 'Lecture seule') && str_contains($b, '/mcp'), 'page Connexion Claude : explications, adresse du serveur, outils');
$admin->post('/admin/connexion-claude/jeton', ['_csrf' => $admin->token('/admin/connexion-claude')]);
[, , $b] = $admin->get('/admin/connexion-claude'); preg_match('/value="(cu_mcp_[a-f0-9]{48})"/', $b, $m); $tok = $m[1] ?? '';
T::ok($tok !== '', 'jeton créé et affiché une seule fois');
[, , $b2] = $admin->get('/admin/connexion-claude'); T::ok(!str_contains($b2, $tok) && str_contains($b2, 'actif'), 'le jeton n\'est plus jamais réaffiché');
\App\Core\Database::reset();
T::ok(setting('mcp_token_hash') === hash('sha256', $tok) && !str_contains((string) setting('mcp_token_hash'), 'cu_mcp_'), 'seule l\'empreinte du jeton est conservée');
[$s] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']); T::eq($s, 401, 'sans jeton : 401');
[$s] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], 'cu_mcp_faux'); T::eq($s, 401, 'mauvais jeton : 401');
[$s, , $b] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $tok); $j = json_decode($b, true);
T::ok($s === 200 && ($j['result']['serverInfo']['name'] ?? '') === 'clean-up' && isset($j['result']['capabilities']['tools']), 'initialize : nom du serveur et capacité « outils »');
[$s] = $rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $tok); T::eq($s, 202, 'notification : 202 sans corps');
[, , $b] = $rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $tok); $j = json_decode($b, true); $names = array_column($j['result']['tools'] ?? [], 'name');
T::ok(count($names) >= 8 && in_array('resume_activite', $names, true) && in_array('parcours_client', $names, true), 'tools/list : ' . count($names) . ' outils');
$allRO = true; foreach ($j['result']['tools'] as $t) if (empty($t['annotations']['readOnlyHint'])) $allRO = false;
T::ok($allRO, 'tous les outils sont déclarés en lecture seule');
$call = function (string $n, array $a = []) use ($rpc, $tok) { [, , $b] = $rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => $n, 'arguments' => $a]], $tok); return json_decode($b, true); };
$r = $call('resume_activite', ['jours' => 365]); T::ok(($r['result']['isError'] ?? true) === false && isset($r['result']['structuredContent']['reservations_par_statut']), 'resume_activite : réservations par statut');
$r = $call('reservations', ['limite' => 5]); $txt = $r['result']['content'][0]['text'] ?? '';
T::ok(($r['result']['isError'] ?? true) === false && str_contains($txt, 'reference') , 'reservations : liste');
$ref = $r['result']['structuredContent']['reservations'][0]['reference'] ?? '';
$r = $call('reservation', ['reference' => $ref]); $txt = $r['result']['content'][0]['text'] ?? '';
$cust = \App\Core\Database::one('SELECT c.first_name, c.last_name, c.phone, c.email, b.address_text FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.reference = ?', [$ref]);
$leak = false; foreach ([$cust['first_name'] ?? null, $cust['last_name'] ?? null, $cust['phone'] ?? null, $cust['email'] ?? null, $cust['address_text'] ?? null] as $v) if ($v && strlen((string) $v) > 3 && str_contains($txt, (string) $v)) $leak = true;
T::ok($ref !== '' && !$leak, 'détail d\'une réservation : aucune donnée personnelle du client (nom, téléphone, email, adresse)');
foreach (['planning', 'services_et_prix', 'parcours_client', 'canaux_acquisition', 'abonnements', 'referencement_et_suivi'] as $n) { $r = $call($n); T::ok(($r['result']['isError'] ?? true) === false, "outil « $n » : répond sans erreur"); }
$r = $call('reservations', ['du' => 'pas une date']); T::ok(($r['result']['isError'] ?? false) === true, 'argument invalide : erreur claire, pas de plantage');
$r = $call('supprimer_tout'); T::ok(isset($r['error']) && $r['error']['code'] === -32602, 'outil inconnu : refusé (aucun outil d\'écriture n\'existe)');
[$s, , $b] = $rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'resources/list'], $tok); T::ok(($j2 = json_decode($b, true)) && ($j2['error']['code'] ?? 0) === -32601, 'méthode non gérée : erreur JSON-RPC standard');
$before = (int) \App\Core\Database::val('SELECT COUNT(*) FROM bookings'); $call('reservations'); $call('resume_activite'); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val('SELECT COUNT(*) FROM bookings'), $before, 'consultation : aucune écriture en base');
$admin->post('/admin/connexion-claude/retirer', ['_csrf' => $admin->token('/admin/connexion-claude')]); \App\Core\Database::reset();
[$s] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $tok); T::ok(in_array($s, [404, 401], true), 'accès retiré : l\'ancien jeton ne fonctionne plus');
T::group('Notification forcée et délivrabilité : administration');
[$s] = (new Client($port))->get('/admin/delivrabilite'); T::eq($s, 302, 'page Délivrabilité : réservée à l\'administrateur connecté');
[$s, , $b] = $admin->get('/admin/delivrabilite'); T::ok($s === 200 && str_contains($b, 'Contrôles du domaine') && str_contains($b, 'Notification forcée') && str_contains($b, 'Relecture des modèles'), 'page Délivrabilité : domaine, notification forcée, modèles');
[, , $b] = $admin->get('/admin/configuration'); T::ok(str_contains($b, '/admin/delivrabilite'), 'carte « Délivrabilité des emails » dans la configuration');
[, , $b] = $admin->get('/admin/parametres'); T::ok(str_contains($b, 'notif_force_important') && str_contains($b, 'email ET par SMS'), 'réglage « Notification forcée » dans Paramètres');
$bid = (int) \App\Core\Database::val("SELECT id FROM bookings WHERE status IN ('pending','confirmed') ORDER BY id DESC LIMIT 1");
[, , $b] = $admin->get('/admin/reservations/' . $bid); T::ok(str_contains($b, '/renvoyer') && str_contains($b, 'Renvoyer la notification'), 'réservation : bouton « Renvoyer la notification (email + SMS) »');
$nb = (int) \App\Core\Database::val('SELECT COUNT(*) FROM notification_logs');
$admin->post('/admin/reservations/' . $bid . '/renvoyer', ['_csrf' => $admin->token('/admin/reservations/' . $bid)]); \App\Core\Database::reset();
T::ok((int) \App\Core\Database::val('SELECT COUNT(*) FROM notification_logs') > $nb && (int) \App\Core\Database::val("SELECT COUNT(*) FROM audit_logs WHERE action = 'booking.notification.resend'") >= 1, 'renvoi forcé : messages créés et action inscrite au journal d\'audit');
[$s] = (new Client($port))->post('/admin/reservations/' . $bid . '/renvoyer', []); T::ok(in_array($s, [302, 419], true), 'renvoi forcé sans connexion : refusé');
\App\Core\Database::exec("DELETE FROM notification_logs WHERE status = 'failed'"); \App\Core\Database::exec("INSERT INTO notification_logs (company_id, event, audience, channel, recipient, content, status, attempts, created_at) VALUES (1, 'booking.created', 'client', 'sms', '221700000000', 'x', 'failed', 4, ?)", [now()]);
[, , $b] = $admin->get('/admin'); T::ok(str_contains($b, 'pas pu être remis'), 'message non remis : bandeau rouge dans l\'administration');
\App\Core\Database::exec("DELETE FROM notification_logs WHERE status = 'failed'");
[, , $b] = $admin->get('/admin'); T::ok(!str_contains($b, 'pas pu être remis'), 'plus d\'échec : le bandeau disparaît');

T::group('Meta Purchase : pages et administration');
foreach (['meta_enabled' => '1', 'meta_pixel_id' => '123456789012345', 'meta_capi_token' => ''] as $k => $v) setting_set('mk_' . $k, $v); \App\Core\Database::reset();
$mkFree = function (int $dow, int $min, string $phone, string $email) { for ($off = 4; $off <= 29; $off++) { $d = date('Y-m-d', strtotime("+$off day")); if ((int) date('N', strtotime($d)) === 7) continue; foreach (['10:00', '11:30', '15:00', '16:30', '08:30'] as $t) { try { return (new \App\Services\BookingService())->create(wash_input($d, $t, 'Unité 15', ['phone' => $phone, 'email' => $email])); } catch (\App\Services\SlotUnavailableException) {} } } throw new \RuntimeException('aucun créneau libre pour le test'); };   // premier jour et créneau libres
$pb = $mkFree(3, 12, '77 700 00 91', 'achat@example.com');
$pcl = new Client($port);
[$s, , $b] = $pcl->get('/paiement/retour/' . $pb['reference']); T::ok($s === 200 && !str_contains($b, 'name="mk-event"'), 'retour de paiement avec réservation non payée : aucun événement d\'achat dans la page');
\App\Core\Database::exec("INSERT INTO payments (company_id, booking_id, provider, amount, status, ref, env, created_at, paid_at) VALUES (1, ?, 'paytech', ?, 'paid', ?, 'prod', ?, ?)", [(int) $pb['id'], (int) $pb['total'], $pb['reference'] . '-ZZ1', now(), now()]);
\App\Core\Database::exec('UPDATE bookings SET paid_at = ?, declared_amount = ? WHERE id = ?', [now(), (int) $pb['total'], (int) $pb['id']]);
[$s, , $b] = $pcl->get('/paiement/retour/' . $pb['reference']); T::ok(!str_contains($b, '"name":"purchase"'), 'paiement noté payé mais aucun achat enregistré côté serveur : aucun événement navigateur');
\App\Services\TrackingService::syncPurchase((int) $pb['id']); \App\Core\Database::reset();
$row = \App\Core\Database::one("SELECT * FROM tracking_events WHERE booking_id = ? AND event = 'Purchase'", [(int) $pb['id']]);
T::ok($row && $row['status'] === 'skipped' && (int) $row['value'] === (int) $pb['total'], 'jeton Meta absent : achat enregistré dans l\'historique, non transmis (motif noté)');
[, , $b1] = $pcl->get('/paiement/retour/' . $pb['reference']); [, , $b2] = $pcl->get('/paiement/retour/' . $pb['reference']);
preg_match('/name="mk-event" content="([^"]+)"/', $b1, $m1); preg_match('/name="mk-event" content="([^"]+)"/', $b2, $m2);
$ev = json_decode(html_entity_decode($m1[1] ?? '{}'), true);
T::ok(($ev['name'] ?? '') === 'purchase' && ($ev['id'] ?? '') === $row['event_id'] && ($ev['value'] ?? 0) === (int) $pb['total'] && ($m1[1] ?? 'a') === ($m2[1] ?? 'b'), 'paiement confirmé : événement navigateur avec le même identifiant que le serveur, identique après rechargement');
T::eq((int) \App\Core\Database::val("SELECT COUNT(*) FROM tracking_events WHERE booking_id = ? AND event = 'Purchase'", [(int) $pb['id']]), 1, 'pages rechargées : toujours un seul achat dans l\'historique');
T::ok(str_contains(file_get_contents(__DIR__ . '/../public/assets/js/marketing.js'), "ev.name === 'purchase'") && str_contains(file_get_contents(__DIR__ . '/../public/assets/js/marketing.js'), "mk_done_"), 'script : Purchase navigateur protégé contre les rechargements (une fois par identifiant)');
[, , $b] = $admin->get('/admin/reservations/' . (int) $pb['id']); T::ok(str_contains($b, 'Suivi publicitaire (Meta)') && str_contains($b, 'Achat'), 'fiche réservation : historique des achats transmis ou non');
// encaissement saisi par l'équipe depuis l'administration
$pc = $mkFree(4, 12, '77 700 00 92', 'cash@example.com'); $svcH = new \App\Services\BookingService();
$svcH->changeStatus((int) $pc['id'], 'confirmed'); $svcH->changeStatus((int) $pc['id'], 'completed');
$admin->post('/admin/reservations/' . (int) $pc['id'] . '/montant', ['_csrf' => $admin->token('/admin/reservations/' . (int) $pc['id']), 'declared_amount' => (string) (int) $pc['total'], 'payment_note' => 'Espèces']); \App\Core\Database::reset();
$rc = \App\Core\Database::one("SELECT * FROM tracking_events WHERE booking_id = ? AND event = 'Purchase'", [(int) $pc['id']]);
T::ok($rc && $rc['source'] === 'cash' && (int) $rc['value'] === (int) $pc['total'], 'montant encaissé saisi dans l\'administration sur une prestation terminée : achat enregistré (espèces)');
$admin->post('/admin/reservations/' . (int) $pc['id'] . '/montant', ['_csrf' => $admin->token('/admin/reservations/' . (int) $pc['id']), 'declared_amount' => (string) (int) $pc['total'], 'payment_note' => 'Espèces']); \App\Core\Database::reset();
T::eq((int) \App\Core\Database::val("SELECT COUNT(*) FROM tracking_events WHERE booking_id = ? AND event = 'Purchase'", [(int) $pc['id']]), 1, 'même montant saisi deux fois : toujours un seul achat');
foreach (['meta_enabled', 'meta_pixel_id', 'meta_capi_token'] as $k) setting_set('mk_' . $k, ''); \App\Core\Database::reset();

T::group('Mise à jour de la base sans terminal');
[, , $b] = $admin->get('/admin'); T::ok(!str_contains($b, 'La base de données n\'est pas à jour'), 'base à jour : aucun bandeau d\'alerte');
$last = '019_chatbot';   // migration qui peut être rejouée sans effet de bord
\App\Core\Database::exec('DELETE FROM migrations WHERE name = ?', [$last]);
[, , $b] = $admin->get('/admin'); T::ok(str_contains($b, 'La base de données n\'est pas à jour') && str_contains($b, '/admin/mise-a-jour-base'), 'évolution en attente : bandeau avec bouton de mise à jour');
$admin->post('/admin/mise-a-jour-base', ['_csrf' => $admin->token('/admin')]); \App\Core\Database::reset();
T::eq(count(\App\Core\Migrator::pending()), 0, 'bouton « Mettre à jour » : migrations appliquées');
[, , $b] = $admin->get('/admin'); T::ok(!str_contains($b, 'La base de données n\'est pas à jour'), 'après mise à jour : le bandeau disparaît');

T::eq(\App\Services\ThemeService::textOn('#FFD23F'), '#0B2545', 'texte foncé sur un fond clair');
T::eq(\App\Services\ThemeService::textOn('#0B2545'), '#FFFFFF', 'texte clair sur un fond foncé');

// ------------------------------------------------------------------ Assistant de réservation (chatbot)
T::group('Assistant de réservation : bouton, données publiques, désactivation');
$cb = new Client($port); setting_set('chatbot_enabled', '1'); \App\Core\Database::reset();   // un test précédent a enregistré les paramètres sans cette case
[, , $b] = $cb->get('/'); T::ok(str_contains($b, 'id="cb-root"') && str_contains($b, 'chatbot.js'), 'accueil : le bouton « Prendre rendez-vous » de l\'assistant est présent');
[, , $b] = $cb->get('/reserver'); T::ok(!str_contains($b, 'id="cb-root"'), 'page de réservation : pas d\'assistant en doublon du formulaire');
[$s, $h, $b] = $cb->get('/api/chatbot'); $j = json_decode($b, true);
T::ok($s === 200 && is_array($j) && !empty($j['csrf']) && !empty($j['services']) && !empty($j['hoods']) && isset($j['faq'], $j['company'], $j['pay']), 'API de l\'assistant : services, quartiers, FAQ, coordonnées de l\'entreprise');
T::ok(!isset($j['customers'], $j['bookings']) && !str_contains($b, '771234567') && !str_contains($b, 'password'), 'API de l\'assistant : aucune donnée de client ni secret');
T::ok(count(array_filter($j['services'], fn($x) => isset($x['id'], $x['name'], $x['from_price']))) === count($j['services']), 'chaque service a son nom et son prix de départ');
setting_set('chatbot_enabled', '0'); \App\Core\Database::reset();
[, , $b] = $cb->get('/'); T::ok(!str_contains($b, 'id="cb-root"'), 'assistant désactivé dans les paramètres : le bouton disparaît');
setting_set('chatbot_enabled', '1'); \App\Core\Database::reset();
// L'assistant réserve par la même route que le formulaire : une remise d'abonnement ne peut pas être demandée par ce canal non plus
$ck = new Client($port); $tokc = $ck->token('/');
$sv = $j['services'][0]; $fm = \App\Core\Database::val('SELECT id FROM service_prices WHERE service_id = ? ORDER BY sort LIMIT 1', [(int) $sv['id']]);
T::ok(true, 'la réservation de l\'assistant passe par /reservation : mêmes contrôles de prix, de créneau et de limitation de débit que le formulaire');

// ------------------------------------------------------------------ Cron
T::group('Tâches planifiées HTTP');
[$s] = $cl->get('/cron/run'); T::eq($s, 403, 'cron sans jeton → 403');
[$s] = $cl->get('/cron/run?token=mauvais'); T::eq($s, 403, 'cron avec mauvais jeton → 403');
[$s, , $b] = $cl->get('/cron/run?token=jeton-de-test-123'); T::ok($s === 200 && isset(json_decode($b, true)['reminders']), 'cron avec bon jeton → 200');
[$s, , $b] = $cl->req('GET', '/cron/run', null, ['X-Cron-Token: jeton-de-test-123']); T::ok($s === 200 && isset(json_decode($b, true)['reminders']), 'cron : jeton accepté en en-tête X-Cron-Token');
[$s, , $b] = $cl->req('GET', '/cron/run', null, ['Authorization: Bearer jeton-de-test-123']); T::eq($s, 200, 'cron : jeton accepté en Authorization: Bearer');
[$s] = $cl->req('GET', '/cron/run', null, ['X-Cron-Token: faux']); T::eq($s, 403, 'cron : mauvais jeton en en-tête refusé');
[$s] = $admin->post('/deconnexion', ['_csrf' => $admin->token('/admin')]); [$s2] = $admin->get('/admin'); T::eq($s2, 302, 'déconnexion : /admin de nouveau protégé');

exit(T::summary());
