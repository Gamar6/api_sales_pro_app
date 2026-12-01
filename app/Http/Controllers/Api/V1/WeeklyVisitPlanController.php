<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WeeklyVisitPlan;
use App\Models\WeeklyVisitPlanItem;
use App\Services\WeeklyVisitPlannerService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeeklyVisitPlanController extends Controller
{
    public function index(
        Request $request,
        WeeklyVisitPlannerService $planner
    ): JsonResponse {
        $validated = $request->validate([
            'week_start' => ['required', 'date_format:Y-m-d'],
        ]);
        $weekStart = CarbonImmutable::parse($validated['week_start']);
        if ($weekStart->dayOfWeekIso !== CarbonInterface::MONDAY) {
            return response()->json([
                'message' => 'week_start harus merupakan tanggal hari Senin.',
                'errors' => ['week_start' => ['week_start harus merupakan tanggal hari Senin.']],
            ], 422);
        }

        $plan = WeeklyVisitPlan::query()
            ->whereDate('week_start', $weekStart->toDateString())
            ->whereNotNull('published_at')
            ->with(['items' => fn ($query) => $query
                ->whereNotNull('sent_at')
                ->with('sales')])
            ->first();

        if (! $plan) {
            return response()->json([
                'data' => [],
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekStart->addDays(6)->toDateString(),
            ]);
        }

        $items = $plan->items
            ->where('sales_user_id', $request->user()->id)
            ->values();
        $statuses = $planner->statuses($items);

        return response()->json([
            'data' => $items->map(fn (WeeklyVisitPlanItem $item): array => [
                'id' => $item->id,
                'scheduled_date' => $item->scheduled_date?->toDateString(),
                'customer' => [
                    'id' => $item->partner_id,
                    'identifier' => $item->partner_identifier,
                    'name' => $item->customer_name,
                ],
                'priority' => $item->priority,
                'task' => $item->task,
                'status' => $statuses[$item->id] ?? 'Planned',
            ])->values(),
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekStart->addDays(6)->toDateString(),
        ]);
    }
}
