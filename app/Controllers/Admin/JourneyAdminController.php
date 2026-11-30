<?php
declare(strict_types=1);
namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Request;
use App\Services\{JourneyService, TrackingService};

/** Parcours client : entonnoir de réservation, actions, origine des visiteurs. */
final class JourneyAdminController extends Controller
{
    public function index(): void
    {
        $days = in_array(Request::int('jours', 30), [7, 30, 90], true) ? Request::int('jours', 30) : 30;
        $device = in_array(Request::str('appareil'), ['mobile', 'desktop'], true) ? Request::str('appareil') : '';
        $funnel = JourneyService::funnel($days, null, $device);
        $actions = []; $c = JourneyService::counts($days, null, $device);
        foreach (JourneyService::ACTIONS as $k => $label) $actions[] = ['label' => $label, 'n' => $c[$k] ?? 0];
        $this->admin('admin/journey', ['title' => 'Parcours client', 'days' => $days, 'device' => $device, 'funnel' => $funnel, 'loss' => JourneyService::biggestLoss($funnel),
            'actions' => $actions, 'sources' => JourneyService::bySource($days), 'pixel' => TrackingService::metaPixel(), 'ga4' => TrackingService::google()['ga4']]);
    }
}
