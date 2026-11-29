<?php
// Suivi du parcours client : une ligne par étape franchie par un visiteur (identifiant de session anonyme, aucune donnée personnelle).
use App\Core\{Database, Migrator};

return function (): void {
    $x = fn(string $sql) => Database::pdo()->exec(Migrator::translate($sql));
    $x("CREATE TABLE journey_events (id {{PK}}, company_id INT NOT NULL DEFAULT 1, sid VARCHAR(32) NOT NULL, step VARCHAR(32) NOT NULL, service_id INT NULL,
        source VARCHAR(80) NULL, device VARCHAR(8) NOT NULL DEFAULT 'desktop', created_at DATETIME NOT NULL) {{ENGINE}}");
    $x('CREATE INDEX idx_journey_date ON journey_events (company_id, created_at)');
    $x('CREATE INDEX idx_journey_sid ON journey_events (sid, step)');
};
