<?php

namespace Tests\Feature;

use App\Models\StoreVisit;
use App\Models\User;
use App\Models\VisitReport;
use App\Models\WeeklyVisitPlan;
use App\Services\Odoo\OdooStoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class WeeklyVisitPlannerTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_admin_can_preview_correct_publish_and_sales_only_sees_own_schedule_and_status(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);
        $sales = User::factory()->create([
            'name' => 'Sari Sales',
            'role' => 'sales',
            'status' => 'active',
        ]);
        $otherSales = User::factory()->create([
            'name' => 'Sales Lain',
            'status' => 'active',
        ]);
        $weekStart = '2026-11-23';

        $this->mock(OdooStoreService::class, function ($mock): void {
            $mock->shouldReceive('findPartnersByIds')
                ->andReturnUsing(fn (array $ids): array => in_array(123, $ids, true)
                    ? array_values(array_filter([
                        ['id' => 123, 'name' => 'Toko Odoo'],
                        in_array(456, $ids, true) ? ['id' => 456, 'name' => 'Toko Legacy'] : null,
                    ]))
                    : (in_array(456, $ids, true)
                        ? [['id' => 456, 'name' => 'Toko Legacy']]
                        : []));
        });

        $this->actingAs($admin)->post(route('admin.weekly-visit-planner.upload'), [
            'week_start' => $weekStart,
            'file' => $this->spreadsheet([
                ['2026-11-23', 'Sari Sales', '123', 'Nama Excel', 'Tinggi', 'Cek stok', 'Done', 'Diabaikan'],
                ['2026-11-24', 'Sales Tidak Ada', '999', 'Nama Salah', 'Normal', 'Follow up', 'Done', 'Diabaikan'],
                ['2026-11-25', 'Sari Sales', '456', 'Nama Legacy', 'Normal', 'Kunjungan lama', 'Done', 'Diabaikan'],
            ], includeExportPreamble: true),
        ])->assertRedirect(route('admin.weekly-visit-planner.index', ['week_start' => $weekStart]));

        $plan = WeeklyVisitPlan::query()->whereDate('week_start', $weekStart)->firstOrFail();
        $items = $plan->items()->orderBy('row_number')->get();
        $this->assertCount(3, $items);
        $this->assertSame('Toko Odoo', $items[0]->customer_name);
        $this->assertNull($items[1]->errors);
        $this->assertSame(['sales_name', 'partner_identifier'], array_keys($items[1]->warnings));
        $this->assertSame(999, $items[1]->partner_id);
        $this->assertNull($items[1]->sales_user_id);
        $this->assertNull($plan->published_at);
        $items[1]->forceFill([
            'errors' => [
                'sales_name' => 'Legacy sales validation error.',
                'partner_identifier' => 'Legacy partner validation error.',
            ],
        ])->save();

        $this->actingAs($admin)->get(route('admin.weekly-visit-planner.index', [
            'week_start' => $weekStart,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/WeeklyVisitPlanner/index')
            ->has('items', 3)
            ->where('items.1.warnings.sales_name', 'Sales belum ditemukan atau belum dipilih. Jadwal belum terkirim.')
            ->where('items.1.errors', [])
            ->where('items.1.delivery_status', 'Belum terkirim: penerima belum dipilih')
            ->has('sales_users', 2));

        $this->actingAs($admin)->post(route('admin.weekly-visit-planner.publish', $plan))
            ->assertRedirect(route('admin.weekly-visit-planner.index', ['week_start' => $weekStart]))
            ->assertSessionHas('status', 'Jadwal tersedia untuk 1 user sales. 1 baris belum terkirim karena sales penerima belum dipilih.');
        $this->assertNotNull($plan->fresh()->published_at);
        $this->assertNotNull($items[0]->fresh()->sent_at);
        $this->assertNull($items[1]->fresh()->sent_at);

        Sanctum::actingAs($sales);
        $this->getJson('/api/v1/weekly-visit-plans?week_start='.$weekStart)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $invalidItem = $items[1];
        $this->actingAs($admin)->patch(route('admin.weekly-visit-planner.items.update', $invalidItem), [
            'scheduled_date' => '2026-11-24',
            'sales_name' => 'Sari Sales',
            'sales_user_id' => $sales->id,
            'partner_identifier' => '999',
            'priority' => 'Normal',
            'task' => 'Follow up',
        ])->assertRedirect(route('admin.weekly-visit-planner.index', ['week_start' => $weekStart]));
        $this->assertNull($invalidItem->fresh()->sent_at);

        Sanctum::actingAs($sales);
        $this->getJson('/api/v1/weekly-visit-plans?week_start='.$weekStart)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($admin)->post(route('admin.weekly-visit-planner.publish', $plan))
            ->assertRedirect(route('admin.weekly-visit-planner.index', ['week_start' => $weekStart]))
            ->assertSessionHas('status', 'Jadwal tersedia untuk 1 user sales.');
        $this->assertNotNull($plan->fresh()->published_at);
        $this->assertNotNull($invalidItem->fresh()->sent_at);

        VisitReport::create([
            'user_id' => $sales->id,
            'store_type' => 'regular',
            'store_id' => 123,
            'visited_at' => '2026-11-23 10:00:00',
        ]);
        $legacyVisit = StoreVisit::create([
            'store_type' => 'regular',
            'odoo_partner_id' => 456,
            'sales_id' => $sales->id,
            'visit_date' => '2026-11-25',
            'status' => 'COMPLETED',
            'check_in_at' => '2026-11-25 09:00:00',
            'check_out_at' => '2026-11-25 09:10:00',
        ]);
        VisitReport::create(['store_visit_id' => $legacyVisit->id]);

        Sanctum::actingAs($sales);
        $this->getJson('/api/v1/weekly-visit-plans?week_start='.$weekStart)
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.status', 'Visited')
            ->assertJsonPath('data.1.status', 'Missed')
            ->assertJsonPath('data.2.status', 'Visited')
            ->assertJsonPath('data.0.customer.name', 'Toko Odoo')
            ->assertJsonPath('data.1.customer.id', 999)
            ->assertJsonPath('data.1.customer.identifier', '999');

        Sanctum::actingAs($otherSales);
        $this->getJson('/api/v1/weekly-visit-plans?week_start='.$weekStart)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_reupload_replaces_week_items_and_resets_publication(): void
    {
        $admin = User::factory()->create([
            'role' => 'superadmin',
            'status' => 'active',
        ]);
        $sales = User::factory()->create([
            'name' => 'Sari Sales',
            'status' => 'active',
        ]);
        $weekStart = '2026-11-23';
        $this->mock(OdooStoreService::class, function ($mock): void {
            $mock->shouldReceive('findPartnersByIds')
                ->andReturn([['id' => 123, 'name' => 'Toko Odoo']]);
        });

        $upload = fn (string $partnerId) => $this->actingAs($admin)->post(
            route('admin.weekly-visit-planner.upload'),
            [
                'week_start' => $weekStart,
                'file' => $this->spreadsheet([
                    ['2026-11-23', 'Sari Sales', $partnerId, 'Toko', 'Normal', 'Visit', '', ''],
                ]),
            ]
        );

        $upload('123')->assertRedirect();
        $plan = WeeklyVisitPlan::query()->firstOrFail();
        $plan->forceFill(['published_at' => now()])->save();
        $upload('123')->assertRedirect();

        $this->assertDatabaseCount('weekly_visit_plan_items', 1);
        $this->assertNull($plan->fresh()->published_at);
        $this->assertSame('Sari Sales', $plan->items()->firstOrFail()->sales_name);
    }

    public function test_sales_api_requires_authentication_and_monday_week_start(): void
    {
        $this->getJson('/api/v1/weekly-visit-plans?week_start=2026-11-24')->assertUnauthorized();

        $sales = User::factory()->create(['status' => 'active']);
        Sanctum::actingAs($sales);
        $this->getJson('/api/v1/weekly-visit-plans?week_start=2026-11-24')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('week_start');
    }

    public function test_non_admin_cannot_access_planner_management_page(): void
    {
        $sales = User::factory()->create([
            'role' => 'sales',
            'status' => 'active',
        ]);

        $this->actingAs($sales)
            ->get(route('admin.weekly-visit-planner.index'))
            ->assertForbidden();
    }

    private function spreadsheet(
        array $rows,
        bool $includeExportPreamble = false
    ): UploadedFile {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'weekly-plan-'.bin2hex(random_bytes(8)).'.xlsx';
        $this->temporaryFiles[] = $path;

        $spreadsheet = new Spreadsheet;
        $headers = ['Tanggal', 'Sales', 'ID Pelanggan', 'Nama', 'Prioritas', 'Tugas', 'Status', 'Hasil'];
        $sheetRows = $includeExportPreamble
            ? [
                ['index', 'FIVA SVES v2.0.0 | PLANNER | Minggu 2026-11-30', 'Unnamed: 1'],
                ['0', ...$headers],
                ...array_map(
                    fn (array $row, int $index): array => [(string) ($index + 1), ...$row],
                    $rows,
                    array_keys($rows)
                ),
            ]
            : [$headers, ...$rows];
        $spreadsheet->getActiveSheet()->fromArray($sheetRows, null, 'A1');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $path,
            'weekly-plan.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }
}
