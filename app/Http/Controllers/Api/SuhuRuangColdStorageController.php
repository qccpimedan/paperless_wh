<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PemeriksaanSuhuRuang;
use App\Models\PemeriksaanSuhuRuangV2;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SuhuRuangColdStorageController extends Controller
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    /**
     * Detail pemeriksaan suhu ruang cold storage, dipaginasi per record
     * (satu record = satu pemeriksaan, berisi hingga 4 unit cold storage).
     * Gabungan dua tabel (food_processing dan cs_meat), jadi diurutkan dan
     * dipotong per halaman di sini, bukan di database.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'month' => ['nullable', 'date_format:Y-m'],
            'plant_id' => ['nullable', 'integer'],
            'plan_id' => ['nullable', 'integer'],
            'plant_name' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'in:food_processing,cs_meat'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ]);

        $plantId = $validated['plant_id'] ?? $validated['plan_id'] ?? null;
        $plantName = isset($validated['plant_name']) ? trim($validated['plant_name']) : null;
        [$from, $to, $month] = $this->resolveDateRange($validated);
        $records = collect();

        if (($validated['source'] ?? null) !== 'cs_meat') {
            $records = $records->merge($this->queryV1($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV1($r)));
        }
        if (($validated['source'] ?? null) !== 'food_processing') {
            $records = $records->merge($this->queryV2($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV2($r)));
        }

        $records = $records->filter(fn ($r) => $r['cold_storage'] !== [])->sortBy([
            ['tanggal_sort', 'asc'],
            ['created_at_sort', 'asc'],
        ])->values();

        $total    = $records->count();
        $page     = (int) ($validated['page'] ?? 1);
        $perPage  = (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);
        $lastPage = max(1, (int) ceil($total / $perPage));

        $pageRecords = $records->forPage($page, $perPage)->values();

        return response()->json([
            'filters' => [
                'date' => $validated['date'] ?? null,
                'start_date' => $validated['start_date'] ?? $from->format('Y-m-d'),
                'end_date' => $validated['end_date'] ?? $to->format('Y-m-d'),
                'month' => $month,
                'plant_id' => $plantId,
                'plant_name' => $plantName,
                'source' => $validated['source'] ?? null,
            ],
            'count' => $total,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_rows' => $total,
                'last_page' => $lastPage,
                'has_more' => $page < $lastPage,
                'from_date' => $pageRecords->first()['tanggal'] ?? null,
                'to_date' => $pageRecords->last()['tanggal'] ?? null,
            ],
            // `source` ikut dikirim: dashboard memakainya untuk memisahkan tab Food Processing / CS Meat.
            'data' => $pageRecords->map(fn ($r) => $this->withoutSortFields($r))->values(),
        ]);
    }

    /**
     * Ringkasan jumlah pemeriksaan suhu cold storage per sumber dan plant.
     * Endpoint ini tidak memakai pagination karena hasilnya berupa agregasi.
     */
    public function summary(Request $request)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'month' => ['nullable', 'date_format:Y-m'],
            'plant_id' => ['nullable', 'integer'],
            'plan_id' => ['nullable', 'integer'],
            'plant_name' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'in:food_processing,cs_meat'],
        ]);

        $plantId = $validated['plant_id'] ?? $validated['plan_id'] ?? null;
        $plantName = isset($validated['plant_name']) ? trim($validated['plant_name']) : null;
        [$from, $to, $month] = $this->resolveDateRange($validated);
        $records = collect();

        if (($validated['source'] ?? null) !== 'cs_meat') {
            $records = $records->merge($this->queryV1($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV1($r)));
        }
        if (($validated['source'] ?? null) !== 'food_processing') {
            $records = $records->merge($this->queryV2($from, $to, $plantId, $plantName)->get()->map(fn ($r) => $this->transformV2($r)));
        }

        $records = $records->filter(fn ($r) => $r['cold_storage'] !== [])->values();
        $countBySource = $records->groupBy('source')->map->count();

        return response()->json([
            'success' => true,
            'filters' => [
                'date' => $validated['date'] ?? null,
                'start_date' => $validated['start_date'] ?? $from->format('Y-m-d'),
                'end_date' => $validated['end_date'] ?? $to->format('Y-m-d'),
                'month' => $month,
                'plant_id' => $plantId,
                'plant_name' => $plantName,
                'source' => $validated['source'] ?? null,
            ],
            'data' => [
                'count' => [
                    'food_processing' => (int) ($countBySource['food_processing'] ?? 0),
                    'cs_meat' => (int) ($countBySource['cs_meat'] ?? 0),
                    'total' => $records->count(),
                ],
                'plants' => $records->groupBy('plant')->map(function ($items, $plant) {
                    $actuals = $items->flatMap(fn ($record) => collect($record['cold_storage'])->pluck('actual'))
                        ->map(fn ($value) => $this->numericTemperature($value))
                        ->filter(fn ($value) => $value !== null)
                        ->values();

                    return [
                        'plant' => $plant,
                        'avg' => $actuals->isNotEmpty() ? round($actuals->avg(), 2) : null,
                        'records' => $items->count(),
                    ];
                })->values(),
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

        if ($plantId !== null) {
            $query->whereHas('user', fn ($q) => $q->where('id_plant', $plantId));
        }

        // Nama persis, tidak peka huruf besar/kecil (mis. "salatiga" cocok dengan "Salatiga").
        if ($plantName) {
            $query->whereHas('user.plant', fn ($q) => $q->whereRaw('LOWER(plant) = ?', [mb_strtolower($plantName)]));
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
        // Tambahkan tanggal 01 agar Carbon tidak memakai tanggal hari ini.
        // Jika hari ini tanggal 31 lalu month=2026-11, parsing Y-m dapat
        // overflow menjadi 2026-12-01 karena November tidak memiliki tanggal 31.
        $monthValue = $filters['month'] ?? now()->format('Y-m');
        $month = Carbon::createFromFormat('Y-m-d', $monthValue . '-01');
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

    /** Buang field bantu pengurutan; `source` tetap dikirim untuk tab di dashboard. */
    private function withoutSortFields(array $record): array
    {
        unset($record['tanggal_sort'], $record['created_at_sort']);
        return $record;
    }

    private function numericTemperature($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = str_replace(',', '.', trim((string) $value));

        return is_numeric($value) ? (float) $value : null;
    }
}
