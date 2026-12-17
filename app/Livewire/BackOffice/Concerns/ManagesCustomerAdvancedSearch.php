<?php

namespace App\Livewire\BackOffice\Concerns;

use App\Models\Booking;
use App\Models\Customer;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Recherche avancée" of the Clients page: a sentence-like list of criteria
 * ("Trouver les clients dont le nom ressemble à … ET qui ont plus de 3 voyages …"),
 * each joined to the previous one with ET / OU and evaluated strictly left to right.
 *
 * The dialog edits a draft; only "Rechercher" copies it to the applied criteria, so typing
 * never queries the database. Every criterion is translated to a query constraint (nothing
 * is filtered in memory).
 */
trait ManagesCustomerAdvancedSearch
{
    public const CRITERION_NAME = 'name';

    public const CRITERION_PHONE = 'phone';

    public const CRITERION_EMAIL = 'email';

    public const CRITERION_GENDER = 'gender';

    public const CRITERION_CATEGORY = 'category';

    public const CRITERION_TAG = 'tag';

    public const CRITERION_TRIPS = 'trips';

    public const CRITERION_CREATED_PERIOD = 'created_period';

    public const CRITERION_TRAVEL_PERIOD = 'travel_period';

    public const MAXIMUM_CRITERIA = 8;

    public bool $showAdvancedSearchModal = false;

    /**
     * @var array<int, array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}>
     */
    public array $draftCriteria = [];

    /**
     * @var array<int, array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}>
     */
    public array $appliedCriteria = [];

    /**
     * @return array<string, string>
     */
    public function criterionTypeLabels(): array
    {
        return [
            self::CRITERION_NAME => 'Dont le nom ressemble à',
            self::CRITERION_PHONE => 'Dont le téléphone contient',
            self::CRITERION_EMAIL => "Dont l'email",
            self::CRITERION_GENDER => 'Qui est',
            self::CRITERION_CATEGORY => 'Dont la catégorie',
            self::CRITERION_TAG => 'Qui a l’étiquette',
            self::CRITERION_TRIPS => 'Qui a voyagé',
            self::CRITERION_CREATED_PERIOD => 'Créé sur la période',
            self::CRITERION_TRAVEL_PERIOD => 'Ayant un voyage sur la période',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function operatorLabelsFor(string $criterionType): array
    {
        return match ($criterionType) {
            self::CRITERION_EMAIL => ['present' => 'est renseigné', 'absent' => "n'est pas renseigné", 'like' => 'ressemble à'],
            self::CRITERION_CATEGORY => ['is' => 'est', 'is_not' => "n'est pas", 'none' => 'est vide (sans catégorie)'],
            self::CRITERION_TAG => ['has' => 'a', 'has_not' => "n'a pas", 'any' => 'a au moins une étiquette', 'none' => "n'a aucune étiquette"],
            self::CRITERION_TRIPS => ['more_than' => 'plus de', 'at_least' => 'au moins', 'exactly' => 'exactement', 'at_most' => 'au plus', 'less_than' => 'moins de'],
            default => [],
        };
    }

    public function openAdvancedSearch(): void
    {
        $this->draftCriteria = $this->appliedCriteria === []
            ? [$this->blankCriterion(self::CRITERION_NAME)]
            : $this->appliedCriteria;
        $this->resetValidation();
        $this->showAdvancedSearchModal = true;
    }

    public function closeAdvancedSearch(): void
    {
        $this->showAdvancedSearchModal = false;
        $this->resetValidation();
    }

    public function addCriterion(): void
    {
        if (count($this->draftCriteria) >= self::MAXIMUM_CRITERIA) {
            return;
        }

        $this->draftCriteria[] = $this->blankCriterion(self::CRITERION_TRIPS);
    }

    public function removeCriterion(int $criterionIndex): void
    {
        unset($this->draftCriteria[$criterionIndex]);
        $this->draftCriteria = array_values($this->draftCriteria);
        $this->resetValidation();

        if ($this->draftCriteria === []) {
            $this->draftCriteria = [$this->blankCriterion(self::CRITERION_NAME)];
        }
    }

    /**
     * Switching the type of a row resets its operator and values to that type's defaults.
     */
    public function updatedDraftCriteria(mixed $newValue, ?string $changedPath = null): void
    {
        if ($changedPath === null || preg_match('/^(\d+)\.type$/', $changedPath, $matches) !== 1) {
            return;
        }

        $criterionIndex = (int) $matches[1];
        $connector = $this->draftCriteria[$criterionIndex]['connector'] ?? 'and';

        $this->draftCriteria[$criterionIndex] = $this->blankCriterion((string) $newValue, $connector);
        $this->resetValidation();
    }

    public function applyAdvancedSearch(): void
    {
        if (! $this->draftCriteriaAreValid()) {
            return;
        }

        $this->appliedCriteria = array_values(array_map(
            fn (array $criterion): array => array_merge($criterion, ['value' => trim($criterion['value'])]),
            $this->draftCriteria,
        ));
        $this->showAdvancedSearchModal = false;
        $this->resetPage();
    }

    public function clearAdvancedSearch(): void
    {
        $this->appliedCriteria = [];
        $this->draftCriteria = [];
        $this->showAdvancedSearchModal = false;
        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Plain-language description of the applied criteria, one sentence fragment per criterion.
     *
     * @return array<int, string>
     */
    public function appliedCriteriaSentences(): array
    {
        return array_map(function (array $criterion, int $criterionIndex): string {
            $connectorWord = $criterionIndex === 0 ? '' : ($criterion['connector'] === 'or' ? 'OU ' : 'ET ');

            return $connectorWord.$this->describeCriterion($criterion);
        }, $this->appliedCriteria, array_keys($this->appliedCriteria));
    }

    /**
     * @param  array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}  $criterion
     */
    private function describeCriterion(array $criterion): string
    {
        $operatorLabel = $this->operatorLabelsFor($criterion['type'])[$criterion['operator']] ?? '';

        return match ($criterion['type']) {
            self::CRITERION_NAME => 'le nom ressemble à « '.$criterion['value'].' »',
            self::CRITERION_PHONE => 'le téléphone contient « '.$criterion['value'].' »',
            self::CRITERION_EMAIL => $criterion['operator'] === 'like'
                ? 'l’email ressemble à « '.$criterion['value'].' »'
                : "l’email {$operatorLabel}",
            self::CRITERION_GENDER => $criterion['value'] === 'F' ? 'est une femme' : 'est un homme',
            self::CRITERION_CATEGORY => $criterion['operator'] === 'none'
                ? 'sans catégorie'
                : "la catégorie {$operatorLabel} « ".($this->categoryOptions[(int) $criterion['value']] ?? '?').' »',
            self::CRITERION_TAG => in_array($criterion['operator'], ['any', 'none'], true)
                ? "{$operatorLabel}"
                : "{$operatorLabel} l’étiquette « ".($this->tagNameFor((int) $criterion['value'])).' »',
            self::CRITERION_TRIPS => "a voyagé {$operatorLabel} {$criterion['value']} fois"
                .$this->describePeriodSuffix($criterion),
            self::CRITERION_CREATED_PERIOD => 'créé '.$this->describePeriod($criterion),
            self::CRITERION_TRAVEL_PERIOD => 'a un voyage '.$this->describePeriod($criterion),
            default => '',
        };
    }

    /**
     * @param  array{startDate: string, endDate: string}  $criterion
     */
    private function describePeriod(array $criterion): string
    {
        return match (true) {
            $criterion['startDate'] !== '' && $criterion['endDate'] !== '' => 'entre le '.$this->frenchDate($criterion['startDate']).' et le '.$this->frenchDate($criterion['endDate']),
            $criterion['startDate'] !== '' => 'à partir du '.$this->frenchDate($criterion['startDate']),
            default => "jusqu'au ".$this->frenchDate($criterion['endDate']),
        };
    }

    /**
     * @param  array{startDate: string, endDate: string}  $criterion
     */
    private function describePeriodSuffix(array $criterion): string
    {
        if ($criterion['startDate'] === '' && $criterion['endDate'] === '') {
            return '';
        }

        return ' '.$this->describePeriod($criterion);
    }

    private function frenchDate(string $isoDate): string
    {
        return Carbon::parse($isoDate)->locale('fr')->translatedFormat('d M Y');
    }

    private function tagNameFor(int $tagId): string
    {
        foreach ($this->tagOptions as $tagOption) {
            if ($tagOption['id'] === $tagId) {
                return $tagOption['name'];
            }
        }

        return '?';
    }

    /**
     * @return array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}
     */
    private function blankCriterion(string $criterionType, string $connector = 'and'): array
    {
        $defaultOperator = match ($criterionType) {
            self::CRITERION_EMAIL => 'present',
            self::CRITERION_CATEGORY => 'is',
            self::CRITERION_TAG => 'has',
            self::CRITERION_TRIPS => 'more_than',
            default => '',
        };

        return [
            'type' => $criterionType,
            'connector' => $connector,
            'operator' => $defaultOperator,
            'value' => $criterionType === self::CRITERION_GENDER ? 'M' : '',
            'startDate' => '',
            'endDate' => '',
        ];
    }

    private function draftCriteriaAreValid(): bool
    {
        $this->resetValidation();
        $isValid = true;

        foreach ($this->draftCriteria as $criterionIndex => $criterion) {
            $value = trim($criterion['value']);
            $errorMessage = match ($criterion['type']) {
                self::CRITERION_NAME, self::CRITERION_PHONE => $value === '' ? 'Saisissez une valeur.' : null,
                self::CRITERION_EMAIL => $criterion['operator'] === 'like' && $value === '' ? 'Saisissez une valeur.' : null,
                self::CRITERION_GENDER => in_array($value, ['M', 'F'], true) ? null : 'Choisissez homme ou femme.',
                self::CRITERION_CATEGORY => $criterion['operator'] !== 'none' && ! array_key_exists((int) $value, $this->categoryOptions) ? 'Choisissez une catégorie.' : null,
                self::CRITERION_TAG => in_array($criterion['operator'], ['has', 'has_not'], true) && $this->tagNameFor((int) $value) === '?' ? 'Choisissez une étiquette.' : null,
                self::CRITERION_TRIPS => ! ctype_digit($value) || (int) $value > 1000 ? 'Saisissez un nombre entier de voyages.' : null,
                self::CRITERION_CREATED_PERIOD, self::CRITERION_TRAVEL_PERIOD => $this->periodErrorMessage($criterion, periodIsRequired: true),
                default => 'Critère inconnu.',
            };

            if ($criterion['type'] === self::CRITERION_TRIPS && $errorMessage === null) {
                $errorMessage = $this->periodErrorMessage($criterion, periodIsRequired: false);
            }

            if ($errorMessage !== null) {
                $this->addError("draftCriteria.{$criterionIndex}.value", $errorMessage);
                $isValid = false;
            }
        }

        return $isValid;
    }

    /**
     * @param  array{startDate: string, endDate: string}  $criterion
     */
    private function periodErrorMessage(array $criterion, bool $periodIsRequired): ?string
    {
        $startDate = $criterion['startDate'];
        $endDate = $criterion['endDate'];

        foreach ([$startDate, $endDate] as $dateText) {
            if ($dateText !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateText) !== 1) {
                return 'Date invalide.';
            }
        }

        if ($periodIsRequired && $startDate === '' && $endDate === '') {
            return 'Indiquez au moins une date de début ou de fin.';
        }

        if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
            return 'La date de début doit précéder la date de fin.';
        }

        return null;
    }

    /**
     * Constrain the customers query with the applied criteria, chained strictly left to right:
     * "A OU B ET C" means "(A OU B) ET C".
     *
     * @param  Builder<Customer>  $customerQuery
     */
    protected function constrainByAppliedCriteria(Builder $customerQuery): void
    {
        $combinedConstraint = null;

        foreach ($this->appliedCriteria as $criterion) {
            $criterionConstraint = $this->constraintForCriterion($criterion);

            if ($combinedConstraint === null) {
                $combinedConstraint = $criterionConstraint;

                continue;
            }

            $previousConstraint = $combinedConstraint;
            $booleanOperator = $criterion['connector'] === 'or' ? 'or' : 'and';
            $combinedConstraint = function (Builder $query) use ($previousConstraint, $criterionConstraint, $booleanOperator): void {
                $query->where($previousConstraint)->where($criterionConstraint, boolean: $booleanOperator);
            };
        }

        if ($combinedConstraint !== null) {
            $customerQuery->where($combinedConstraint);
        }
    }

    /**
     * @param  array{type: string, connector: string, operator: string, value: string, startDate: string, endDate: string}  $criterion
     */
    private function constraintForCriterion(array $criterion): Closure
    {
        $value = $criterion['value'];
        $operator = $criterion['operator'];
        $escapedValue = addcslashes($value, '%_\\');

        return match ($criterion['type']) {
            self::CRITERION_NAME => fn (Builder $query) => $query->where(function (Builder $nameQuery) use ($escapedValue): void {
                // Matches "prénom nom" and "nom prénom", so several words can be typed in any order.
                foreach (preg_split('/\s+/', $escapedValue, -1, PREG_SPLIT_NO_EMPTY) as $nameWord) {
                    $nameQuery->where(fn (Builder $wordQuery) => $wordQuery
                        ->where('prenom', 'like', "%{$nameWord}%")
                        ->orWhere('nom', 'like', "%{$nameWord}%"));
                }
            }),
            self::CRITERION_PHONE => fn (Builder $query) => $query->where('phone_number', 'like', "%{$escapedValue}%"),
            self::CRITERION_EMAIL => fn (Builder $query) => match ($operator) {
                'like' => $query->where('email', 'like', "%{$escapedValue}%"),
                'absent' => $query->where(fn (Builder $emailQuery) => $emailQuery->whereNull('email')->orWhere('email', '')),
                default => $query->whereNotNull('email')->where('email', '!=', ''),
            },
            self::CRITERION_GENDER => fn (Builder $query) => $query->where('sexe', $value),
            self::CRITERION_CATEGORY => fn (Builder $query) => match ($operator) {
                'none' => $query->whereNull('customer_category_id'),
                'is_not' => $query->where(fn (Builder $categoryQuery) => $categoryQuery
                    ->whereNull('customer_category_id')
                    ->orWhere('customer_category_id', '!=', (int) $value)),
                default => $query->where('customer_category_id', (int) $value),
            },
            self::CRITERION_TAG => fn (Builder $query) => match ($operator) {
                'has_not' => $query->whereDoesntHave('tags', fn (Builder $tagQuery) => $tagQuery->whereKey((int) $value)),
                'any' => $query->whereHas('tags'),
                'none' => $query->whereDoesntHave('tags'),
                default => $query->whereHas('tags', fn (Builder $tagQuery) => $tagQuery->whereKey((int) $value)),
            },
            self::CRITERION_TRIPS => fn (Builder $query) => $this->constrainByTripCount($query, $criterion),
            self::CRITERION_CREATED_PERIOD => fn (Builder $query) => $this->constrainByDateRange($query, 'created_at', $criterion),
            self::CRITERION_TRAVEL_PERIOD => fn (Builder $query) => $query->whereHas(
                'bookings',
                fn (Builder $bookingQuery) => $this->constrainBookingsByTravelPeriod($bookingQuery, $criterion),
            ),
            default => fn (Builder $query) => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * A trip is a (non-cancelled) booking; the optional period is the departure date of the trip.
     *
     * @param  Builder<Customer>  $customerQuery
     * @param  array{operator: string, value: string, startDate: string, endDate: string}  $criterion
     */
    private function constrainByTripCount(Builder $customerQuery, array $criterion): void
    {
        $tripCount = (int) $criterion['value'];
        $hasPeriod = $criterion['startDate'] !== '' || $criterion['endDate'] !== '';
        $periodConstraint = $hasPeriod
            ? fn (Builder $bookingQuery) => $this->constrainBookingsByTravelPeriod($bookingQuery, $criterion)
            : null;

        [$comparison, $comparedCount] = match ($criterion['operator']) {
            'more_than' => ['>', $tripCount],
            'at_least' => ['>=', $tripCount],
            'exactly' => ['=', $tripCount],
            'at_most' => ['<=', $tripCount],
            default => ['<', $tripCount],
        };

        $customerQuery->has('bookings', $comparison, $comparedCount, 'and', $periodConstraint);
    }

    /**
     * @param  Builder<Booking>  $bookingQuery
     * @param  array{startDate: string, endDate: string}  $criterion
     */
    private function constrainBookingsByTravelPeriod(Builder $bookingQuery, array $criterion): void
    {
        $bookingQuery->whereHas('depart', fn (Builder $departQuery) => $this->constrainByDateRange($departQuery, 'date', $criterion));
    }

    /**
     * Inclusive start and end days (an empty bound is open).
     *
     * @param  array{startDate: string, endDate: string}  $criterion
     */
    private function constrainByDateRange(Builder $query, string $dateColumn, array $criterion): void
    {
        if ($criterion['startDate'] !== '') {
            $query->where($dateColumn, '>=', Carbon::parse($criterion['startDate'])->startOfDay());
        }

        if ($criterion['endDate'] !== '') {
            $query->where($dateColumn, '<=', Carbon::parse($criterion['endDate'])->endOfDay());
        }
    }
}
