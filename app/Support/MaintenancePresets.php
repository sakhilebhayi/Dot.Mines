<?php

namespace App\Support;

/**
 * Maintenance presets (connected template library T6): a starting service plan for each kind of machine, keyed by
 * the canonical EquipmentType. Intervals are typical for mining equipment, not any maker's figures: the machine's own
 * service manual wins, so the panel asks people to check them before adding (no Mines page edits a schedule yet).
 */
final class MaintenancePresets
{
    /** The InfoDot processes these presets serve (connected template library standard). */
    public const PROCESSES = ['maintaining-equipment-and-vehicles', 'workplace-health-and-safety-basics'];

    /**
     * @return array<string, list<array{key: string, title: string, schedule_type: 'hours'|'calendar', interval: int, priority: 'low'|'medium'|'high'|'critical', duration: int, description: string}>>
     */
    public static function all(): array
    {
        $walkaround = self::item('walkaround', 'Weekly walk-around inspection', 'calendar', 7, 'medium', 1, 'Review the week\'s pre-use checklists, then walk the machine: leaks, guards, lights, horn, seat belt, mirrors, fire extinguisher.');
        $fire = self::item('fire-suppression', 'Fire suppression inspection', 'calendar', 180, 'high', 2, 'Fire suppression system inspected and signed off by a qualified technician.');
        $s250 = self::item('service-250', '250-hour service', 'hours', 250, 'medium', 3, 'Engine oil and filter, all grease points, coolant level, belts and hoses.');
        $s500 = self::item('service-500', '500-hour service', 'hours', 500, 'medium', 4, 'Fuel filters, air filter check, hydraulic oil sample sent for analysis.');
        $s1000 = self::item('service-1000', '1,000-hour service', 'hours', 1000, 'high', 6, 'Drive and transmission oils, air filters replaced, breather and valve checks.');
        $s2000 = self::item('service-2000', '2,000-hour service', 'hours', 2000, 'high', 10, 'Hydraulic oil and filters, coolant tested or replaced, full structural inspection.');
        $tyres = self::item('tyres', 'Weekly tyre inspection', 'calendar', 7, 'high', 1, 'Pressures, cuts, bulges and tread depth on every tyre; wheel nuts checked.');
        $brakes = self::item('brakes', 'Monthly brake and steering test', 'calendar', 30, 'critical', 1, 'Service, park and emergency brakes tested on a ramp; steering and its emergency system checked.');
        $engine = [$walkaround, $s250, $s500, $s1000, $s2000, $fire];

        return [
            EquipmentType::EXCAVATOR => [...$engine, self::item('undercarriage', 'Undercarriage inspection', 'hours', 500, 'medium', 2, 'Track tension, rollers, idlers, sprockets and shoes measured for wear; swing bearing greased.')],
            EquipmentType::DOZER => [...$engine, self::item('undercarriage', 'Undercarriage inspection', 'hours', 250, 'high', 2, 'Track tension and wear measured; blade and ripper pins and cutting edges checked.')],
            EquipmentType::ADT => [...$engine, $tyres, $brakes, self::item('body', 'Dump body and hinge inspection', 'hours', 500, 'medium', 2, 'Body hinge pins, hoist cylinders and articulation joint checked for wear and cracks.')],
            EquipmentType::HAUL_TRUCK => [...$engine, $tyres, $brakes, self::item('body', 'Dump body and hinge inspection', 'hours', 500, 'medium', 2, 'Body hinge pins, hoist cylinders and suspension struts checked for wear and cracks.')],
            EquipmentType::LOADER => [...$engine, $tyres, $brakes, self::item('bucket', 'Bucket, pins and bushes', 'hours', 500, 'medium', 2, 'Bucket cutting edge, teeth, linkage pins and bushes checked for wear.')],
            EquipmentType::GRADER => [...$engine, $tyres, $brakes, self::item('blade', 'Circle and blade inspection', 'hours', 500, 'medium', 2, 'Circle drive, moldboard wear strips and cutting edges checked.')],
            EquipmentType::WATER_TRUCK => [$walkaround, $s250, $s500, $s1000, $fire, $tyres, $brakes, self::item('spray', 'Spray pump and nozzles', 'calendar', 30, 'medium', 1, 'Pump, valves and spray nozzles cleaned and tested; tank checked for leaks.')],
            EquipmentType::DRILL_RIG => [...$engine, self::item('compressor', 'Compressor service', 'hours', 500, 'high', 4, 'Compressor oil, separator and air filters; safety valves tested.'), self::item('drill-string', 'Drill string and dust collector', 'calendar', 7, 'medium', 1, 'Rods, bits and hammer checked for wear; dust collector filters cleaned.')],
            EquipmentType::SUPPORT => [
                self::item('walkaround', 'Weekly vehicle check', 'calendar', 7, 'medium', 1, 'Tyres, lights, wipers, fluids, first-aid kit, fire extinguisher and mine flag or beacon.'),
                self::item('vehicle-service', 'Vehicle service', 'calendar', 180, 'medium', 4, 'Service by the dealer or workshop at the interval in the vehicle\'s service book.'),
                self::item('licence', 'Licence disc and roadworthiness', 'calendar', 365, 'high', 1, 'Licence disc renewed and roadworthiness confirmed before it expires.'),
            ],
        ];
    }

    /**
     * The preset for a machine's raw machine_type, or an empty list when its kind has none.
     *
     * @return list<array{key: string, title: string, schedule_type: 'hours'|'calendar', interval: int, priority: 'low'|'medium'|'high'|'critical', duration: int, description: string}>
     */
    public static function forMachineType(?string $rawType): array
    {
        return self::all()[EquipmentType::normalise($rawType)] ?? [];
    }

    /**
     * @param  'hours'|'calendar'  $scheduleType
     * @param  'low'|'medium'|'high'|'critical'  $priority
     * @return array{key: string, title: string, schedule_type: 'hours'|'calendar', interval: int, priority: 'low'|'medium'|'high'|'critical', duration: int, description: string}
     */
    private static function item(string $key, string $title, string $scheduleType, int $interval, string $priority, int $duration, string $description): array
    {
        return ['key' => $key, 'title' => $title, 'schedule_type' => $scheduleType, 'interval' => $interval, 'priority' => $priority, 'duration' => $duration, 'description' => $description];
    }
}
