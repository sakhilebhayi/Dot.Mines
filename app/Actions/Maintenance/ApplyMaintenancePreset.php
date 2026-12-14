<?php

namespace App\Actions\Maintenance;

use App\Models\Machine;
use App\Models\MaintenanceSchedule;
use App\Support\MaintenancePresets;
use Illuminate\Support\Facades\DB;

/**
 * Adds a machine's maintenance preset as schedules. Add-only: a schedule whose title the machine already has is left
 * alone, so running it twice adds nothing. Hour-based items need an engine-hours reading to count from; without one
 * they are left out and reported, never guessed from zero.
 */
final class ApplyMaintenancePreset
{
    /**
     * The current engine hours: the latest telemetry reading, else the hours meter on the machine record.
     */
    public function currentHours(Machine $machine): ?float
    {
        $reading = $machine->latestEngineHoursMetric?->operating_hours;
        if ($reading !== null) {
            return $reading;
        }

        return $machine->hours_meter > 0 ? $machine->hours_meter : null;
    }

    /**
     * @return list<array{key: string, title: string, schedule_type: 'hours'|'calendar', interval: int, priority: 'low'|'medium'|'high'|'critical', duration: int, description: string}>
     */
    public function missing(Machine $machine): array
    {
        $have = [];
        foreach (MaintenanceSchedule::where('machine_id', $machine->id)->get(['title']) as $schedule) {
            $have[] = mb_strtolower($schedule->title);
        }

        return array_values(array_filter(
            MaintenancePresets::forMachineType($machine->machine_type),
            fn (array $item): bool => ! in_array(mb_strtolower($item['title']), $have, true),
        ));
    }

    /**
     * @return array{added: int, waiting_for_hours: int}
     */
    public function execute(Machine $machine): array
    {
        return DB::transaction(function () use ($machine): array {
            $hours = $this->currentHours($machine);
            $added = 0;
            $waiting = 0;

            foreach ($this->missing($machine) as $item) {
                $values = [
                    'team_id' => $machine->team_id,
                    'machine_id' => $machine->id,
                    'maintenance_type' => 'preventive',
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'schedule_type' => $item['schedule_type'],
                    'priority' => $item['priority'],
                    'status' => 'active',
                    'estimated_duration_hours' => $item['duration'],
                    'auto_generate_work_order' => false,
                ];

                if ($item['schedule_type'] === 'hours') {
                    if ($hours === null) {
                        $waiting++;

                        continue;
                    }
                    $values['interval_hours'] = $item['interval'];
                    $values['next_service_hours'] = (int) ceil($hours) + $item['interval'];
                } else {
                    $values['interval_days'] = $item['interval'];
                    $values['next_service_date'] = now()->addDays($item['interval'])->toDateString();
                }

                MaintenanceSchedule::create($values);
                $added++;
            }

            return ['added' => $added, 'waiting_for_hours' => $waiting];
        });
    }
}
