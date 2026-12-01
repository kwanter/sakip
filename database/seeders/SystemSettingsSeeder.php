<?php

namespace Database\Seeders;

use App\Models\SystemSetting;
use App\Services\SystemSettingsService;
use Illuminate\Database\Seeder;

class SystemSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $service = app(SystemSettingsService::class);

        // Seed default application name
        $existingName = SystemSetting::where('key', 'app.name')->first();
        if (! $existingName) {
            $service->set('app.name', 'SAKIP System', 'string', 'Application name');
        }

        // Seed default application description
        $existingDesc = SystemSetting::where('key', 'app.description')->first();
        if (! $existingDesc) {
            $service->set('app.description', 'Sistem Akuntabilitas Kinerja Instansi Pemerintah', 'string', 'Application description');
        }
    }
}
