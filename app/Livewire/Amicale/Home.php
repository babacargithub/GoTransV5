<?php

namespace App\Livewire\Amicale;

use App\Livewire\Amicale\Concerns\ResolvesLoggedInAmicale;
use App\Models\Depart;
use App\Services\AmicalePerformanceService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Amicale space home page: what the amicale has earned and the bookings its members made on its website.
 */
#[Layout('components.layouts.amicale')]
class Home extends Component
{
    use ResolvesLoggedInAmicale;
    use WithPagination;

    #[Computed]
    public function balance(): int
    {
        return app(AmicalePerformanceService::class)->getBalance($this->amicale);
    }

    /**
     * What the company already paid the amicale out of its commissions.
     */
    #[Computed]
    public function totalPaid(): int
    {
        return app(AmicalePerformanceService::class)->getTotalPaid($this->amicale);
    }

    #[Computed]
    public function paidBookingsCount(): int
    {
        return app(AmicalePerformanceService::class)->countPaidBookings($this->amicale);
    }

    /**
     * @return Collection<int, array{depart: Depart, displayed_name: string, trajet_label: string, special_ticket_price: ?int, paid_tickets_count: int}>
     */
    #[Computed]
    public function plannedDeparts(): Collection
    {
        return app(AmicalePerformanceService::class)->getPlannedDeparts($this->amicale);
    }

    /**
     * Public address of the amicale's website, to share with its members.
     */
    #[Computed]
    public function websiteUrl(): string
    {
        return request()->getScheme().'://'.$this->amicale->slug.'.'.config('app.public_website_domain');
    }

    #[Computed]
    public function bookings(): LengthAwarePaginator
    {
        return app(AmicalePerformanceService::class)->paginateBookings($this->amicale);
    }

    public function render(): View
    {
        return view('livewire.amicale.home')->title('Mon espace amicale — Globe One Transport');
    }
}
