<?php

namespace Modules\InterlineBridge\Tests;

use App\Models\Role;
use App\Models\User;
use App\Services\ModuleService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Providers\InterlineBridgeServiceProvider;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Pages;
use Modules\InterlineBridge\Services\Settings;
use Tests\TestCase;

final class PilotInterfaceTest extends TestCase
{
    private Settings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(InterlineBridgeServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();
        Artisan::call('migrate', ['--force' => true]);
        Lot::forget();
        Pages::forget();
        $directory = sys_get_temp_dir().'/interline-interface-'.bin2hex(random_bytes(8));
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
        $this->app->forgetInstance(Pages::class);
        $this->settings->saveKey('ib_synthetic_fixture');
        Http::preventStrayRequests();
        Http::fake([]);
    }

    protected function tearDown(): void
    {
        Pages::forget();
        if (isset($this->settings)) {
            File::deleteDirectory($this->settings->dir());
        }
        parent::tearDown();
    }

    public function testLegacyDefaultAndModePersistenceWithoutChangingOperationalSettings(): void
    {
        $this->assertSame(Settings::PILOT_FULL, $this->settings->pilotInterface());
        $this->settings->save(['enabled' => true, 'claim' => true, 'flights' => 'all', 'share' => 50, 'names' => true]);
        foreach (Settings::PILOT_INTERFACES as $mode) {
            $this->settings->save(['pilot_interface' => $mode]);
            $this->settings->forget();
            $this->assertSame($mode, $this->settings->pilotInterface());
            $this->assertTrue($this->settings->on('enabled'));
            $this->assertTrue($this->settings->on('claim'));
            $this->assertSame('all', $this->settings->flights());
            $this->assertSame(50, $this->settings->limit('share'));
            $this->assertTrue($this->settings->show('names'));
        }
        $this->settings->save(['pilot_interface' => ['invalid']]);
        $this->settings->save(['share' => 60]); // A form opened before the update does not send pilot_interface.
        $this->settings->forget();
        $this->assertSame(Settings::PILOT_BACKGROUND, $this->settings->pilotInterface());
        Http::assertNothingSent();
    }

    public function testSummaryOnlyAggregatesConfirmedManagedReservationsForTheSignedInPilotAndFlight(): void
    {
        $pilot = User::factory()->create();
        $other = User::factory()->create();
        $flight = (object) ['id' => 'flight-one', 'dpt_airport_id' => 'KJFK', 'arr_airport_id' => 'KBOS'];
        $this->lot($pilot, $flight->id, 'one-confirmed', 440, 200);
        $this->lot($pilot, $flight->id, 'two-confirmed', 220, 100);
        $this->lot($pilot, $flight->id, 'pending', 1000, 450, Lot::WAITING, Lot::CLAIMED);
        $this->lot($pilot, $flight->id, 'pending-release', 1000, 450, Lot::CLAIMED, Lot::RELEASED);
        $this->lot($pilot, $flight->id, 'delivered', 1000, 450, Lot::DELIVERED);
        $this->lot($pilot, $flight->id, 'by-hand', 1000, 450, Lot::CLAIMED, null, true);
        $this->lot($pilot, 'flight-two', 'other-flight', 999, 453);
        $this->lot($other, $flight->id, 'other-pilot', 900, 408);

        $this->actingAs($pilot);
        $this->settings->save(['pilot_interface' => Settings::PILOT_SUMMARY]);
        foreach (['flight', 'bid'] as $block) {
            $html = view('interlinebridge::blocks.'.$block, compact('flight'))->render();
            $this->assertStringContainsString('660 lb (300 kg)', $html);
            $this->assertStringContainsString('Interline freight reserved:', $html);
            $this->assertStringNotContainsString('PRIVATE SHIPMENT', $html);
            $this->assertStringNotContainsString('See what waits', $html);
            $this->assertStringNotContainsString('being claimed', $html);
        }
        $this->assertNull(app(Pages::class)->summaryForFlight($pilot, (object) ['id' => 'no-freight']));
        $this->assertSame(['lb' => 900, 'kg' => 408], app(Pages::class)->summaryForFlight($other, $flight));

        $this->settings->save(['pilot_interface' => Settings::PILOT_BACKGROUND]);
        foreach (['flight', 'bid'] as $block) {
            $this->assertSame('', trim(view('interlinebridge::blocks.'.$block, compact('flight'))->render()));
        }
        $this->assertCount(8, Lot::all());
        Http::assertNothingSent();
    }

    public function testFullVisibilityRetainsExistingDetailedBlock(): void
    {
        $pilot = User::factory()->create();
        $flight = (object) ['id' => 'flight-one', 'dpt_airport_id' => 'KJFK', 'arr_airport_id' => 'KBOS'];
        $this->lot($pilot, $flight->id, 'full-confirmed', 440, 200);
        $this->actingAs($pilot);

        $this->assertStringContainsString('PRIVATE SHIPMENT', view('interlinebridge::blocks.flight', compact('flight'))->render());
        $this->assertStringContainsString('Interline freight: 440 lb', view('interlinebridge::blocks.bid', compact('flight'))->render());
        Http::assertNothingSent();
    }

    public function testHiddenBoardReturnsNotFoundForOrdinaryPilotsButRemainsAvailableToAdmins(): void
    {
        $pilot = User::factory()->create();
        $admin = User::factory()->create();
        $admin->addRole(Role::where('name', 'admin')->firstOrFail());
        $this->actingAs($pilot);
        $this->get('/interlinebridge')->assertOk();
        foreach ([Settings::PILOT_SUMMARY, Settings::PILOT_BACKGROUND] as $mode) {
            $this->settings->save(['pilot_interface' => $mode]);
            $this->getJson('/interlinebridge')->assertNotFound();
            $this->getJson('/interlinebridge/gateway/KJFK')->assertNotFound();
        }
        $this->actingAs($admin);
        $this->get('/interlinebridge')->assertOk();
        $this->get('/interlinebridge/gateway/KJFK')->assertOk();
        $this->get('/admin/interlinebridge')->assertOk()->assertSee('Pilot interface')->assertSee('Background operation');
        Http::assertNothingSent();
    }

    public function testAdminFormSavesModeAndIgnoresOmittedOrInvalidValues(): void
    {
        $admin = User::factory()->create();
        $admin->addRole(Role::where('name', 'admin')->firstOrFail());
        $this->actingAs($admin);
        $this->post('/admin/interlinebridge/settings', ['pilot_interface' => Settings::PILOT_SUMMARY])->assertRedirect();
        $this->assertSame(Settings::PILOT_SUMMARY, $this->settings->pilotInterface());
        $this->post('/admin/interlinebridge/settings', ['pilot_interface' => ['wrong']])->assertRedirect();
        $this->post('/admin/interlinebridge/settings', ['share' => '60'])->assertRedirect();
        $this->assertSame(Settings::PILOT_SUMMARY, $this->settings->pilotInterface());
        $this->assertSame(60, $this->settings->limit('share'));
        Http::assertNothingSent();
    }

    public function testBackgroundSkipsCargoPageQueriesAndIgnoresThemeSuppliedFreightData(): void
    {
        $this->actingAs(User::factory()->create());
        $this->settings->save(['pilot_interface' => Settings::PILOT_BACKGROUND]);
        $pages = \Mockery::mock(Pages::class);
        $pages->shouldNotReceive('forFlight');
        $pages->shouldNotReceive('onBid');
        $pages->shouldNotReceive('summaryForFlight');
        $this->app->instance(Pages::class, $pages);
        foreach (['flight', 'bid'] as $block) {
            $html = view('interlinebridge::blocks.'.$block, [
                'flight' => (object) ['id' => 'flight-one'],
                'ib' => ['description' => 'PRIVATE SHIPMENT'],
                'ibSummary' => ['lb' => 123, 'kg' => 56],
            ])->render();
            $this->assertSame('', trim($html));
        }
        Http::assertNothingSent();
    }

    public function testMenuRegistrationFollowsModeWithoutRemovingAdminMenu(): void
    {
        $this->settings->save(['enabled' => true]);
        foreach (Settings::PILOT_INTERFACES as $mode) {
            $this->settings->save(['pilot_interface' => $mode]);
            $menu = \Mockery::mock(ModuleService::class);
            $menu->shouldReceive('addAdminLink')->once();
            if ($mode === Settings::PILOT_FULL) {
                $menu->shouldReceive('addFrontendLink')->with('Interline freight', '/interlinebridge', 'bi bi-box-seam', true)->once();
            } else {
                $menu->shouldReceive('addFrontendLink')->never();
            }
            $this->app->instance(ModuleService::class, $menu);
            $provider = new InterlineBridgeServiceProvider($this->app);
            $this->invokeMethod($provider, 'bootLinks');
        }
        Http::assertNothingSent();
    }

    private function lot(User $pilot, string $flight, string $id, int $lb, int $kg, string $state = Lot::CLAIMED, ?string $want = null, bool $hand = false): Lot
    {
        return Lot::create([
            'shipment_id' => $id, 'user_id' => $pilot->id, 'flight_id' => $flight, 'state' => $state, 'want' => $want,
            'gateway' => 'KJFK', 'dest' => 'KBOS', 'at' => 'KJFK', 'what' => 'PRIVATE SHIPMENT', 'lb' => $lb, 'kg' => $kg,
            'by_hand' => $hand, 'claimed_at' => now(),
        ]);
    }
}
