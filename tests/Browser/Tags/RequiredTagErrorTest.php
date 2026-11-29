<?php

use App\Models\City;
use App\Models\Country;
use App\Models\Meetup;
use Database\Seeders\TagSeeder;

/**
 * Issue #170: in a country that requires a tag, saving without one was refused but
 * showed no message — the page just seemed to reload. The rule is validated by the
 * event form, while the only error tag sat inside the tag picker, a child component
 * whose error bag never receives it. Feature tests render the child as a stub, so
 * only a real browser shows what the organiser sees.
 */
beforeEach(function () {
    $this->seed(TagSeeder::class);

    // The page is browsed under /de/ (German labels); the tag requirement follows the
    // meetup's own country, which is Czechia.
    Country::factory()->create(['code' => 'de', 'name' => 'Deutschland']);
    $country = Country::factory()->create(['code' => 'cz', 'name' => 'Česko']);
    $city = City::factory()->create(['country_id' => $country->id]);
    $this->meetup = Meetup::factory()->create([
        'city_id' => $city->id,
        'created_by' => actingAsUser()->id,
    ]);
});

it('tells the organiser that a tag is missing when saving is refused', function () {
    $page = visit("/de/meetup/{$this->meetup->id}/events/create");
    $page->wait(1);

    $page->assertDontSee('Bitte wähle mindestens einen Tag.');

    $page->press('Event erstellen');
    $page->wait(1);

    $page->assertSee('Bitte wähle mindestens einen Tag.')
        ->assertNoJavaScriptErrors();
});
