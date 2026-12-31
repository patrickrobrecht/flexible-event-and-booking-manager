<?php

namespace App\Models;

use App\Enums\Ability;
use App\Enums\EventType;
use App\Enums\FilterValue;
use App\Enums\Visibility;
use App\Models\QueryBuilder\BuildsQueryFromRequest;
use App\Models\QueryBuilder\SortOptions;
use App\Models\Traits\BelongsToLocation;
use App\Models\Traits\BelongsToOrganization;
use App\Models\Traits\FiltersByRelationExistence;
use App\Models\Traits\HasBookings;
use App\Models\Traits\HasDocuments;
use App\Models\Traits\HasNameAndDescription;
use App\Models\Traits\HasResponsibleUsers;
use App\Models\Traits\HasSlugForRouting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Enums\SortDirection;

/**
 * @property-read int $id
 * @property string $name
 * @property string $slug
 * @property ?string $description
 * @property Visibility $visibility
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?string $website_url
 * @property-read BookingOption[]|Collection $bookingOptions {@see self::bookingOptions()}
 * @property-read ?EventSeries $eventSeries {@see self::eventSeries()}
 * @property-read Collection|Group[] $groups {@see self::groups()}
 * @property-read ?Event $parentEvent {@see self::parentEvent()}
 * @property-read Collection|Event[] $subEvents {@see self::subEvents()}
 */
class Event extends Model
{
    use BelongsToLocation;
    use BelongsToOrganization;
    use BuildsQueryFromRequest;
    use FiltersByRelationExistence;
    use HasBookings;
    use HasDocuments;
    use HasFactory;
    use HasNameAndDescription;
    use HasResponsibleUsers;
    use HasSlugForRouting;

    protected $casts = [
        'groups_count' => 'integer',
        'visibility' => Visibility::class,
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'parent_event_id' => 'integer',
        'event_series_id' => 'integer',
        'organization_id' => 'integer',
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'visibility',
        'started_at',
        'finished_at',
        'website_url',
    ];

    public function bookingOptions(): HasMany
    {
        return $this->hasMany(BookingOption::class, 'event_id');
    }

    public function bookings(): HasManyThrough
    {
        return $this->hasManyThrough(Booking::class, BookingOption::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class, 'event_id')
            ->orderBy('name');
    }

    public function eventSeries(): BelongsTo
    {
        return $this->belongsTo(EventSeries::class, 'event_series_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parentEvent(): BelongsTo
    {
        return $this->belongsTo(__CLASS__, 'parent_event_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function subEvents(): HasMany
    {
        return $this->hasMany(__CLASS__, 'parent_event_id')
            ->orderBy('started_at')
            ->orderBy('finished_at');
    }

    public function scopeDateFrom(Builder $query, Carbon|string $date): Builder
    {
        return $query
            ->where('started_at', '>=', Carbon::parse($date)->startOfDay()->format(self::getDateFormat()))
            ->orWhere(
                fn (Builder $startsBeforeAndEndsAfterSubQuery) => $startsBeforeAndEndsAfterSubQuery
                    ->where('started_at', '<=', Carbon::parse($date)->endOfDay()->format(self::getDateFormat()))
                    ->where('finished_at', '>=', Carbon::parse($date)->startOfDay()->format(self::getDateFormat()))
            );
    }

    public function scopeDateUntil(Builder $query, Carbon|string $date): Builder
    {
        return $query
            ->where('finished_at', '<=', Carbon::parse($date)->endOfDay()->format(self::getDateFormat()))
            ->orWhere(
                fn (Builder $startsBeforeButEndsAfter) => $startsBeforeButEndsAfter
                    ->where('started_at', '<=', Carbon::parse($date)->endOfDay()->format(self::getDateFormat()))
                    ->where('finished_at', '>=', Carbon::parse($date)->startOfDay()->format(self::getDateFormat()))
            );
    }

    public function scopeEventSeries(Builder $query, int|string $eventSeriesId): Builder
    {
        return $this->scopeRelation($query, $eventSeriesId, 'eventSeries', fn (Builder $q) => $q->where('id', '=', $eventSeriesId));
    }

    public function scopeEventType(Builder $query, EventType|string $eventType): Builder
    {
        if (is_string($eventType)) {
            $eventType = EventType::tryFrom($eventType);
        }

        return match ($eventType) {
            EventType::MainEvent => $query->whereNull('parent_event_id'),
            EventType::PartOfEvent => $query->whereNotNull('parent_event_id'),
            EventType::EventWithParts => $query->whereHas('subEvents'),
            EventType::EventWithoutParts => $query->whereDoesntHave('subEvents'),
            default => $query,
        };
    }

    public function deleteWithGroups(): bool
    {
        $this->groups()->delete();
        return $this->delete() === true;
    }

    /**
     * @param array{location_id: int, event_series_id?: int, parent_event_id?: int, organization_id: int} $validatedData
     */
    public function fillAndSave(array $validatedData): bool
    {
        $this->fill($validatedData);
        $this->location()->associate($validatedData['location_id']);
        $this->eventSeries()->associate($validatedData['event_series_id'] ?? null);
        $this->parentEvent()->associate($validatedData['parent_event_id'] ?? null);
        $this->organization()->associate($validatedData['organization_id']);

        if (!$this->save()) {
            return false;
        }

        $this->saveResponsibleUsers($validatedData);
        return true;
    }

    public function findOrCreateGroup(int $groupIndex, int $groupsCount = 1): Group
    {
        $digits = strlen((string) $groupsCount);

        /** @phpstan-ignore return.type */
        return $this->groups()
            ->firstOrCreate([
                'name' => __('Group') . ' ' . str_pad((string) $groupIndex, $digits, '0', STR_PAD_LEFT),
            ]);
    }

    public function getAbilityToViewResponsibilities(): Ability
    {
        return Ability::ViewResponsibilitiesOfEvents;
    }

    /**
     * @return Collection<int, BookingOption>
     */
    public function getBookingOptions(): Collection
    {
        if (isset($this->parentEvent)) {
            return $this->parentEvent->getBookingOptions();
        }

        $this->loadMissing([
            'bookingOptions' => fn (HasMany $bookingOptionsQuery) => $bookingOptionsQuery->withCount([
                'bookingsConfirmed',
            ]),
        ]);

        return $this->bookingOptions;
    }

    /**
     * @return Collection<int, Booking>
     */
    public function getBookings(): Collection
    {
        if (isset($this->parentEvent)) {
            return $this->parentEvent->getBookings();
        }

        $this->loadMissing([
            'bookingsConfirmed.bookingOption',
            'bookingsConfirmed.groups',
        ]);

        return $this->bookingsConfirmed;
    }

    public function formatDateRange(): string
    {
        if (isset($this->started_at, $this->finished_at)) {
            return __(':start until :end', [
                'start' => $this->started_at->isMidnight()
                    ? formatDate($this->started_at)
                    : formatDateTime($this->started_at),
                'end' => $this->started_at->isSameDay($this->finished_at)
                    ? formatTime($this->finished_at)
                    : (
                        $this->finished_at->isMidnight()
                            ? formatDate($this->finished_at)
                            : formatDateTime($this->finished_at)
                    ),
            ]);
        }

        if (isset($this->started_at)) {
            return __('starting :start', [
                'start' => $this->started_at->isMidnight()
                    ? formatDate($this->started_at)
                    : formatDateTime($this->started_at),
            ]);
        }

        if (isset($this->finished_at)) {
            return __('until :end', [
                'end' => $this->finished_at->isMidnight()
                    ? formatDate($this->finished_at)
                    : formatDateTime($this->finished_at),
            ]);
        }

        return __('unknown');
    }

    public function getRoute(): string
    {
        return route('events.show', $this);
    }

    public function getRouteForGallery(): string
    {
        return route('events.gallery', $this);
    }

    public function getStoragePath(): string
    {
        return 'events/' . $this->id;
    }

    /**
     * @return AllowedFilter[]
     */
    public static function allowedFilters(): array
    {
        return [
            /** @see self::scopeSearchNameAndDescription() */
            AllowedFilter::scope('search', 'searchNameAndDescription'),
            AllowedFilter::exact('visibility')
                ->ignore(FilterValue::All->value),
            /** @see self::scopeDateFrom() */
            AllowedFilter::scope('date_from'),
            /** @see self::scopeDateUntil() */
            AllowedFilter::scope('date_until'),
            /** @see self::scopeEventSeries() */
            AllowedFilter::scope('event_series_id', 'eventSeries'),
            AllowedFilter::exact('organization_id')
                ->ignore(FilterValue::All->value),
            AllowedFilter::exact('location_id')
                ->ignore(FilterValue::All->value),
            /** @see self::scopeDocument() */
            AllowedFilter::scope('document_id', 'document'),
            /** @see self::scopeEventType() */
            AllowedFilter::scope('event_type')
                ->default(EventType::MainEvent->value)
                ->ignore(FilterValue::All->value),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function filterOptions(): array
    {
        return [
            FilterValue::All->value => __('all'),
            FilterValue::With->value => __('with at least one event'),
            FilterValue::Without->value => __('without events'),
        ];
    }

    public static function sortOptions(): SortOptions
    {
        return self::sortOptionsForNameAndTimeStamps()
            ->addBothDirections(
                __('Period of the event'),
                AllowedSort::callback(
                    'period',
                    static fn (Builder $query, bool $descending, string $property) => $query
                        ->orderBy('started_at', self::sortDirection($descending))
                        ->orderBy('finished_at', self::sortDirection($descending))
                )
                ->defaultDirection(SortDirection::Descending),
                true
            );
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultValuesForQuery(): array
    {
        return [
            ...self::defaultValuesForFilters(),
            /** @phpstan-ignore array.invalidKey */
            config('query-builder.parameters.sort') => '-period',
        ];
    }
}
