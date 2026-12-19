<?php

namespace App\Imports;

use App\Http\Requests\StoreFollowUpRequest;
use App\Models\Child;
use App\Models\FollowUp;
use Carbon\Carbon;

class FollowUpsImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'follow-ups';
    }

    public static function expectedTemplateColumns(): array
    {
        return ['child_nik', 'type', 'status', 'follow_up_date', 'notes'];
    }

    protected function idColumnsToCheck(): array
    {
        return ['child_nik'];
    }

    protected function prepareRow(array $row): array
    {
        $status = $this->cleanString($row['status'] ?? null);

        return [
            'posyandu_id' => $this->posyandu->id,
            'child_nik' => $this->cleanString($row['child_nik'] ?? $row['nik'] ?? null),
            'type' => $this->cleanString($row['type'] ?? null),
            'status' => $status !== null ? strtolower($status) : 'pending',
            'follow_up_date' => $this->normalizeDate($row['follow_up_date'] ?? null),
            'notes' => $this->cleanString($row['notes'] ?? null),
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreFollowUpRequest())->rules();
        unset($baseRules['child_id'], $baseRules['examination_id'], $baseRules['handled_by']);
        $baseRules['child_nik'] = 'required|digits:16';
        // Untuk data riwayat tindak lanjut (completed/in_progress), tanggal lampau diperbolehkan namun tidak boleh di masa depan jika completed
        $baseRules['follow_up_date'] = 'nullable|date|before_or_equal:today';

        return $baseRules;
    }

    protected function messages(): array
    {
        return [
            'child_nik.required' => 'NIK anak (child_nik) wajib diisi.',
            'child_nik.digits' => 'NIK anak harus berjumlah 16 digit angka.',
            'follow_up_date.before_or_equal' => 'Tanggal tindak lanjut tidak boleh di masa depan.',
        ];
    }

    protected function validateDomain(array $data): array
    {
        $child = Child::where('nik', $data['child_nik'])
            ->where('posyandu_id', $this->posyandu->id)
            ->first();

        if (! $child) {
            return [[
                'column' => 'child_nik',
                'reason' => 'Data anak dengan NIK tersebut tidak ditemukan pada posyandu ini.',
            ]];
        }

        if (! empty($data['follow_up_date']) && $child->tanggal_lahir) {
            if (Carbon::parse($data['follow_up_date'])->lt(Carbon::parse($child->tanggal_lahir))) {
                return [[
                    'column' => 'follow_up_date',
                    'reason' => 'Tanggal tindak lanjut tidak boleh lebih awal dari tanggal lahir anak.',
                ]];
            }
        }

        return [];
    }

    protected function persistRow(array $data): string
    {
        $child = Child::where('nik', $data['child_nik'])
            ->where('posyandu_id', $this->posyandu->id)
            ->firstOrFail();

        // Kunci idempotensi: (child_id, posyandu_id, type, follow_up_date)
        $query = FollowUp::where('child_id', $child->id)
            ->where('posyandu_id', $this->posyandu->id)
            ->where('type', $data['type']);

        if (! empty($data['follow_up_date'])) {
            $query->whereDate('follow_up_date', $data['follow_up_date']);
        } else {
            $query->whereNull('follow_up_date');
        }

        $existing = $query->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'child_id' => $child->id,
            'posyandu_id' => $this->posyandu->id,
            'type' => $data['type'],
            'status' => $data['status'] ?: 'pending',
            'follow_up_date' => $data['follow_up_date'],
            'notes' => $data['notes'],
            'handled_by' => auth()->id(),
        ];

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        FollowUp::create($payload);

        return 'inserted';
    }
}
