<?php

namespace App\Http\Controllers;

use App\Enums\PermissionName;
use App\Models\Incident;
use App\Models\IncidentCustomer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports the customers an incident touched, restricted to the ones ticked on the incidents page (`customers`
 * query value: comma-separated incident-customer ids) in the format given by `format`:
 * - "pdf" (default): printable page (browser print dialog -> "Enregistrer au format PDF"), like the bookings export;
 * - "text": plain-text file, one customer per line.
 * The third option, "Format de contact", is the copyable phone list shown on the page itself.
 */
class IncidentCustomersExportController extends Controller
{
    public function __invoke(Incident $incident, Request $request): Response
    {
        PermissionName::ManageIncidents->authorizeForCurrentUser();

        $requestedIncidentCustomerIds = collect(explode(',', (string) $request->query('customers')))
            ->map(fn (string $incidentCustomerId): int => (int) $incidentCustomerId)
            ->filter();

        $customerRows = IncidentCustomer::query()
            ->where('incident_id', $incident->id)
            ->whereIn('id', $requestedIncidentCustomerIds->all())
            ->with(['customer', 'booking.bus'])
            ->orderBy('id')
            ->get()
            ->map(fn (IncidentCustomer $incidentCustomer): array => [
                'fullName' => normalize_passenger_display_name((string) $incidentCustomer->customer?->full_name),
                'phoneNumber' => $incidentCustomer->customer?->phone_number,
                'seatNumber' => $incidentCustomer->booking?->seat_number,
                'busName' => $incidentCustomer->booking?->bus?->name,
                'followUpLabel' => $incidentCustomer->follow_up_status->label(),
                'notes' => $incidentCustomer->notes,
                'compensationDecision' => $incidentCustomer->compensation_decision,
            ])
            ->all();

        $documentTitle = 'Incident — '.$incident->title;
        $headerLines = [
            $incident->incidentType->name.' · '.$incident->occurred_at->translatedFormat('d F Y à H:i'),
            'Départ : '.($incident->depart?->identifier(with_trajet_prefix: true) ?? '—'),
        ];
        $fileNameWithoutExtension = Str::slug('incident-'.$incident->title.'-clients');

        if ($request->query('format') === 'text') {
            $textLines = [...[$documentTitle], ...$headerLines, count($customerRows).' client(s)', ''];
            foreach ($customerRows as $customerRow) {
                $textLines[] = implode(' | ', [
                    $customerRow['fullName'],
                    $customerRow['phoneNumber'] ?? '—',
                    $customerRow['busName'] ?? '—',
                    $customerRow['followUpLabel'],
                ]);
            }

            return response(implode("\n", $textLines)."\n")
                ->header('Content-Type', 'text/plain; charset=UTF-8')
                ->header('Content-Disposition', 'attachment; filename="'.$fileNameWithoutExtension.'.txt"');
        }

        return response(view('back-office.exports.incident-customers', [
            'documentTitle' => $documentTitle,
            'headerLines' => $headerLines,
            'customerRows' => $customerRows,
            'downloadFileName' => $fileNameWithoutExtension.'.pdf',
        ])->render())->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
