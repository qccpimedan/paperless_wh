<?php

namespace App\Http\Controllers;

use App\Models\PemeriksaanBarangMudahPecah;
use App\Models\PemeriksaanBarangMudahPecahDetail;
use App\Models\Shift;
use App\Models\InputArea;
use App\Models\InputAreaLocation;
use App\Models\Barang;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\QcAutoApprovalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use App\Exports\SingleRecordViewExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\Traits\HasAuditController;

class PemeriksaanBarangMudahPecahController extends Controller
{
    use HasAuditController;
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        $search = trim((string) $request->input('search', ''));
        
        $query = PemeriksaanBarangMudahPecah::with(['user', 'shift', 'area', 'details.barang', 'details.areaLocation']);
        
        // Filter berdasarkan role dan plant
        if ($user->role) {
            $role = strtolower($user->role->role);
            
            // SuperAdmin: lihat semua data
            if ($role !== 'superadmin') {
                // Admin dan role lain: lihat data dari plant mereka saja
                $query->whereHas('user', function($q) use ($user) {
                    $q->where('id_plant', $user->getEffectivePlantId());
                });
            }
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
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
                    ->orWhereHas('shift', function ($qs) use ($search) {
                        $qs->where('shift', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('area', function ($qa) use ($search) {
                        $qa->where('nama_area', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('user.plant', function ($qp) use ($search) {
                        $qp->where('plant', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('details', function ($qd) use ($search) {
                        $qd->where('nama_barang_manual', 'like', '%' . $search . '%')
                            ->orWhereHas('barang', function ($qb) use ($search) {
                                $qb->where('nama_barang', 'like', '%' . $search . '%');
                            });
                    });
            });
        }

        
        $query->filterSubArea($request->sub_area);

        $pemeriksaans = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25);
        
        return view('qc-sistem.pemeriksaan-barang-mudah-pecah.index', compact('pemeriksaans'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $user = Auth::user();
        
        // Get shifts berdasarkan plant user
        $shiftQuery = Shift::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $shiftQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $shifts = $shiftQuery->get();
        
        // Get areas berdasarkan plant user
        $areaQuery = InputArea::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $areaQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $areas = $areaQuery->get();
        
        // Get barangs berdasarkan plant user
        $barangQuery = Barang::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $barangQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $barangs = $barangQuery->get();
        
        return view('qc-sistem.pemeriksaan-barang-mudah-pecah.create', compact('shifts', 'areas', 'barangs'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        // 1. VALIDASI BASIC FIELDS
        $request->validate([
            'id_shift' => 'required|exists:shifts,id',
            'tanggal' => 'required|date',
            'id_area' => 'required|exists:input_areas,id',
            'details' => 'required|array|min:1',
        ]);

        // 2. PROSES DETAILS - TERIMA DATA APA ADANYA
        $validDetails = [];
        
        foreach ($request->details as $index => $detail) {
            // Awal dan Akhir sekarang NULLABLE - tidak perlu skip
            
            // Tentukan apakah manual atau database
            $isManual = !empty($detail['nama_barang_manual'] ?? null);
            
            if ($isManual) {
                // MANUAL MODE
                if (empty($detail['nama_barang_manual'] ?? null) && empty($detail['jumlah_manual'] ?? null)) {
                    continue;
                }
                $validDetails[] = [
                    'id_barang' => null,
                    'nama_barang_manual' => $detail['nama_barang_manual'],
                    'jumlah_barang' => $detail['jumlah_manual'] ?? 0,
                    'id_input_area_locations' => $detail['id_input_area_locations'] ?? null,
                    'awal' => $detail['awal'] ?? null,  // Nullable
                    'akhir' => $detail['akhir'] ?? null,  // Nullable
                    'temuan_ketidaksesuaian' => $detail['temuan_ketidaksesuaian'] ?? null,
                    'tindakan_koreksi' => $detail['tindakan_koreksi'] ?? null,
                    'nama_karyawan' => $detail['nama_karyawan'] ?? null,
                ];
            } else {
                // DATABASE MODE
                $barang = Barang::find($detail['id_barang'] ?? null);
                if (!$barang) {
                    continue;
                }
                
                $validDetails[] = [
                    'id_barang' => $barang->id,
                    'nama_barang_manual' => null,
                    'jumlah_barang' => $detail['jumlah_barang'] ?? ($barang->jumlah_barang ?? 0),
                    'id_input_area_locations' => $detail['id_input_area_locations'] ?? null,
                    'awal' => $detail['awal'] ?? null,  // Nullable
                    'akhir' => $detail['akhir'] ?? null,  // Nullable
                    'temuan_ketidaksesuaian' => $detail['temuan_ketidaksesuaian'] ?? null,
                    'tindakan_koreksi' => $detail['tindakan_koreksi'] ?? null,
                    'nama_karyawan' => $detail['nama_karyawan'] ?? null,
                ];
            }
        }
        
        // 3. CEK APAKAH ADA DETAIL YANG VALID
        if (empty($validDetails)) {
            return back()
                ->withErrors(['error' => 'Minimal harus ada 1 detail barang yang lengkap.'])
                ->withInput();
        }

        try {
            DB::beginTransaction();

            // 4. CREATE MAIN RECORD
            $pemeriksaan = PemeriksaanBarangMudahPecah::create([
                'uuid' => Str::uuid(),
                'id_user' => Auth::id(),
                'id_shift' => $request->id_shift,
                'tanggal' => $request->tanggal,
                'id_area' => $request->id_area,
            ]);
            app(QcAutoApprovalService::class)->applyOnCreate($pemeriksaan);

            // 5. CREATE DETAIL RECORDS
            foreach ($validDetails as $detail) {
                PemeriksaanBarangMudahPecahDetail::create([
                    'id_pemeriksaan' => $pemeriksaan->id,
                    'id_barang' => $detail['id_barang'],
                    'nama_barang_manual' => $detail['nama_barang_manual'],
                    'id_input_area_locations' => $detail['id_input_area_locations'],
                    'jumlah_barang' => $detail['jumlah_barang'],
                    'awal' => $detail['awal'],
                    'akhir' => $detail['akhir'],
                    'temuan_ketidaksesuaian' => $detail['temuan_ketidaksesuaian'],
                    'tindakan_koreksi' => $detail['tindakan_koreksi'],
                    'nama_karyawan' => $detail['nama_karyawan'],
                ]);
            }

            DB::commit();

            return redirect()
                ->route('pemeriksaan-barang-mudah-pecah.index')
                ->with('success', 'Pemeriksaan barang berhasil ditambahkan!');
                    
        } catch (\Exception $e) {
            DB::rollBack();
            return back()
                ->withErrors(['error' => 'Terjadi kesalahan: ' . $e->getMessage()])
                ->withInput();
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        
        $pemeriksaanBarangMudahPecah->load(['user', 'shift', 'area', 'details.barang', 'details.areaLocation']);
        
        return view('qc-sistem.pemeriksaan-barang-mudah-pecah.show', compact('pemeriksaanBarangMudahPecah'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        
        $user = Auth::user();
        
        $shiftQuery = Shift::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $shiftQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $shifts = $shiftQuery->get();
        
        $areaQuery = InputArea::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $areaQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $areas = $areaQuery->get();
        
        // Get barangs berdasarkan plant user
        $barangQuery = Barang::query();
        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $barangQuery->whereHas('user', function($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }
        $barangs = $barangQuery->get();
        
        $pemeriksaanBarangMudahPecah->load('details');
        
        return view('qc-sistem.pemeriksaan-barang-mudah-pecah.edit', compact('pemeriksaanBarangMudahPecah', 'shifts', 'areas', 'barangs'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        // Validasi basic fields
        $request->validate([
            'id_shift' => 'required|exists:shifts,id',
            'tanggal' => 'required|date',
            'id_area' => 'required|exists:input_areas,id',
            'details' => 'required|array|min:1',
        ]);

        // Validasi details dengan conditional logic
        foreach ($request->details as $index => $detail) {
            $isManual = !empty($detail['nama_barang_manual'] ?? null);
            
            $rules = [
                'details.' . $index . '.id_input_area_locations' => 'nullable|exists:input_area_locations,id',
                'details.' . $index . '.awal' => 'nullable|in:baik,tidak-baik',
                'details.' . $index . '.akhir' => 'nullable|in:baik,tidak-baik',
                'details.' . $index . '.temuan_ketidaksesuaian' => 'nullable|string',
                'details.' . $index . '.tindakan_koreksi' => 'nullable|string',
                'details.' . $index . '.nama_karyawan' => 'nullable|string|max:255',
            ];
            
            if ($isManual) {
                // Jika manual input
                $rules['details.' . $index . '.nama_barang_manual'] = 'required|string|max:255';
                $rules['details.' . $index . '.jumlah_manual'] = 'required|integer|min:1';
            } else {
                // Jika dari database
                $rules['details.' . $index . '.id_barang'] = 'required|exists:barangs,id';
            }
            
            $request->validate($rules);
        }

        try {
            DB::beginTransaction();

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
                if (!is_null($pemeriksaanBarangMudahPecah->$field)) {
                    $oldApprovalData[$field] = $pemeriksaanBarangMudahPecah->$field;
                }
            }

            // Update main record
            $pemeriksaanBarangMudahPecah->update([
                'id_shift' => $request->id_shift,
                'tanggal' => $request->tanggal,
                'id_area' => $request->id_area,
            ]);

            // Restore approval fields jika ada
            if (!empty($oldApprovalData)) {
                $pemeriksaanBarangMudahPecah->update($oldApprovalData);
            }

            // Delete old details
            $pemeriksaanBarangMudahPecah->details()->delete();

            // Create new detail records
            foreach ($request->details as $detail) {
                // Tentukan apakah menggunakan input manual atau dari database
                $isManual = !empty($detail['nama_barang_manual']);
                
                if ($isManual) {
                    // Input manual
                    $jumlahBarang = $detail['jumlah_manual'] ?? 0;
                    $namaBarang = $detail['nama_barang_manual'];
                    $idBarang = null;
                } else {
                    // Dari database
                    $barang = Barang::find($detail['id_barang']);
                    $jumlahBarang = $barang->jumlah_barang ?? 0;
                    $namaBarang = $barang->nama_barang;
                    $idBarang = $detail['id_barang'];
                }
                
                PemeriksaanBarangMudahPecahDetail::create([
                    'id_pemeriksaan' => $pemeriksaanBarangMudahPecah->id,
                    'id_barang' => $idBarang,
                    'nama_barang_manual' => $isManual ? $namaBarang : null,
                    'id_input_area_locations' => $detail['id_input_area_locations'] ?? null,
                    'jumlah_barang' => $jumlahBarang,
                    'awal' => $detail['awal'] ?? null,
                    'akhir' => $detail['akhir'] ?? null,
                    'temuan_ketidaksesuaian' => $detail['temuan_ketidaksesuaian'] ?? null,
                    'tindakan_koreksi' => $detail['tindakan_koreksi'] ?? null,
                    'nama_karyawan' => $detail['nama_karyawan'] ?? null,
                ]);
            }

            DB::commit();

            return redirect()->route('pemeriksaan-barang-mudah-pecah.index')
                           ->with('success', 'Pemeriksaan barang berhasil diperbarui!');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withErrors(['error' => 'Terjadi kesalahan: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $pemeriksaanBarangMudahPecah->delete();
        
        return redirect()->route('pemeriksaan-barang-mudah-pecah.index')
                       ->with('success', 'Pemeriksaan barang berhasil dihapus!');
    }

    /**
     * AJAX: Get area locations by area
     */
    /**
     * Check if user has access to pemeriksaan based on plant
     */
    private function checkPlantAccess(PemeriksaanBarangMudahPecah $pemeriksaan)
    {
        $user = Auth::user();
        
        // SuperAdmin dapat akses semua data
        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            return;
        }
        
        // Admin dan role lain hanya dapat akses data dari plant mereka
        if ($pemeriksaan->user->id_plant !== $user->getEffectivePlantId()) {
            abort(403, 'Anda tidak memiliki akses ke data ini.');
        }
    }

    public function getAreaLocations($idArea)
    {
        $locations = InputAreaLocation::where('id_input_area', $idArea)->get(['id', 'lokasi_area']);
        return response()->json($locations);
    }

    /**
     * AJAX: Get barang details
     */
    public function getBarangDetails($idBarang)
    {
        $barang = Barang::find($idBarang);
        
        if (!$barang) {
            return response()->json(['error' => 'Barang tidak ditemukan'], 404);
        }

        return response()->json([
            'id' => $barang->id,
            'nama_barang' => $barang->nama_barang,
            'jumlah_barang' => $barang->jumlah_barang ?? 0,
        ]);
    }

    /**
     * Send pemeriksaan to Produksi for verification (QC Inspector action)
     */
    public function sendToProduksi(PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        $user = Auth::user();
        
        // Only QC Inspector can send to Produksi
        if (!$user->role || strtolower($user->role->role) !== 'qc inspector') {
            return redirect()->back()->with('error', 'Hanya QC Inspector yang dapat mengirim ke Produksi.');
        }
        
        // Only pending status can be sent
        if ($pemeriksaanBarangMudahPecah->status_verifikasi !== 'pending') {
            return redirect()->back()->with('error', 'Hanya pemeriksaan dengan status pending yang dapat dikirim.');
        }
        
        $pemeriksaanBarangMudahPecah->update([
            'status_verifikasi' => 'sent_to_produksi',
            'verified_by' => $user->id,
            'verified_by_qc' => $user->id,
            'verified_at' => now(),
        ]);
        
        return redirect()->back()->with('success', 'Pemeriksaan berhasil dikirim ke Produksi.');
    }

    /**
     * Approve pemeriksaan from Produksi (Produksi action)
     */
    public function approveProduksi(Request $request, PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        $user = Auth::user();
        
        // Only Produksi role can approve
        if (!$user->role || strtolower($user->role->role) !== 'produksi') {
            return redirect()->back()->with('error', 'Hanya Produksi yang dapat approve.');
        }
        
        // Only sent_to_produksi status can be approved
        if ($pemeriksaanBarangMudahPecah->status_verifikasi !== 'sent_to_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-approve.');
        }
        
        $pemeriksaanBarangMudahPecah->update([
            'status_verifikasi' => 'approved_produksi',
            'verified_by' => $user->id,
            'verified_by_produksi' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes'),
        ]);
        
        return redirect()->back()->with('success', 'Pemeriksaan berhasil di-approve oleh Produksi.');
    }

    /**
     * Reject pemeriksaan from Produksi (Produksi action)
     */
    public function rejectProduksi(Request $request, PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $request->validate([
            'notes' => 'required|string|min:5',
        ]);
        
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        $user = Auth::user();
        
        // Only Produksi role can reject
        if (!$user->role || strtolower($user->role->role) !== 'produksi') {
            return redirect()->back()->with('error', 'Hanya Produksi yang dapat reject.');
        }
        
        // Only sent_to_produksi status can be rejected
        if ($pemeriksaanBarangMudahPecah->status_verifikasi !== 'sent_to_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-reject.');
        }
        
        $pemeriksaanBarangMudahPecah->update([
            'status_verifikasi' => 'rejected_produksi',
            'verified_by' => $user->id,
            'verified_by_produksi' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes'),
        ]);
        
        return redirect()->back()->with('error', 'Pemeriksaan ditolak oleh Produksi. Silakan perbaiki dan kirim ulang.');
    }

    /**
     * Approve pemeriksaan from SPV QC (SPV QC final verification)
     */
    public function approveSPV(Request $request, PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        $user = Auth::user();
        
        // Only SPV QC role can approve
        if (!$user->role || strtolower($user->role->role) !== 'spv qc') {
            return redirect()->back()->with('error', 'Hanya SPV QC yang dapat melakukan verifikasi final.');
        }
        
        // Only approved_produksi status can be approved by SPV
        if ($pemeriksaanBarangMudahPecah->status_verifikasi !== 'approved_produksi') {
            return redirect()->back()->with('error', 'Pemeriksaan harus disetujui Produksi terlebih dahulu.');
        }
        
        $pemeriksaanBarangMudahPecah->update([
            'status_verifikasi' => 'approved_spv',
            'verified_by' => $user->id,
            'verified_by_spv' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes'),
        ]);
        
        return redirect()->back()->with('success', 'Pemeriksaan berhasil diverifikasi oleh SPV QC.');
    }

    /**
     * Reject pemeriksaan from SPV QC (SPV QC final verification)
     */
    public function rejectSPV(Request $request, PemeriksaanBarangMudahPecah $pemeriksaanBarangMudahPecah)
    {
        $request->validate([
            'notes' => 'required|string|min:5',
        ]);
        
        $this->checkPlantAccess($pemeriksaanBarangMudahPecah);
        $user = Auth::user();
        
        // Only SPV QC role can reject
        if (!$user->role || strtolower($user->role->role) !== 'spv qc') {
            return redirect()->back()->with('error', 'Hanya SPV QC yang dapat melakukan verifikasi final.');
        }
        
        // Only approved_produksi status can be rejected by SPV
        if ($pemeriksaanBarangMudahPecah->status_verifikasi !== 'approved_produksi') {
            return redirect()->back()->with('error', 'Status pemeriksaan tidak valid untuk di-reject.');
        }
        
        $pemeriksaanBarangMudahPecah->update([
            'status_verifikasi' => 'rejected_spv',
            'verified_by' => $user->id,
            'verified_by_spv' => $user->id,
            'verified_at' => now(),
            'verification_notes' => $request->input('notes'),
        ]);
        
        return redirect()->back()->with('error', 'Pemeriksaan ditolak oleh SPV QC. Silakan perbaiki dan kirim ulang.');
    }

    public function exportPDF(Request $request)
    {
        $user = Auth::user();
        if ($request->filled('uuid')) {
            $pemeriksaan = PemeriksaanBarangMudahPecah::where('uuid', $request->input('uuid'))
                ->with(['user.role', 'user.plant', 'shift', 'area', 'details.barang', 'details.areaLocation', 'qcVerifier', 'produksiVerifier', 'spvVerifier'])
                ->firstOrFail();
            if ($user->role && strtolower($user->role->role) !== 'superadmin'
                && $user->getEffectivePlantId() !== $pemeriksaan->user->id_plant) {
                abort(403, 'Unauthorized');
            }
            return PDF::loadView('qc-sistem.pemeriksaan-barang-mudah-pecah.pdf-report', [
                'pemeriksaans' => collect([$pemeriksaan]),
                'tanggal' => $pemeriksaan->tanggal,
                'shift' => $pemeriksaan->shift,
                'isAllShift' => false,
                'dataPerShift' => [[
                    'shift' => $pemeriksaan->shift,
                    'pemeriksaans' => collect([$pemeriksaan]),
                ]],
            ])->download('barang-mudah-pecah-' . $pemeriksaan->uuid . '.pdf');
        }
        $id_shift = $request->input('id_shift');
        $tanggalDari = $request->input('tanggal_dari');
        $tanggalSampai = $request->input('tanggal_sampai');
        $tanggal = $request->input('tanggal');

        if ($id_shift === 'all') {
            return $this->exportPDFAllShift($request, $user, $tanggalDari, $tanggalSampai);
        }

        $query = PemeriksaanBarangMudahPecah::with([
            'user.role',
            'user.plant',
            'shift',
            'area',
            'details.barang',
            'details.areaLocation',
            'qcVerifier',
            'produksiVerifier',
            'spvVerifier',
        ]);

        if ($user->role && strtolower($user->role->role) !== 'superadmin') {
            $query->whereHas('user', function ($q) use ($user) {
                $q->where('id_plant', $user->getEffectivePlantId());
            });
        }

        if ($id_shift) {
            $query->where('id_shift', $id_shift);
        }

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
                if ($tanggal) {
                    $query->whereDate('tanggal', $tanggal);
                }
            }
        } else {
            if ($tanggal) {
                $query->whereDate('tanggal', $tanggal);
            }
        }

        $pemeriksaans = $query->latest()->get();

        $shift = $id_shift ? Shift::find($id_shift) : null;

        $pdf = PDF::loadView('qc-sistem.pemeriksaan-barang-mudah-pecah.pdf-report', [
            'pemeriksaans'   => $pemeriksaans,
            'tanggal'        => $tanggal,
            'tanggal_dari'   => $tanggalDari,
            'tanggal_sampai' => $tanggalSampai,
            'shift'          => $shift,
            'isAllShift'     => false,
            'dataPerShift'   => [],
        ]);

        $firstP = $pemeriksaans->first();
        $filename = 'laporan-barang-mudah-pecah-' . ($firstP ? $firstP->uuid : date('Ymd-His')) . '.pdf';
        return $pdf->download($filename);
    }

    public function exportExcel(Request $request)
    {
        $user = Auth::user();
        $pemeriksaan = PemeriksaanBarangMudahPecah::where('uuid', $request->input('uuid'))
            ->with(['user.role', 'user.plant', 'shift', 'area', 'details.barang', 'details.areaLocation', 'qcVerifier', 'produksiVerifier', 'spvVerifier'])
            ->firstOrFail();
        if ($user->role && strtolower($user->role->role) !== 'superadmin'
            && $user->getEffectivePlantId() !== $pemeriksaan->user->id_plant) {
            abort(403, 'Unauthorized');
        }
        return Excel::download(new SingleRecordViewExport(
            'qc-sistem.pemeriksaan-barang-mudah-pecah.pdf-report',
            [
                'pemeriksaans' => collect([$pemeriksaan]),
                'tanggal' => $pemeriksaan->tanggal,
                'shift' => $pemeriksaan->shift,
                'isAllShift' => false,
                'dataPerShift' => [[
                    'shift' => $pemeriksaan->shift,
                    'pemeriksaans' => collect([$pemeriksaan]),
                ]],
            ],
            'Barang Mudah Pecah'
        ), 'barang-mudah-pecah-' . $pemeriksaan->uuid . '.xlsx');
    }

    /**
     * Export PDF semua shift dikelompokkan per shift
     */
    private function exportPDFAllShift($request, $user, $tanggalDari, $tanggalSampai)
    {
        if ($user->role && strtolower($user->role->role) === 'superadmin') {
            $allShifts = Shift::all();
        } else {
            $allShifts = Shift::query()
                ->when($user->id_plant, fn($q) => $q->whereHas('user', fn($qu) => $qu->where('id_plant', $user->id_plant)))
                ->get();
        }

        $dataPerShift = [];
        foreach ($allShifts as $shift) {
            $query = PemeriksaanBarangMudahPecah::with([
                'user.role', 'user.plant', 'shift', 'area',
                'details.barang', 'details.areaLocation',
                'qcVerifier', 'produksiVerifier', 'spvVerifier',
            ]);
            if ($user->role && strtolower($user->role->role) !== 'superadmin') {
                $query->whereHas('user', fn($q) => $q->where('id_plant', $user->getEffectivePlantId()));
            }
            $query->where('id_shift', $shift->id);
            if ($tanggalDari && $tanggalSampai) { $query->whereBetween('tanggal', [$tanggalDari, $tanggalSampai]); }
            elseif ($tanggalDari) { $query->whereDate('tanggal', '>=', $tanggalDari); }
            elseif ($tanggalSampai) { $query->whereDate('tanggal', '<=', $tanggalSampai); }
            $records = $query->latest()->get();
            if ($records->isEmpty()) continue;
            $dataPerShift[] = ['shift' => $shift, 'pemeriksaans' => $records];
        }

        $pdf = PDF::loadView('qc-sistem.pemeriksaan-barang-mudah-pecah.pdf-report', [
            'pemeriksaans'   => collect(),
            'tanggal'        => null,
            'tanggal_dari'   => $tanggalDari,
            'tanggal_sampai' => $tanggalSampai,
            'shift'          => null,
            'isAllShift'     => true,
            'dataPerShift'   => $dataPerShift,
        ]);

        return $pdf->download('laporan-semua-shift-barang-mudah-pecah-' . ($tanggalDari ?? date('Y-m-d')) . ($tanggalSampai ? '-to-' . $tanggalSampai : '') . '.pdf');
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

        $query = PemeriksaanBarangMudahPecah::query();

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
        } elseif ($userRole === 'produksi' || $userRole === 'warehouse' || $userRole === 'produksi/warehouse') {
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
        return PemeriksaanBarangMudahPecah::class;
    }

    protected function auditRoutePrefix(): string
    {
        return 'pemeriksaan-barang-mudah-pecah';
    }

    protected function auditViewPrefix(): string
    {
        return 'qc-sistem.pemeriksaan-barang-mudah-pecah';
    }

    protected function auditRelations(): array
    {
        return ['user', 'shift', 'area', 'details.barang'];
    }

    protected function auditSearchColumns(): array
    {
        return ['tanggal', 'status_verifikasi', 'verification_notes'];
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
}
