<?php
declare(strict_types=1);
namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Services\{DeliverabilityService, NotificationService};

/** « Mes emails arrivent-ils en boîte de réception ? » : contrôles du domaine, relecture des modèles, rappel de la notification forcée. */
final class DeliverabilityController extends Controller
{
    public function index(): void
    {
        $this->admin('admin/deliverability', ['title' => 'Délivrabilité des emails', 'checks' => DeliverabilityService::check(), 'templates' => DeliverabilityService::templates(),
            'forced' => NotificationService::forceImportant(), 'important' => array_map(fn($e) => NotificationService::EVENTS[$e], NotificationService::IMPORTANT)]);
    }
}
