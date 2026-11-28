{{-- Phase 3.6 (OD-037): admin area navigation. Admin pages only; never an organizer or customer link.
     Links come from config('tickabo.navigation.admin') and render only when their page exists. --}}
@include('nav.bar', ['nav' => app(\App\Modules\Identity\Services\PanelNavigation::class)->area(\App\Modules\Identity\Services\PanelNavigation::ADMIN, request())])
