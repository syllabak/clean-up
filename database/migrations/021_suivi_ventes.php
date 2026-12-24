<?php
// Historique des événements publicitaires liés aux ventes (Meta) : un événement ne part qu'une fois (clé unique), avec son montant, son consentement et son état.
use App\Core\{Database, Migrator};

return function (): void {
    $x = fn(string $sql) => Database::pdo()->exec(Migrator::translate($sql));
    $x("CREATE TABLE tracking_events (id {{PK}}, company_id INT NOT NULL DEFAULT 1, booking_id INT NULL, event VARCHAR(30) NOT NULL, event_id VARCHAR(90) NOT NULL, source VARCHAR(10) NULL,
        value INT NOT NULL DEFAULT 0, currency VARCHAR(3) NOT NULL DEFAULT 'XOF', consent TINYINT NOT NULL DEFAULT 0, ip VARCHAR(45) NULL, ua VARCHAR(255) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INT NOT NULL DEFAULT 0, reason VARCHAR(255) NULL, event_time DATETIME NULL, created_at DATETIME NOT NULL, sent_at DATETIME NULL) {{ENGINE}}");
    $x('CREATE UNIQUE INDEX uq_tracking_event ON tracking_events (event, event_id)');
    $x('CREATE INDEX idx_tracking_booking ON tracking_events (booking_id)');
};
