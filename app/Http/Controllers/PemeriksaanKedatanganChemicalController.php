<?php

namespace App\Http\Controllers;

use App\Models\PemeriksaanKedatanganChemical;
use App\Models\Shift;
use App\Models\Chemical;
use App\Models\Produsen;
use App\Models\User;
use App\Models\Distributor;
use App\Models\Produk;
use App\Exports\SingleRecordViewExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\QcAutoApprovalService;
use Illuminate\Validation\ValidationException;
use Monarobase\CountryList\CountryListFacade as Countries;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\Traits\HasAuditController;
use App\Http\Controllers\Traits\RejectsTruncatedDynamicInput;

class PemeriksaanKedatanganChemicalController extends Controller
{
    use HasAuditController;
    use RejectsTruncatedDynamicInput;
    private function normalizeSupplierIds($value): array
    {
        if (is_array($value)) {
            $values = $value;
        } else {
            $decoded = json_decode((string) $value, true);
            $values = is_array($decoded) ? $decoded : [$value];
        }

        return array_values(array_unique(array_filter(array_map('intval', $values), fn ($id) => $id > 0)));
    }

    private function safeFuzzyMatch($a, $b)
    {
        if (!$a || !$b) return false;
        $shorter = min(strlen($a), strlen($b));
        $longer  = max(strlen($a), strlen($b));
        return $shorter >= 4 && $longer > 0 && ($shorter / $longer) >= 0.5
            && (str_contains($a, $b) || str_contains($b, $a));
    }

    public function index(Request $request)
    {
        $user = Auth::user();

        // Detect audit mode from request
        $isAuditView = $request->has('mode') && $request->mode === 'audit';

        $search = trim((string) $request->input('search', ''));

        $query = PemeriksaanKedatanganChemical::with(['user.role', 'user.plant', 'shift'])
            ->where('is_audit', $isAuditView); // Use is_audit based on mode

        if (!($user->role && strtolower($user->role->role) === 'superadmin')) {
            $query->whereHas('user', function ($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }

        if ($search !== '') {
            $matchingChemicalIds = Chemical::query()
                ->select('id')
                ->where('nama_chemical', 'like', '%' . $search . '%')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $query->where(function ($q) use ($search, $matchingChemicalIds) {
                // Konversi format d/m/Y ke Y-m-d
                $tanggalSearch = null;
                if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $search)) {
                    $parts = explode('/', $search);
                    $tanggalSearch = $parts[2] . '-' . $parts[1] . '-' . $parts[0];
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $search)) {
                    $tanggalSearch = $search;
                }

                if ($tanggalSearch) {
                    $q->whereDate('tanggal', $tanggalSearch);
                }

                $q->orWhere('status_verifikasi', 'like', '%' . $search . '%')
                    ->orWhere('verification_notes', 'like', '%' . $search . '%')
                    ->orWhere('detail_chemicals', 'like', '%' . $search . '%')
                    ->orWhereHas('shift', function ($qs) use ($search) {
                        $qs->where('shift', 'like', '%' . $search . '%');
                    });

                if (!empty($matchingChemicalIds)) {
                    $q->orWhere(function ($qj) use ($matchingChemicalIds) {
                        foreach ($matchingChemicalIds as $cid) {
                            $qj->orWhereRaw(
                                "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                [json_encode(['id_chemical' => $cid])]
                            );

                            $qj->orWhereRaw(
                                "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                [json_encode(['id_chemical' => (string) $cid])]
                            );

                            $qj->orWhere('detail_chemicals', 'like', '%"id_chemical":' . $cid . '%');
                            $qj->orWhere('detail_chemicals', 'like', '%"id_chemical":"' . $cid . '"%');
                        }
                    });
                }
            });
        }

        $query->filterSubArea($request->sub_area);

        $pemeriksaans = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25);

        
        $produkKategoriOptions = \App\Models\Produk::query()
            ->whereNotNull('kategori_code')
            ->select('kategori_code')
            ->distinct()
            ->orderBy('kategori_code')
            ->pluck('kategori_code')
            ->values();

        $produkList = \App\Models\Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

                $produkByKategori = $produkList
            ->groupBy('kategori_code')
            ->map(function ($items) {
                return $items->map(function ($p) {
                    return ['id' => $p->id, 'nama' => $p->nama_produk];
                })->values();
            });

return view('qc-sistem.pemeriksaan-kedatangan-chemical.index', compact('pemeriksaans', 'produkKategoriOptions', 'produkList', 'produkByKategori', 'isAuditView'));
    }

    public function create()
    {
        $user = Auth::user();
        
        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            $shifts = Shift::with(['user.plant'])->get();
            $chemicals = Chemical::with(['user.plant'])->get();
            $produsens = Produsen::with(['user.plant'])->get();
            $distributors = Distributor::with(['user.plant'])->get();
            $countries = Countries::getList('en', 'php');
        } else {
            $shifts = Shift::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $chemicals = Chemical::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $produsens = Produsen::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $distributors = Distributor::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $countries = Countries::getList('en', 'php');
        }

        $plantId = $user->getEffectivePlantId();

        $produkKategoriOptions = Produk::query()
            ->select('kategori_code')
            ->distinct()
            ->orderBy('kategori_code')
            ->pluck('kategori_code')
            ->values();

        if ($produkKategoriOptions->isEmpty()) {
            $produkKategoriOptions = collect(['CHEMICAL']);
        }

        $produkList = Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

        $produkByKategori = $produkList
            ->groupBy('kategori_code')
            ->map(function ($items) {
                return $items->map(function ($p) {
                    return [
                        'id' => $p->id,
                        'nama' => $p->nama_produk,
                    ];
                })->values();
            });

        $produkMeta = Produk::with([
                'produsens' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
                'distributors' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
            ])
            ->get()
            ->mapWithKeys(function ($p) {
                return [
                    $p->id => [
                        'produsen_ids' => $p->produsens->pluck('id')->values()->toArray(),
                        'produsen_names' => $p->produsens->pluck('nama_produsen')->values()->toArray(),
                        'distributor_ids' => $p->distributors->pluck('id')->values()->toArray(),
                        'distributor_names' => $p->distributors->pluck('nama_distributor')->values()->toArray(),
                    ],
                ];
            });

        $chemicalByName = $chemicals
            ->mapWithKeys(function ($c) {
                $key = strtolower(trim((string) $c->nama_chemical));
                return [$key => $c->id];
            });

        $normalizeName = function ($value) {
            $v = strtolower(trim((string) $value));
            $v = preg_replace('/[^a-z0-9]+/i', '', $v);
            return $v;
        };

        $chemicalByNorm = $chemicals
            ->mapWithKeys(function ($c) use ($normalizeName) {
                return [$normalizeName($c->nama_chemical) => $c->id];
            });

        $chemicalByProdukId = $produkList
            ->mapWithKeys(function ($p) use ($chemicalByName, $chemicalByNorm, $normalizeName) {
                $rawKey = strtolower(trim((string) $p->nama_produk));
                $normKey = $normalizeName($p->nama_produk);

                $exact = $chemicalByName[$rawKey] ?? null;
                if ($exact) {
                    return [$p->id => $exact];
                }

                $normExact = $chemicalByNorm[$normKey] ?? null;
                if ($normExact) {
                    return [$p->id => $normExact];
                }

                // Fallback partial match on normalized strings
                foreach ($chemicalByNorm as $chemNorm => $chemId) {
                    if ($this->safeFuzzyMatch($chemNorm, $normKey)) {
                        return [$p->id => $chemId];
                    }
                }

                return [$p->id => null];
            });

        return view('qc-sistem.pemeriksaan-kedatangan-chemical.create', compact('shifts', 'chemicals', 'produsens', 'distributors', 'countries', 'produkKategoriOptions', 'produkByKategori', 'produkMeta', 'chemicalByName', 'chemicalByProdukId'));
    }

    private function compressAndStoreCoa($file)
    {
        if (!$file) return null;

        $mimeType = $file->getMimeType();

        // 1. Jika PDF, langsung load & save apa adanya di memori / disk
        if ($mimeType === 'application/pdf') {
            return $file->storePublicly('kemasan-coa', 'public');
        }

        // 2. Jika bukan gambar (misal tipe lain), langsung simpan juga (meskipun fallback)
        if (!str_starts_with($mimeType, 'image/')) {
            return $file->storePublicly('kemasan-coa', 'public');
        }

        // 3. Masih gambar? Mari cek ukurannya (max: 1024KB dalam ukuran byte)
        // Kita izinkan compress otomatis di server JIKA di bawah 3MB tapi di atas ideal. 
        // Namun, script FE + PHP Post Max Size sering menangani < 1~3MB saja.
        $maxSizeBytes = 1 * 1024 * 1024; // 1 MB (contoh agar aman)
        $fileSize = $file->getSize();

        // Jika ukuran sudah OKE (< 1MB) langsung store
        if ($fileSize <= $maxSizeBytes) {
            return $file->storePublicly('kemasan-coa', 'public');
        }

        // Jika ukuran > 1MB, kita turunkan quality menjadi 60% pakai GD bawaan PHP (tanpa package luar)
        $path = $file->getRealPath();
        
        switch ($mimeType) {
            case 'image/jpeg':
            case 'image/jpg':
                $image = @imagecreatefromjpeg($path);
                break;
            case 'image/png':
                $image = @imagecreatefrompng($path);
                break;
            case 'image/webp':
                $image = @imagecreatefromwebp($path);
                break;
            case 'image/gif':
                $image = @imagecreatefromgif($path);
                break;
            default:
                // Tipe gambar aneh, skip kompresi
                return $file->storePublicly('kemasan-coa', 'public');
        }

        if (!$image) {
            // Jika rusak? Simpan aja
            return $file->storePublicly('kemasan-coa', 'public');
        }

        // Buat destinasi unik di storage public
        $filename = 'coa_cmp_' . uniqid() . '.jpg'; 
        // pastikan folder exists
        $uploadDir = storage_path('app/public/kemasan-coa');
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        $destinationPath = $uploadDir . '/' . $filename;

        // Save 60% quality always as JPEG to reduce PDF mapping later/ukuran
        imagejpeg($image, $destinationPath, 60);
        imagedestroy($image);

        return 'kemasan-coa/' . $filename;
    }

    private function checkPlantAccess($pemeriksaan)
    {
        $user = Auth::user();
        
        if (!($user->role && strtolower($user->role->role) === 'superadmin')) {
            if ($pemeriksaan->user->id_plant !== $user->getEffectivePlantId()) {
                abort(403, 'Unauthorized access to different plant data.');
            }
        }
    }

    public function store(Request $request)
    {
        $inputProdukIds = $request->input('id_produk', []);
        $inputChemicalIds = $request->input('id_chemical', []);
        $this->rejectMismatchedDynamicArrayLengths($request, 'id_produk', [
            'id_chemical', 'kondisi_chemical', 'id_produsen', 'negara_produsen',
            'id_distributor', 'kode_produksi', 'expire_date', 'jumlah_datang',
            'unit_datang', 'jumlah_sampling', 'unit_sampling',
            'kondisi_fisik_kemasan', 'kondisi_fisik_warna',
            'persyaratan_dokumen_halal', 'coa', 'status_baris', 'keterangan',
        ]);

        if (is_array($inputProdukIds) && is_array($inputChemicalIds)) {
            $produkRows = Produk::query()
                ->select(['id', 'nama_produk'])
                ->whereIn('id', array_filter($inputProdukIds))
                ->get();

            $produkNameById = $produkRows
                ->mapWithKeys(function ($p) {
                    return [$p->id => strtolower(trim((string) $p->nama_produk))];
                });

            $produkRawNameById = $produkRows
                ->mapWithKeys(function ($p) {
                    return [$p->id => (string) $p->nama_produk];
                });

            $user = Auth::user();

            if ($user->role && strtolower($user->role->role) === 'superadmin') {
                $chemicalRows = Chemical::query()
                    ->select(['id', 'nama_chemical'])
                    ->get();
            } else {
                $chemicalRows = Chemical::query()
                    ->select(['id', 'nama_chemical'])
                    ->whereHas('user', function ($q) use ($user) {
                        $q->where('id_plant', $user->getEffectivePlantId());
                    })
                    ->get();
            }

            $chemicalIdByName = $chemicalRows
                ->mapWithKeys(function ($c) {
                    return [strtolower(trim((string) $c->nama_chemical)) => $c->id];
                });

            $normalizeName = function ($value) {
                $v = strtolower(trim((string) $value));
                $v = preg_replace('/[^a-z0-9]+/i', '', $v);
                return $v;
            };

            $chemicalIdByNorm = $chemicalRows
                ->mapWithKeys(function ($c) use ($normalizeName) {
                    return [$normalizeName($c->nama_chemical) => $c->id];
                });

            $mappedChemicalIds = [];
            $missingMapErrors = [];
            foreach ($inputProdukIds as $idx => $produkId) {
                $produkKey = $produkNameById[(int) $produkId] ?? null;
                $produkRawName = $produkRawNameById[(int) $produkId] ?? null;
                $currentChemicalId = $inputChemicalIds[$idx] ?? null;

                if (!empty($currentChemicalId)) {
                    $mappedChemicalIds[$idx] = $currentChemicalId;
                    continue;
                }

                $mapped = $produkKey ? ($chemicalIdByName[$produkKey] ?? null) : null;
                if (!$mapped && $produkKey) {
                    $normProdukKey = $normalizeName($produkKey);
                    $mapped = $chemicalIdByNorm[$normProdukKey] ?? null;
                }

                if (!$mapped && $produkKey) {
                    $normProdukKey = $normalizeName($produkKey);
                    foreach ($chemicalIdByNorm as $chemNorm => $chemId) {
                        if ($this->safeFuzzyMatch($chemNorm, $normProdukKey)) {
                            $mapped = $chemId;
                            break;
                        }
                    }
                }

                if (!$mapped && $produkRawName) {
                    $createPayload = [
                        'id_user' => $user->id,
                        'nama_chemical' => $produkRawName,
                    ];

                    $incomingProdusen = $this->normalizeSupplierIds($request->input('id_produsen.' . $idx));
                    if (!empty($incomingProdusen)) {
                        $createPayload['id_produsen'] = $incomingProdusen[0];
                    }

                    $incomingDistributor = $this->normalizeSupplierIds($request->input('id_distributor.' . $idx));
                    if (!empty($incomingDistributor)) {
                        $createPayload['id_distributor'] = $incomingDistributor[0];
                    }

                    $createdChemical = Chemical::create($createPayload);
                    $mapped = $createdChemical->id;
                }

                if (!$mapped) {
                    $missingMapErrors['id_chemical.' . $idx] = 'Produk "' . ($produkRawName ?? $produkKey ?? '-') . '" belum terhubung ke master Chemical dan tidak bisa dibuat otomatis. Silakan cek master Chemical.';
                }

                $mappedChemicalIds[$idx] = $mapped;
            }

            $request->merge([
                'id_chemical' => $mappedChemicalIds,
            ]);

            if (!empty($missingMapErrors)) {
                throw ValidationException::withMessages($missingMapErrors);
            }
        }

        $request->validate([
            'tanggal' => 'required|date',
            'jenis_mobil' => 'nullable|string|max:255',
            'no_mobil' => 'nullable|string|max:255',
            'nama_supir' => 'nullable|string|max:255',
            'id_shift' => 'nullable|exists:shifts,id',
            // Validasi array untuk dynamic rows
            'id_chemical' => 'required|array',
            'id_chemical.*' => 'required|exists:chemicals,id',
            'kondisi_chemical' => 'nullable|array',
            'id_produsen' => 'nullable|array',
            'negara_produsen' => 'nullable|array',
            'id_distributor' => 'nullable|array',
            'kode_produksi' => 'nullable|array',
            'expire_date' => 'nullable|array',
            'jumlah_datang' => 'nullable|array',
            'unit_datang' => 'nullable|array',
            'unit_datang.*' => 'nullable|string|in:kg,gram,pcs,roll,karung,box,lembar,liter,pail',
            'jumlah_sampling' => 'nullable|array',
            'unit_sampling' => 'nullable|array',
            'unit_sampling.*' => 'nullable|string|in:kg,gram,pcs,roll,karung,box,lembar,liter,pail',
            'kondisi_fisik_kemasan' => 'nullable|array',
            'kondisi_fisik_warna' => 'nullable|array',
            'persyaratan_dokumen_halal' => 'nullable|array',
            'coa' => 'nullable|array',
            'status_baris' => 'required|array',
            'status_baris.*' => 'required|in:Release,Hold,Retur',
            'keterangan' => 'nullable|array',
            'image_chemical' => 'nullable|array',
            'image_chemical.*' => 'nullable|image|max:3072',
            'file_coa' => 'nullable|array',
            'file_coa.*' => 'nullable|mimes:pdf,jpg,jpeg,png,webp|max:3072',
            'file_coa_img' => 'nullable|array',
            'file_coa_img.*' => 'nullable|image|max:3072',
        ]);

        // Process kondisi mobil (11 items)
        $kondisiMobil = [
            'bersih' => $request->input('kondisi_mobil.bersih') === '1',
            'bebas_hama' => $request->input('kondisi_mobil.bebas_hama') === '1',
            'tidak_kondensasi' => $request->input('kondisi_mobil.tidak_kondensasi') === '1',
            'bebas_produk_halal' => $request->input('kondisi_mobil.bebas_produk_halal') === '1',
            'tidak_berbau' => $request->input('kondisi_mobil.tidak_berbau') === '1',
            'tidak_ada_sampah' => $request->input('kondisi_mobil.tidak_ada_sampah') === '1',
            'tidak_ada_mikroba' => $request->input('kondisi_mobil.tidak_ada_mikroba') === '1',
            'lampu_cover_utuh' => $request->input('kondisi_mobil.lampu_cover_utuh') === '1',
            'pallet_utuh' => $request->input('kondisi_mobil.pallet_utuh') === '1',
            'tertutup_rapat' => $request->input('kondisi_mobil.tertutup_rapat') === '1',
            'bebas_kontaminan' => $request->input('kondisi_mobil.bebas_kontaminan') === '1',
        ];

        // Process detail chemicals dari dynamic rows
        $detailChemicals = [];
        $idChemicals = $request->input('id_chemical', []);
        $uploadedImages = (array) $request->file('image_chemical', []);
        
        foreach ($idChemicals as $index => $idChemical) {
            $uploadedImage = $uploadedImages[$index] ?? null;
            $imagePath = $uploadedImage ? $uploadedImage->storePublicly('pemeriksaan-chemical/images', 'public') : null;

            // Proses upload file COA per baris
            $coaFile = $request->file("file_coa_img.{$index}") ?? $request->file("file_coa.{$index}");
            $coaPath = $this->compressAndStoreCoa($coaFile);

            $detailChemicals[] = [
                'id_chemical' => $idChemical,
                'kondisi_chemical' => $request->input('kondisi_chemical.' . $index),
                'id_produsen' => $this->normalizeSupplierIds($request->input('id_produsen.' . $index)),
                'negara_produsen' => $request->input('negara_produsen.' . $index),
                'id_distributor' => $this->normalizeSupplierIds($request->input('id_distributor.' . $index)),
                'kode_produksi' => $request->input('kode_produksi.' . $index),
                'expire_date' => $request->input('expire_date.' . $index),
                'jumlah_datang' => $request->input('jumlah_datang.' . $index),
                'unit_datang' => !empty($request->input('unit_datang.' . $index)) ? [$request->input('unit_datang.' . $index)] : [],
                'jumlah_sampling' => $request->input('jumlah_sampling.' . $index),
                'unit_sampling' => !empty($request->input('unit_sampling.' . $index)) ? [$request->input('unit_sampling.' . $index)] : [],
                'image_chemical' => $imagePath,
                'file_coa' => $coaPath,
                'kondisi_fisik' => [
                    'kemasan' => $request->input('kondisi_fisik_kemasan.' . $index) === '1',
                    'warna' => $request->input('kondisi_fisik_warna.' . $index) === '1',
                ],
                'persyaratan_dokumen_halal' => $request->input('persyaratan_dokumen_halal.' . $index) === '1',
                'coa' => $request->input('coa.' . $index) === '1',
                'status' => $request->input('status_baris.' . $index),
                'keterangan' => $request->input('keterangan.' . $index),
            ];
        }

        // Create data
        $data = [
            'id_user' => Auth::id(),
            'id_shift' => $request->input('id_shift'),
            'tanggal' => $request->input('tanggal'),
            'jenis_mobil' => $request->input('jenis_mobil'),
            'no_mobil' => $request->input('no_mobil'),
            'nama_supir' => $request->input('nama_supir'),
            'segel_gembok' => $request->input('segel_gembok'),
            'no_segel' => $request->input('no_segel'),
            'kondisi_mobil' => $kondisiMobil,
            'detail_chemicals' => $detailChemicals,
        ];

        $pemeriksaan = PemeriksaanKedatanganChemical::create($data);
        app(QcAutoApprovalService::class)->applyOnCreate($pemeriksaan);

        return redirect()->route('pemeriksaan-chemical.index')
            ->with('success', 'Data pemeriksaan kedatangan chemical berhasil ditambahkan!');
    }

    public function show(PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);
        
        // Load hanya relasi yang masih digunakan (tidak ada relasi chemical, produsen, distributor lagi)
        $pemeriksaanChemical->load(['user.plant', 'shift']);

        $user = Auth::user();
        $plantId = $user->getEffectivePlantId();

        $produkList = Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

        $produkMeta = Produk::with([
                'produsens' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
                'distributors' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
            ])
            ->get()
            ->mapWithKeys(function ($p) {
                return [
                    $p->id => [
                        'produsen_ids' => $p->produsens->pluck('id')->values()->toArray(),
                        'produsen_names' => $p->produsens->pluck('nama_produsen')->values()->toArray(),
                        'distributor_ids' => $p->distributors->pluck('id')->values()->toArray(),
                        'distributor_names' => $p->distributors->pluck('nama_distributor')->values()->toArray(),
                    ],
                ];
            });

        $produkByName = $produkList
            ->mapWithKeys(function ($p) {
                $key = strtolower(trim((string) $p->nama_produk));
                return [$key => ['id' => $p->id, 'kategori_code' => $p->kategori_code]];
            });

        $chemicals = Chemical::query()->select(['id', 'nama_chemical'])->get();
        $produkByChemicalId = $chemicals
            ->mapWithKeys(function ($c) use ($produkByName) {
                $key = strtolower(trim((string) $c->nama_chemical));
                $produk = $produkByName[$key] ?? null;
                return [
                    $c->id => [
                        'id_produk' => $produk['id'] ?? null,
                        'kategori_code' => $produk['kategori_code'] ?? null,
                    ],
                ];
            });

        $produkNamaById = $produkList->pluck('nama_produk', 'id')->all();
        $allSupplierIds = collect($pemeriksaanChemical->detail_chemicals ?? [])->flatMap(function ($detail) {
            return array_merge($this->normalizeSupplierIds($detail['id_produsen'] ?? null), $this->normalizeSupplierIds($detail['id_distributor'] ?? null));
        })->unique()->values();
        $produsenNamesById = Produsen::whereIn('id', $allSupplierIds)->pluck('nama_produsen', 'id')->all();
        $distributorNamesById = Distributor::whereIn('id', $allSupplierIds)->pluck('nama_distributor', 'id')->all();
        
        return view('qc-sistem.pemeriksaan-kedatangan-chemical.show', compact('pemeriksaanChemical', 'produkMeta', 'produkByChemicalId', 'produkNamaById', 'produsenNamesById', 'distributorNamesById'));
    }

    public function edit(PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);
        
        $user = Auth::user();
        
        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            $shifts = Shift::with(['user.plant'])->get();
            $chemicals = Chemical::with(['user.plant'])->get();
            $produsens = Produsen::with(['user.plant'])->get();
            $distributors = Distributor::with(['user.plant'])->get();
        } else {
            $shifts = Shift::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $chemicals = Chemical::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $produsens = Produsen::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
            
            $distributors = Distributor::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
        }
        
        $countries = Countries::getList('en', 'php');

        $plantId = $user->getEffectivePlantId();

        $produkKategoriOptions = Produk::query()
            ->select('kategori_code')
            ->distinct()
            ->orderBy('kategori_code')
            ->pluck('kategori_code')
            ->values();

        if ($produkKategoriOptions->isEmpty()) {
            $produkKategoriOptions = collect(['CHEMICAL']);
        }

        $produkList = Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

        $produkByKategori = $produkList
            ->groupBy('kategori_code')
            ->map(function ($items) {
                return $items->map(function ($p) {
                    return [
                        'id' => $p->id,
                        'nama' => $p->nama_produk,
                    ];
                })->values();
            });

        $produkMeta = Produk::with([
                'produsens' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
                'distributors' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
            ])
            ->get()
            ->mapWithKeys(function ($p) {
                return [
                    $p->id => [
                        'produsen_ids' => $p->produsens->pluck('id')->values()->toArray(),
                        'produsen_names' => $p->produsens->pluck('nama_produsen')->values()->toArray(),
                        'distributor_ids' => $p->distributors->pluck('id')->values()->toArray(),
                        'distributor_names' => $p->distributors->pluck('nama_distributor')->values()->toArray(),
                    ],
                ];
            });

        $chemicalByName = $chemicals
            ->mapWithKeys(function ($c) {
                $key = strtolower(trim((string) $c->nama_chemical));
                return [$key => $c->id];
            });

        $produkByName = $produkList
            ->mapWithKeys(function ($p) {
                $key = strtolower(trim((string) $p->nama_produk));
                return [$key => ['id' => $p->id, 'kategori_code' => $p->kategori_code]];
            });

        $detailChemicalIds = collect($pemeriksaanChemical->detail_chemicals ?? [])
            ->pluck('id_chemical')
            ->filter()
            ->unique()
            ->values();
        $detailChemicalRows = Chemical::query()
            ->whereIn('id', $detailChemicalIds)
            ->get(['id', 'nama_chemical']);
        $chemicalNamesById = $detailChemicalRows->pluck('nama_chemical', 'id');
        $chemicalRowsForMapping = $chemicals
            ->concat($detailChemicalRows)
            ->unique('id')
            ->values();

        $normalizeName = function ($value) {
            $v = strtolower(trim((string) $value));
            return preg_replace('/[^a-z0-9]+/i', '', $v);
        };

        $produkByChemicalId = $chemicalRowsForMapping
            ->mapWithKeys(function ($c) use ($produkByName, $produkList, $normalizeName) {
                $key = strtolower(trim((string) $c->nama_chemical));
                $produk = $produkByName[$key] ?? null;

                if (!$produk) {
                    $normalizedChemicalName = $normalizeName($c->nama_chemical);
                    $matches = $produkList->filter(function ($candidate) use ($normalizedChemicalName, $normalizeName) {
                        $normalizedProductName = $normalizeName($candidate->nama_produk);
                        return strlen($normalizedChemicalName) >= 4
                            && (str_contains($normalizedProductName, $normalizedChemicalName)
                                || $this->safeFuzzyMatch($normalizedChemicalName, $normalizedProductName));
                    });

                    // Gunakan fuzzy match hanya jika unik agar tidak memilih produk yang ambigu.
                    if ($matches->count() === 1) {
                        $match = $matches->first();
                        $produk = ['id' => $match->id, 'kategori_code' => $match->kategori_code];
                    }
                }

                return [
                    $c->id => [
                        'id_produk' => $produk['id'] ?? null,
                        'kategori_code' => $produk['kategori_code'] ?? null,
                    ],
                ];
            });

        $chemicalByNorm = $chemicals
            ->mapWithKeys(function ($c) use ($normalizeName) {
                return [$normalizeName($c->nama_chemical) => $c->id];
            });

        $chemicalByProdukId = $produkList
            ->mapWithKeys(function ($p) use ($chemicalByName, $chemicalByNorm, $normalizeName) {
                $rawKey = strtolower(trim((string) $p->nama_produk));
                $normKey = $normalizeName($p->nama_produk);

                $exact = $chemicalByName[$rawKey] ?? null;
                if ($exact) {
                    return [$p->id => $exact];
                }

                $normExact = $chemicalByNorm[$normKey] ?? null;
                if ($normExact) {
                    return [$p->id => $normExact];
                }

                foreach ($chemicalByNorm as $chemNorm => $chemId) {
                    if ($this->safeFuzzyMatch($chemNorm, $normKey)) {
                        return [$p->id => $chemId];
                    }
                }

                return [$p->id => null];
            });

        return view('qc-sistem.pemeriksaan-kedatangan-chemical.edit', compact('pemeriksaanChemical', 'shifts', 'chemicals', 'produsens', 'distributors', 'countries', 'produkKategoriOptions', 'produkByKategori', 'produkMeta', 'chemicalByName', 'produkByChemicalId', 'chemicalByProdukId', 'chemicalNamesById'));
    }

    public function createRow(PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);

        $user = Auth::user();

        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            $chemicals = Chemical::with(['user.plant'])->get();
            $produsens = Produsen::with(['user.plant'])->get();
            $distributors = Distributor::with(['user.plant'])->get();
        } else {
            $chemicals = Chemical::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();

            $produsens = Produsen::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();

            $distributors = Distributor::whereHas('user', function ($query) use ($user) {
                $query->where('id_plant', $user->getEffectivePlantId());
            })->with(['user.plant'])->get();
        }

        $countries = Countries::getList('en', 'php');

        $plantId = $user->getEffectivePlantId();

        $produkKategoriOptions = Produk::query()
            ->select('kategori_code')
            ->distinct()
            ->orderBy('kategori_code')
            ->pluck('kategori_code')
            ->values();

        if ($produkKategoriOptions->isEmpty()) {
            $produkKategoriOptions = collect(['CHEMICAL']);
        }

        $produkList = Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

        $produkByKategori = $produkList
            ->groupBy('kategori_code')
            ->map(function ($items) {
                return $items->map(function ($p) {
                    return [
                        'id' => $p->id,
                        'nama' => $p->nama_produk,
                    ];
                })->values();
            });

        $produkMeta = Produk::with([
                'produsens' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
                'distributors' => function ($q) use ($plantId) {
                    if ($plantId) {
                        $q->wherePivot('id_plant', $plantId);
                    }
                },
            ])
            ->get()
            ->mapWithKeys(function ($p) {
                return [
                    $p->id => [
                        'produsen_ids' => $p->produsens->pluck('id')->values()->toArray(),
                        'produsen_names' => $p->produsens->pluck('nama_produsen')->values()->toArray(),
                        'distributor_ids' => $p->distributors->pluck('id')->values()->toArray(),
                        'distributor_names' => $p->distributors->pluck('nama_distributor')->values()->toArray(),
                    ],
                ];
            });

        $chemicalByName = $chemicals
            ->mapWithKeys(function ($c) {
                $key = strtolower(trim((string) $c->nama_chemical));
                return [$key => $c->id];
            });

        $normalizeName = function ($value) {
            $v = strtolower(trim((string) $value));
            $v = preg_replace('/[^a-z0-9]+/i', '', $v);
            return $v;
        };

        $chemicalByNorm = $chemicals
            ->mapWithKeys(function ($c) use ($normalizeName) {
                return [$normalizeName($c->nama_chemical) => $c->id];
            });

        $chemicalByProdukId = $produkList
            ->mapWithKeys(function ($p) use ($chemicalByName, $chemicalByNorm, $normalizeName) {
                $rawKey = strtolower(trim((string) $p->nama_produk));
                $normKey = $normalizeName($p->nama_produk);

                $exact = $chemicalByName[$rawKey] ?? null;
                if ($exact) {
                    return [$p->id => $exact];
                }

                $normExact = $chemicalByNorm[$normKey] ?? null;
                if ($normExact) {
                    return [$p->id => $normExact];
                }

                foreach ($chemicalByNorm as $chemNorm => $chemId) {
                    if ($this->safeFuzzyMatch($chemNorm, $normKey)) {
                        return [$p->id => $chemId];
                    }
                }

                return [$p->id => null];
            });

        return view('qc-sistem.pemeriksaan-kedatangan-chemical.tambah-baris', compact(
            'pemeriksaanChemical',
            'chemicals',
            'produsens',
            'distributors',
            'countries',
            'produkKategoriOptions',
            'produkByKategori',
            'produkMeta',
            'chemicalByName',
            'chemicalByProdukId'
        ));
    }

    public function storeRow(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);

        $inputProdukId = $request->input('id_produk');
        $inputChemicalId = $request->input('id_chemical');

        if (!empty($inputProdukId)) {
            $produk = Produk::query()->select(['id', 'nama_produk'])->find($inputProdukId);
            $user = Auth::user();

            if ($produk) {
                if ($user->role && strtolower($user->role->role) === 'superadmin') {
                    $chemicalRows = Chemical::query()->select(['id', 'nama_chemical'])->get();
                } else {
                    $chemicalRows = Chemical::query()
                        ->select(['id', 'nama_chemical'])
                        ->whereHas('user', function ($q) use ($user) {
                            $q->where('id_plant', $user->getEffectivePlantId());
                        })
                        ->get();
                }

                $chemicalIdByName = $chemicalRows
                    ->mapWithKeys(function ($c) {
                        return [strtolower(trim((string) $c->nama_chemical)) => $c->id];
                    });

                $normalizeName = function ($value) {
                    $v = strtolower(trim((string) $value));
                    $v = preg_replace('/[^a-z0-9]+/i', '', $v);
                    return $v;
                };

                $chemicalIdByNorm = $chemicalRows
                    ->mapWithKeys(function ($c) use ($normalizeName) {
                        return [$normalizeName($c->nama_chemical) => $c->id];
                    });

                $produkKey = strtolower(trim((string) $produk->nama_produk));
                $mapped = $chemicalIdByName[$produkKey] ?? null;
                if (!$mapped) {
                    $normKey = $normalizeName($produkKey);
                    $mapped = $chemicalIdByNorm[$normKey] ?? null;
                }
                if (!$mapped) {
                    $normKey = $normalizeName($produkKey);
                    foreach ($chemicalIdByNorm as $chemNorm => $chemId) {
                        if ($this->safeFuzzyMatch($chemNorm, $normKey)) {
                            $mapped = $chemId;
                            break;
                        }
                    }
                }

                if (!$mapped) {
                    $createPayload = [
                        'id_user' => $user->id,
                        'nama_chemical' => (string) $produk->nama_produk,
                    ];

                    $incomingProdusen = $this->normalizeSupplierIds($request->input('id_produsen'));
                    if (!empty($incomingProdusen)) {
                        $createPayload['id_produsen'] = $incomingProdusen[0];
                    }

                    $incomingDistributor = $this->normalizeSupplierIds($request->input('id_distributor'));
                    if (!empty($incomingDistributor)) {
                        $createPayload['id_distributor'] = $incomingDistributor[0];
                    }

                    $createdChemical = Chemical::create($createPayload);
                    $mapped = $createdChemical->id;
                }

                if (!empty($mapped)) {
                    $request->merge(['id_chemical' => $mapped]);
                } elseif (!empty($inputChemicalId)) {
                    $request->merge(['id_chemical' => $inputChemicalId]);
                }
            }
        }

        $request->validate([
            'status_baris' => 'required|in:Release,Hold,Retur',
            'kategori_code' => 'required|string',
            'id_produk' => 'required|exists:produks,id',
            'id_chemical' => 'required|exists:chemicals,id',
            'kondisi_chemical' => 'nullable|string|max:255',
            'id_produsen' => 'nullable|exists:produsens,id',
            'negara_produsen' => 'nullable|string|max:255',
            'id_distributor' => 'nullable|exists:distributors,id',
            'kode_produksi' => 'nullable|string|max:255',
            'expire_date' => 'nullable|date',
            'jumlah_datang' => 'nullable|string|max:255',
            'jumlah_sampling' => 'nullable|string|max:255',
            'kondisi_fisik_kemasan' => 'nullable|in:0,1',
            'kondisi_fisik_warna' => 'nullable|in:0,1',
            'persyaratan_dokumen_halal' => 'nullable|in:0,1',
            'coa' => 'nullable|in:0,1',
            'keterangan' => 'nullable|string|max:500',
            'image_chemical' => 'nullable|image|max:1024',
        ]);

        $detailChemicals = $pemeriksaanChemical->detail_chemicals ?? [];
        if (!is_array($detailChemicals)) {
            $detailChemicals = [];
        }

        $uploadedCoa = $request->file('file_coa_img') ?? $request->file('file_coa');
        $coaPath = $uploadedCoa ? $this->compressAndStoreCoa($uploadedCoa) : null;

        $newRow = [
            'id_chemical' => $request->input('id_chemical'),
            'kondisi_chemical' => $request->input('kondisi_chemical'),
            'id_produsen' => $request->input('id_produsen'),
            'negara_produsen' => $request->input('negara_produsen'),
            'id_distributor' => $request->input('id_distributor'),
            'kode_produksi' => $request->input('kode_produksi'),
            'expire_date' => $request->input('expire_date'),
            'jumlah_datang' => $request->input('jumlah_datang'),
            'jumlah_sampling' => $request->input('jumlah_sampling'),
            'image_chemical' => ($request->file('image_chemical'))
                ? $request->file('image_chemical')->storePublicly('pemeriksaan-chemical/images', 'public')
                : null,
            'file_coa' => $coaPath,
            'kondisi_fisik' => [
                'kemasan' => $request->input('kondisi_fisik_kemasan') === '1',
                'warna' => $request->input('kondisi_fisik_warna') === '1',
            ],
            'persyaratan_dokumen_halal' => $request->input('persyaratan_dokumen_halal') === '1',
            'coa' => $request->input('coa') === '1',
            'status' => $request->input('status_baris'),
            'keterangan' => $request->input('keterangan'),
        ];

        $detailChemicals[] = $newRow;

        $pemeriksaanChemical->update([
            'detail_chemicals' => $detailChemicals,
        ]);

        return redirect()->route('pemeriksaan-chemical.index')
            ->with('success', 'Baris chemical berhasil ditambahkan!');
    }

    public function update(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);

        $this->rejectMismatchedDynamicArrayLengths($request, 'id_produk', [
            'id_chemical', 'kondisi_chemical', 'id_produsen', 'negara_produsen',
            'id_distributor', 'kode_produksi', 'expire_date', 'jumlah_datang',
            'unit_datang', 'jumlah_sampling', 'unit_sampling',
            'kondisi_fisik_kemasan', 'kondisi_fisik_warna',
            'persyaratan_dokumen_halal', 'coa', 'status_baris', 'keterangan',
        ]);

        $inputProdukIds = $request->input('id_produk', []);
        $inputChemicalIds = $request->input('id_chemical', []);

        if (is_array($inputProdukIds) && is_array($inputChemicalIds)) {
            $produkRows = Produk::query()
                ->select(['id', 'nama_produk'])
                ->whereIn('id', array_filter($inputProdukIds))
                ->get();

            $produkNameById = $produkRows
                ->mapWithKeys(function ($p) {
                    return [$p->id => strtolower(trim((string) $p->nama_produk))];
                });

            $produkRawNameById = $produkRows
                ->mapWithKeys(function ($p) {
                    return [$p->id => (string) $p->nama_produk];
                });

            $user = Auth::user();

            if ($user->role && strtolower($user->role->role) === 'superadmin') {
                $chemicalRows = Chemical::query()
                    ->select(['id', 'nama_chemical'])
                    ->get();
            } else {
                $chemicalRows = Chemical::query()
                    ->select(['id', 'nama_chemical'])
                    ->whereHas('user', function ($q) use ($user) {
                        $q->where('id_plant', $user->getEffectivePlantId());
                    })
                    ->get();
            }

            $chemicalIdByName = $chemicalRows
                ->mapWithKeys(function ($c) {
                    return [strtolower(trim((string) $c->nama_chemical)) => $c->id];
                });

            $normalizeName = function ($value) {
                $v = strtolower(trim((string) $value));
                $v = preg_replace('/[^a-z0-9]+/i', '', $v);
                return $v;
            };

            $chemicalIdByNorm = $chemicalRows
                ->mapWithKeys(function ($c) use ($normalizeName) {
                    return [$normalizeName($c->nama_chemical) => $c->id];
                });

            $mappedChemicalIds = [];
            $missingMapErrors = [];
            foreach ($inputProdukIds as $idx => $produkId) {
                $produkKey = $produkNameById[(int) $produkId] ?? null;
                $produkRawName = $produkRawNameById[(int) $produkId] ?? null;
                $currentChemicalId = $inputChemicalIds[$idx] ?? null;

                // Always prefer mapping based on the selected product.
                $mapped = $produkKey ? ($chemicalIdByName[$produkKey] ?? null) : null;
                if (!$mapped && $produkKey) {
                    $normProdukKey = $normalizeName($produkKey);
                    $mapped = $chemicalIdByNorm[$normProdukKey] ?? null;
                }

                if (!$mapped && $produkKey) {
                    $normProdukKey = $normalizeName($produkKey);
                    foreach ($chemicalIdByNorm as $chemNorm => $chemId) {
                        if ($this->safeFuzzyMatch($chemNorm, $normProdukKey)) {
                            $mapped = $chemId;
                            break;
                        }
                    }
                }

                // If there is still no mapping, auto-create chemical master using product name.
                if (!$mapped && $produkRawName) {
                    $createPayload = [
                        'id_user' => $user->id,
                        'nama_chemical' => $produkRawName,
                    ];

                    $incomingProdusen = $this->normalizeSupplierIds($request->input('id_produsen.' . $idx));
                    if (!empty($incomingProdusen)) {
                        $createPayload['id_produsen'] = $incomingProdusen[0];
                    }

                    $incomingDistributor = $this->normalizeSupplierIds($request->input('id_distributor.' . $idx));
                    if (!empty($incomingDistributor)) {
                        $createPayload['id_distributor'] = $incomingDistributor[0];
                    }

                    $createdChemical = Chemical::create($createPayload);
                    $mapped = $createdChemical->id;
                    $chemicalIdByName->put($produkKey, $mapped);
                    $chemicalIdByNorm->put($normalizeName($produkKey), $mapped);
                }

                if (!$mapped && !empty($currentChemicalId)) {
                    // As a last resort, keep the submitted chemical id.
                    $mapped = $currentChemicalId;
                }

                if (!$mapped) {
                    $missingMapErrors['id_chemical.' . $idx] = 'Produk "' . ($produkRawName ?? $produkKey ?? '-') . '" belum terhubung ke master Chemical dan tidak bisa dibuat otomatis. Silakan cek master Chemical.';
                }

                $mappedChemicalIds[$idx] = $mapped;
            }

            $request->merge([
                'id_chemical' => $mappedChemicalIds,
            ]);

            if (!empty($missingMapErrors)) {
                throw ValidationException::withMessages($missingMapErrors);
            }
        }
        
        $request->validate([
            'tanggal' => 'required|date',
            'jenis_mobil' => 'nullable|string|max:255',
            'no_mobil' => 'nullable|string|max:255',
            'nama_supir' => 'nullable|string|max:255',
            'id_shift' => 'nullable|exists:shifts,id',
            'id_produk' => 'required|array',
            // Baris Chemical lama belum tentu memiliki pasangan di master Produk.
            // Saat edit, pertahankan id_chemical lama jika produk tidak tersedia.
            'id_produk.*' => 'nullable|exists:produks,id',
            // Validasi array untuk dynamic rows
            'id_chemical' => 'required|array',
            'id_chemical.*' => 'required|exists:chemicals,id',
            'kondisi_chemical' => 'nullable|array',
            'id_produsen' => 'nullable|array',
            'negara_produsen' => 'nullable|array',
            'id_distributor' => 'nullable|array',
            'kode_produksi' => 'nullable|array',
            'expire_date' => 'nullable|array',
            'jumlah_datang' => 'nullable|array',
            'unit_datang' => 'nullable|array',
            'unit_datang.*' => 'nullable|string|in:kg,gram,pcs,roll,karung,box,lembar,liter,pail',
            'jumlah_sampling' => 'nullable|array',
            'unit_sampling' => 'nullable|array',
            'unit_sampling.*' => 'nullable|string|in:kg,gram,pcs,roll,karung,box,lembar,liter,pail',
            'kondisi_fisik_kemasan' => 'nullable|array',
            'kondisi_fisik_warna' => 'nullable|array',
            'persyaratan_dokumen_halal' => 'nullable|array',
            'coa' => 'nullable|array',
            'status_baris' => 'required|array',
            'status_baris.*' => 'required|in:Release,Hold,Retur',
            'keterangan' => 'nullable|array',
            'image_chemical' => 'nullable|array',
            'image_chemical.*' => 'nullable|image|max:3072',
            'file_coa' => 'nullable|array',
            'file_coa.*' => 'nullable|mimes:pdf,jpg,jpeg,png,webp|max:3072',
            'file_coa_img' => 'nullable|array',
            'file_coa_img.*' => 'nullable|image|max:3072',
            'detail_origin_index' => 'nullable|array',
        ]);

        // Process kondisi mobil (11 items)
        $kondisiMobil = [
            'bersih' => $request->input('kondisi_mobil.bersih') === '1',
            'bebas_hama' => $request->input('kondisi_mobil.bebas_hama') === '1',
            'tidak_kondensasi' => $request->input('kondisi_mobil.tidak_kondensasi') === '1',
            'bebas_produk_halal' => $request->input('kondisi_mobil.bebas_produk_halal') === '1',
            'tidak_berbau' => $request->input('kondisi_mobil.tidak_berbau') === '1',
            'tidak_ada_sampah' => $request->input('kondisi_mobil.tidak_ada_sampah') === '1',
            'tidak_ada_mikroba' => $request->input('kondisi_mobil.tidak_ada_mikroba') === '1',
            'lampu_cover_utuh' => $request->input('kondisi_mobil.lampu_cover_utuh') === '1',
            'pallet_utuh' => $request->input('kondisi_mobil.pallet_utuh') === '1',
            'tertutup_rapat' => $request->input('kondisi_mobil.tertutup_rapat') === '1',
            'bebas_kontaminan' => $request->input('kondisi_mobil.bebas_kontaminan') === '1',
        ];

        // Process detail chemicals dari dynamic rows
        $detailChemicals = [];
        $idChemicals = $request->input('id_chemical', []);
        $uploadedImages = (array) $request->file('image_chemical', []);
        $uploadedCoas = (array) $request->file('file_coa', []);
        $uploadedCoaImgs = (array) $request->file('file_coa_img', []);

        $existingDetails = $pemeriksaanChemical->detail_chemicals;
        if (!is_array($existingDetails)) {
            $existingDetails = [];
        }

        foreach ($idChemicals as $index => $idChemical) {
            $uploadedImage = $request->file("image_chemical.{$index}") ?? ($uploadedImages[$index] ?? null);
            $origIdx = $request->input('detail_origin_index.' . $index);
            $existingDetail = ($origIdx !== null && $origIdx !== '')
                ? ($existingDetails[(int) $origIdx] ?? [])
                : [];
            $existingImage = $existingDetail['image_chemical'] ?? null;
            $imagePath = $uploadedImage
                ? $uploadedImage->storePublicly('pemeriksaan-chemical/images', 'public')
                : $existingImage;

            $uploadedFile = $request->file("file_coa_img.{$index}") ?? $request->file("file_coa.{$index}") ?? ($uploadedCoaImgs[$index] ?? $uploadedCoas[$index] ?? null);
            $existingCoa = $existingDetail['file_coa'] ?? null;
            if ($uploadedFile) {
                $coaPath = $this->compressAndStoreCoa($uploadedFile);
            } else {
                $coaPath = $existingCoa;
            }

            // Extract unit parameters
            $unitDatang = $request->input('unit_datang.' . $index);
            $unitSampling = $request->input('unit_sampling.' . $index);

            $detailChemicals[] = [
                'id_chemical' => $idChemical,
                'kondisi_chemical' => $request->input('kondisi_chemical.' . $index),
                'id_produsen' => $this->normalizeSupplierIds($request->input('id_produsen.' . $index)),
                'negara_produsen' => $request->input('negara_produsen.' . $index),
                'id_distributor' => $this->normalizeSupplierIds($request->input('id_distributor.' . $index)),
                'kode_produksi' => $request->input('kode_produksi.' . $index),
                'expire_date' => $request->input('expire_date.' . $index),
                'jumlah_datang' => $request->input('jumlah_datang.' . $index),
                'unit_datang' => !empty($unitDatang) ? [$unitDatang] : [],
                'jumlah_sampling' => $request->input('jumlah_sampling.' . $index),
                'unit_sampling' => !empty($unitSampling) ? [$unitSampling] : [],
                'image_chemical' => $imagePath,
                'file_coa' => $coaPath,
                'kondisi_fisik' => [
                    'kemasan' => $request->input('kondisi_fisik_kemasan.' . $index) === '1',
                    'warna' => $request->input('kondisi_fisik_warna.' . $index) === '1',
                ],
                'persyaratan_dokumen_halal' => $request->input('persyaratan_dokumen_halal.' . $index) === '1',
                'coa' => $request->input('coa.' . $index) === '1',
                'status' => $request->input('status_baris.' . $index),
                'keterangan' => $request->input('keterangan.' . $index),
            ];
        }

        // Update data
        $data = [
            'id_shift' => $request->input('id_shift'),
            'tanggal' => $request->input('tanggal'),
            'jenis_mobil' => $request->input('jenis_mobil'),
            'no_mobil' => $request->input('no_mobil'),
            'nama_supir' => $request->input('nama_supir'),
            'segel_gembok' => $request->input('segel_gembok'),
            'no_segel' => $request->input('no_segel'),
            'kondisi_mobil' => $kondisiMobil,
            'detail_chemicals' => $detailChemicals,
        ];

        // FIX: Preserve approval fields agar tidak ter-overwrite saat edit data
        $preserveFields = [
            'verified_by_qc',
            'verified_by_produksi',
            'verified_by_spv',
            'verified_by',
            'verified_at',
            'status_verifikasi',
            'verification_notes',
        ];

        // Simpan nilai lama approval fields
        $oldApprovalData = [];
        foreach ($preserveFields as $field) {
            if (!is_null($pemeriksaanChemical->$field)) {
                $oldApprovalData[$field] = $pemeriksaanChemical->$field;
            }
        }

        // Update dengan data baru
        $pemeriksaanChemical->update($data);

        // Restore approval fields jika ada
        if (!empty($oldApprovalData)) {
            $pemeriksaanChemical->update($oldApprovalData);
        }

        return redirect()->route('pemeriksaan-chemical.index')
            ->with('success', 'Data pemeriksaan kedatangan chemical berhasil diupdate!');
    }

    public function destroy(PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $this->checkPlantAccess($pemeriksaanChemical);
        
        $pemeriksaanChemical->delete();

        return redirect()->route('pemeriksaan-chemical.index')
            ->with('success', 'Data pemeriksaan kedatangan chemical berhasil dihapus!');
    }

    public function sendToProduksi(PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $user = Auth::user();
        $this->checkPlantAccess($pemeriksaanChemical);
        if ($pemeriksaanChemical->status_verifikasi !== 'pending') {
            return redirect()->back()->with('error', 'Hanya pemeriksaan dengan status pending yang dapat dikirim.');
        }
        $pemeriksaanChemical->update([
            'status_verifikasi' => 'sent_to_produksi',
            'verified_by' => $user->id,
            'verified_by_qc' => $user->id,
            'verified_at' => now()
        ]);
        return redirect()->back()->with('success', 'Pemeriksaan berhasil dikirim ke Produksi.');
    }

    public function approveProduksi(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $user = Auth::user();
        $this->checkPlantAccess($pemeriksaanChemical);
        if ($pemeriksaanChemical->status_verifikasi !== 'sent_to_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-approve.');
        }
        $pemeriksaanChemical->update([
            'status_verifikasi' => 'approved_produksi',
            'verified_by' => $user->id,
            'verified_by_produksi' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes')
        ]);
        return redirect()->back()->with('success', 'Pemeriksaan berhasil di-approve oleh Produksi.');
    }

    public function rejectProduksi(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $request->validate(['notes' => 'required|string|min:5']);
        $user = Auth::user();
        $this->checkPlantAccess($pemeriksaanChemical);
        if ($pemeriksaanChemical->status_verifikasi !== 'sent_to_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-reject.');
        }
        $pemeriksaanChemical->update([
            'status_verifikasi' => 'rejected_produksi',
            'verified_by' => $user->id,
            'verified_by_produksi' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes')
        ]);
        return redirect()->back()->with('error', 'Pemeriksaan ditolak oleh Produksi. Silakan perbaiki dan kirim ulang.');
    }

    public function approveSPV(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $user = Auth::user();
        $this->checkPlantAccess($pemeriksaanChemical);
        if ($pemeriksaanChemical->status_verifikasi !== 'approved_produksi') {
            return redirect()->back()->with('error', 'Pemeriksaan harus disetujui Produksi terlebih dahulu.');
        }
        $pemeriksaanChemical->update([
            'status_verifikasi' => 'approved_spv',
            'verified_by' => $user->id,
            'verified_by_spv' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes')
        ]);
        return redirect()->back()->with('success', 'Pemeriksaan berhasil diverifikasi oleh SPV QC.');
    }

    public function rejectSPV(Request $request, PemeriksaanKedatanganChemical $pemeriksaanChemical)
    {
        $request->validate(['notes' => 'required|string|min:5']);
        $user = Auth::user();
        $this->checkPlantAccess($pemeriksaanChemical);
        if ($pemeriksaanChemical->status_verifikasi !== 'approved_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-reject.');
        }
        $pemeriksaanChemical->update([
            'status_verifikasi' => 'rejected_spv',
            'verified_by' => $user->id,
            'verified_by_spv' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes')
        ]);
        return redirect()->back()->with('error', 'Pemeriksaan ditolak oleh SPV QC. Silakan perbaiki dan kirim ulang.');
    }

    public function exportPDF(Request $request)
    {
        $user = Auth::user();
        $uuid = $request->input('uuid'); // UUID for single record export from traceability
        
        // === MODE: SINGLE RECORD (from Traceability) ===
        if ($uuid) {
            $pemeriksaan = PemeriksaanKedatanganChemical::where('uuid', $uuid)
                ->with([
                    'user.role',
                    'user.plant',
                    'shift',
                    'qcVerifier' => function($q) { $q->select('id', 'name'); },
                    'produksiVerifier' => function($q) { $q->select('id', 'name'); },
                    'spvVerifier' => function($q) { $q->select('id', 'name'); },
                ])
                ->firstOrFail();
            
            // Check permission
            if ($user->role && strtolower($user->role->role) !== 'superadmin') {
                if ($user->getEffectivePlantId() !== $pemeriksaan->user->id_plant) {
                    abort(403, 'Unauthorized');
                }
            }
            
            // Get verifier names
            $qcUser = $pemeriksaan->qcVerifier ? $pemeriksaan->qcVerifier->name : null;
            $produksiUser = $pemeriksaan->produksiVerifier ? $pemeriksaan->produksiVerifier->name : null;
            $spvQcUser = $pemeriksaan->spvVerifier ? $pemeriksaan->spvVerifier->name : null;
            
            // Prepare data in same format as filter mode for view compatibility
            $dataPerShift = [[
                'shift' => $pemeriksaan->shift,
                'pemeriksaans' => collect([$pemeriksaan]),
                'qcUser' => $qcUser,
                'produksiUser' => $produksiUser,
                'spvQcUser' => $spvQcUser,
                'filterChemicalIds' => null,
            ]];
            
            $pdf = \PDF::loadView('qc-sistem.pemeriksaan-kedatangan-chemical.pdf-report', [
                'pemeriksaans' => collect([$pemeriksaan]),
                'tanggal' => $pemeriksaan->tanggal,
                'shift' => $pemeriksaan->shift,
                'qcUser' => $qcUser,
                'produksiUser' => $produksiUser,
                'spvQcUser' => $spvQcUser,
                'filterChemicalIds' => null,
                'isAllShift' => false,
                'dataPerShift' => $dataPerShift,
            ]);
            
            return $pdf->download('chemical-' . $pemeriksaan->uuid . '.pdf');
        }
        
        // === MODE: FILTER (original functionality) ===
        $id_shift = $request->input('id_shift');
        $tanggalDari = $request->input('tanggal_dari');
        $tanggalSampai = $request->input('tanggal_sampai');
        $tanggal = $request->input('tanggal');
        $id_produk = $request->input('id_produk');
        $kategori_code = $request->input('kategori_code');

        // === MODE: ALL SHIFT ===
        if ($id_shift === 'all') {
            return $this->exportPDFAllShift($request, $user, $tanggalDari, $tanggalSampai, $id_produk, $kategori_code);
        }

        $query = PemeriksaanKedatanganChemical::with([
            'user.role', 
            'user.plant',    
            'shift', 
            'verifiedBy.role'
        ])->with([
            'qcVerifier' => function($q) {
                $q->select('id', 'name');
            },
            'produksiVerifier' => function($q) {
                $q->select('id', 'name');
            },
            'spvVerifier' => function($q) {
                $q->select('id', 'name');
            }
        ]);

        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $query->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }

        
        // Filter by produk / kategori
        if ($id_produk || $kategori_code) {
            $produkNames = [];
            
            if ($id_produk) {
                $produk = \App\Models\Produk::find($id_produk);
                if ($produk) {
                    $produkNames[] = $produk->nama_produk;
                }
            } elseif ($kategori_code) {
                $produkNames = \App\Models\Produk::where('kategori_code', $kategori_code)
                    ->pluck('nama_produk')
                    ->filter()
                    ->toArray();
            }

            if (!empty($produkNames)) {
                $matchedChemicalIds = \App\Models\Chemical::whereIn('nama_chemical', $produkNames)
                    ->pluck('id')
                    ->toArray();

                if (!empty($matchedChemicalIds)) {
                    $query->where(function ($q) use ($matchedChemicalIds) {
                        foreach ($matchedChemicalIds as $cid) {
                            $q->orWhereRaw(
                                "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                [json_encode(['id_chemical' => (int)$cid])]
                            );
                            $q->orWhereRaw(
                                "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                [json_encode(['id_chemical' => (string)$cid])]
                            );
                            $q->orWhere('detail_chemicals', 'like', '%"id_chemical":' . $cid . '%');
                            $q->orWhere('detail_chemicals', 'like', '%"id_chemical":"' . $cid . '"%');
                        }
                    });
                } else {
                    $query->whereRaw('1 = 0');
                }
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($id_shift) {
            $query->where('id_shift', $id_shift);
        }

        // Filter tanggal berdasarkan shift
        if ($id_shift) {
            $shift = Shift::find($id_shift);
            $shiftName = $shift ? trim(strtolower((string) $shift->shift)) : null;

            $isShift1 = $shift && $shift->is_date_range;

            if ($isShift1) {
                if ($tanggalDari && $tanggalSampai) {
                    $query->whereBetween('tanggal', [$tanggalDari, $tanggalSampai]);
                } elseif ($tanggalDari) {
                    $query->whereDate('tanggal', '>=', $tanggalDari);
                } elseif ($tanggalSampai) {
                    $query->whereDate('tanggal', '<=', $tanggalSampai);
                }
            } else {
                // Shift 2/3 dan lainnya: single date
                if ($tanggal) {
                    $query->whereDate('tanggal', $tanggal);
                }
            }
        } else {
            // Jika shift tidak dipilih, fallback single date jika ada
            if ($tanggal) {
                $query->whereDate('tanggal', $tanggal);
            }
        }

        $pemeriksaans = $query->latest()->get();

        $shift = $id_shift ? Shift::find($id_shift) : null;
        
        $qcUser = null;
        $produksiUser = null;
        $spvQcUser = null;
        
        $allQcIds = $pemeriksaans->pluck('verified_by_qc')->filter()->unique();
        $allProduksiIds = $pemeriksaans->pluck('verified_by_produksi')->filter()->unique();
        $allSpvIds = $pemeriksaans->pluck('verified_by_spv')->filter()->unique();
        
        if($allQcIds->count() > 0) {
            $qcUserData = User::with('role')->whereIn('id', $allQcIds->toArray())->first();
            if($qcUserData) {
                $qcUser = $qcUserData->name;
            }
        }
        
        if($allProduksiIds->count() > 0) {
            $produksiUserData = User::with('role')->whereIn('id', $allProduksiIds->toArray())->first();
            if($produksiUserData) {
                $produksiUser = $produksiUserData->name;
            }
        }
        
        if($allSpvIds->count() > 0) {
            $spvUserData = User::with('role')->whereIn('id', $allSpvIds->toArray())->first();
            if($spvUserData) {
                $spvQcUser = $spvUserData->name;
            }
        }

        $pdf = \PDF::loadView('qc-sistem.pemeriksaan-kedatangan-chemical.pdf-report', [
            'pemeriksaans' => $pemeriksaans,
            'tanggal' => $tanggal,
            'tanggal_dari' => $tanggalDari,
            'tanggal_sampai' => $tanggalSampai,
            'shift' => $shift,
            'qcUser' => $qcUser,
            'produksiUser' => $produksiUser,
            'spvQcUser' => $spvQcUser,
            'isAllShift' => false,
            'dataPerShift' => [[
                'pemeriksaans' => $pemeriksaans,
                'shift' => $shift,
                'qcUser' => $qcUser,
                'produksiUser' => $produksiUser,
                'spvQcUser' => $spvQcUser,
            ]],
        ]);

        $filenameDate = $tanggal ?? $tanggalDari ?? date('Y-m-d');
        $filename = 'laporan-pemeriksaan-chemical-' . $filenameDate . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Export one record to Excel based on its UUID.
     */
    public function exportExcel(Request $request)
    {
        $user = Auth::user();
        $uuid = $request->input('uuid');

        abort_unless($uuid, 404);

        $pemeriksaan = PemeriksaanKedatanganChemical::where('uuid', $uuid)
            ->with([
                'user.role',
                'user.plant',
                'shift',
                'qcVerifier' => function ($q) { $q->select('id', 'name'); },
                'produksiVerifier' => function ($q) { $q->select('id', 'name'); },
                'spvVerifier' => function ($q) { $q->select('id', 'name'); },
            ])
            ->firstOrFail();

        if ($user->role && strtolower($user->role->role) !== 'superadmin'
            && $user->getEffectivePlantId() !== $pemeriksaan->user->id_plant) {
            abort(403, 'Unauthorized');
        }

        $qcUser = $pemeriksaan->qcVerifier?->name;
        $produksiUser = $pemeriksaan->produksiVerifier?->name;
        $spvQcUser = $pemeriksaan->spvVerifier?->name;
        $dataPerShift = [[
            'shift' => $pemeriksaan->shift,
            'pemeriksaans' => collect([$pemeriksaan]),
            'qcUser' => $qcUser,
            'produksiUser' => $produksiUser,
            'spvQcUser' => $spvQcUser,
            'filterChemicalIds' => null,
        ]];

        return Excel::download(
            new SingleRecordViewExport(
                'qc-sistem.pemeriksaan-kedatangan-chemical.pdf-report',
                [
                    'pemeriksaans' => collect([$pemeriksaan]),
                    'tanggal' => $pemeriksaan->tanggal,
                    'shift' => $pemeriksaan->shift,
                    'qcUser' => $qcUser,
                    'produksiUser' => $produksiUser,
                    'spvQcUser' => $spvQcUser,
                    'filterChemicalIds' => null,
                    'isAllShift' => false,
                    'dataPerShift' => $dataPerShift,
                ],
                'Pemeriksaan Chemical'
            ),
            'chemical-' . $pemeriksaan->uuid . '.xlsx'
        );
    }

    private function exportPDFAllShift($request, $user, $tanggalDari, $tanggalSampai, $id_produk, $kategori_code)
    {
        // Ambil semua shift yang accessible
        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            $allShifts = Shift::all();
        } else {
            $allShifts = Shift::query()
                ->when($user->id_plant, function ($q) use ($user) {
                    $q->whereHas('user', function ($qu) use ($user) {
                        $qu->where('id_plant', $user->id_plant);
                    });
                })
                ->get();
        }

        // Kumpulkan data per shift
        $dataPerShift = [];

        foreach ($allShifts as $shift) {
            $query = PemeriksaanKedatanganChemical::with([
                'user.role',
                'user.plant',
                'shift',
                'qcVerifier'       => fn($q) => $q->select('id', 'name'),
                'produksiVerifier' => fn($q) => $q->select('id', 'name'),
                'spvVerifier'      => fn($q) => $q->select('id', 'name'),
            ]);

            // Plant filter
            if ($user->role && strtolower($user->role->role) !== 'superadmin') {
                $query->whereHas('user', function ($q) use ($user) {
                    $q->where('id_plant', $user->getEffectivePlantId());
                });
            }

            // Filter shift
            $query->where('id_shift', $shift->id);

            // Filter tanggal (rentang)
            if ($tanggalDari && $tanggalSampai) {
                $query->whereBetween('tanggal', [$tanggalDari, $tanggalSampai]);
            } elseif ($tanggalDari) {
                $query->whereDate('tanggal', '>=', $tanggalDari);
            } elseif ($tanggalSampai) {
                $query->whereDate('tanggal', '<=', $tanggalSampai);
            }

            // Filter produk / kategori
            if ($id_produk || $kategori_code) {
                $produkNames = [];

                if ($id_produk) {
                    $produk = \App\Models\Produk::find($id_produk);
                    if ($produk) {
                        $produkNames[] = $produk->nama_produk;
                    }
                } elseif ($kategori_code) {
                    $produkNames = \App\Models\Produk::where('kategori_code', $kategori_code)
                        ->pluck('nama_produk')
                        ->filter()
                        ->toArray();
                }

                if (!empty($produkNames)) {
                    $matchedChemicalIds = \App\Models\Chemical::whereIn('nama_chemical', $produkNames)
                        ->pluck('id')
                        ->toArray();

                    if (!empty($matchedChemicalIds)) {
                        $query->where(function ($q) use ($matchedChemicalIds) {
                            foreach ($matchedChemicalIds as $cid) {
                                $q->orWhereRaw(
                                    "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                    [json_encode(['id_chemical' => (int)$cid])]
                                );
                                $q->orWhereRaw(
                                    "JSON_CONTAINS(detail_chemicals, ?, '$')",
                                    [json_encode(['id_chemical' => (string)$cid])]
                                );
                                $q->orWhere('detail_chemicals', 'like', '%"id_chemical":' . $cid . '%');
                                $q->orWhere('detail_chemicals', 'like', '%"id_chemical":"' . $cid . '"%');
                            }
                        });
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            $records = $query->latest()->get();

            // Hanya masukkan jika ada data
            if ($records->isNotEmpty()) {
                // Kumpulkan verifier names
                $qcUser = null; $produksiUser = null; $spvQcUser = null;
                $qcId = $records->pluck('verified_by_qc')->filter()->unique()->first();
                $prodId = $records->pluck('verified_by_produksi')->filter()->unique()->first();
                $spvId = $records->pluck('verified_by_spv')->filter()->unique()->first();
                if ($qcId) $qcUser = optional(User::find($qcId))->name;
                if ($prodId) $produksiUser = optional(User::find($prodId))->name;
                if ($spvId) $spvQcUser = optional(User::find($spvId))->name;

                $dataPerShift[] = [
                    'shift'        => $shift,
                    'pemeriksaans' => $records,
                    'qcUser'       => $qcUser,
                    'produksiUser' => $produksiUser,
                    'spvQcUser'    => $spvQcUser,
                ];
            }
        }

        $pdf = \PDF::loadView('qc-sistem.pemeriksaan-kedatangan-chemical.pdf-report', [
            'dataPerShift'   => $dataPerShift,
            'tanggal'        => null,
            'tanggal_dari'   => $tanggalDari,
            'tanggal_sampai' => $tanggalSampai,
            'shift'          => null,
            'pemeriksaans'   => collect(),
            'qcUser'         => null,
            'produksiUser'   => null,
            'spvQcUser'      => null,
            'isAllShift'     => true,
        ]);

        $filename = 'laporan-semua-shift-chemical-'
            . ($tanggalDari ?? date('Y-m-d'))
            . ($tanggalSampai ? '-to-' . $tanggalSampai : '')
            . '.pdf';

        return $pdf->download($filename);
    }

    public function batchVerify(Request $request)
    {
        $user = Auth::user();
        $userRole = $user->role ? strtolower($user->role->role) : null;
        $id_shift = $request->input('id_shift');
        $tanggal_dari = $request->input('tanggal_dari');
        $tanggal_sampai = $request->input('tanggal_sampai');
        $tanggal = $request->input('tanggal');
        $selected_uuids = $request->input('selected_uuids');

        $query = PemeriksaanKedatanganChemical::query();

        if ($userRole !== 'superadmin') {
            $query->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }

        if (!empty($selected_uuids)) {
            $query->whereIn('uuid', $selected_uuids);
        } else {
            // JIKA MENGGUNAKAN KONTROL RANGE TANGGAL (FALLBACK)
            $tanggal_dari = $request->input('tanggal_dari');
            $tanggal_sampai = $request->input('tanggal_sampai');

            if (!$tanggal_dari || !$tanggal_sampai) {
                return back()->with('error', 'Silakan tentukan rentang tanggal atau gunakan checkbox untuk memilih data.');
            }

            $query->whereBetween('tanggal', [$tanggal_dari, $tanggal_sampai]);
        }

        $fromStatus = null;
        $updateData = [];

        if ($userRole === 'qc inspector') {
            $fromStatus = ['pending', null];
            $updateData = [
                'status_verifikasi' => 'sent_to_produksi',
                'verified_by' => $user->id,
                'verified_by_qc' => $user->id,
                'verified_at' => now()
            ];
        } elseif ($userRole === 'produksi' || $userRole === 'warehouse') {
            $fromStatus = ['sent_to_produksi'];
            $updateData = [
                'status_verifikasi' => 'approved_produksi',
                'verified_by' => $user->id,
                'verified_by_produksi' => $user->id,
                'verified_at' => now()
            ];
        } elseif ($userRole === 'spv qc' || $userRole === 'superadmin') {
            $fromStatus = ['approved_produksi'];
            $updateData = [
                'status_verifikasi' => 'approved_spv',
                'verified_by' => $user->id,
                'verified_by_spv' => $user->id,
                'verified_at' => now()
            ];
        }

        if (!$fromStatus) {
            return back()->with('error', 'Role Anda tidak diizinkan melakukan verifikasi.');
        }

        $query->whereIn('status_verifikasi', (array) $fromStatus);
        $count = $query->count();

        if ($count > 0) {
            $query->update($updateData);
            return back()->with('success', "$count data pemeriksaan berhasil diverifikasi secara massal.");
        }

        return back()->with('info', 'Tidak ada data yang memenuhi syarat untuk diverifikasi pada filter tersebut.');
    }

    // ==========================================
    // AUDIT METHODS (HasAuditController Trait)
    // ==========================================

    protected function auditModel(): string
    {
        return PemeriksaanKedatanganChemical::class;
    }

    protected function auditRoutePrefix(): string
    {
        return 'pemeriksaan-chemical';
    }

    protected function auditViewPrefix(): string
    {
        return 'qc-sistem.pemeriksaan-kedatangan-chemical';
    }

    protected function auditRelations(): array
    {
        return ['user', 'shift'];
    }

    protected function auditSearchColumns(): array
    {
        return ['no_mobil', 'nama_supir', 'status_verifikasi', 'verification_notes'];
    }

    protected function auditDateColumn(): string
    {
        return 'tanggal';
    }

    protected function auditTimeColumn(): string
    {
        return 'created_at';
    }

    protected function auditShiftColumn(): string
    {
        return 'id_shift';
    }

    protected function auditPlanColumn(): ?string
    {
        return null;
    }

    protected function auditExtraViewData($records): array
    {
        $produkKategoriOptions = \App\Models\Produk::query()
            ->whereNotNull('kategori_code')
            ->select('kategori_code')
            ->distinct()
            ->orderBy('kategori_code')
            ->pluck('kategori_code')
            ->values();

        $produkList = \App\Models\Produk::query()
            ->select(['id', 'nama_produk', 'kategori_code'])
            ->orderBy('nama_produk')
            ->get();

        $produkByKategori = $produkList
            ->groupBy('kategori_code')
            ->map(function ($items) {
                return $items->map(function ($p) {
                    return ['id' => $p->id, 'nama' => $p->nama_produk];
                })->values();
            });

        return compact('produkKategoriOptions', 'produkList', 'produkByKategori');
    }
}
