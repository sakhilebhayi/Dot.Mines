<?php

namespace Tests\Feature;

use App\Actions\Maintenance\ApplyMaintenancePreset;
use App\Livewire\MachineDetail;
use App\Models\Machine;
use App\Models\MachineMetric;
use App\Models\MaintenanceSchedule;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamRoleProvisioner;
use App\Support\EquipmentType;
use App\Support\MaintenancePresets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class MaintenancePresetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_preset_is_for_a_known_type_and_fits_the_schedule_columns(): void
    {
        $this->assertNotEmpty(MaintenancePresets::all());

        foreach (MaintenancePresets::all() as $type => $items) {
            $this->assertTrue(EquipmentType::exists($type), $type);
            $this->assertNotEmpty($items, $type);
            $titles = array_map(fn (array $item): string => mb_strtolower($item['title']), $items);
            $this->assertSame(count($titles), count(array_unique($titles)), $type.': two items share a title');

            foreach ($items as $item) {
                $this->assertContains($item['schedule_type'], ['hours', 'calendar']);
                $this->assertContains($item['priority'], ['low', 'medium', 'high', 'critical']);
                $this->assertGreaterThan(0, $item['interval']);
                $this->assertGreaterThan(0, $item['duration']);
                $this->assertLessThanOrEqual(255, mb_strlen($item['title']));
                $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', $item['title'].' '.$item['description']);
            }
        }

        $this->assertSame([], MaintenancePresets::forMachineType('other'));
        $this->assertNotEmpty(MaintenancePresets::forMachineType('Bulldozer'));
    }

    public function test_applying_a_preset_adds_schedules_counted_from_current_hours_and_is_add_only(): void
    {
        [$team, $manager] = $this->teamWithRole('fleet_manager');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'digger', 'hours_meter' => 0]);
        MachineMetric::create(['team_id' => $team->id, 'machine_id' => $machine->id, 'operating_hours' => 4321.4, 'recorded_at' => now()]);

        $preset = MaintenancePresets::forMachineType('excavator');
        $result = app(ApplyMaintenancePreset::class)->execute($machine->fresh());

        $this->assertSame(['added' => count($preset), 'waiting_for_hours' => 0], $result);
        $this->assertDatabaseHas('maintenance_schedules', ['machine_id' => $machine->id, 'title' => '250-hour service', 'interval_hours' => 250, 'next_service_hours' => 4572, 'status' => 'active', 'team_id' => $team->id]);
        $this->assertDatabaseHas('maintenance_schedules', ['machine_id' => $machine->id, 'title' => 'Weekly walk-around inspection', 'interval_days' => 7, 'next_service_date' => now()->addDays(7)->toDateString().' 00:00:00']);

        MaintenanceSchedule::where('machine_id', $machine->id)->where('title', '250-hour service')->update(['interval_hours' => 300]);
        $this->assertSame(['added' => 0, 'waiting_for_hours' => 0], app(ApplyMaintenancePreset::class)->execute($machine->fresh()));
        $this->assertSame(count($preset), MaintenanceSchedule::where('machine_id', $machine->id)->count());
        $this->assertDatabaseHas('maintenance_schedules', ['title' => '250-hour service', 'interval_hours' => 300]);
    }

    public function test_hour_based_services_wait_for_an_engine_hours_reading(): void
    {
        [$team] = $this->teamWithRole('fleet_manager');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'dozer', 'hours_meter' => 0]);

        $result = app(ApplyMaintenancePreset::class)->execute($machine);

        $this->assertSame(2, $result['added']);
        $this->assertSame(5, $result['waiting_for_hours']);
        $this->assertSame(0, MaintenanceSchedule::where('machine_id', $machine->id)->where('schedule_type', 'hours')->count());
    }

    public function test_the_machine_page_offers_the_plan_and_adds_it(): void
    {
        [$team, $manager] = $this->teamWithRole('fleet_manager');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'adt', 'hours_meter' => 1200]);

        Livewire::actingAs($manager)->test(MachineDetail::class, ['machine' => $machine])
            ->assertSee('Service plan')
            ->assertSee('Add the Articulated Dump Truck plan')
            ->call('addMaintenancePreset')
            ->assertDispatched('notify')
            ->assertSee('Monthly brake and steering test')
            ->assertDontSee('Add the Articulated Dump Truck plan');

        $this->assertSame(count(MaintenancePresets::forMachineType('adt')), MaintenanceSchedule::where('machine_id', $machine->id)->count());
    }

    /**
     * T7 QA: the demo data and older records call an articulated dump truck "articulated_hauler"; it must get the ADT plan.
     */
    public function test_an_articulated_hauler_gets_the_articulated_dump_truck_plan(): void
    {
        $this->assertSame(EquipmentType::ADT, EquipmentType::normalise('articulated_hauler'));
        $this->assertSame(EquipmentType::ADT, EquipmentType::normalise('Articulated Hauler'));

        [$team, $manager] = $this->teamWithRole('fleet_manager');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'articulated_hauler', 'hours_meter' => 0]);

        Livewire::actingAs($manager)->test(MachineDetail::class, ['machine' => $machine])
            ->assertSee('Add the Articulated Dump Truck plan')
            ->assertDontSee('There is no starting plan for this kind of machine');
    }

    /**
     * T7 QA (F8): the panel must not promise an edit that no Mines page offers.
     */
    public function test_the_plan_panel_does_not_promise_an_edit_the_page_cannot_make(): void
    {
        [$team, $manager] = $this->teamWithRole('fleet_manager');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'excavator', 'hours_meter' => 0]);

        Livewire::actingAs($manager)->test(MachineDetail::class, ['machine' => $machine])
            ->assertDontSee('can be changed after it is added')
            ->assertSee('check them against the service manual before you add the plan');
    }

    public function test_someone_who_cannot_update_machines_cannot_add_a_plan(): void
    {
        [$team, $viewer] = $this->teamWithRole('viewer');
        $machine = Machine::factory()->create(['team_id' => $team->id, 'machine_type' => 'loader', 'hours_meter' => 50]);

        Livewire::actingAs($viewer)->test(MachineDetail::class, ['machine' => $machine])
            ->assertDontSee('Add the Loader plan')
            ->call('addMaintenancePreset')
            ->assertForbidden();

        $this->assertSame(0, MaintenanceSchedule::count());
    }

    /**
     * T7 QA (section 2): the plan stays inside its own team. A fleet manager cannot open another team's machine, and
     * someone in two teams cannot add a plan to a machine of the team they have switched away from.
     */
    public function test_a_plan_cannot_be_added_to_another_teams_machine(): void
    {
        [$teamA, $managerA] = $this->teamWithRole('fleet_manager');
        [$teamB] = $this->teamWithRole('fleet_manager');
        $theirs = Machine::factory()->create(['team_id' => $teamB->id, 'machine_type' => 'loader', 'hours_meter' => 50]);

        // Refused twice over: by the page's own team check and by its production-loss panel's.
        Livewire::withoutLazyLoading()->actingAs($managerA)->test(MachineDetail::class, ['machine' => $theirs])->assertForbidden()->assertDontSee('Service plan');
        $this->assertTrue(Gate::forUser($managerA)->denies('update', $theirs));

        // In both teams, page opened while in team B, then switched to team A in another tab: the add is refused.
        $teamB->users()->attach($managerA->id);
        TeamRoleProvisioner::assignRole($managerA, $teamB, 'fleet_manager');
        $managerA->forceFill(['current_team_id' => $teamB->id])->save();

        $page = Livewire::withoutLazyLoading()->actingAs($managerA->fresh())->test(MachineDetail::class, ['machine' => $theirs])->assertSee('Add the Loader plan');
        $managerA->forceFill(['current_team_id' => $teamA->id])->save();
        $this->actingAs($managerA->fresh());
        $page->call('addMaintenancePreset')->assertForbidden();

        $this->assertSame(0, MaintenanceSchedule::withoutGlobalScopes()->count());
        $this->assertSame(0, MaintenanceSchedule::withoutGlobalScopes()->where('team_id', $teamA->id)->count());
    }

    /**
     * @return array{0: Team, 1: User}
     */
    private function teamWithRole(string $role): array
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);
        $user = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($user->id);
        TeamRoleProvisioner::assignRole($user, $team, $role);

        return [$team, $user->fresh()];
    }
}
