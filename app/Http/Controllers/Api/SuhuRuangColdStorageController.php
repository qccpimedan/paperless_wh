<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PemeriksaanSuhuRuang;
use App\Models\PemeriksaanSuhuRuangV2;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SuhuRuangColdStorageController extends Controller
{
    public function index(Request $request)
    {
        $validated = $this->validateFilters($request);
        $plantId = $validated['plant_id'] ?? $validated['plan_id'] ?? null;
        $plantName = $validated['plant_name'] ?? null;
        [$from, $to, $month] = $this->resolveDateRange($validated);
        $records = $this->getRecords($from, $to, $plantId, $plantName, $validated['source'] ?? null);

        $foodProcessing = $records
            ->where('source', 'food_processing')
            ->map(fn ($r) => $this->withoutSortFields($r))
            ->values();
        $csMeat = $records
            ->where('source', 'cs_meat')
            ->map(fn ($r) => $this->withoutSortFields($r))
            ->values();

        return response()->json([
            'filters' => [
                'date' => $validated['date'] ?? null,
                'start_date' => $validated['start_date'] ?? $from->format('Y-m-d'),
                'end_date' => $validated['end_date'] ?? $to->format('Y-m-d'),
                'month' => $month,
                'plant' => $plantName,
                'source' => $validated['source'] ?? null,
            ],
<<<<<<< Updated upstream
            'count' => [
                'food_processing' => $foodProcessing->count(),
                'cs_meat' => $csMeat->count(),
                'total' => $records->count(),
            ],
            'data' => [
                'food_processing' => $foodProcessing,
                'cs_meat' => $csMeat,
=======
            'data' => [
                'food_processing' => $records->where('source', 'food_processing')->map(fn ($r) => $this->withoutSortFields($r))->values(),
                'cs_meat' => $records->where('source', 'cs_meat')->map(fn ($r) => $this->withoutSortFields($r))->values(),
            ],
        ]);
    }

    public function summary(Request $request)
    {
        $validated = $this->validateFilters($request);
        $plantId = $validated['plant_id'] ?? $validated['plan_id'] ?? null;
        $plantName = $validated['plant_name'] ?? null;
        [$from, $to, $month] = $this->resolveDateRange($validated);
        $records = $this->getRecords($from, $to, $plantId, $plantName, $validated['source'] ?? null);

        $plants = $records->groupBy('plant')->map(function ($plantRecords, $plant) {
            $actuals = $plantRecords
                ->flatMap(fn ($record) => collect($record['cold_storage']))
                ->pluck('actual')
                ->map(fn ($value) => $this->numericTemperature($value))
                ->filter(fn ($value) => $value !== null)
                ->values();

            $insideStd = $actuals->filter(fn ($value) => $value <= -18)->count();

            return [
                'plant' => $plant,
                'avg' => $actuals->isNotEmpty() ? round($actuals->avg(), 2) : null,
                'inside_std' => $insideStd,
                'outside_std' => $actuals->count() - $insideStd,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'filters' => [
                'month' => $month,
                'start_date' => $validated['start_date'] ?? $from->format('Y-m-d'),
                'end_date' => $validated['end_date'] ?? $to->format('Y-m-d'),
                'plant' => $plantName,
                'source' => $validated['source'] ?? null,
            ],
            'data' => [
                'count' => [
                    'food_processing' => $records->where('source', 'food_processing')->count(),
                    'cs_meat' => $records->where('source', 'cs_meat')->count(),
                    'total' => $records->count(),
                ],
                'plants' => $plants,
>>>>>>> Stashed changes
            ],
        ]);
    }

    public function show(string $uuid)
    {
        $record = PemeriksaanSuhuRuang::with(['user.plant', 'produk'])->where('uuid', $uuid)->first();
        $source = 'food_processing';

        if (!$record) {
            $record = PemeriksaanSuhuRuangV2::with(['user.plant', 'produk'])->where('uuid', $uuid)->first();
            $source = 'cs_meat';
        }

        if (!$record) return response()->json(['message' => 'Data suhu ruang tidak ditemukan.'], 404);

        $data = $source === 'food_processing' ? $this->transformV1($record) : $this->transformV2($record);
        return response()->json(['data' => $this->withoutSortFields($data)]);
    }

    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'month' => ['nullable', 'date_format:Y-m'],
            'plant_id' => ['nullable', 'integer'],
            'plan_id' => ['nullable', 'integer'],
            'plant_name' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'in:food_processing,cs_meat'],
        ]);
    }

    private function getRecords(Carbon $from, Carbon $to, ?int $plantId, ?string $plantName, ?string $source)
    {
        $records = collect();
        if ($source !== 'cs_meat') {
            $records = $records->merge($this->queryV1($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV1($r)));
        }
        if ($source !== 'food_processing') {
            $records = $records->merge($this->queryV2($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV2($r)));
        }

        return $records->filter(fn ($r) => $r['cold_storage'] !== [])->sortBy([
            ['tanggal_sort', 'asc'],
            ['created_at_sort', 'asc'],
        ])->values();
    }

    private function queryV1(Carbon $from, Carbon $to, ?int $plantId, ?string $plantName = null)
    {
        return $this->applyFilters(PemeriksaanSuhuRuang::with(['user.plant', 'produk']), $from, $to, $plantId, $plantName);
    }

    private function queryV2(Carbon $from, Carbon $to, ?int $plantId, ?string $plantName = null)
    {
        return $this->applyFilters(PemeriksaanSuhuRuangV2::with(['user.plant', 'produk']), $from, $to, $plantId, $plantName);
    }

    private function applyFilters($query, Carbon $from, Carbon $to, ?int $plantId, ?string $plantName = null)
    {
        $query->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()])->where('is_audit', false);
        if ($plantId !== null) $query->whereHas('user', fn ($q) => $q->where('id_plant', $plantId));
        if ($plantName !== null && trim($plantName) !== '') {
            $normalizedPlant = strtolower(trim($plantName));
            $query->whereHas('user.plant', fn ($q) => $q->whereRaw('LOWER(plant) = ?', [$normalizedPlant]));
        }
        return $query->orderBy('tanggal')->orderBy('created_at');
    }

    private function resolveDateRange(array $filters): array
    {
        if (!empty($filters['date'])) {
            $date = Carbon::createFromFormat('Y-m-d', $filters['date']);
            return [$date->copy()->startOfDay(), $date->copy()->endOfDay(), $date->format('Y-m')];
        }
        if (!empty($filters['start_date'])) {
            $from = Carbon::createFromFormat('Y-m-d', $filters['start_date'])->startOfDay();
            $to = Carbon::createFromFormat('Y-m-d', $filters['end_date'] ?? $filters['start_date'])->endOfDay();
            return [$from, $to, $from->format('Y-m')];
        }
        $month = Carbon::createFromFormat('Y-m', $filters['month'] ?? now()->format('Y-m'));
        return [$month->copy()->startOfMonth(), $month->copy()->endOfMonth(), $month->format('Y-m')];
    }

    private function transformV1(PemeriksaanSuhuRuang $record): array
    {
        $data = is_array($record->suhu_data) ? $record->suhu_data : [];
        return $this->transformRecord($record, 'food_processing', $data['cold_storage'] ?? []);
    }

    private function transformV2(PemeriksaanSuhuRuangV2 $record): array
    {
        return $this->transformRecord($record, 'cs_meat', $record->suhu_cold_storage ?? []);
    }

    private function transformRecord($record, string $source, $coldStorage): array
    {
        return [
            'source' => $source,
            'tanggal' => $record->tanggal?->format('d/m/Y'),
            'pukul' => $record->pukul ? Carbon::parse($record->pukul)->format('H:i') : null,
            'plant' => $record->user?->plant?->plant,
            'cold_storage' => $this->onlyColdStorageUnits($coldStorage),
            'tanggal_sort' => $record->tanggal?->toDateString(),
            'created_at_sort' => $record->created_at?->timestamp ?? 0,
        ];
    }

    private function onlyColdStorageUnits($value): array
    {
        $items = is_array($value) ? $value : [];
        $result = [];
        foreach ($items as $key => $item) {
            if (!is_array($item)) continue;
            $unit = (int) ($item['unit'] ?? $key);
            if ($unit < 1 || $unit > 4) continue;
            $result[(string) $unit] = [
                'setting' => $item['setting'] ?? null,
                'display' => $item['display'] ?? null,
                'actual' => $item['actual'] ?? null,
            ];
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    private function withoutSortFields(array $record): array
    {
        unset($record['source'], $record['tanggal_sort'], $record['created_at_sort']);
        return $record;
    }

    private function numericTemperature($value): ?float
    {
        $normalized = str_replace(',', '.', (string) $value);
        return $value !== null && $value !== '' && is_numeric($normalized) ? (float) $normalized : null;
    }
}
