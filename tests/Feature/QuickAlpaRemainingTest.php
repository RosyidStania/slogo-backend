<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Generus;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuickAlpaRemainingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migrations = [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_05_15_123233_create_generuses_table.php',
            'database/migrations/2026_05_16_101334_create_events_table.php',
            'database/migrations/2026_05_16_101335_create_attendances_table.php',
            'database/migrations/2026_05_16_104305_add_target_kategori_to_events_table.php',
            'database/migrations/2026_05_17_174305_create_event_types_table.php',
            'database/migrations/2026_05_17_174338_add_event_type_id_to_events_table.php',
            'database/migrations/2026_05_17_175934_add_template_fields_to_event_types_table.php',
            'database/migrations/2026_05_17_181932_add_event_type_id_to_events_table.php',
            'database/migrations/2026_07_29_195225_add_user_id_to_generus_table.php',
            'database/migrations/2026_08_06_104335_add_kode_unik_to_generus_table.php',
            'database/migrations/2026_08_18_203140_add_is_pengurus_to_generus_table.php',
            'database/migrations/2026_08_30_190132_add_is_closed_to_events_table.php',
            'database/migrations/2026_09_02_082219_add_is_pengurus_muda_mudi_to_generus_table.php',
            'database/migrations/2026_09_02_110324_add_allow_other_participants_to_events_table.php',
            'database/migrations/2026_09_02_111505_add_is_ketua_wakil_kelompok_to_generus_table.php',
            'database/migrations/2026_10_03_131233_add_kelompok_to_users_and_events_table.php',
            'database/migrations/2026_10_03_135857_add_is_group_attendance_to_event_types_table.php',
            'database/migrations/2026_10_04_032139_add_infaq_to_events_table.php',
            'database/migrations/2026_11_07_224500_create_group_schedules_table.php',
            'database/migrations/2026_11_07_224501_add_schedule_fields_to_events_table.php',
            'database/migrations/2026_11_08_021500_add_generation_tracking_columns.php',
            'database/migrations/2026_11_09_161500_create_pengurus_tables_and_migrate_data.php',
            'database/migrations/2026_11_12_150000_add_auto_alpa_at_to_events_table.php',
        ];

        foreach ($migrations as $path) {
            Artisan::call('migrate', ['--path' => $path]);
        }
    }

    private function createUser(string $role, ?string $kelompok = null): User
    {
        return User::create([
            'name' => ucfirst($role) . ' Test',
            'username' => $role . '_' . uniqid(),
            'password' => Hash::make('password'),
            'role' => $role,
            'kelompok' => $kelompok,
        ]);
    }

    private function createGenerus(array $overrides = []): Generus
    {
        return Generus::create(array_merge([
            'kode_unik' => 'KODE-' . uniqid(),
            'nama_lengkap' => 'Generus ' . uniqid(),
            'jenis_kelamin' => 'L',
            'kelompok' => 'Gawan',
            'jenjang' => '1 SMP',
            'status' => 'aktif',
        ], $overrides));
    }

    public function test_events_index_and_show_expose_accurate_remaining_target_count(): void
    {
        $admin = $this->createUser('admin');
        Sanctum::actingAs($admin);

        $g1 = $this->createGenerus(['kelompok' => 'GAWAN', 'jenjang' => '1 SMP', 'status' => 'aktif']);
        $this->createGenerus(['kelompok' => 'gawan', 'jenjang' => '1 SMP', 'status' => 'pasif']);
        $this->createGenerus(['kelompok' => 'GAWAN', 'jenjang' => '1 SMP', 'status' => 'tidak aktif']);
        $gOutside = $this->createGenerus(['kelompok' => 'GAWAN', 'jenjang' => '2 SMP', 'status' => 'aktif']);

        $event = Event::create([
            'name' => 'Pengajian Kelompok Gawan',
            'event_date' => '2026-11-30',
            'start_time' => '19:30:00',
            'target_kategori' => json_encode(['1 SMP']),
            'allow_other_participants' => true,
            'kelompok' => ' Gawan ',
            'is_closed' => false,
        ]);

        Attendance::create(['event_id' => $event->id, 'generus_id' => $g1->id, 'status' => 'hadir', 'is_late' => false]);
        Attendance::create(['event_id' => $event->id, 'generus_id' => $gOutside->id, 'status' => 'hadir', 'is_late' => false]);

        $indexRes = $this->getJson('/api/admin/events');
        $indexRes->assertStatus(200);
        $item = collect($indexRes->json('data'))->firstWhere('id', $event->id);

        $this->assertNotNull($item);
        $this->assertSame(2, $item['target_count']);
        $this->assertSame(2, $item['attendances_count']);
        $this->assertSame(1, $item['remaining_target_count']);

        $showRes = $this->getJson("/api/admin/events/{$event->id}");
        $showRes->assertStatus(200);
        $this->assertSame(2, $showRes->json('data.target_count'));
        $this->assertSame(1, $showRes->json('data.remaining_target_count'));
    }

    public function test_remaining_target_count_falls_back_to_event_type_target_kategori(): void
    {
        $admin = $this->createUser('admin');
        Sanctum::actingAs($admin);

        $eventType = EventType::create([
            'name' => 'Pengajian SMP',
            'code' => 'SMP',
            'target_kategori' => json_encode(['1 SMP']),
            'is_group_attendance' => false,
        ]);

        $this->createGenerus(['kelompok' => 'Slogo', 'jenjang' => '1 SMP', 'status' => 'aktif']);
        $this->createGenerus(['kelompok' => 'Slogo', 'jenjang' => '2 SMP', 'status' => 'aktif']);

        $event = Event::create([
            'name' => 'Pengajian Fallback',
            'event_date' => '2026-11-30',
            'start_time' => '19:30:00',
            'event_type_id' => $eventType->id,
            'target_kategori' => json_encode([]),
            'is_closed' => false,
        ]);

        $indexRes = $this->getJson('/api/admin/events');
        $indexRes->assertStatus(200);
        $item = collect($indexRes->json('data'))->firstWhere('id', $event->id);

        $this->assertNotNull($item);
        $this->assertSame(1, $item['target_count']);
        $this->assertSame(1, $item['remaining_target_count']);
    }

    public function test_events_index_loads_attendance_pairs_without_n_plus_one(): void
    {
        $admin = $this->createUser('admin');
        Sanctum::actingAs($admin);

        $g1 = $this->createGenerus(['kelompok' => 'Slogo', 'jenjang' => '1 SMP', 'status' => 'aktif']);

        for ($i = 1; $i <= 5; $i++) {
            $event = Event::create([
                'name' => "Acara {$i}",
                'event_date' => sprintf('2026-11-%02d', 20 + $i),
                'start_time' => '19:30:00',
                'target_kategori' => json_encode(['1 SMP']),
                'is_closed' => false,
            ]);
            Attendance::create(['event_id' => $event->id, 'generus_id' => $g1->id, 'status' => 'hadir', 'is_late' => false]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->getJson('/api/admin/events');
        $res->assertStatus(200);
        foreach ($res->json('data') as $eventItem) {
            $this->assertSame(0, $eventItem['remaining_target_count']);
        }

        $queries = collect(DB::getQueryLog())->pluck('query');
        $attendanceSelectQueries = $queries->filter(
            fn (string $sql) => preg_match('/^select\s+[^()]*\bfrom\s+["`]?attendances["`]?/i', trim($sql)) === 1
        );

        $this->assertSame(
            1,
            $attendanceSelectQueries->count(),
            'Expected exactly 1 batch query on attendances table, got: ' . $attendanceSelectQueries->implode(' | ')
        );
    }
}
