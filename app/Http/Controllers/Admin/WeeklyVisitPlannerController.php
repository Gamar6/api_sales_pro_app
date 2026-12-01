<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WeeklyVisitPlan;
use App\Models\WeeklyVisitPlanItem;
use App\Services\WeeklyVisitPlannerService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WeeklyVisitPlannerController extends Controller
{
    public function index(
        Request $request,
        WeeklyVisitPlannerService $planner
    ): Response {
        $validated = $request->validate([
            'week_start' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $weekStart = CarbonImmutable::parse(
            $validated['week_start'] ?? now()->startOfWeek(CarbonInterface::MONDAY)->toDateString()
        )->startOfWeek(CarbonInterface::MONDAY);
        $plan = WeeklyVisitPlan::query()
            ->whereDate('week_start', $weekStart->toDateString())
            ->with('items.sales')
            ->first();
        $items = $plan?->items ?? collect();
        $statuses = $planner->statuses($items);

        return Inertia::render('Admin/WeeklyVisitPlanner/index', [
            'week_start' => $weekStart->toDateString(),
            'plan' => $plan ? [
                'id' => $plan->id,
                'published_at' => $plan->published_at,
            ] : null,
            'sales_users' => User::query()
                ->where('role', 'sales')
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name']),
            'items' => $items->map(function (WeeklyVisitPlanItem $item) use ($plan, $statuses): array {
                $storedErrors = $item->errors ?? [];
                $warnings = [
                    ...array_intersect_key($storedErrors, array_flip([
                        'sales_name',
                        'sales_user_id',
                        'partner_identifier',
                    ])),
                    ...($item->warnings ?? []),
                ];

                return [
                    'id' => $item->id,
                    'row_number' => $item->row_number,
                    'scheduled_date' => $item->scheduled_date?->toDateString(),
                    'sales_name' => $item->sales_name,
                    'partner_identifier' => $item->partner_identifier,
                    'customer_name' => $item->customer_name,
                    'priority' => $item->priority,
                    'task' => $item->task,
                    'errors' => array_intersect_key($storedErrors, ['scheduled_date' => true]),
                    'warnings' => $warnings,
                    'sales_user_id' => $item->sales_user_id,
                    'recipient_name' => $item->sales?->name,
                    'sent_at' => $item->sent_at,
                    'delivery_status' => $item->sent_at !== null
                        ? 'Tersedia untuk sales'
                        : ($item->sales_user_id === null
                            ? 'Belum terkirim: penerima belum dipilih'
                            : ($plan?->published_at
                                ? 'Perlu dikirim ulang'
                                : 'Belum dipublikasikan')),
                    'status' => $statuses[$item->id] ?? 'Planned',
                ];
            })->values(),
        ]);
    }

    public function upload(
        Request $request,
        WeeklyVisitPlannerService $planner
    ): RedirectResponse {
        $validated = $request->validate([
            'week_start' => ['required', 'date_format:Y-m-d'],
            'file' => ['required', 'file', 'mimes:xlsx,ods,csv', 'max:10240'],
        ]);
        $weekStart = CarbonImmutable::parse($validated['week_start']);
        abort_if(
            $weekStart->dayOfWeekIso !== CarbonInterface::MONDAY,
            422,
            'Tanggal awal minggu harus hari Senin.'
        );

        $plan = $planner->replaceWeekFromSpreadsheet(
            $request->file('file'),
            $weekStart
        );

        return redirect()->route('admin.weekly-visit-planner.index', [
            'week_start' => $plan->week_start->toDateString(),
        ])->with('status', 'Jadwal berhasil diimpor. Periksa preview dan perbaiki semua error sebelum publish.');
    }

    public function update(
        Request $request,
        WeeklyVisitPlanItem $item,
        WeeklyVisitPlannerService $planner
    ): RedirectResponse {
        $validated = $request->validate([
            'scheduled_date' => ['nullable', 'date_format:Y-m-d'],
            'sales_name' => ['nullable', 'string', 'max:255'],
            'partner_identifier' => ['nullable', 'string', 'max:100'],
            'sales_user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', 'sales')->where('status', 'active'),
            ],
            'priority' => ['nullable', 'string', 'max:100'],
            'task' => ['nullable', 'string', 'max:2000'],
        ]);

        $planner->updateItem($item, $validated);

        return redirect()->route('admin.weekly-visit-planner.index', [
            'week_start' => $item->plan->week_start->toDateString(),
        ])->with('status', 'Jadwal berhasil diperbarui.');
    }

    public function publish(
        WeeklyVisitPlan $plan,
        WeeklyVisitPlannerService $planner
    ): RedirectResponse {
        $result = $planner->publish($plan);

        return redirect()->route('admin.weekly-visit-planner.index', [
            'week_start' => $plan->week_start->toDateString(),
        ])->with(
            'status',
            $result['unassigned'] > 0
                ? "Jadwal tersedia untuk {$result['sent']} user sales. {$result['unassigned']} baris belum terkirim karena sales penerima belum dipilih."
                : "Jadwal tersedia untuk {$result['sent']} user sales."
        );
    }
}
