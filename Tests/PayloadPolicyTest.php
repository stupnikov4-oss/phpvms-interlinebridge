<?php

namespace Modules\InterlineBridge\Tests;

use App\Models\Aircraft;
use App\Models\Bid;
use App\Models\Enums\FareType;
use App\Models\Enums\FlightType;
use App\Models\Enums\PirepState;
use App\Models\Fare;
use App\Models\Pirep;
use App\Models\Role;
use App\Models\SimBrief;
use App\Models\SimBriefAirframe;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Models\PayloadPlan;
use Modules\InterlineBridge\Providers\InterlineBridgeServiceProvider;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Network;
use Modules\InterlineBridge\Services\PayloadPlanning;
use Modules\InterlineBridge\Services\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PayloadPolicyTest extends TestCase
{
    private Settings $settings;

    private bool $outage = false;

    private int $fittingWeight = 220;

    private MockHandler $simbrief;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(InterlineBridgeServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();
        Artisan::call('migrate', ['--force' => true]);
        Lot::forget();
        $directory = sys_get_temp_dir().'/interline-payload-'.bin2hex(random_bytes(8));
        $this->settings = new class($directory) extends Settings
        {
            public function __construct(private string $directory) {}

            public function dir(): string
            {
                return $this->directory;
            }
        };
        $this->app->instance(Settings::class, $this->settings);
        $this->app->forgetInstance(Freight::class);
        $this->simbrief = new MockHandler();
        $this->app->instance(Client::class, new Client(['handler' => HandlerStack::create($this->simbrief)]));
        $this->settings->saveKey('ib_synthetic_fixture');
        $this->settings->remember('TEST', 'Fixture Member');
        $network = $this->partialMock(Network::class);
        $network->shouldReceive('ours')->andReturn(['KJFK' => ['KBOS']]);
        $network->shouldReceive('due', 'oursDue')->andReturn(false);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            return match ($path) {
                '/api/v1/shipments/waiting' => Http::response(['shipments' => [
                    $this->piece('large-1', 5000), $this->piece('fitting-1', $this->fittingWeight),
                ]]),
                '/api/v1/shipments/fitting-1/claim' => $this->outage ? throw new ConnectionException('Simulated Bridge outage') : Http::response(['ok' => true]),
                '/api/v1/shipments/fitting-1/release', '/api/v1/shipments/fitting-1/deliver' => Http::response(['ok' => true]),
                default => throw new \RuntimeException('Unexpected HTTP request '.$path),
            };
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->settings)) {
            File::deleteDirectory($this->settings->dir());
        }
        parent::tearDown();
    }

    public static function policyMatrix(): iterable
    {
        yield 'Included passenger kilograms' => [Settings::INCLUDED, 'kg', true, 'seven', null];
        yield 'Included passenger pounds' => [Settings::INCLUDED, 'lbs', true, 'seven', null];
        yield 'Included freighter kilograms' => [Settings::INCLUDED, 'kg', false, 'beta', null];
        yield 'Included freighter pounds' => [Settings::INCLUDED, 'lbs', false, 'seven', null];
        yield 'Additive passenger kilograms' => [Settings::ADDITIVE, 'kg', true, 'beta', '1.5'];
        yield 'Additive passenger pounds' => [Settings::ADDITIVE, 'lbs', true, 'seven', '1.5'];
        yield 'Additive freighter kilograms' => [Settings::ADDITIVE, 'kg', false, 'seven', '1.6'];
        yield 'Additive freighter pounds' => [Settings::ADDITIVE, 'lbs', false, 'seven', '1.8'];
    }

    #[DataProvider('policyMatrix')]
    public function testStockFormAndActualOfp(string $policy, string $unit, bool $passengers, string $theme, ?string $expected): void
    {
        [$bid, $aircraft] = $this->booking($policy, $unit, $passengers, $theme);
        $parameters = $this->form($bid, $aircraft);
        $nativeFares = session('simbrief_fares');
        $first = $this->prepare($parameters);
        $this->assertSame($expected, $first['cargo'] ?? null);
        $this->assertSame($first, $this->prepare($parameters));
        $this->assertSame($nativeFares, session('simbrief_fares'));
        $this->assertSame(['fitting-1'], Lot::pluck('shipment_id')->all());
        $this->assertClaimCount(1);
        $plan = PayloadPlan::findOrFail($bid->id);
        $this->assertSame(PayloadPlan::SUBMITTED, $plan->state);

        $brief = $this->receive($plan, $expected ?? $parameters['cargo']);
        $this->assertSame(PayloadPlan::CONFIRMED, $plan->fresh()->state);
        $this->assertEquals($nativeFares, json_decode($brief->fare_data, true));
        $this->assertSame((string) $brief->xml->weights->cargo, (string) simplexml_load_string($brief->acars_xml)->weights->cargo);
        $this->assertClaimCount(1);
    }

    public function testLegacyUpgradeKeepsBookingAllocationAndStockForm(): void
    {
        [$bid, $aircraft] = $this->booking(null, 'lbs', false);
        $this->assertSame(Settings::LEGACY, $this->settings->payloadPolicy());
        $this->get(route('frontend.simbrief.generate', ['flight_id' => $bid->flight_id, 'aircraft_id' => $aircraft->id]))
            ->assertOk()->assertDontSee('interlinebridge/payload/prepare', false);
        $this->runBridge();
        $this->assertClaimCount(1);
        $this->assertNull(Lot::firstOrFail()->payload_bid_id);
    }

    public function testFullHoldOnlyAllowsIncludedFreight(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $aircraft->subfleet->update(['cargo_capacity' => 3000]);
        $bid->flight->update(['load_factor' => 100]);
        $this->assertSame([], $this->prepare($this->form($bid, $aircraft)));
        $this->assertClaimCount(0);
        $this->assertStringContainsString('no room', PayloadPlanning::lastNotice()['message']);

        $this->settings->save(['payload_policy' => Settings::INCLUDED]);
        $form = $this->form($bid, $aircraft);
        $this->assertSame([], $this->prepare($form));
        $this->assertClaimCount(1);
        $this->receive(PayloadPlan::findOrFail($bid->id), $form['cargo']);
        $this->assertSame(PayloadPlan::CONFIRMED, PayloadPlan::findOrFail($bid->id)->state);
    }

    public function testMissingLimitsAndMismatchedUnitsSkipAdditive(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'kg', true);
        $form = $this->form($bid, $aircraft);
        $this->assertSame([], $this->prepare(array_replace($form, ['units' => 'LBS'])));
        SimBriefAirframe::where('icao', $aircraft->icao)->delete();
        $this->assertSame([], $this->prepare($form));
        $this->assertStringContainsString('Weight limits', PayloadPlanning::lastNotice()['message']);
        Http::assertNothingSent();
    }

    public function testAircraftSubstitutionAndRegenerationUseFreshBaseline(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $first = $this->form($bid, $aircraft);
        $this->assertSame('1.8', $this->prepare($first)['cargo']);
        $brief = $this->receive(PayloadPlan::findOrFail($bid->id), '1.8');
        $this->get(route('frontend.simbrief.generate_new', ['id' => $brief->id]))->assertRedirect();
        $replacement = Aircraft::factory()->create([
            'registration' => 'N456IB', 'icao' => $aircraft->icao, 'subfleet_id' => $aircraft->subfleet_id, 'zfw' => 0,
        ]);
        $bid->update(['aircraft_id' => $replacement->id]);
        $this->assertSame([], $this->prepare($first));
        $second = $this->form($bid, $replacement);
        $second['timestamp'] = $first['timestamp'] + 1;
        $this->assertSame('1.8', $this->prepare($second)['cargo']);
        $this->assertClaimCount(1);
        $plan = PayloadPlan::findOrFail($bid->id);
        $this->assertSame((int) $replacement->id, (int) $plan->aircraft_id);
        $this->receive($plan, '1.8', 1500);
        $this->assertSame(PayloadPlan::DECLINED, $plan->fresh()->state);
        $this->runBridge();
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);
    }

    public function testCancelledBookingAndRejectedPirepReleaseReservations(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $this->prepare($this->form($bid, $aircraft));
        $this->receive(PayloadPlan::findOrFail($bid->id), '1.8');
        $bid->delete();
        $this->runBridge();
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);

        [$bid, $aircraft] = $this->booking(Settings::INCLUDED, 'lbs', false);
        $form = $this->form($bid, $aircraft);
        $form['timestamp']++;
        $this->prepare($form);
        $this->receive(PayloadPlan::findOrFail($bid->id), $form['cargo']);
        $this->report($bid, $aircraft, PirepState::REJECTED);
        $this->runBridge();
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);
    }

    public function testConfirmedOFPWithMatchingAcarsTailCanDeliverOnlyOnce(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $this->prepare($this->form($bid, $aircraft));
        $brief = $this->receive(PayloadPlan::findOrFail($bid->id), '1.8');
        $report = $this->report($bid, $aircraft, PirepState::IN_PROGRESS);
        $originalXml = $brief->ofp_xml;
        $this->runBridge();
        $this->assertSame($originalXml, $brief->fresh()->ofp_xml);
        $this->assertSame((string) $report->id, PayloadPlan::findOrFail($bid->id)->pirep_id);

        $report->update(['state' => PirepState::ACCEPTED]);
        $bid->delete();
        $this->runBridge();
        $this->runBridge();
        $this->assertSame(Lot::DELIVERED, Lot::firstOrFail()->state);
        $this->assertSame(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/deliver'))->count());
    }

    public function testAcarsAircraftChangeReturnsFreightWithoutEditingOfp(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $this->prepare($this->form($bid, $aircraft));
        $brief = $this->receive(PayloadPlan::findOrFail($bid->id), '1.8');
        $replacement = Aircraft::factory()->create(['registration' => 'N456IB', 'icao' => $aircraft->icao]);
        $this->report($bid, $replacement, PirepState::ACCEPTED);

        $this->runBridge();

        $this->assertSame($brief->ofp_xml, $brief->fresh()->ofp_xml);
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);
        $this->assertCount(0, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/deliver')));
    }

    public function testUnansweredClaimNeverAddsPayloadOrRetriesAfterSubmission(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $this->outage = true;
        $this->assertSame([], $this->prepare($this->form($bid, $aircraft)));
        $this->assertSame(PayloadPlan::DECLINED, PayloadPlan::findOrFail($bid->id)->state);
        $this->assertStringContainsString('could not be confirmed', PayloadPlanning::lastNotice()['message']);
        $this->outage = false;
        $this->runBridge();
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);
        $this->assertClaimCount(0); // No completed HTTP claim response was recorded.
    }

    public function testAirframeMzfwAndConfiguredShareCanEachPreventAClaim(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $aircraft->refresh()->update(['zfw' => 41650]);
        $this->assertSame([], $this->prepare($this->form($bid, $aircraft)));
        $this->assertClaimCount(0);

        $aircraft->update(['zfw' => 74000]);
        $aircraft->subfleet->update(['cargo_capacity' => 5000]);
        $this->fittingWeight = 510;
        $this->settings->save(['share' => 10]);
        $this->assertSame([], $this->prepare($this->form($bid, $aircraft)));
        $this->assertClaimCount(0);
    }

    public function testFreshGenerationReturnsClaimsLeftByAnInterruptedAttempt(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'lbs', false);
        $form = $this->form($bid, $aircraft);
        $this->outage = true;
        $this->assertSame([], $this->prepare($form));
        $this->assertSame(Lot::WAITING, Lot::firstOrFail()->state);

        $this->outage = false;
        $form['timestamp']++;
        $this->assertSame([], $this->prepare($form));
        $this->assertSame(Lot::RELEASED, Lot::firstOrFail()->state);
        $this->assertClaimCount(0);
    }

    public function testFreighterWithDeclaredHoldAndNoGeneratedCargoCanAddFreight(): void
    {
        [$bid, $aircraft] = $this->booking(Settings::ADDITIVE, 'kg', false);
        $aircraft->subfleet->fares()->detach();
        $form = $this->form($bid, $aircraft);
        $this->assertSame('0.0', $form['cargo']);
        $fields = $this->prepare($form);
        $this->assertSame('0.1', $fields['cargo']);
        $this->assertSame('0', $fields['pax']);
        $this->receive(PayloadPlan::findOrFail($bid->id), '0.1');
        $this->assertSame(PayloadPlan::CONFIRMED, PayloadPlan::findOrFail($bid->id)->state);
    }

    public function testAdminCanSelectAndPersistPayloadPolicy(): void
    {
        $admin = User::factory()->create();
        $admin->addRole(Role::where('name', 'admin')->firstOrFail());
        $this->actingAs($admin);
        $this->post('/admin/interlinebridge/settings', ['payload_policy' => Settings::ADDITIVE])->assertRedirect();
        $this->settings->forget();
        $this->assertSame(Settings::ADDITIVE, $this->settings->payloadPolicy());
        $this->get('/admin/interlinebridge')->assertOk()->assertSee('Interline payload policy')->assertSee('Added to generated cargo');
    }

    private function booking(?string $policy, string $unit, bool $passengers, string $theme = 'seven'): array
    {
        $this->settings->save(array_filter(['enabled' => true, 'claim' => true, 'flights' => 'all', 'payload_policy' => $policy]));
        $this->updateSetting('units.weight', $unit);
        $this->updateSetting('general.theme', $theme);
        $this->updateSetting('simbrief.api_key', 'synthetic-simbrief-fixture');
        $user = User::factory()->create();
        $type = $passengers ? 'A320' : 'B77F';
        $aircraft = Aircraft::factory()->create(['icao' => $type, 'registration' => 'N'.(123 + $user->id).'IB', 'zfw' => 0]);
        $subfleet = $aircraft->subfleet;
        $subfleet->update(['cargo_capacity' => $passengers ? ($unit === 'kg' ? 1900 : 2200) : 1800]);
        $cargo = Fare::factory()->create(['code' => 'C'.$user->id, 'type' => FareType::CARGO, 'capacity' => 3000]);
        $subfleet->fares()->attach($cargo);
        if ($passengers) {
            $subfleet->fares()->attach(Fare::factory()->create(['code' => 'Y'.$user->id, 'type' => FareType::PASSENGER, 'capacity' => 40]));
        }
        SimBriefAirframe::updateOrCreate(['icao' => $type, 'name' => 'Default'], ['options' => json_encode([
            'wgtunits' => 'LBS', 'oew' => 40000, 'mzfw' => 74000, 'maxpax' => $passengers ? 200 : 0,
        ])]);
        $flight = $this->addFlight($user, [
            'dpt_airport_id' => 'KJFK', 'arr_airport_id' => 'KBOS', 'alt_airport_id' => null,
            'flight_type' => $passengers ? FlightType::SCHED_PAX : FlightType::SCHED_CARGO,
            'load_factor' => 50, 'load_factor_variance' => 0,
        ], $subfleet->id);
        $bid = Bid::create(['user_id' => $user->id, 'flight_id' => $flight->id, 'aircraft_id' => $aircraft->id]);
        $this->actingAs($user);

        return [$bid, $aircraft];
    }

    private function form(Bid $bid, Aircraft $aircraft): array
    {
        $response = $this->get(route('frontend.simbrief.generate', ['flight_id' => $bid->flight_id, 'aircraft_id' => $aircraft->id]))->assertOk();
        $this->assertSame(1, preg_match('/const token = "([^"]+)"/', $response->getContent(), $token), 'The payload script must appear in the native SimBrief form.');
        $data = $response->original->getData();

        return [
            'token' => $token[1], 'type' => $aircraft->icao, 'timestamp' => time(),
            'origin' => 'KJFK', 'destination' => 'KBOS', 'registration' => $aircraft->registration,
            'units' => setting('units.weight') === 'kg' ? 'KGS' : 'LBS',
            'cargo' => number_format($data['tcargoload'] / 1000, 1, '.', ''), 'pax' => (string) $data['tpaxfig'],
        ];
    }

    private function prepare(array $form): array
    {
        return $this->postJson(route('interlinebridge.payload.prepare'), $form)->assertOk()->json();
    }

    private function receive(PayloadPlan $plan, string $requestedCargo, ?int $actualFreight = null): SimBrief
    {
        $load = $plan->load;
        $freight = $actualFreight ?? (int) round((float) $requestedCargo * 1000);
        $cargo = $freight + $load['baggage'];
        $payload = $cargo + $load['passengers'];
        $empty = $load['units'] === 'kg' ? 18144 : 40000;
        $zfw = $empty + $payload;
        $xml = "<OFP><params><units>{$load['units']}</units></params>
          <origin><icao_code>KJFK</icao_code></origin><destination><icao_code>KBOS</icao_code></destination>
          <aircraft><reg>{$load['registration']}</reg></aircraft>
          <api_params><type>{$load['type']}</type><cargo>{$requestedCargo}</cargo></api_params>
          <weights><pax_count>{$load['pax']}</pax_count><freight_added>{$freight}</freight_added><cargo>{$cargo}</cargo>
          <payload>{$payload}</payload><est_zfw>{$zfw}</est_zfw><max_zfw>74000</max_zfw></weights></OFP>";
        $this->simbrief->append(new Response(200, [], $xml));
        $this->getJson(route('frontend.simbrief.check_ofp', [
            'ofp_id' => $plan->ofp_id, 'flight_id' => $plan->flight_id, 'aircraft_id' => $plan->aircraft_id,
        ]))->assertOk()->assertJson(['id' => $plan->ofp_id]);

        return SimBrief::findOrFail($plan->ofp_id);
    }

    private function report(Bid $bid, Aircraft $aircraft, int $state): Pirep
    {
        return Pirep::factory()->create([
            'user_id' => $bid->user_id, 'flight_id' => $bid->flight_id, 'aircraft_id' => $aircraft->id,
            'dpt_airport_id' => 'KJFK', 'arr_airport_id' => 'KBOS', 'state' => $state,
            'created_at' => now()->addSeconds(5), 'submitted_at' => now()->addSeconds(6),
        ]);
    }

    private function piece(string $id, int $lb): array
    {
        return ['id' => $id, 'lb' => $lb, 'gateway' => 'KJFK', 'dest' => 'KBOS', 'from_va' => 'PART', 'status' => 'waiting'];
    }

    private function assertClaimCount(int $expected): void
    {
        $claims = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/claim'));
        $this->assertCount($expected, $claims);
        foreach ($claims as [$request]) {
            $this->assertSame('POST', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer ib_synthetic_fixture'));
            $this->assertSame('bridge.pac-va.com', parse_url($request->url(), PHP_URL_HOST));
        }
    }

    private function runBridge(): void
    {
        $result = app(Freight::class)->run(8, null, false, 2);
        $this->assertTrue($result['ran']);
        $this->assertSame('', $result['why']);
    }
}
