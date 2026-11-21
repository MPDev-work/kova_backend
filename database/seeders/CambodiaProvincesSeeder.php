<?php

namespace Database\Seeders;

use App\Models\Province;
use Illuminate\Database\Seeder;

class CambodiaProvincesSeeder extends Seeder
{
    public function run(): void
    {
        $provinces = [
            ['name' => 'Phnom Penh', 'code' => 'PP'],
            ['name' => 'Kandal', 'code' => 'KD'],
            ['name' => 'Siem Reap', 'code' => 'SR'],
            ['name' => 'Battambang', 'code' => 'BB'],
            ['name' => 'Preah Sihanouk', 'code' => 'SH'],
            ['name' => 'Kampong Cham', 'code' => 'KC'],
            ['name' => 'Kampong Chhnang', 'code' => 'KN'],
            ['name' => 'Kampong Speu', 'code' => 'KS'],
            ['name' => 'Kampong Thom', 'code' => 'KT'],
            ['name' => 'Kampot', 'code' => 'KP'],
            ['name' => 'Kep', 'code' => 'KE'],
            ['name' => 'Koh Kong', 'code' => 'KK'],
            ['name' => 'Kratie', 'code' => 'KR'],
            ['name' => 'Mondulkiri', 'code' => 'MK'],
            ['name' => 'Oddar Meanchey', 'code' => 'OM'],
            ['name' => 'Pailin', 'code' => 'PL'],
            ['name' => 'Preah Vihear', 'code' => 'PV'],
            ['name' => 'Prey Veng', 'code' => 'PY'],
            ['name' => 'Pursat', 'code' => 'PS'],
            ['name' => 'Ratanakiri', 'code' => 'RK'],
            ['name' => 'Stung Treng', 'code' => 'ST'],
            ['name' => 'Svay Rieng', 'code' => 'SG'],
            ['name' => 'Takeo', 'code' => 'TK'],
            ['name' => 'Tboung Khmum', 'code' => 'TM'],
            ['name' => 'Banteay Meanchey', 'code' => 'BM'],
        ];

        foreach ($provinces as $p) {
            Province::firstOrCreate(['code' => $p['code']], [
                'name' => $p['name'],
                'is_active' => true,
            ]);
        }
    }
}
