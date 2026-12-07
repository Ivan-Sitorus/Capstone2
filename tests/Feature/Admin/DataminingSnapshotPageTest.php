<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\DataminingSnapshotPage;
use App\Models\DataminingRun;
use App\Models\User;
use App\Profiles\ProfileManager;
use App\Providers\Filament\AdminPanelProvider;
use App\Support\DataminingPayload;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\Feature\Admin\Datamining\Fixtures\DataminingWidgetFixtures;
use Tests\TestCase;

class DataminingSnapshotPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config(['profiles.active' => 'android']);
        $this->app->forgetInstance(ProfileManager::class);

        DataminingPayload::flush();

        $admin = User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);

        $this->actingAs($admin, 'admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        config(['profiles.active' => 'vps']);
        $this->app->forgetInstance(ProfileManager::class);

        parent::tearDown();
    }

    public function test_android_snapshot_page_renders_latest_summary_tables_and_metadata(): void
    {
        $run = $this->createRun('association', DataminingWidgetFixtures::association());

        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Tipe Snapshot')
            ->assertSee('Asosiasi Menu')
            ->assertSee('Versi Skema')
            ->assertSee('v2')
            ->assertSee('Tanggal Snapshot')
            ->assertSee($run->created_at->translatedFormat('d M Y H:i'))
            ->assertSee('Snapshot terbaru')
            ->assertSee('Ringkasan')
            ->assertSee('Total Menu')
            ->assertSee('Total Aturan')
            ->assertSee('Tabel Snapshot')
            ->assertSee('Kopi')
            ->assertSee('Roti')
            ->assertSee('0,5')
            ->assertSee('100 transaksi dibaca');
    }

    public function test_snapshot_page_renders_the_selected_snapshot_from_public_id_query_string(): void
    {
        $older = $this->createRun(
            'association',
            DataminingWidgetFixtures::association(),
            '2026-12-01 10:00:00',
        );
        $newer = $this->createRun(
            'prediction',
            DataminingWidgetFixtures::menuPrediction(),
            '2026-12-02 10:00:00',
        );

        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Prediksi Menu')
            ->assertSee('Snapshot terbaru')
            ->assertDontSee('Asosiasi Menu');

        Livewire::withQueryParams(['run' => (string) $newer->public_id])
            ->test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Prediksi Menu')
            ->assertSee('Snapshot dipilih');

        Livewire::withQueryParams(['run' => (string) $older->public_id])
            ->test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Asosiasi Menu')
            ->assertSee('Snapshot dipilih')
            ->assertDontSee('Prediksi Menu');
    }

    public function test_numeric_run_query_does_not_resolve_a_snapshot(): void
    {
        $older = $this->createRun(
            'association',
            DataminingWidgetFixtures::association(),
            '2026-12-01 10:00:00',
        );
        $newer = $this->createRun(
            'prediction',
            DataminingWidgetFixtures::menuPrediction(),
            '2026-12-02 10:00:00',
        );

        Livewire::withQueryParams(['run' => (string) $older->id])
            ->test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Prediksi Menu')
            ->assertSee('Snapshot terbaru')
            ->assertDontSee('Asosiasi Menu')
            ->assertDontSee('Snapshot dipilih');

        $this->assertNotSame((string) $older->id, (string) $older->public_id);
        $this->assertNotSame((string) $newer->id, (string) $newer->public_id);
    }

    public function test_android_snapshot_page_has_no_chart_spec_image_or_run_export_import_controls(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->createRun('association', DataminingWidgetFixtures::association());

        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Ringkasan')
            ->assertDontSee('Frekuensi')
            ->assertDontSee('frequent_items')
            ->assertDontSee('Jalankan')
            ->assertDontSee('Ekspor')
            ->assertDontSee('Impor')
            ->assertDontSee('Antrean')
            ->assertDontSee('Chart');

        Queue::assertNothingPushed();
        Storage::disk('local')->assertDirectoryEmpty('/');

        $method = new ReflectionMethod(DataminingSnapshotPage::class, 'getHeaderActions');
        $method->setAccessible(true);

        $this->assertSame([], $method->invoke(app(DataminingSnapshotPage::class)));
    }

    public function test_empty_snapshot_state_is_clear_and_read_only(): void
    {
        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Belum ada snapshot data mining')
            ->assertSee('Snapshot disediakan lewat CLI snapshot di luar aplikasi Android.')
            ->assertSee('Versi skema: belum tersedia')
            ->assertDontSee('Total Menu')
            ->assertDontSee('Tabel Snapshot');
    }

    public function test_server_profiles_do_not_register_the_snapshot_page(): void
    {
        foreach (['vps', 'vercel'] as $profile) {
            config(['profiles.active' => $profile]);
            $this->app->forgetInstance(ProfileManager::class);

            $panel = (new AdminPanelProvider($this->app))->panel(Panel::make());

            $this->assertNotContains(
                DataminingSnapshotPage::class,
                array_values($panel->getPages()),
                "Server profile [{$profile}] must not register the Android snapshot page.",
            );
        }

        $this->assertFalse(DataminingSnapshotPage::isDiscovered());
    }

    public function test_legacy_payload_does_not_leak_raw_keys_or_png_svg_content(): void
    {
        $legacyPayload = [
            'status' => 'success',
            'total_menu' => 2,
            'predictions' => [
                ['nama_menu' => 'Kopi Legacy', 'total_forecast' => 10.0],
            ],
            'summary_table' => [
                ['nama_menu' => 'Kopi Legacy', 'total_forecast' => 10.0],
            ],
            'table_rows' => [
                ['Nama Item' => 'Kopi Legacy', 'Klaster' => 1],
            ],
            'chart_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
            'chart_svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            'png_path' => '/tmp/chart.png',
        ];

        $this->createRun('prediction', $legacyPayload);

        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Payload Tidak Didukung')
            ->assertSee('bukan kontrak v2')
            ->assertSee('Tidak didukung')
            ->assertDontSee('predictions')
            ->assertDontSee('summary_table')
            ->assertDontSee('table_rows')
            ->assertDontSee('chart_image')
            ->assertDontSee('chart_svg')
            ->assertDontSee('png_path')
            ->assertDontSee('Kopi Legacy')
            ->assertDontSee('data:image/png')
            ->assertDontSee('<svg', false)
            ->assertDontSee('PHN2Zy')
            ->assertDontSee('.png');
    }

    public function test_snapshot_tables_are_bounded_by_table_row_and_column_limits(): void
    {
        $rows = [];

        for ($index = 1; $index <= 30; $index++) {
            $row = ['menu_pertama' => 'Menu '.$index];

            for ($column = 1; $column <= 12; $column++) {
                $row['kolom_'.$column] = 'Nilai '.$index.'-'.$column;
            }

            $rows[] = $row;
        }

        $tables = ['rules' => $rows];

        for ($index = 1; $index <= 10; $index++) {
            $tables['tabel_'.$index] = [['nama' => 'Baris '.$index]];
        }

        $this->createRun('association', $this->payload([
            'total_menu' => 30,
            'total_ingredients' => 12,
            'best_k' => null,
            'silhouette_score' => null,
            'total_rules' => 30,
            'total_transactions' => 100,
            'horizon_days' => null,
        ], $tables));

        Livewire::test(DataminingSnapshotPage::class)
            ->assertOk()
            ->assertSee('Menu 20')
            ->assertDontSee('Menu 21')
            ->assertSee('Menampilkan 20 dari 30 baris; 10 baris lainnya tidak ditampilkan.')
            ->assertSee('Menampilkan 8 dari 13 kolom; 5 kolom lainnya tidak ditampilkan.')
            ->assertSee('Tabel 7')
            ->assertDontSee('Tabel 8')
            ->assertSee('Menampilkan 8 dari 11 tabel; 3 tabel lainnya tidak ditampilkan.');
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     * @return array<string, mixed>
     */
    private function payload(array $summary, array $tables): array
    {
        return [
            'payload_schema_version' => 2,
            'summary' => $summary,
            'tables' => $tables,
            'charts' => [],
            'warnings' => [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function createRun(string $type, ?array $payload = null, ?string $createdAt = null): DataminingRun
    {
        $run = DataminingRun::create([
            'type' => $type,
            'status' => 'completed',
            'parameters' => ['date_from' => '2026-11-01', 'date_to' => '2026-11-07'],
            'payload' => $payload ?? DataminingWidgetFixtures::association(),
        ]);

        if ($createdAt !== null) {
            $run->forceFill([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->saveQuietly();
        }

        DataminingPayload::flush();

        return $run;
    }
}
