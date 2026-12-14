<?php

namespace App\Livewire;

use App\Actions\Maintenance\ApplyMaintenancePreset;
use App\Livewire\Concerns\NotifiesUser;
use App\Models\Machine;
use App\Models\MaintenanceSchedule;
use App\Models\User;
use App\Services\OperationalSnapshotService;
use App\Support\CurrentUser;
use App\Support\EquipmentType;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * @psalm-suppress MissingConstructor -- Livewire injects state via mount()
 */
#[Lazy]
class MachineDetail extends Component
{
    use NotifiesUser;

    /**
     * Skeleton shown while this page lazy-loads -- the page shell paints
     * immediately instead of blocking on mount()'s data queries.
     *
     * @psalm-suppress PossiblyUnusedMethod -- invoked by Livewire's lazy-loading lifecycle
     */
    public function placeholder(): View
    {
        return view('livewire.placeholders.detail');
    }

    public Machine $machine;

    public function mount(Machine $machine): void
    {
        if ($machine->team_id !== CurrentUser::get()?->currentTeam?->id) {
            abort(403);
        }
        $this->machine = $machine;
    }

    /**
     * T6: add the starting service plan for this kind of machine. Add-only; no Mines page edits a schedule yet, so the panel asks for a check first.
     */
    public function addMaintenancePreset(ApplyMaintenancePreset $preset): void
    {
        Gate::authorize('update', $this->machine);

        $result = $preset->execute($this->machine);
        $kind = EquipmentType::label(EquipmentType::normalise($this->machine->machine_type));

        if ($result['added'] === 0 && $result['waiting_for_hours'] === 0) {
            $this->notify("Nothing to add: this machine already has the {$kind} service plan.", 'info');

            return;
        }

        $message = $result['added'] === 1 ? '1 service schedule added.' : "{$result['added']} service schedules added.";
        if ($result['waiting_for_hours'] > 0) {
            $message .= " {$result['waiting_for_hours']} hour-based services wait for an engine-hours reading.";
        }
        $this->notify($message, $result['added'] > 0 ? 'success' : 'warning');
    }

    public function render(): View
    {
        $metrics = $this->machine->metrics()
            ->latest('created_at')
            ->take(10)
            ->get();

        $recentAlerts = $this->machine->alerts()
            ->latest('created_at')
            ->take(5)
            ->get();

        $user = CurrentUser::get();
        $preset = app(ApplyMaintenancePreset::class);

        return view('livewire.machine-detail', [
            'schedules' => MaintenanceSchedule::where('machine_id', $this->machine->id)->orderBy('schedule_type')->orderBy('interval_hours')->orderBy('interval_days')->orderBy('title')->get(),
            'presetMissing' => $preset->missing($this->machine),
            'presetKind' => EquipmentType::label(EquipmentType::normalise($this->machine->machine_type)),
            'presetHours' => $preset->currentHours($this->machine),
            'canPlan' => $user instanceof User && $user->can('update', $this->machine),
            'metrics' => $metrics,
            'recentAlerts' => $recentAlerts,
            'snapshot' => app(OperationalSnapshotService::class)->forMachine($this->machine),
        ]);
    }
}
