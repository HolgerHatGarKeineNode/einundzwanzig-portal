<?php

use App\Actions\MeetupEvents\ExpandRecurrenceSeries;
use App\Attributes\SeoDataAttribute;
use App\Enums\RecurrenceType;
use App\Models\Meetup;
use App\Models\MeetupEvent;
use App\Models\Tag;
use App\Observers\MeetupEventObserver;
use App\Traits\SeoTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;

new
#[SeoDataAttribute(key: 'meetups_create_edit_events')]
class extends Component
{
    use SeoTrait;

    public Meetup $meetup;

    public ?MeetupEvent $event = null;

    #[Locked]
    public $country = 'de';

    public ?string $startDate = null;

    public ?string $startTime = null;

    // Explicitly track timezone for reactivity
    public string $userTimezone = '';

    public bool $seriesMode = false;

    public ?string $endDate = null;

    public ?RecurrenceType $recurrenceType = null;

    public ?string $recurrenceDayOfWeek = null;

    public ?string $recurrenceDayPosition = null;

    public function getPreviewDatesProperty(): array
    {
        if (! $this->seriesMode || ! $this->startDate || ! $this->endDate) {
            return [];
        }

        try {
            // Ensure timezone is always set - use fallback if not initialized yet
            $timezone = $this->userTimezone ?: (auth()->user()->timezone ?? 'Europe/Berlin');
            $startDate = Carbon::createFromFormat('Y-m-d H:i', $this->startDate.' '.$this->startTime, $timezone);
            // Enddatum kommt aus einem reinen Datums-Picker: bis zum Ende des
            // gewählten Tages (inklusiv). endOfDay() macht das deterministisch —
            // createFromFormat('Y-m-d', …) würde sonst die AKTUELLE Uhrzeit
            // einsetzen und das letzte Vorkommen je nach Laufzeit ein-/ausschließen.
            $endDate = Carbon::createFromFormat('Y-m-d', $this->endDate, $timezone)->endOfDay();

            return array_map(fn (Carbon $date): array => [
                'date' => $date,
                // ISO 8601, like every other date the portal renders. The instances
                // ExpandRecurrenceSeries returns keep the timezone they were built with
                // ($timezone above), so no conversion belongs here — same as 'time' below.
                // translatedFormat('l, d.m.Y') used to sit here and was the last display
                // site that carried both a day name and a d.m.Y date (issue #48).
                'formatted' => $date->format('Y-m-d'),
                'time' => $date->format('H:i'),
            ], $this->generateEventDates($startDate, $endDate));
        } catch (Exception $e) {
            return [];
        }
    }

    public function getRecurrenceTypesProperty(): array
    {
        return [
            RecurrenceType::Weekly,
            RecurrenceType::Monthly,
        ];
    }

    public function getDaysOfWeekProperty(): array
    {
        return [
            'monday' => __('Montag'),
            'tuesday' => __('Dienstag'),
            'wednesday' => __('Mittwoch'),
            'thursday' => __('Donnerstag'),
            'friday' => __('Freitag'),
            'saturday' => __('Samstag'),
            'sunday' => __('Sonntag'),
        ];
    }

    public function getDayPositionsProperty(): array
    {
        return [
            'first' => __('Erster'),
            'second' => __('Zweiter'),
            'third' => __('Dritter'),
            'fourth' => __('Vierter'),
            'last' => __('Letzter'),
        ];
    }

    // A structured OSM place is an equally valid answer to "where" — see save()'s
    // matching 'required_without:osmPlace.osm_id' rule, the one that actually applies.
    #[Validate('nullable|string|max:255|required_without:osmPlace.osm_id')]
    public ?string $location = null;

    #[Validate('required|string')]
    public ?string $description = null;

    /**
     * The event's links, in the organiser's order (issue #70).
     *
     * A repeatable list rather than the meetup's named-field shape ("Website",
     * "Telegram", "Twitter", …): this form is already long, and the places organisers
     * cross-post to are not a closed set — Meetup.com, Luma, X, a Nostr note. Each row
     * is `['url' => …, 'label' => …]`, and the label is what a named field would have
     * been, written by the organiser instead of chosen from a list.
     *
     * Rows are kept as a list with consecutive keys, never with holes: removeLink()
     * re-indexes, because `wire:model="links.3.url"` addresses a POSITION, and a gap
     * would leave an input bound to a key nobody can reach.
     *
     * @var array<int, array{url: ?string, label: ?string}>
     */
    public array $links = [];

    public ?string $title = null;

    /**
     * End time of the single event, as HH:MM.
     *
     * Deliberately NOT called endDate — that name is already taken by the end of a
     * recurring series, and the two mean very different things. Only a time is asked
     * for: a meetup runs for hours, not days. If it is earlier than the start time the
     * event is taken to end after midnight.
     */
    public ?string $endTime = null;

    /** @var array<int, int> */
    /**
     * Die gewaehlten Marken.
     *
     * Bewusst untypisiert, wie im Waehler selbst: Flux' Combobox schreibt bei ENTER den
     * getippten Text ins Model, und ueber #[Modelable] landet derselbe Wert hier. Ein
     * `array`-Typ macht daraus einen TypeError in HandleComponents::updateProperty() —
     * also bevor irgendein Hook laufen koennte, und je nach Reihenfolge im Payload
     * trifft es dieses Formular vor dem Waehler. Gemeldet am 2026-08-23 aus dem
     * Termin-Formular: "Cannot assign string to property ... of type array".
     *
     * @var array<int, int>|string
     */
    public $tagIds = [];

    /**
     * Nur Ids behalten.
     *
     * Der Waehler fuehrt seine eigene Normalisierung (dort wird ein getippter Name zu
     * einer Marke); hier geht es allein darum, dass nichts anderes als Ids in die
     * Validierung gegen `array` und in whereIn() geraet.
     */
    public function updatedTagIds(): void
    {
        $this->tagIds = collect(is_array($this->tagIds) ? $this->tagIds : [])
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * OpenStreetMap place, or empty. Keys match the meetup_events columns.
     *
     * @var array<string, mixed>
     */
    public array $osmPlace = [];

    public function getOsmCountryProperty(): ?string
    {
        return $this->meetup->city?->country?->code;
    }

    /**
     * Whether to nudge the organiser about a missing map location.
     *
     * Only on an existing event: a new one is being filled in right now, and a warning
     * about something not yet entered is just noise. On an old event it is the honest
     * message — either the automatic OSM matching never ran, or it was called off
     * because its confidence was too low to trust.
     */
    public function getNeedsOsmHintProperty(): bool
    {
        return $this->event !== null && empty($this->osmPlace['osm_id']);
    }

    /**
     * Whether this event's country demands at least one tag.
     *
     * Read from the meetup's own country rather than the route segment: the route
     * only says which country's pages the visitor is browsing, which is not
     * necessarily where the meetup is.
     */
    public function getTagsRequiredProperty(): bool
    {
        $code = $this->meetup->city?->country?->code;

        return $code !== null
            && in_array(mb_strtolower($code), config('einundzwanzig.tags_required_countries', []), true);
    }

    /**
     * Termine darf nur verwalten, wer das zugehörige Meetup bearbeiten darf
     * (Ersteller/Leader/Super-Admin) — dieselbe update-Ability wie die
     * Stammdaten. Spiegelt meetups.edit::authorizeAccess().
     */
    protected function authorizeManage(): void
    {
        if (auth()->guest() || auth()->user()->cannot('update', $this->meetup)) {
            abort(403);
        }
    }

    public function mount(): void
    {
        $this->authorizeManage();
        $this->country = request()->route('country', config('app.domain_country'));
        $this->userTimezone = auth()->user()->timezone ?? 'Europe/Berlin';
        $timezone = $this->userTimezone;

        if ($this->event) {
            $localStart = $this->event->start->setTimezone($timezone);
            $this->startDate = $localStart->format('Y-m-d');
            $this->startTime = $localStart->format('H:i');
            $this->location = $this->event->location;
            $this->description = $this->event->description;
            // Every link the event carries, including the one it had before #70 — the
            // migration made that link the first entry, and linkList() falls back to the
            // old column for a row the backfill never reached.
            $this->links = array_map(
                fn (array $link): array => ['url' => $link['url'], 'label' => $link['label']],
                $this->event->linkList(),
            );
            $this->title = $this->event->title;
            $this->endTime = $this->event->end?->setTimezone($timezone)->format('H:i');
            $this->tagIds = $this->event->tags->pluck('id')->all();
            $this->osmPlace = $this->event->osm_id ? [
                'osm_type' => $this->event->osm_type,
                'osm_id' => $this->event->osm_id,
                'osm_name' => $this->event->osm_name,
                'osm_address' => $this->event->osm_address,
                'osm_lat' => $this->event->osm_lat,
                'osm_lon' => $this->event->osm_lon,
            ] : [];

            if ($this->event->recurrence_type) {
                $this->seriesMode = true;
                $this->recurrenceType = $this->event->recurrence_type;
                $this->recurrenceDayOfWeek = $this->event->recurrence_day_of_week;
                $this->recurrenceDayPosition = $this->event->recurrence_day_position;
                $this->endDate = $this->event->recurrence_end_date ? $this->event->recurrence_end_date->format('Y-m-d') : '';
            }
        } else {
            // Set default start time to next Monday at 19:00 in user's timezone
            $defaultStart = now($timezone)->next('Monday')->setTime(19, 0);
            $this->startDate = $defaultStart->format('Y-m-d');
            $this->startTime = $defaultStart->format('H:i');
            $this->endDate = $defaultStart->copy()->addMonths(6)->format('Y-m-d');
            $this->recurrenceType = RecurrenceType::Weekly;
        }

        // One empty row to start from: most events have exactly one link, and without
        // it the field would be a button the organiser has to find first. Only here —
        // an organiser who removes the last row has answered the question, so
        // removeLink() does not put one back.
        if ($this->links === []) {
            $this->links[] = ['url' => null, 'label' => null];
        }
    }

    /**
     * The upper limit, for the template — a Blade view does not see the `use` imports
     * of this component's PHP block, so the constant is handed over rather than named
     * again as a literal that could drift from the model and the validation rule.
     */
    public function getMaxLinksProperty(): int
    {
        return MeetupEvent::MAX_LINKS;
    }

    public function addLink(): void
    {
        // The button is hidden at the limit; this is the second lock, for a crafted
        // request. Adding is not an error worth a message — it is a UI affordance that
        // is simply not available any more.
        if (count($this->links) >= MeetupEvent::MAX_LINKS) {
            return;
        }

        $this->links[] = ['url' => null, 'label' => null];
    }

    public function removeLink(int $index): void
    {
        unset($this->links[$index]);

        // Re-indexed, see the property docblock: the template addresses rows by
        // position, so the list must not keep a hole where the removed row was.
        $this->links = array_values($this->links);
    }

    public function save(): void
    {
        $this->authorizeManage();

        $validationRules = [
            'startDate' => 'required|date',
            'startTime' => 'required',
            // A structured OSM place is an equally valid answer to "where" — only reject
            // when the event has neither a text location nor a picked map place.
            'location' => ['nullable', 'string', 'max:255', 'required_without:osmPlace.osm_id'],
            'description' => 'required|string',
            // The link list (issue #70). A row's URL is `nullable` on purpose: an empty
            // row is not an error but nothing entered, and normalizedLinks() drops it.
            // The COUNT is where the limit bites, and it bites with a message — a sixth
            // link must not be swallowed quietly.
            'links' => ['array', 'max:'.MeetupEvent::MAX_LINKS],
            'links.*.url' => ['nullable', 'url', 'max:2048'],
            'links.*.label' => ['nullable', 'string', 'max:100'],
            // Both optional: existing events have neither, and a meetup event without
            // its own title simply carries the meetup's name.
            'title' => 'nullable|string|max:255',
            'endTime' => 'nullable|date_format:H:i',
        ];

        // Only while a series is being laid out. On an existing event these two rules
        // guarded nothing — createOrUpdateSingleEvent() writes no `recurrence_*` column —
        // and blocked everything: mount() leaves $endDate as '' whenever the stored
        // `recurrence_end_date` is null (it is nullable), so 'required' rejected even a
        // plain description fix on an occurrence of a series.
        if ($this->seriesMode && ! $this->event) {
            $validationRules['endDate'] = 'required|date|after:startDate';
            $validationRules['recurrenceType'] = 'required';
        }

        if ($this->tagsRequired) {
            $validationRules['tagIds'] = 'required|array|min:1';
        }

        $this->validate($validationRules, [
            'location.required_without' => __('Gib entweder einen Ort als Text ein oder wähle einen Ort auf der Karte.'),
            'tagIds.required' => __('Bitte wähle mindestens einen Tag.'),
            'tagIds.min' => __('Bitte wähle mindestens einen Tag.'),
        ]);

        $timezone = $this->userTimezone;

        if ($this->seriesMode && ! $this->event) {
            // Create series of events
            $this->createEventSeries($timezone);
        } else {
            // Create or update single event
            $this->createOrUpdateSingleEvent($timezone);
        }

        $this->redirect(route('meetups.landingpage', ['meetup' => $this->meetup, 'country' => $this->country]),
            navigate: true);
    }

    /**
     * The free-text location, or null when it was left blank.
     *
     * Blank rather than an empty string: 'required_without:osmPlace.osm_id' allows an
     * event with only a structured place to clear the text field, and the empty string
     * Livewire binds from a cleared input should not linger in the column afterwards.
     */
    private function normalizedLocation(): ?string
    {
        return blank($this->location) ? null : $this->location;
    }

    /**
     * The link rows as they are stored (issue #70).
     *
     * Same reasoning as {@see self::normalizedLocation()}, one level up: the empty
     * strings Livewire binds from cleared inputs should not linger in the column as fake
     * entries. A row whose URL is blank is dropped whether or not it carries a label —
     * the URL is the link, the label only names it — and a blank label drops out of its
     * row, so the column never holds `"label": ""`.
     *
     * The rule itself lives on the model ({@see MeetupEvent::normaliseLinks()}), shared
     * with the API and the MCP tools, so all four write paths store one shape.
     *
     * @return list<array{url: string, label?: string}>
     */
    private function normalizedLinks(): array
    {
        return MeetupEvent::normaliseLinks($this->links);
    }

    /**
     * The six OSM columns, all null when no place was picked.
     *
     * Always returns every key so clearing a place actually clears the columns —
     * omitting them would silently keep the old location on an update.
     *
     * @return array<string, mixed>
     */
    private function osmFields(): array
    {
        $keys = ['osm_type', 'osm_id', 'osm_name', 'osm_address', 'osm_lat', 'osm_lon'];

        return collect($keys)
            ->mapWithKeys(fn (string $key): array => [$key => $this->osmPlace[$key] ?? null])
            ->all();
    }

    /**
     * Turn the entered end time into a UTC timestamp on the event's own day.
     *
     * A time earlier than or equal to the start means the event runs past midnight —
     * a 20:00 meetup ending at 01:00 ends the next day, not five minutes into the past.
     */
    private function resolveEnd(Carbon $localStart): ?Carbon
    {
        if (blank($this->endTime)) {
            return null;
        }

        [$hour, $minute] = array_pad(explode(':', $this->endTime), 2, '0');

        $end = $localStart->copy()->setTime((int) $hour, (int) $minute);

        if ($end->lessThanOrEqualTo($localStart)) {
            $end->addDay();
        }

        return $end->setTimezone('UTC');
    }

    /**
     * The tags the user was actually offered, PLUS the ones this event already carries.
     *
     * The second half repairs the silent data loss of issue #143. `selectableBy()` alone
     * answered with what the current user may PICK, and a save re-filtered the whole
     * selection through it — so a co-admin who opened an event tagged by someone else
     * with a tag they could not see (a third user's pending suggestion) dropped that tag
     * on any save at all. Measured: tagIds [1] after mount, picker options [], no
     * validation error, zero tags afterwards. In a `tags_required_countries` country the
     * next save then failed validation on an event the organiser had never emptied.
     *
     * Keeping what is already attached costs nothing — those ids were not chosen in this
     * request, they were loaded from the event in mount() — while an id that is NEITHER
     * selectable NOR already attached is still refused, which is the property that keeps
     * a crafted request out.
     *
     * The widening only has work to do while the approval gate is ON; that is also the
     * only state in which the defect bites, and the state this code has to survive the
     * gate being switched back to.
     *
     * Resolved once. Every occurrence of a series shares the same selection (see
     * {@see self::syncTags()}), so this must not run again per occurrence — the query is
     * otherwise identical every time. For a NEW event (and therefore for every series,
     * which only ever creates) `$this->event` is null and the second half contributes
     * nothing, so that path is unchanged.
     */
    private function allowedTags(): Collection
    {
        $picked = Tag::query()
            ->where('type', 'meetup_event')
            ->whereIn('id', $this->tagIds);

        /*
         * With the approval gate off, scopeSelectableBy() adds no constraint at all —
         * every tag is selectable, so an already-attached one is preserved by the plain
         * selection and there is nothing left to widen past. The branch is not an
         * optimisation: an OR group whose only remaining member is the attached-tag list
         * would NARROW the result to exactly that list and drop every newly picked tag.
         */
        if (! config('einundzwanzig.tags.require_approval', true)) {
            return $picked->get();
        }

        return $picked
            ->where(function (Builder $query): void {
                $query->selectableBy(auth()->user());

                if ($this->event !== null) {
                    // Straight at the pivot, not through $event->tags(): a second query
                    // over `tags` is what AdministrationFormPerformanceTest pins to one.
                    $query->orWhereIn('id', DB::table('taggables')
                        ->select('tag_id')
                        ->where('taggable_type', $this->event->getMorphClass())
                        ->where('taggable_id', $this->event->getKey()));
                }
            })
            ->get();
    }

    /**
     * Attach the picked tags, scoped to the event type so nothing else is disturbed.
     *
     * Only ids {@see self::allowedTags()} lets through are accepted — a crafted request
     * must not be able to attach a tag outside the user's scope that this event does not
     * already carry. Pass an already-resolved
     * $allowedTags when calling this in a loop (see {@see self::createEventSeries()});
     * without it, each call re-resolves the same list from scratch.
     */
    private function syncTags(MeetupEvent $event, ?Collection $allowedTags = null): void
    {
        $allowed = $allowedTags ?? $this->allowedTags();

        $event->syncTagsWithType($allowed->all(), 'meetup_event');
    }

    private function createOrUpdateSingleEvent(string $timezone): void
    {
        // Combine date and time in user's timezone, then convert to UTC
        $localDateTime = Carbon::createFromFormat('Y-m-d H:i', $this->startDate.' '.$this->startTime, $timezone);
        // copy() matters: setTimezone() mutates in place, and resolveEnd() below needs
        // the start still expressed in the user's own timezone to compare against.
        $utcDateTime = $localDateTime->copy()->setTimezone('UTC');

        $data = [
            'start' => $utcDateTime,
            'end' => $this->resolveEnd($localDateTime),
            'title' => $this->title,
            'location' => $this->normalizedLocation(),
            'description' => $this->description,
            'links' => $this->normalizedLinks(),
            ...$this->osmFields(),
        ];

        if ($this->event) {
            // Update existing event
            $this->event->update($data);
            $this->syncTags($this->event);
            session()->flash('status', __('Event erfolgreich aktualisiert!'));
        } else {
            // Create new event
            $event = $this->meetup->meetupEvents()->create([
                ...$data,
                'created_by' => auth()->id(),
                'attendees' => [],
                'might_attendees' => [],
            ]);
            $this->syncTags($event);
            session()->flash('status', __('Event erfolgreich erstellt!'));
        }
    }

    private function createEventSeries(string $timezone): void
    {
        $startDate = Carbon::createFromFormat('Y-m-d H:i', $this->startDate.' '.$this->startTime, $timezone);
        // Inklusiv bis zum Ende des gewählten Tages, deterministisch (siehe
        // getPreviewDatesProperty) — Vorschau und Anlegen erzeugen so dieselbe Liste.
        $endDate = Carbon::createFromFormat('Y-m-d', $this->endDate, $timezone)->endOfDay();

        $eventsCreated = 0;

        $dates = $this->generateEventDates($startDate, $endDate);

        // Resolved once: every occurrence shares the same selection, and the query
        // behind it is otherwise identical on every iteration below.
        $allowedTags = $this->allowedTags();

        /*
         * Die Serien-Identitaet (P5): ein UUID fuer alle Vorkommen, dazu die fuenf
         * `recurrence_*`-Werte auf JEDEM Termin. Der MeetupEventResource verspricht sie
         * seit jeher pro Termin und lieferte fuer jede je angelegte Serie null.
         *
         * Die Expansion bleibt hier und wandert NICHT in CreateMeetupEventSeries: dort
         * laufen Start und Ende in UTC, hier in der Zeitzone des Nutzers. Ueber eine
         * Zeitumstellung hinweg ist das der Unterschied zwischen "immer 18:00 Ortszeit"
         * und "ab Ende Oktober 17:00".
         */
        $seriesFields = [
            'recurrence_type' => $this->recurrenceType?->value,
            'recurrence_day_of_week' => $this->recurrenceDayOfWeek ?: null,
            'recurrence_day_position' => $this->recurrenceDayPosition ?: null,
            'recurrence_interval' => 1,
            'recurrence_end_date' => $endDate->copy()->setTimezone('UTC'),
            'recurrence_group' => (string) Str::uuid(),
        ];

        // Ein Nachlauf statt einer Neuberechnung je Termin, siehe MeetupEventObserver::batched().
        MeetupEventObserver::batched(function () use ($dates, $seriesFields, $allowedTags, &$eventsCreated): void {
            foreach ($dates as $date) {
                $utcDateTime = $date->copy()->setTimezone('UTC');

                $event = $this->meetup->meetupEvents()->create([
                    'start' => $utcDateTime,
                    'end' => $this->resolveEnd($date),
                    'title' => $this->title,
                    'location' => $this->normalizedLocation(),
                    'description' => $this->description,
                    'links' => $this->normalizedLinks(),
                    'created_by' => auth()->id(),
                    'attendees' => [],
                    'might_attendees' => [],
                    ...$this->osmFields(),
                    ...$seriesFields,
                ]);

                // Every occurrence of a series carries the same tags.
                $this->syncTags($event, $allowedTags);

                $eventsCreated++;
            }
        });

        session()->flash('status', __(':count Events erfolgreich erstellt!', ['count' => $eventsCreated]));
    }

    /**
     * @return array<int, Carbon>
     */
    private function generateEventDates(Carbon $startDate, Carbon $endDate): array
    {
        return app(ExpandRecurrenceSeries::class)->handle(
            $startDate,
            $endDate,
            $this->recurrenceType,
            $this->recurrenceDayOfWeek ?: null,
            $this->recurrenceDayPosition ?: null,
        );
    }

    /**
     * Authorised here as well as in mount(), and that is not belt-and-braces
     * (issue #96).
     *
     * A Livewire action is a request of its own. mount() guards the page at the
     * moment it is opened; a component left open across a role change still
     * dispatches this method, and deletion is the least reversible thing on this
     * form -- exactly the one that most needs the check save() and cancel()
     * already make.
     */
    public function delete(): void
    {
        $this->authorizeManage();

        if ($this->event) {
            $this->event->delete();
            session()->flash('status', __('Event erfolgreich gelöscht!'));
            $this->redirect(route('meetups.landingpage', ['meetup' => $this->meetup, 'country' => $this->country]),
                navigate: true);
        }
    }

    /**
     * Call the event off without removing it (issue #56).
     *
     * The difference to delete() is who gets told. A deleted event stops appearing
     * in the calendar feed and nothing announces that, so a subscriber whose client
     * already materialised the date keeps it — the feed has no way to say "gone".
     * A cancelled event stays in the feed as STATUS:CANCELLED until
     * MeetupEvent::CANCELLED_FEED_WINDOW_DAYS after its start, which is what
     * actually reaches the people who were going to turn up.
     *
     * Deletion is therefore for an event that should not exist (duplicate, typo,
     * wrong meetup); cancellation is for one that existed and is not happening.
     *
     * Stays on the form instead of redirecting like delete() does: the event is
     * still there and still editable, and the organiser's next move is usually to
     * write into the description WHY it was called off.
     */
    public function cancel(): void
    {
        $this->authorizeManage();

        if ($this->event && ! $this->event->isCancelled()) {
            // update(), not a direct assignment plus save(): it is the touch of
            // `updated_at` that raises SEQUENCE in the feed, which is what makes a
            // client accept the cancellation over the CONFIRMED copy it holds.
            $this->event->update(['cancelled_at' => now()]);

            session()->flash('status', __('Event abgesagt. Abonnenten des Kalenders werden informiert.'));
        }
    }

    /**
     * Take a cancellation back (issue #97).
     *
     * The mis-click cancel() protects against with a confirm dialog was, until
     * now, undoable only by editing the database row — while every calendar
     * subscriber had already been told the event was off.
     *
     * This is NOT a database-only reversal, and that distinction is the whole
     * feature. Writing `cancelled_at = null` puts the portal back but leaves every
     * subscriber on the cancelled copy for good, which is worse than no reversal
     * at all: the two would then disagree silently. The save raises
     * `calendar_sequence_offset` (see MeetupEvent::booted()), so the feed emits
     * the same UID again as STATUS:CONFIRMED with a SEQUENCE above the
     * cancellation's — the only form a subscriber's client is obliged to accept
     * over the copy it holds (RFC 5546 §2.1.5).
     *
     * ONE CASE IT CANNOT REACH, stated because it is invisible from here: an event
     * whose start is already past leaves the feed the moment it is un-cancelled
     * (MeetupEvent::scopeVisibleInCalendarFeed keeps a past event only while it is
     * cancelled), so its subscribers keep the cancellation. Reinstating an event
     * that has already been and gone is a different operation from the mis-click
     * this issue is about, and the organiser's answer for it is a new event.
     *
     * Stays on the form for the same reason cancel() does.
     */
    public function uncancel(): void
    {
        $this->authorizeManage();

        if ($this->event && $this->event->isCancelled()) {
            $this->event->update(['cancelled_at' => null]);

            session()->flash('status', __('Absage zurückgenommen. Abonnenten des Kalenders werden informiert.'));
        }
    }
}; ?>

<div class="max-w-4xl mx-auto p-6">
    <flux:heading size="xl" class="mb-8">
        {{ $event ? __('Event bearbeiten') : __('Neues Event erstellen') }}: {{ $meetup->name }}
    </flux:heading>

    <form wire:submit="save" class="space-y-10">

        <!-- Event Details -->
        <flux:fieldset class="space-y-6">
            <flux:legend>{{ __('Event Details') }}</flux:legend>

            {{-- When the event happens is ONE fact, so it is one row (issue #48). The end
                 time used to sit further down, after the title and a callout, labelled
                 just "Ende" — which does not say end of what, in a form that also creates
                 series and therefore has a genuine end DATE elsewhere. Start and end now
                 sit side by side, where the only way to read them is against each other.

                 "Startzeit"/"Endzeit" are not new words: the courses form next door has
                 used them all along, so this aligns the two forms instead of inventing a
                 third vocabulary — and both keys already exist in all nine locales.

                 Three columns collapse to one below lg, the same breakpoint every other
                 row in this form uses. That is deliberate: two time pickers side by side
                 on a phone is the obvious way for this to go wrong.

                 Known and measured: the End time control sits 6.66px higher than its two
                 neighbours (control top 185.5 vs 192.16 at 1280px, wrapper height 40 vs
                 46.67). Flux renders a required, non-clearable picker taller than an
                 optional clearable one, and the gap between label and control is a
                 correct 8px in all three. Not patched here: neither equalising the label
                 boxes (h-6 on all three) nor a shared min-height on the controls reaches
                 the element that differs, and End time must stay clearable, so
                 :clearable="false" is not an option. Left visible and reported rather
                 than papered over with a class that does not explain itself.

                 These pickers follow the portal's own language selection, and that is
                 SETTLED — do not pin them to an ISO locale. Issue #48 put the portal on
                 ISO 8601 in every locale, but that rule governs DATA DISPLAY, not an input
                 widget: a date picker is a control the organiser operates, and its calendar
                 may speak their language. What must be ISO is what the form renders as data
                 (the series preview above) and what it stores.

                 Written down because someone will try the ISO pinning again, and the
                 measurement is worth more than the code was. Flux hardcodes
                 {day:"numeric", month:"short", year:"numeric"} for the selected-date
                 display (vendor/livewire/flux-pro/dist/flux.js:8383) and offers no `format`
                 attribute, so `locale` is the only lever over it. Across 74 language tags
                 measured in Chromium, exactly one answers that option set with a plain
                 YYYY-MM-DD: lt-*. Not sv-SE, the usual ISO candidate — it renders
                 "7 sep. 2026"; de-DE gives "7. Sept. 2026", en-US "Sep 7, 2026".

                 A locale="lt-LT" pinning was built, measured and then REJECTED by the owner
                 on 2026-09-04: the same attribute also drives the popover, so it turned the
                 month heading ("2026 m. rugsėjis"), the weekday initials and every day
                 cell's aria-label Lithuanian — the last of those is what a US organiser's
                 screen reader announces ("2026 m. rugsėjo 7 d., pirmadienis"). Trading an
                 accessible calendar for an ISO string in one input field is the wrong way
                 round.

                 What actually matters here is storage, and it is independent of this
                 attribute: `locale` touches display only, wire:model carries Y-m-d and H:i,
                 and createOrUpdateSingleEvent() converts those from the user's timezone to
                 UTC. Measured through the real widget on 2026-09-04 for an
                 America/Indiana/Indianapolis organiser — en-US and lt-LT store the
                 identical instant, which is what makes the choice of locale here free. --}}
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <flux:field>
                    <flux:label>{{ $seriesMode && !$event ? __('Startdatum') : __('Datum') }} <span class="text-red-500">*</span></flux:label>
                    <flux:date-picker :clearable="false" min="today" wire:model.live="startDate" required locale="{{ session('lang_country', 'de-DE') }}"/>
                    <flux:description>{{ $seriesMode && !$event ? __('Datum des ersten Termins') : __('An welchem Tag findet das Event statt?') }}</flux:description>
                    <flux:error name="startDate"/>
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Startzeit') }} <span class="text-red-500">*</span></flux:label>
                    <flux:time-picker :clearable="false" wire:model="startTime" required locale="{{ session('lang_country', 'de-DE') }}"/>
                    <flux:description>{{ __('Um wie viel Uhr startet das Event?') }} ({{ $this->userTimezone }})</flux:description>
                    <flux:error name="startTime"/>
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Endzeit') }}</flux:label>
                    <flux:time-picker wire:model="endTime" locale="{{ session('lang_country', 'de-DE') }}"/>
                    <flux:description>{{ __('Optional. Eine Zeit vor dem Beginn bedeutet: das Event endet nach Mitternacht.') }}</flux:description>
                    <flux:error name="endTime"/>
                </flux:field>
            </div>

            {{-- Recurrence is a creation-only setting: save() has always run
                 createOrUpdateSingleEvent() for an existing event, so nothing below can
                 change a series after it exists. In edit mode the switch and the series
                 fields are therefore replaced by a note, and `recurrence_group` is what
                 identifies a series — the 2026_08_25_194948 migration backfilled only
                 that column, so pre-P5 series carry no `recurrence_type` at all. --}}
            @if($event && $event->recurrence_group !== null)
                <flux:callout icon="arrow-path" variant="secondary" data-testid="series-locked-note">
                    <flux:callout.heading>{{ __('Dieses Event gehört zu einer Serie') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Die Serieneinstellungen lassen sich nach dem Anlegen nicht mehr ändern. Was du hier speicherst, gilt nur für diesen einen Termin — die übrigen Termine der Serie bleiben unverändert.') }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            {{-- The exact complement of the callout above, so no edit view is ever silent
                 about recurrence: a series occurrence gets the callout, a standalone event
                 gets this line, and create mode gets the switch instead of either. Before
                 this, editing a standalone event just showed no switch at all, which is
                 what issue #43 reported as "unclear whether recurrence is intentionally
                 creation-only".

                 It ranks below the callout on purpose, and structurally rather than by
                 size: no border, no background, no heading, muted text. This is a passive
                 fact on a form the user came to for something else, not a warning. It sits
                 in the slot the switch occupies in create mode, so the empty spot explains
                 itself, and it takes its 24px rhythm from the fieldset's space-y-6 instead
                 of carrying a margin of its own. --}}
            @if($event && $event->recurrence_group === null)
                <div class="flex items-start gap-2 text-sm text-zinc-600 dark:text-zinc-400"
                     data-testid="recurrence-creation-only-note">
                    <flux:icon.arrow-path class="mt-0.5 size-4 shrink-0" aria-hidden="true"/>
                    <span>{{ __('Serientermine bestimmst du beim Erstellen. Später geht das nicht mehr.') }}</span>
                </div>
            @endif

            <!-- Series Mode Toggle -->
            @if(!$event)
                <flux:field variant="inline">
                    <flux:label>{{ __('Serientermine erstellen') }}</flux:label>
                    <flux:switch wire:model.live="seriesMode" />
                    <flux:description>{{ __('Aktiviere diese Option, um mehrere Events mit regelmäßigen Abständen zu erstellen') }}</flux:description>
                    <flux:error name="seriesMode" />
                </flux:field>
            @endif

            @if($seriesMode && !$event)
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <flux:field>
                        <flux:label>{{ __('Enddatum') }} <span class="text-red-500">*</span></flux:label>
                        <flux:date-picker :clearable="false" min="today" wire:model.live="endDate" required locale="{{ session('lang_country', 'de-DE') }}"/>
                        <flux:description>{{ __('Datum des letzten Termins') }}</flux:description>
                        <flux:error name="endDate"/>
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Wiederholungstyp') }} <span class="text-red-500">*</span></flux:label>
                        <flux:select wire:model.live="recurrenceType" required>
                            @foreach($this->recurrenceTypes as $type)
                                <flux:select.option value="{{ $type->value }}">{{ $type->getLabel() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('Wie oft soll das Event wiederholt werden?') }}</flux:description>
                        <flux:error name="recurrenceType"/>
                    </flux:field>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <flux:field>
                        <flux:label>{{ __('Wochentag') }}</flux:label>
                        <flux:select wire:model.live="recurrenceDayOfWeek">
                            <flux:select.option value="">{{ __('Automatisch (wie Startdatum)') }}</flux:select.option>
                            @foreach($this->daysOfWeek as $key => $label)
                                <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('An welchem Wochentag soll das Event stattfinden?') }}</flux:description>
                        <flux:error name="recurrenceDayOfWeek"/>
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Position im Monat') }}</flux:label>
                        <flux:select wire:model.live="recurrenceDayPosition">
                            <flux:select.option value="">{{ __('Automatisch (gleiches Datum)') }}</flux:select.option>
                            @foreach($this->dayPositions as $key => $label)
                                <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('Welcher Wochentag im Monat? (z.B. „letzter Freitag“)') }}</flux:description>
                        <flux:error name="recurrenceDayPosition"/>
                    </flux:field>
                </div>

                <flux:field>
                    <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                        {{ __('Für regelmäßige Termine wie "immer am letzten Freitag des Monats":') }}<br>
                        • {{ __('Wiederholungstyp: Monatlich') }}<br>
                        • {{ __('Wochentag: Freitag') }}<br>
                        • {{ __('Position im Monat: Letzter') }}
                    </flux:text>
                </flux:field>
            @endif

            <flux:field>
                <flux:label>{{ __('Titel') }}</flux:label>
                <flux:input wire:model="title" placeholder="{{ __('z.B. Einsteigerabend: Wallets einrichten') }}"/>
                <flux:description>{{ __('Optional — ohne Titel erscheint der Name des Meetups.') }}</flux:description>
                <flux:error name="title"/>
            </flux:field>

            @if ($this->needsOsmHint)
                <flux:callout icon="map-pin" data-testid="osm-missing-hint">
                    <flux:callout.heading>{{ __('Dieses Event hat noch keinen Kartenort') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Bitte such den Ort einmal heraus — dann finden Besucher ihn auf der Karte statt nur als Text. Passt nichts, lass das Feld leer und beschreib den Ort unten.') }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            <livewire:osm.place-picker
                wire:model="osmPlace"
                :country-code="$this->osmCountry"
            />

            {{-- Issue #48: this field and the map picker above it were called "Ort" and
                 "Ort auf der Karte" and carried the SAME placeholder, so nothing told the
                 user which to use. The names are now a contrastive pair — auf der Karte
                 vs als Text — where only the distinguishing word changes, and the
                 placeholder shows the job a map pin cannot do rather than repeating an
                 address the picker above already asks for.

                 The picker's own copy is deliberately untouched: its placeholder IS an
                 address because it feeds an OSM search, which is correct. The field at
                 fault was this one, imitating a search box while being free text. --}}
            <flux:field>
                <flux:label>{{ __('Ort als Text') }}</flux:label>
                <flux:input wire:model="location" placeholder="{{ __('z.B. Hinterzimmer im Café Mustermann') }}"/>
                <flux:description>{{ __('Freitext für Besucher. Auch Details, die ein Kartenpunkt nicht zeigt.') }}</flux:description>
                <flux:error name="location"/>
            </flux:field>

            <livewire:tags.picker
                wire:model="tagIds"
                type="meetup_event"
                :required="$this->tagsRequired"
            />
            {{-- The required-tag rule is validated here, so its error is in this
                 component's bag, not the picker's — it has to be rendered here (#170). --}}
            <flux:error name="tagIds"/>

            <flux:field>
                <flux:label>{{ __('Beschreibung') }}</flux:label>
                <flux:textarea wire:model="description" rows="6" placeholder="{{ __('Beschreibe das Event...') }}"/>
                <flux:description>{{ __('Details über das Event') }}</flux:description>
                <flux:error name="description"/>
            </flux:field>

            {{-- Issue #70: one anonymous link became a short repeatable list, because
                 organisers cross-post the same date to Meetup.com, Luma, their own
                 site, X, Telegram and Nostr, and the form could carry exactly one of
                 them. NOT the meetup's "Links & Social Media" shape with a named field
                 per platform: that is a closed set, and this form is long already.

                 The label is the organiser's own word for the link ("Meetup.com"), and
                 it is optional — an entry without one is published and shown as the
                 bare URL. A row with a label but no URL is not a link and is dropped on
                 save; see normalizedLinks(). --}}
            <flux:field>
                <flux:label>{{ __('Event-Link(s)') }}</flux:label>
                <flux:description>{{ __('Höchstens :count Links, z. B. Meetup.com, Luma, eigene Website, Telegram.', ['count' => $this->maxLinks]) }}</flux:description>

                <div class="space-y-3">
                    @foreach(array_keys($links) as $index)
                        {{-- Keyed by POSITION, matching wire:model below: removeLink()
                             re-indexes the list, so row 2 really becomes row 1 rather
                             than Livewire keeping the removed row's DOM in place. --}}
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start" wire:key="event-link-{{ $index }}">
                            <div class="flex-1">
                                <flux:input wire:model="links.{{ $index }}.url" type="url"
                                            placeholder="https://example.com"/>
                                <flux:error name="links.{{ $index }}.url"/>
                            </div>

                            <div class="sm:w-56">
                                <flux:input wire:model="links.{{ $index }}.label"
                                            placeholder="{{ __('Bezeichnung (optional)') }}"/>
                                <flux:error name="links.{{ $index }}.label"/>
                            </div>

                            <flux:button type="button" variant="subtle" icon="trash" class="cursor-pointer"
                                         wire:click="removeLink({{ $index }})"
                                         :aria-label="__('Entfernen')"
                                         data-testid="remove-link-{{ $index }}"/>
                        </div>
                    @endforeach
                </div>

                @if(count($links) < $this->maxLinks)
                    <div>
                        <flux:button type="button" size="sm" variant="ghost" icon="plus" class="cursor-pointer"
                                     wire:click="addLink" data-testid="add-link">
                            {{ __('Link hinzufügen') }}
                        </flux:button>
                    </div>
                @endif

                <flux:error name="links"/>
            </flux:field>
        </flux:fieldset>

        <!-- Series Preview -->
        @if($seriesMode && !$event && count($this->previewDates) > 0)
            <flux:card class="space-y-4">
                <div class="flex items-center justify-between">
                    <flux:heading size="lg">{{ __('Vorschau der Termine') }}</flux:heading>
                    <flux:badge color="zinc" size="lg">{{ trans_choice(':count Event|:count Events', count($this->previewDates)) }}</flux:badge>
                </div>

                <flux:separator />

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3 max-h-96 overflow-y-auto">
                    @foreach($this->previewDates as $index => $dateInfo)
                        <flux:card class="bg-zinc-50 dark:bg-zinc-800/50">
                            <div class="flex items-start gap-3">
                                <div class="shrink-0 w-10 h-10 rounded-full bg-zinc-200 dark:bg-zinc-700 flex items-center justify-center">
                                    <flux:text class="font-semibold text-sm">{{ $index + 1 }}</flux:text>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <flux:text class="font-semibold text-sm truncate">{{ $dateInfo['formatted'] }}</flux:text>
                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{ __(':time Uhr', ['time' => $dateInfo['time']]) }}</flux:text>
                                </div>
                            </div>
                        </flux:card>
                    @endforeach
                </div>

                @if(count($this->previewDates) >= 100)
                    <flux:text class="text-sm text-amber-600 dark:text-amber-400">
                        {{ __('Eine Serie umfasst höchstens 100 Termine. Spätere Termine dieser Serie werden nicht erstellt.') }}
                    </flux:text>
                @endif
            </flux:card>
        @endif

        <!-- Form Actions -->
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pt-8 border-t border-gray-200 dark:border-gray-700">
            {{-- `flex-wrap` because this group does not fit a phone in one line, and what
                 it does when it does not fit is disappear: measured at 375px, the row is
                 279px wide and the buttons run to 622px, while documentElement.scrollWidth
                 stays 375 — so there is no scrollbar to reach them with. The delete button
                 was already 37px past the edge before #97 added a fourth control; with the
                 un-cancel button it would sit entirely off-screen, which is the same as not
                 shipping it (issue #97, DoD "reachable"). Wrapping changes nothing above
                 sm: the group needs 574px of the 848px the form is capped at. --}}
            <div class="flex flex-wrap items-center gap-4">
                <flux:button variant="ghost" type="button"
                             :href="route_with_country('meetups.edit', ['meetup' => $meetup])">
                    {{ __('Abbrechen') }}
                </flux:button>

                @if($event)
                    {{-- Cancelling and deleting are offered side by side because they are
                         different answers (issue #56): cancelling keeps the event and tells
                         calendar subscribers it is off, deleting removes it and tells them
                         nothing. Only deleting is styled `danger` — the loud variant belongs
                         to the irreversible one, and two red buttons next to each other would
                         say the choice does not matter. --}}
                    @if($event->isCancelled())
                        {{-- The badge says what the state is, the button next to it is the
                             way out of it (issue #97). Not styled `danger` either: taking a
                             cancellation back is the reversible half of this pair, and the
                             loud variant stays with deletion. --}}
                        <flux:badge color="amber">{{ __('Abgesagt') }}</flux:badge>

                        <flux:button type="button" wire:click="uncancel"
                                     wire:confirm="{{ __('Absage dieses Events wirklich zurücknehmen? Kalender-Abonnenten erhalten die Wiederaufnahme.') }}">
                            {{ __('Absage zurücknehmen') }}
                        </flux:button>
                    @else
                        <flux:button type="button" wire:click="cancel"
                                     wire:confirm="{{ __('Dieses Event wirklich absagen? Kalender-Abonnenten erhalten die Absage.') }}">
                            {{ __('Event absagen') }}
                        </flux:button>
                    @endif

                    <flux:button variant="danger" type="button" wire:click="delete"
                                 wire:confirm="{{ __('Bist du sicher, dass du dieses Event löschen möchtest?') }}">
                        {{ __('Event löschen') }}
                    </flux:button>
                @endif
            </div>

            <div class="flex items-center gap-4">
                @if (session('status'))
                    <flux:text class="text-green-600 dark:text-green-400 font-medium">
                        {{ session('status') }}
                    </flux:text>
                @endif

                {{-- Not gated on seriesMode: both save paths (single event and series)
                     need a visible pending indicator, not only a disabled button.
                     Plain span, not <flux:text> — Flux renders `wire:loading` as
                     `wire:loading=""` rather than the bare attribute Livewire expects. --}}
                <span wire:loading wire:target="save" class="text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('Wird gespeichert…') }}
                </span>

                @if($seriesMode && !$event)
                    {{-- Disabled while save() is in flight: the confirm button below
                         sits after the form's closing tag, so Livewire's automatic
                         form-disabling (which only reaches elements inside the <form>)
                         never covers it — without this, a second click here reopens
                         the modal and fires a second series while the first is still
                         saving. --}}
                    <flux:modal.trigger name="confirm-series">
                        <flux:button variant="primary" type="button" wire:loading.attr="disabled" wire:target="save">
                            {{ __('Serientermine erstellen') }}
                        </flux:button>
                    </flux:modal.trigger>
                @else
                    <flux:button variant="primary" type="submit">
                        {{ $event ? __('Event aktualisieren') : __('Event erstellen') }}
                    </flux:button>
                @endif
            </div>
        </div>
    </form>

    <!-- Confirmation Modal for Series -->
    @if($seriesMode && !$event)
        <flux:modal name="confirm-series" class="min-w-88">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Serientermine erstellen?') }}</flux:heading>

                    <flux:text class="mt-2">
                        {{ __('Du bist dabei, mehrere Events zu erstellen.') }}<br>
                        {{ __('Falsch angelegte Termine müssen alle händisch wieder gelöscht werden.') }}<br><br>
                        <strong>{{ __('Bist du sicher, dass die Einstellungen korrekt sind?') }}</strong>
                    </flux:text>
                </div>

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Abbrechen') }}</flux:button>
                    </flux:modal.close>

                    <flux:modal.close>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save" wire:click="save">{{ __('Jetzt erstellen') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
