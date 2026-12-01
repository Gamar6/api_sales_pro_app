<?php

namespace App\Services;

use App\Models\StoreVisit;
use App\Models\User;
use App\Models\VisitReport;
use App\Models\WeeklyVisitPlan;
use App\Models\WeeklyVisitPlanItem;
use App\Services\Odoo\OdooStoreService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Rap2hpoutre\FastExcel\FastExcel;
use Throwable;

class WeeklyVisitPlannerService
{
    public function __construct(private OdooStoreService $odooStore) {}

    public function replaceWeekFromSpreadsheet(
        UploadedFile $file,
        CarbonImmutable $weekStart
    ): WeeklyVisitPlan {
        $records = (new FastExcel)->withoutHeaders()->import($file);
        $rows = $this->normalizeSpreadsheetRows($records->all());

        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => 'File tidak berisi jadwal kunjungan.',
            ]);
        }

        $rows = $this->resolveRows($rows, $weekStart);

        return DB::transaction(function () use ($rows, $weekStart): WeeklyVisitPlan {
            $plan = WeeklyVisitPlan::query()
                ->whereDate('week_start', $weekStart->toDateString())
                ->lockForUpdate()
                ->first();

            if (! $plan) {
                $plan = WeeklyVisitPlan::create([
                    'week_start' => $weekStart->toDateString(),
                ]);
            }

            $plan->items()->delete();
            $plan->forceFill(['published_at' => null])->save();
            $plan->items()->createMany(array_map(
                fn (array $row): array => [...$row, 'sent_at' => null],
                $rows
            ));

            return $plan->load('items');
        });
    }

    public function updateItem(
        WeeklyVisitPlanItem $item,
        array $attributes
    ): WeeklyVisitPlanItem {
        $weekStart = CarbonImmutable::parse($item->plan->week_start)
            ->startOfWeek(CarbonInterface::MONDAY);
        $row = $this->resolveRows([[
            'scheduled_date' => $this->parseDate($attributes['scheduled_date'] ?? null),
            'sales_name' => $this->stringValue($attributes['sales_name'] ?? null),
            'partner_identifier' => $this->stringValue($attributes['partner_identifier'] ?? null),
            'sales_user_id' => $attributes['sales_user_id'] ?? null,
            'customer_name' => $item->customer_name,
            'priority' => $this->stringValue($attributes['priority'] ?? null),
            'task' => $this->stringValue($attributes['task'] ?? null),
            'row_number' => $item->row_number,
        ]], $weekStart)[0];

        $item->fill([...$row, 'sent_at' => null])->save();

        return $item->refresh();
    }

    public function publish(WeeklyVisitPlan $plan): array
    {
        $weekStart = CarbonImmutable::parse($plan->week_start)
            ->startOfWeek(CarbonInterface::MONDAY);
        $items = $plan->items()->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'schedule' => 'Jadwal kosong tidak dapat dipublikasikan.',
            ]);
        }

        $resolvedRows = $this->resolveRows($items->map(fn (WeeklyVisitPlanItem $item): array => [
            'scheduled_date' => $item->scheduled_date?->toDateString(),
            'sales_name' => $item->sales_name,
            'partner_identifier' => $item->partner_identifier,
            'sales_user_id' => $item->sales_user_id,
            'customer_name' => $item->customer_name,
            'priority' => $item->priority,
            'task' => $item->task,
            'row_number' => $item->row_number,
        ])->all(), $weekStart);

        $hasErrors = collect($resolvedRows)->contains(
            fn (array $row): bool => ! empty($row['errors'])
        );

        DB::transaction(function () use ($items, $resolvedRows, $plan, $hasErrors): void {
            foreach ($items as $index => $item) {
                $item->fill([
                    ...$resolvedRows[$index],
                    ...($hasErrors ? [] : [
                        'sent_at' => $resolvedRows[$index]['sales_user_id'] !== null
                            ? now()
                            : null,
                    ]),
                ])->save();
            }

            if (! $hasErrors) {
                $plan->forceFill(['published_at' => now()])->save();
            }
        });

        if ($hasErrors) {
            throw ValidationException::withMessages([
                'schedule' => 'Perbaiki semua baris yang masih memiliki error sebelum memublikasikan jadwal.',
            ]);
        }

        return [
            'sent' => collect($resolvedRows)->pluck('sales_user_id')->filter()->unique()->count(),
            'sent_rows' => collect($resolvedRows)->filter(
                fn (array $row): bool => $row['sales_user_id'] !== null
            )->count(),
            'unassigned' => collect($resolvedRows)->filter(
                fn (array $row): bool => $row['sales_user_id'] === null
            )->count(),
        ];
    }

    /**
     * Attach a calculated status to each item without creating visit records.
     *
     * @param  Collection<int, WeeklyVisitPlanItem>  $items
     * @return array<int, string>
     */
    public function statuses(Collection $items): array
    {
        $validItems = $items->filter(
            fn (WeeklyVisitPlanItem $item): bool => $item->scheduled_date !== null
                && $item->sales_user_id !== null
                && $item->partner_id !== null
        );

        $reports = collect();
        if ($validItems->isNotEmpty()) {
            $firstVisitDate = $validItems->min('scheduled_date');
            $lastVisitDate = $validItems->max('scheduled_date');
            $dateRange = [
                $firstVisitDate->startOfDay(),
                $lastVisitDate->endOfDay(),
            ];
            $visitDateRange = [
                $firstVisitDate->toDateString(),
                $lastVisitDate->toDateString(),
            ];
            $reportKeys = VisitReport::query()
                ->where('store_type', 'regular')
                ->whereIn('user_id', $validItems->pluck('sales_user_id')->unique())
                ->whereIn('store_id', $validItems->pluck('partner_id')->unique())
                ->whereBetween('visited_at', $dateRange)
                ->get(['user_id', 'store_id', 'visited_at'])
                ->map(fn (VisitReport $report): string => $this->reportKey(
                    (int) $report->user_id,
                    (int) $report->store_id,
                    $report->visited_at->toDateString()
                ));
            $legacyVisitKeys = StoreVisit::query()
                ->join('visit_reports', 'visit_reports.store_visit_id', '=', 'store_visits.id')
                ->where('store_visits.store_type', 'regular')
                ->whereIn('store_visits.sales_id', $validItems->pluck('sales_user_id')->unique())
                ->whereIn('store_visits.odoo_partner_id', $validItems->pluck('partner_id')->unique())
                ->whereBetween('store_visits.visit_date', $visitDateRange)
                ->get([
                    'store_visits.sales_id',
                    'store_visits.odoo_partner_id',
                    'store_visits.visit_date',
                ])
                ->map(fn (object $visit): string => $this->reportKey(
                    (int) $visit->sales_id,
                    (int) $visit->odoo_partner_id,
                    CarbonImmutable::parse($visit->visit_date)->toDateString()
                ));
            $reports = collect($reportKeys->all())
                ->merge($legacyVisitKeys->all())
                ->flip();
        }

        $statuses = [];
        foreach ($items as $item) {
            if (
                $item->scheduled_date !== null
                && $item->sales_user_id !== null
                && $item->partner_id !== null
                && $reports->has($this->reportKey(
                    $item->sales_user_id,
                    $item->partner_id,
                    $item->scheduled_date->toDateString()
                ))
            ) {
                $statuses[$item->id] = 'Visited';
            } elseif (
                $item->scheduled_date !== null
                && $item->scheduled_date->lt(CarbonImmutable::today(config('app.timezone')))
            ) {
                $statuses[$item->id] = 'Missed';
            } else {
                $statuses[$item->id] = 'Planned';
            }
        }

        return $statuses;
    }

    private function normalizeSpreadsheetRows(array $records): array
    {
        $requiredHeaders = [
            'tanggal',
            'sales',
            'id pelanggan',
            'nama',
            'prioritas',
            'tugas',
            'status',
            'hasil',
        ];
        $headerRowIndex = null;
        $columnIndexes = [];

        foreach ($records as $recordIndex => $record) {
            if (! is_array($record)) {
                continue;
            }

            $candidateIndexes = [];
            foreach ($record as $columnIndex => $value) {
                $header = $this->normalizeHeader($value);
                if (in_array($header, $requiredHeaders, true)) {
                    $candidateIndexes[$header] = $columnIndex;
                }
            }

            if (count($candidateIndexes) === count($requiredHeaders)) {
                $headerRowIndex = $recordIndex;
                $columnIndexes = $candidateIndexes;
                break;
            }
        }

        if ($headerRowIndex === null) {
            throw ValidationException::withMessages([
                'file' => 'Kolom Excel tidak sesuai. Kolom wajib: Tanggal, Sales, ID Pelanggan, Nama, Prioritas, Tugas, Status, Hasil.',
            ]);
        }

        $rows = [];
        foreach ($records as $recordIndex => $record) {
            if ($recordIndex <= $headerRowIndex || ! is_array($record)) {
                continue;
            }

            if (collect($record)->every(fn (mixed $value): bool => $this->isBlank($value))) {
                continue;
            }

            $value = fn (string $header): mixed => $record[$columnIndexes[$header]] ?? null;
            $rows[] = [
                'scheduled_date' => $this->parseDate($value('tanggal')),
                'sales_name' => $this->stringValue($value('sales')),
                'partner_identifier' => $this->stringValue($value('id pelanggan')),
                'customer_name' => $this->stringValue($value('nama')),
                'priority' => $this->stringValue($value('prioritas')),
                'task' => $this->stringValue($value('tugas')),
                'row_number' => $recordIndex + 1,
            ];
        }

        return $rows;
    }

    private function normalizeHeader(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            mb_strtolower(trim((string) $value))
        ) ?? '';
    }

    private function resolveRows(array $rows, CarbonImmutable $weekStart): array
    {
        $weekEnd = $weekStart->addDays(6);
        $salesUsers = User::query()
            ->where('role', 'sales')
            ->where('status', 'active')
            ->get(['id', 'name']);
        $salesByName = $salesUsers->groupBy(
            fn (User $user): string => mb_strtolower(trim($user->name))
        );
        $salesById = $salesUsers->keyBy('id');

        $partnerIds = collect($rows)
            ->map(fn (array $row): ?int => $this->partnerId($row['partner_identifier'] ?? null))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $partnersById = collect($this->odooStore->findPartnersByIds($partnerIds))
            ->filter(fn (array $partner): bool => isset($partner['id']))
            ->keyBy(fn (array $partner): int => (int) $partner['id']);

        foreach ($rows as &$row) {
            $errors = [];
            $warnings = [];
            $scheduledDate = $row['scheduled_date'] ?? null;
            if ($scheduledDate === null) {
                $errors['scheduled_date'] = 'Tanggal tidak valid atau kosong.';
            } elseif (
                CarbonImmutable::parse($scheduledDate)->lt($weekStart)
                || CarbonImmutable::parse($scheduledDate)->gt($weekEnd)
            ) {
                $errors['scheduled_date'] = 'Tanggal harus berada di minggu yang dipilih.';
            }

            $salesKey = mb_strtolower(trim((string) ($row['sales_name'] ?? '')));
            $salesMatches = collect();
            if (array_key_exists('sales_user_id', $row)) {
                $salesId = $row['sales_user_id'] !== null
                    ? (int) $row['sales_user_id']
                    : null;
                $sales = $salesId === null ? null : $salesById->get($salesId);
                if ($salesId !== null && ! $sales) {
                    $warnings['sales_user_id'] = 'User penerima tidak tersedia atau bukan sales aktif.';
                }
            } else {
                $salesMatches = $salesByName->get($salesKey, collect());
                $sales = $salesMatches->count() === 1 ? $salesMatches->first() : null;
            }
            if (! $sales) {
                $warnings['sales_name'] = $salesMatches->count() > 1
                    ? 'Nama sales tidak unik. Pilih penerima dari daftar user aktif.'
                    : 'Sales belum ditemukan atau belum dipilih. Jadwal belum terkirim.';
            }

            $partnerId = $this->partnerId($row['partner_identifier'] ?? null);
            $partner = $partnerId === null ? null : $partnersById->get($partnerId);
            if (! $partner) {
                $warnings['partner_identifier'] = 'ID Pelanggan tidak ditemukan pada Odoo res.partner. Jadwal tetap dapat dipublikasikan.';
            }

            $row['sales_user_id'] = $sales?->id;
            $row['partner_id'] = $partnerId;
            $row['customer_name'] = $partner['name'] ?? ($row['customer_name'] ?? null);
            $row['errors'] = $errors === [] ? null : $errors;
            $row['warnings'] = $warnings === [] ? null : $warnings;
        }
        unset($row);

        return $rows;
    }

    private function parseDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->toDateString();
        }

        if (is_numeric($value)) {
            try {
                return CarbonImmutable::instance(
                    ExcelDate::excelToDateTimeObject((float) $value)
                )->toDateString();
            } catch (Throwable) {
                return null;
            }
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), config('app.timezone'))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private function partnerId(?string $identifier): ?int
    {
        if ($identifier === null || ! preg_match('/^\d+$/', trim($identifier))) {
            return null;
        }

        $id = (int) $identifier;

        return $id > 0 ? $id : null;
    }

    private function reportKey(int $salesId, int $partnerId, string $date): string
    {
        return "{$salesId}:{$date}:{$partnerId}";
    }
}
