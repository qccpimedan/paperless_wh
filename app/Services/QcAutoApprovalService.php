<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class QcAutoApprovalService
{
    public function applyOnCreate(Model $record, string $workflow = 'produksi'): Model
    {
        $user = Auth::user();

        if (!$user || !$this->isQcInspector($user)) {
            return $record;
        }

        $approvalData = [
            'verified_by' => $user->id,
            'verified_at' => now(),
        ];

        if ($workflow === 'complaint') {
            $approvalData['status_verifikasi'] = 'approved_qc';
        } else {
            $approvalData['status_verifikasi'] = 'sent_to_produksi';
            $approvalData['verified_by_qc'] = $user->id;
        }

        // Detail Komplain tidak memiliki kolom verified_by_qc.
        $fillable = $record->getFillable();
        $approvalData = array_filter(
            $approvalData,
            fn ($value, $key) => in_array($key, $fillable, true),
            ARRAY_FILTER_USE_BOTH
        );

        $record->forceFill($approvalData)->save();

        return $record;
    }

    private function isQcInspector(object $user): bool
    {
        $role = $user->role?->role;
        $normalizedRole = strtolower(str_replace('_', ' ', trim((string) $role)));

        return $normalizedRole === 'qc inspector';
    }
}
