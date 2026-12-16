<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\Ambassador;
use App\Services\AmbassadorPerformanceService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Statistiques" of the ambassadors: one card per ambassador with their customers, existing-customer
 * bookings and commissions, best performer (most new customers) first.
 */
#[Layout('components.layouts.back-office')]
class AmbassadorStatistics extends Component
{
    /**
     * @return Collection<int, Ambassador>
     */
    #[Computed]
    public function ambassadorStatistics(): Collection
    {
        return app(AmbassadorPerformanceService::class)->getAmbassadorStatistics();
    }

    public function render(): View
    {
        PermissionName::ViewAmbassadors->authorizeForCurrentUser();

        return view('livewire.back-office.ambassador-statistics')->title('Statistiques des ambassadeurs — Back Office');
    }
}
