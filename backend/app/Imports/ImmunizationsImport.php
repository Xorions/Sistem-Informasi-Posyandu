<?php

namespace App\Imports;

use App\Http\Requests\StoreImmunizationRequest;
use App\Models\Child;
use App\Models\Immunization;
use Carbon\Carbon;

class ImmunizationsImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'immunizations';
    }

    public static function expectedTemplateColumns(): array
    {
        return ['child_nik', 'jenis', 'vaccine_name', 'batch', 'vaccination_date', 'status', 'notes'];
    }

    protected function idColumnsToCheck(): array
    {
        return ['child_nik'];
    }

    protected function prepareRow(array $row): array
    {
        $jenis = $this->cleanString($row['jenis'] ?? null);
        $status = $this->cleanString($row['status'] ?? null);

        return [
            'child_nik' => $this->cleanString($row['child_nik'] ?? $row['nik'] ?? null),
            'jenis' => $jenis !== null ? strtoupper($jenis) : 'VAKSIN',
            'vaccine_name' => $this->cleanString($row['vaccine_name'] ?? null),
            'batch' => $this->cleanString($row['batch'] ?? null),
            'vaccination_date' => $this->normalizeDate($row['vaccination_date'] ?? null),
            'status' => $status !== null ? strtolower($status) : 'sudah',
            'notes' => $this->cleanString($row['notes'] ?? null),
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreImmunizationRequest())->rules();
        unset($baseRules['child_id']);
        $baseRules['child_nik'] = 'required|digits:16';

        return $baseRules;
    }

    protected function messages(): array
    {
        return array_merge((new StoreImmunizationRequest())->messages(), [
            'child_nik.required' => 'NIK anak (child_nik) wajib diisi.',
            'child_nik.digits' => 'NIK anak harus berjumlah 16 digit angka.',
        ]);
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

        if (! empty($data['vaccination_date']) && $child->tanggal_lahir) {
            if (Carbon::parse($data['vaccination_date'])->lt(Carbon::parse($child->tanggal_lahir))) {
                return [[
                    'column' => 'vaccination_date',
                    'reason' => 'Tanggal imunisasi tidak boleh lebih awal dari tanggal lahir anak.',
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

        // Kunci idempotensi: (child_id, vaccine_name, vaccination_date)
        $query = Immunization::where('child_id', $child->id)
            ->where('vaccine_name', $data['vaccine_name']);

        if (! empty($data['vaccination_date'])) {
            $query->whereDate('vaccination_date', $data['vaccination_date']);
        } else {
            $query->whereNull('vaccination_date');
        }

        $existing = $query->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'child_id' => $child->id,
            'jenis' => $data['jenis'] ?: 'VAKSIN',
            'vaccine_name' => $data['vaccine_name'],
            'batch' => $data['batch'],
            'vaccination_date' => $data['vaccination_date'],
            'status' => $data['status'] ?: 'sudah',
            'notes' => $data['notes'],
            'recorded_by' => auth()->id(),
        ];

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        Immunization::create($payload);

        return 'inserted';
    }
}
