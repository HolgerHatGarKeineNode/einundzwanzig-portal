<?php

namespace App\Models;

use App\Models\Concerns\NormalizesText;
use App\Models\Concerns\SetsCreatedBy;
use App\Observers\ApiChangeObserver;
use App\Support\Broadcasting\ChangeRecorder;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

#[ObservedBy([ApiChangeObserver::class])]
class Meetup extends Model implements HasMedia
{
    use HasFactory;
    use HasSlug;
    use InteractsWithMedia;
    use NormalizesText;
    use SetsCreatedBy;

    /** @var list<string> */
    protected array $normalizedLabels = ['name'];

    /** @var list<string> */
    protected array $normalizedProse = ['intro'];

    /** @var list<string> */
    protected array $normalizedRequired = ['name'];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'slug',
        'city_id',
        'intro',
        'telegram_link',
        'webpage',
        'twitter_username',
        'matrix_group',
        'nostr',
        'nostr_status',
        'simplex',
        'signal',
        'community',
        'github_data',
        'visible_on_map',
        'is_active',
        'last_event_at',
        'rsvp_enabled',
        'attendees_public',
        'nostr_publishing_enabled',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'id' => 'integer',
        'city_id' => 'integer',
        'github_data' => 'json',
        'simplified_geojson' => 'array',
        /*
         * Fehlte bis P6, waehrend die drei anderen Schalter des Meetups hier standen.
         * Das Feld kam damit als `0`/`1` aus der API, wo `rsvp_enabled`,
         * `attendees_public` und `is_active` `false`/`true` lieferten — dieselbe Sorte
         * Wert, zwei Formen, je nachdem welche Zeile jemand ergaenzt hatte.
         *
         * Der Cast aendert die oeffentliche Ausgabe mit; das ist gewollt und der Grund,
         * warum die Form jetzt in einem Test festgenagelt ist. Ein Konsument, der auf
         * `== true` prueft, sieht keinen Unterschied; einer, der `=== 1` prueft, hat sich
         * schon vorher auf eine Zufaelligkeit verlassen.
         */
        'visible_on_map' => 'boolean',
        'is_active' => 'boolean',
        'last_event_at' => 'datetime',
        'restore_point' => 'array',
        'rsvp_enabled' => 'boolean',
        'attendees_public' => 'boolean',
        'nostr_publishing_enabled' => 'boolean',
    ];

    /**
     * Stammdaten, die im Restore-Point gesichert und wiederhergestellt werden.
     *
     * @var list<string>
     */
    public const RESTORE_POINT_ATTRIBUTES = [
        'name',
        'slug',
        'city_id',
        'intro',
        'telegram_link',
        'webpage',
        'twitter_username',
        'matrix_group',
        'nostr',
        'simplex',
        'signal',
        'community',
        'github_data',
        'visible_on_map',
        'rsvp_enabled',
        'attendees_public',
    ];

    /**
     * Sichert den aktuellen Stand der Stammdaten als Restore-Point.
     * restore_point ist bewusst nicht fillable und nur per Command erreichbar.
     */
    public function captureRestorePoint(): void
    {
        $this->forceFill([
            'restore_point' => [
                'captured_at' => now()->toIso8601String(),
                'attributes' => $this->only(self::RESTORE_POINT_ATTRIBUTES),
            ],
        ])->saveQuietly();
    }

    /**
     * Stellt die Stammdaten aus dem Restore-Point wieder her.
     * Liefert false, wenn noch kein Restore-Point gesichert wurde.
     */
    public function restoreFromRestorePoint(): bool
    {
        $attributes = $this->restore_point['attributes'] ?? null;

        if (! is_array($attributes)) {
            return false;
        }

        $this->forceFill(
            collect($attributes)->only(self::RESTORE_POINT_ATTRIBUTES)->all()
        )->save();

        return true;
    }

    protected static function booted()
    {
        // Der Ersteller wird automatisch als Leiter in die meetup_user-Pivot eingetragen,
        // damit das Meetup einheitlich (MCP, REST-API, Livewire) in „Meine Meetups"
        // erscheint – egal über welchen Pfad es angelegt wurde.
        static::created(function (Meetup $model): void {
            if ($model->created_by !== null) {
                $model->users()->syncWithoutDetaching([
                    $model->created_by => ['is_leader' => true],
                ]);
            }
        });

        /*
         * Issue #167: the slug may change, the URLs it was shared under may not stop
         * working. Recorded here and not in the edit form, so a change through the
         * REST API, an MCP tool or a restore point leaves the same trail.
         */
        static::updating(function (Meetup $model): void {
            if (! $model->isDirty('slug')) {
                return;
            }

            $retiredSlug = $model->getOriginal('slug');
            $currentSlug = $model->slug;

            // Taking back a slug it gave up earlier: that slug is live again, not a redirect.
            MeetupSlugRedirect::query()
                ->where('meetup_id', $model->getKey())
                ->where('slug', $currentSlug)
                ->delete();

            if (filled($retiredSlug) && $retiredSlug !== $currentSlug) {
                MeetupSlugRedirect::query()->updateOrCreate(
                    ['slug' => $retiredSlug],
                    ['meetup_id' => $model->getKey()],
                );
            }
        });
    }

    /**
     * Slugs this meetup used to have, each answered with a redirect (issue #167).
     *
     * @return HasMany<MeetupSlugRedirect, $this>
     */
    public function slugRedirects(): HasMany
    {
        return $this->hasMany(MeetupSlugRedirect::class);
    }

    /**
     * The first slug this meetup ever had, if it has changed since.
     *
     * @return HasOne<MeetupSlugRedirect, $this>
     */
    public function originalSlugRedirect(): HasOne
    {
        return $this->hasOne(MeetupSlugRedirect::class)->oldestOfMany();
    }

    /**
     * The slug the meetup was created with, which stays stable across renames.
     *
     * For consumers that use the slug as a foreign identifier rather than as a URL —
     * BTC Map keys its communities by it — a changed slug would read as a new record.
     */
    public function stableSlug(): string
    {
        return $this->originalSlugRedirect?->slug ?? (string) $this->slug;
    }

    /**
     * Resolve `{meetup:slug}` and send a retired slug on to the current URL.
     *
     * A GET for a slug the meetup gave up is answered with a 301 to the same URL
     * under the current slug; any other method resolves to the meetup directly, since
     * a redirect would turn a POST into a GET.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $meetup = parent::resolveRouteBinding($value, $field);

        if ($meetup !== null || ($field ?? $this->getRouteKeyName()) !== 'slug' || ! is_string($value)) {
            return $meetup;
        }

        $meetup = MeetupSlugRedirect::query()->where('slug', $value)->first()?->meetup;

        if ($meetup === null) {
            return null;
        }

        $request = request();

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            // Anchored on "meetup/" so a country code that happens to equal the slug stays put.
            $path = preg_replace(
                '#(^|/)meetup/'.preg_quote($value, '#').'(?=/|$)#',
                '${1}meetup/'.$meetup->slug,
                $request->path(),
                1,
            );

            if ($path === null || $path === $request->path()) {
                return $meetup;
            }

            $query = $request->getQueryString();

            throw new HttpResponseException(
                redirect()->to(url($path).($query !== null ? '?'.$query : ''), 301)
            );
        }

        return $meetup;
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom(['name'])
            ->saveSlugsTo('slug')
            /*
             * Feste Sprache statt Cookie::get('lang'): die Transliteration haengt sonst
             * am Nutzer, der gerade speichert — Str::slug macht aus "Koeln" nur im
             * deutschen Modus "koeln", sonst "koln". Gemessen am 2026-08-22: 37 der 314
             * Meetups haetten sich allein dadurch verschoben. Ausserdem greift Cookie::get()
             * in Konsolenbefehlen und Jobs ins Leere.
             */
            ->usingLanguage(config('app.locale'))
            /*
             * Der Slug ist Route-Key (/{country}/meetup/{meetup:slug}): HasSlug darf ihn nie
             * von sich aus neu erzeugen, sonst wandert die URL bei JEDER Namensaenderung.
             * Aendern darf ihn seit Issue #167 nur noch jemand ausdruecklich (Bearbeiten-
             * Formular); die alte URL leitet dann ueber meetup_slug_redirects weiter.
             */
            ->doNotGenerateSlugsOnUpdate();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this
            ->addMediaConversion('preview')
            ->fit(Fit::Crop, 300, 300)
            ->nonQueued();
        $this
            ->addMediaConversion('thumb')
            ->fit(Fit::Crop, 130, 130)
            ->width(130)
            ->height(130);
    }

    public function registerMediaCollections(): void
    {
        $this
            ->addMediaCollection('logo')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'])
            ->singleFile()
            ->useFallbackUrl(get_domain_attributes()['image']);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function users()
    {
        return $this->belongsToMany(User::class);
    }

    /**
     * Ist der Nutzer über die meetup_user-Pivot Mitglied dieses Meetups?
     */
    public function hasMember(User $user): bool
    {
        return $this->users()->whereKey($user->id)->exists();
    }

    /**
     * Ist der Nutzer Leader dieses Meetups (meetup_user.is_leader = true)?
     * Nur Leader (und der Ersteller/Super-Admin) dürfen Stammdaten bearbeiten
     * und weitere Leader einsetzen/entziehen.
     */
    public function isLeader(User $user): bool
    {
        return $this->users()
            ->whereKey($user->id)
            ->wherePivot('is_leader', true)
            ->exists();
    }

    /**
     * Darf der (ggf. anonyme) Betrachter die Teilnehmerliste/Zähler dieses Meetups
     * sehen? Öffentlich, wenn attendees_public gesetzt ist – sonst nur für die, die
     * das Meetup verwalten dürfen (Ersteller/Super-Admin/Leader, = update-Ability).
     */
    public function attendeesVisibleTo(?User $user): bool
    {
        return $this->attendees_public || ($user !== null && $user->can('update', $this));
    }

    /**
     * Aktuelle Leader dieses Meetups (meetup_user.is_leader = true), Ersteller
     * zuerst. Gemeinsame Quelle für REST-API (MeetupLeaderController) und das
     * Portal-Frontend (meetups.edit).
     *
     * @return Collection<int, User>
     */
    public function leaders(): Collection
    {
        return $this->users()
            ->wherePivot('is_leader', true)
            ->get()
            ->sortByDesc(fn (User $user): bool => $user->getKey() === $this->created_by)
            ->values();
    }

    /**
     * Nutzer zum Leader befördern (meetup_user.is_leader = true). Idempotent.
     * Geteilt von REST-Controller, MCP-Tools und Portal-Frontend.
     */
    public function promoteLeader(User $user): void
    {
        $this->users()->syncWithoutDetaching([$user->getKey() => ['is_leader' => true]]);
    }

    /**
     * Nutzer die Leader-Rolle entziehen (Demote; bleibt Mitglied). Der Ersteller
     * des Meetups ist geschützt und wird nie entzogen (Domain-Invariante) —
     * Aufrufer dürfen zusätzlich mit 403 antworten.
     */
    public function demoteLeader(User $user): void
    {
        if ($user->getKey() === $this->created_by) {
            return;
        }

        $this->users()->updateExistingPivot($user->getKey(), ['is_leader' => false]);
    }

    /**
     * Den Nutzer als Mitglied (nicht Leader) zu „Meine Meetups" hinzufügen.
     * Idempotent: ein bereits hinzugefügter Nutzer bleibt unverändert. Gibt
     * true zurück, wenn neu hinzugefügt (false = war bereits Mitglied).
     * Geteilt von REST-Controller (addToMine) und MCP-Tool (AddMeetupToMineTool).
     *
     * Bewusst attach() statt syncWithoutDetaching([...  => ['is_leader' => false]]):
     * sync() schreibt übergebene Pivot-Attribute per updateExistingPivot auch auf
     * BESTEHENDE Zeilen. Ein Leader, der sein eigenes Meetup nochmals zu „Meine
     * Meetups" hinzufügt, wurde dadurch still auf is_leader = false degradiert und
     * verlor Schreibrechte auf Meetup und alle Termine (403 beim Termin-Anlegen).
     */
    public function addMember(User $user): bool
    {
        if ($this->hasMember($user)) {
            return false;
        }

        $this->users()->attach($user->getKey(), ['is_leader' => false]);

        return true;
    }

    /**
     * Den Nutzer wieder aus „Meine Meetups" entfernen (löst die meetup_user-Pivot).
     * Idempotent: war der Nutzer kein Mitglied, passiert nichts. Gibt true zurück,
     * wenn tatsächlich eine Zuordnung gelöst wurde (false = war kein Mitglied).
     * Gegenstück zu {@see addMember()}; die Stammdaten bleiben unberührt.
     */
    public function removeMember(User $user): bool
    {
        return $this->users()->detach($user->getKey()) > 0;
    }

    /**
     * RateLimiter-Key für Meetup-Stammdaten-Updates über das Portal-Frontend.
     */
    public static function updateRateLimitKey(int $userId): string
    {
        return 'meetup-update:'.$userId;
    }

    /**
     * Meetups, die dem Nutzer zugeordnet sind: selbst erstellt (created_by) ODER
     * Mitglied über die meetup_user-Pivot. Entspricht „Meine Meetups" im Portal.
     */
    public function scopeAssociatedWith(Builder $query, int $userId): void
    {
        $query->where(function (Builder $inner) use ($userId): void {
            $inner->where('created_by', $userId)
                ->orWhereHas('users', fn (Builder $user) => $user->whereKey($userId));
        });
    }

    /**
     * Meetups, die der Nutzer als Leader führt (meetup_user.is_leader = true).
     * Maßgeblich dafür, wer Stammdaten UND Termine bearbeiten darf.
     */
    public function scopeLedBy(Builder $query, int $userId): void
    {
        $query->whereHas('users', fn (Builder $user) => $user->whereKey($userId)->where('meetup_user.is_leader', true));
    }

    /**
     * Führt der eingeloggte Nutzer dieses Meetup als Leader? Steuert die
     * Sichtbarkeit der Bearbeiten-/Termin-Affordances im Portal-Frontend
     * (Gegenstück zu {@see belongsToMe()}, aber leader- statt mitgliedschafts-
     * basiert).
     */
    /**
     * ->shouldCache() matters: bool-returning accessors are NOT cached by Eloquent by
     * default (only object-returning ones are), so without it every template access —
     * e.g. once per event card on a meetup's events list — re-ran this query.
     */
    protected function leadByMe(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => auth()->check() && DB::table('meetup_user')
                ->where('meetup_id', $this->id)
                ->where('user_id', auth()->id())
                ->where('is_leader', true)
                ->exists()
        )->shouldCache();
    }

    /**
     * The name without a leading "Einundzwanzig" ("EINUNDZWANZIG WÜRZBURG" →
     * "WÜRZBURG"), for lists where every entry would repeat the brand. Display
     * only: the stored name keeps the prefix. A name that is nothing but the
     * prefix, or carries it inside a word ("Einundzwanzigste"), stays as it is.
     */
    protected function shortName(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                $name = (string) $this->name;
                $shortened = preg_replace('/^einundzwanzig(?:[\s\-–:|·]+)/iu', '', $name);

                return $shortened === null || trim($shortened) === '' ? $name : $shortened;
            }
        );
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    protected function logoSquare(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                $media = $this->getFirstMedia('logo');

                return url()->route('img', [
                    'path' => $media ? str($media->getPath())->after('storage/app/') : 'img/einundzwanzig.png',
                    'w' => 900,
                    'h' => 900,
                    'fit' => 'crop',
                    'fm' => 'webp',
                ]);
            },
        )->shouldCache();
    }

    /**
     * The query lives INSIDE the getter, and the result is cached. Eloquent calls this
     * method again on every access, cached or not (mergeAttributeFromAttributeCasts()
     * looks for a setter), so a query in the method body re-ran each time:
     * meetups/index reads `$meetup->nextEvent[...]` up to eight times per card, 81
     * queries for ten meetups (measured 2026-10-25). logoSquare() had the same shape.
     */
    protected function nextEvent(): Attribute
    {
        return Attribute::make(
            get: function (): ?array {
                // The attendance aggregates ride along in the same SELECT, so an event
                // without a LINKED Nostr RSVP costs no extra query at all and an unlinked
                // RSVP is counted rather than loaded (MeetupEventAttendance).
                $nextEvent = $this->upcomingEvent;

                return $nextEvent ? [
                    'id' => $nextEvent->id,
                    'start' => $nextEvent->start,
                    // The event's own title, null when it has none (issue #157). Not the
                    // displayTitle() fallback: every reader of this array sits next to the
                    // meetup's name already.
                    'title' => $nextEvent->title,
                    'portalLink' => url()->route('meetups.landingpage-event',
                        ['country' => $this->city->country, 'meetup' => $this, 'event' => $nextEvent]),
                    'location' => $nextEvent->location,
                    // Der praezise Kartenort, wenn einer gewaehlt wurde — das Popup zeigt
                    // ihn ueber dem Freitext, statt ihn zu ersetzen.
                    'osm_name' => $nextEvent->osm_name,
                    'osm_type' => $nextEvent->osm_type,
                    'osm_id' => $nextEvent->osm_id,
                    'osm_address' => $nextEvent->osm_address,
                    'description' => $nextEvent->description,
                    // Read from `links` (issue #165); same value as the deprecated
                    // `link` column, which the model keeps as a mirror of entry one.
                    'link' => $nextEvent->linkList()[0]['url'] ?? null,
                    // The full list, in the shape MeetupEventResource gives it: every
                    // entry has `url` and `label`, label null when there is none (issue
                    // #165). Added next to `link`, which stays for existing consumers.
                    'links' => $nextEvent->linkList(),
                    // null = Teilnehmerzahl öffentlich verborgen (attendees_public=false).
                    'attendees' => $this->attendees_public ? $nextEvent->attendeesCount() : null,
                    'might_attendees' => $this->attendees_public ? $nextEvent->mightAttendeesCount() : null,
                    // Nostr RSVPs of keys linked to no portal account (D12a, "+N via Nostr").
                    'nostr_attendees' => $this->attendees_public ? $nextEvent->nostrAttendeesCount() : null,
                    'nostr_might_attendees' => $this->attendees_public ? $nextEvent->nostrMightAttendeesCount() : null,
                    'nostr_note' => str($nextEvent->nostr_status)->after('Sent event ')->before(' to '),
                ] : null;
            },
        )->shouldCache();
    }

    protected function belongsToMe(): Attribute
    {
        return Attribute::make(
            get: fn () => DB::table('meetup_user')->where('meetup_id', $this->id)->where('user_id',
                auth()->id())->exists(),
        )->shouldCache();
    }

    /**
     * The next event that has not started yet, with the attendance aggregates in the
     * same SELECT. A relation rather than a query in {@see nextEvent()}, so a list can
     * eager-load it for a whole page in one query instead of one per meetup.
     */
    public function upcomingEvent(): HasOne
    {
        return $this->hasOne(MeetupEvent::class)
            ->ofMany(['start' => 'min', 'id' => 'min'], fn (Builder $query) => $query->where('start', '>=', now()))
            ->withAttendanceCounts();
    }

    public function meetupEvents(): HasMany
    {
        return $this->hasMany(MeetupEvent::class);
    }

    public function recalculateActivity(): void
    {
        $threshold = now()->subYear();

        $lastEventAt = MeetupEvent::query()
            ->where('meetup_id', $this->id)
            ->where('start', '<=', now())
            ->max('start');

        $lastEventAt = $lastEventAt ? Date::parse($lastEventAt) : null;

        $hasFutureEvent = MeetupEvent::query()
            ->where('meetup_id', $this->id)
            ->where('start', '>', now())
            ->exists();

        /*
         * Die dritte Bedingung bleibt bewusst stehen (P5, 2026-08-25).
         *
         * Sie galt als toter Zweig: die fuenf `recurrence_*`-Spalten wurden angeblich
         * nie geschrieben. Das stimmt nur fuer den Livewire-Serienpfad. Ueber
         * `POST /api/meetup-events` (Einzelpfad, {@see MeetupEventController::store})
         * und ueber `PATCH` sind beide Felder seit jeher setzbar, und vier Tests in
         * `tests/Feature/Database/UpdateMeetupActivityTest.php` legen das Verhalten
         * ausdruecklich fest. Der Zweig ist also kein Versehen, sondern Vertrag.
         *
         * Seit P5 schreibt {@see CreateMeetupEventSeries} die Felder auf jedes
         * Vorkommen. Das macht den Zweig haeufiger erfuellbar, aber nicht gefaehrlich:
         * eine frisch angelegte Serie mit Enddatum in der Zukunft hat per Konstruktion
         * auch kuenftige Vorkommen — `$hasFutureEvent` traegt denselben Fall bereits.
         * Ein Massenumschlag auf Bestandsdaten ist ausgeschlossen, weil die
         * Gruppierungs-Migration ausschliesslich `recurrence_group` fuellt und keine
         * einzige `recurrence_*`-Spalte rueckwirkend setzt.
         *
         * Bekannte Restluecke, nicht in P5 geloest: schneidet
         * {@see ExpandRecurrenceSeries::MAX_OCCURRENCES} eine lange Serie ab, steht ein
         * Enddatum in der Zukunft, zu dem irgendwann kein Vorkommen mehr existiert —
         * dann haelt allein dieser Zweig das Meetup aktiv.
         */
        $hasActiveRecurrence = MeetupEvent::query()
            ->where('meetup_id', $this->id)
            ->whereNotNull('recurrence_type')
            ->whereNotNull('recurrence_end_date')
            ->where('recurrence_end_date', '>=', now())
            ->exists();

        $isActive = ($lastEventAt && $lastEventAt->greaterThanOrEqualTo($threshold))
            || $hasFutureEvent
            || $hasActiveRecurrence;

        $this->forceFill([
            'is_active' => $isActive,
            'last_event_at' => $lastEventAt,
        ]);

        /*
         * Der Aktivitaetswechsel muss von Hand gemeldet werden (Issue #29).
         *
         * `saveQuietly()` unterdrueckt jedes Model-Event, also auch das `updated`, an
         * dem der ApiChangeObserver haengt. `is_active` und `last_event_at` stehen aber
         * beide im MeetupResource und aendern sich naechtlich fuer viele Meetups —
         * ohne diesen Aufruf veraltet jeder Listen-Cache still an genau diesen zwei
         * Feldern, ohne Fehler und ohne dass es jemandem auffiele.
         *
         * `isDirty()` wird VOR dem Speichern gefragt: danach sind die neuen Werte die
         * originalen und der Vergleich waere immer falsch. Damit erzeugt ein Lauf, der
         * nichts aendert — der Normalfall des naechtlichen Commands ueber alle Meetups —
         * auch keine Zeile.
         */
        $activityChanged = $this->isDirty(['is_active', 'last_event_at']);

        $this->saveQuietly();

        if ($activityChanged) {
            ChangeRecorder::record($this, 'updated');
        }
    }
}
