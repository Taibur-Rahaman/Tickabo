{{-- Phase 3.6 (OD-037): customer area navigation. Customer pages only; never an organizer or admin link.
     Links come from config('tickabo.navigation.customer') and render only when their page exists. --}}
@include('nav.bar', ['nav' => app(\App\Modules\Identity\Services\PanelNavigation::class)->area(\App\Modules\Identity\Services\PanelNavigation::CUSTOMER, request())])
