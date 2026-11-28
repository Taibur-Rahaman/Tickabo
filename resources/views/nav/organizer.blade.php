{{-- Phase 3.6 (OD-037): organizer area navigation. Organizer pages only; never an admin or customer link.
     Links come from config('tickabo.navigation.organizer') and render only when their page exists. --}}
@include('nav.bar', ['nav' => app(\App\Modules\Identity\Services\PanelNavigation::class)->area(\App\Modules\Identity\Services\PanelNavigation::ORGANIZER, request())])
