<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * What the store profile starts with (docs/MAINTENANCE.md §8). Run by the
 * 2026_12_28 seed migration. Only what is missing is inserted, so running it
 * again changes nothing: names are matched ignoring capitals and repeated
 * spaces (deleted ones count as present), and an issue title that does not
 * exist is skipped. Writes tables directly, so it does not hang on the models.
 */
class StoreProfileSeed
{
    private const PROVIDERS = [
        'internet' => ['Spectrum', 'AT&T', 'Starlink'],
        'water' => ['Municipal / City Water'],
        'gas' => ['Natural Gas Provider', 'Propane Supplier'],
        'power' => ['Duke Energy', 'AES Ohio'],
        'waste' => ['Rumpke', 'Republic Services', 'Waste Management'],
    ];

    /** Group => [code => type name], in list order. */
    private const EQUIPMENT = [
        'Food Preparation' => [
            'EQ001' => 'VCM',
            'EQ002' => 'Dough Rounder',
            'EQ003' => 'Dough Mixer',
            'EQ004' => 'Dough Sheeter',
            'EQ005' => 'Dough Oiler',
            'EQ006' => 'Food Processor',
            'EQ007' => 'Scale',
            'EQ008' => 'Prep Counter',
        ],
        'Cooking & Holding' => [
            'EQ009' => 'Conveyor Pizza Oven',
            'EQ010' => 'Pizza Portal',
            'EQ011' => 'Landing Station',
            'EQ012' => 'Hot Holding Cabinet',
            'EQ013' => 'Warming Cabinet',
        ],
        'Refrigeration' => [
            'EQ014' => 'Walk-in Cooler',
            'EQ015' => 'Walk-in Freezer',
            'EQ016' => 'Upright Freezer',
            'EQ017' => 'Reach-in Refrigerator',
            'EQ018' => 'Making Table / Pizza Prep Table',
            'EQ019' => 'Undercounter Refrigerator',
            'EQ020' => 'Ice Machine',
            'EQ021' => 'Refrigerated Display',
        ],
        'HVAC & Ventilation' => [
            'EQ022' => 'Rooftop AC Unit',
            'EQ023' => 'Split AC Unit',
            'EQ024' => 'Thermostat',
            'EQ025' => 'Exhaust Fan',
            'EQ026' => 'Makeup Air Unit',
            'EQ027' => 'Air Curtain',
        ],
        'POS & Technology' => [
            'EQ028' => 'POS Register',
            'EQ029' => 'Payment Terminal',
            'EQ030' => 'Landing Printer',
            'EQ031' => 'Receipt Printer',
            'EQ032' => 'Menu Screen',
            'EQ033' => 'Command Screen',
            'EQ034' => 'UPS',
            'EQ035' => 'Router',
            'EQ036' => 'Modem',
            'EQ037' => 'Network Switch',
            'EQ038' => 'Wi-Fi Access Point',
        ],
        'Security' => [
            'EQ039' => 'Camera',
            'EQ040' => 'NVR / DVR',
            'EQ041' => 'Safe',
            'EQ042' => 'Alarm Panel',
            'EQ043' => 'Door Access Control',
        ],
        'Plumbing & Facility' => [
            'EQ044' => 'Water Heater',
            'EQ045' => 'Grease Trap',
            'EQ046' => 'Backflow Preventer',
            'EQ047' => 'Commercial Faucet',
            'EQ048' => 'Hand Sink',
            'EQ049' => 'Three-Compartment Sink',
            'EQ050' => 'Mop Sink',
            'EQ051' => 'Dishwasher',
            'EQ052' => 'Water Filter',
            'EQ053' => 'Door Closer',
            'EQ054' => 'Door Hinges / Pivots',
        ],
        'Other' => [
            'EQ055' => 'Other Equipment',
        ],
    ];

    /** Type name => the catalog issue titles that affect it. */
    private const ISSUE_LINKS = [
        'VCM' => ['Dough Mixer / VCM'],
        'Dough Rounder' => ['Dough Rounder'],
        'Dough Mixer' => ['Dough Mixer / VCM'],
        'Dough Sheeter' => ['Dough Presser'],
        'Dough Oiler' => ['Dough oiler'],
        'Scale' => ['scale'],
        'Conveyor Pizza Oven' => ['Oven'],
        'Pizza Portal' => ['Portal'],
        'Hot Holding Cabinet' => ['Cress cor', 'Cress cor gaskets'],
        'Walk-in Cooler' => ['Walk-in cooler', 'Walk-in cooler gaskets'],
        'Walk-in Freezer' => ['Freezer'],
        'Upright Freezer' => ['Freezer'],
        'Making Table / Pizza Prep Table' => ['Making table', 'Making table gaskets'],
        'Refrigerated Display' => ['Pepsi cooler'],
        'Rooftop AC Unit' => ['HVAC / AC'],
        'Split AC Unit' => ['HVAC / AC'],
        'Thermostat' => ['HVAC / AC'],
        'Exhaust Fan' => ['Hood'],
        'Makeup Air Unit' => ['Hood'],
        'POS Register' => ['Register'],
        'Payment Terminal' => ['Credit Card Machine'],
        'Landing Printer' => ['Landing printer'],
        'Receipt Printer' => ['Printer'],
        'Menu Screen' => ['Menu Screens', 'HDMI'],
        'Command Screen' => ['Making screen', 'Landing Screen', 'Screens ( communication screens)'],
        'UPS' => ['UPS'],
        'Router' => ['internet', 'Firewall'],
        'Modem' => ['internet'],
        'Wi-Fi Access Point' => ['internet'],
        'Camera' => ['Camera'],
        'NVR / DVR' => ['Camera'],
        'Safe' => ['Safe'],
        'Water Heater' => ['Water Heater'],
        'Grease Trap' => ['Grease trap', 'Grease trap / Plumbing'],
        'Backflow Preventer' => ['backflow test'],
        'Commercial Faucet' => ['Sink faucet/tap'],
        'Hand Sink' => ['Sink'],
        'Three-Compartment Sink' => ['Sink'],
        'Mop Sink' => ['Sink'],
        'Door Closer' => ['Doors'],
        'Door Hinges / Pivots' => ['Doors'],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $this->providers();
            $this->equipment();
            $this->issueLinks();
        });
    }

    private function providers(): void
    {
        foreach (self::PROVIDERS as $utility => $names) {
            foreach ($names as $name) {
                $key = ['utility' => $utility, 'name_key' => NameKey::of($name)];
                if (! DB::table('utility_providers')->where($key)->exists()) {
                    DB::table('utility_providers')->insert($key + ['name' => $name] + $this->stamps());
                }
            }
        }
    }

    private function equipment(): void
    {
        $groupOrder = 0;
        foreach (self::EQUIPMENT as $group => $types) {
            $groupOrder++;
            $groupId = DB::table('equipment_groups')->where('name_key', NameKey::of($group))->value('id')
                ?? DB::table('equipment_groups')->insertGetId(
                    ['name' => $group, 'name_key' => NameKey::of($group), 'sort_order' => $groupOrder] + $this->stamps()
                );

            $typeOrder = 0;
            foreach ($types as $code => $name) {
                $typeOrder++;
                $present = DB::table('equipment_types')->where('code', $code)->orWhere('name_key', NameKey::of($name))->exists();
                if (! $present) {
                    DB::table('equipment_types')->insert([
                        'code' => $code,
                        'name' => $name,
                        'name_key' => NameKey::of($name),
                        'equipment_group_id' => $groupId,
                        'sort_order' => $typeOrder,
                    ] + $this->stamps());
                }
            }
        }
    }

    private function issueLinks(): void
    {
        $issues = DB::table('issues')->get(['id', 'title'])->groupBy(fn (object $i) => NameKey::of($i->title));
        $types = DB::table('equipment_types')->pluck('id', 'name_key');

        foreach (self::ISSUE_LINKS as $type => $titles) {
            $typeId = $types[NameKey::of($type)] ?? null;
            if ($typeId === null) {
                continue;
            }
            foreach ($titles as $title) {
                foreach ($issues[NameKey::of($title)] ?? [] as $issue) {
                    DB::table('equipment_type_issue')->insertOrIgnore(['equipment_type_id' => $typeId, 'issue_id' => $issue->id]);
                }
            }
        }
    }

    /** @return array<string, \Illuminate\Support\Carbon> */
    private function stamps(): array
    {
        return ['created_at' => now(), 'updated_at' => now()];
    }
}
