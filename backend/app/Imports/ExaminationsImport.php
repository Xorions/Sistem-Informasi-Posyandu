<?php

namespace App\Imports;

use App\Enums\Role;
use App\Http\Requests\StoreExaminationRequest;
use App\Models\Child;
use App\Models\Examination;
use App\Models\GrowthStandard;
use App\Models\User;
use App\Services\GrowthAnalysisService;
use Carbon\Carbon;

class ExaminationsImport extends BaseEntityImport
{
    private ?bool $hasGrowthStandards = null;

    public function entityName(): string
    {
        return 'examinations';
    }

    public static function expectedTemplateColumns(): array
    {
        return [
            'child_nik', 'examination_date', 'weight', 'height', 'length',
            'head_circumference', 'arm_circumference', 'notes', 'status',
        ];
    }

    protected function idColumnsToCheck(): array
    {
        return ['child_nik'];
    }

    protected function prepareRow(array $row): array
    {
        return [
            'posyandu_id' => $this->posyandu->id,
            'child_nik' => $this->cleanString($row['child_nik'] ?? $row['nik'] ?? null),
            'examination_date' => $this->normalizeDate($row['examination_date'] ?? null),
            'weight' => $this->cleanNumeric($row['weight'] ?? null),
            'height' => $this->cleanNumeric($row['height'] ?? null),
            'length' => $this->cleanNumeric($row['length'] ?? null),
            'head_circumference' => $this->cleanNumeric($row['head_circumference'] ?? null),
            'arm_circumference' => $this->cleanNumeric($row['arm_circumference'] ?? null),
            'notes' => $this->cleanString($row['notes'] ?? null),
            'status' => strtolower($this->cleanString($row['status'] ?? null) ?? 'active'),
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreExaminationRequest())->rules();
        unset($baseRules['child_id']);
        $baseRules['child_nik'] = 'required|digits:16';
        // Batas medis ketat antropometri anak
        $baseRules['weight'] = 'nullable|numeric|min:1.5|max:35';
        $baseRules['height'] = 'nullable|numeric|min:40|max:130';
        $baseRules['length'] = 'nullable|numeric|min:40|max:130';
        $baseRules['head_circumference'] = 'nullable|numeric|min:30|max:60';
        $baseRules['arm_circumference'] = 'required|numeric|min:8|max:25';
        $baseRules['status'] = 'nullable|in:active,voided';

        return $baseRules;
    }

    protected function messages(): array
    {
        return array_merge((new StoreExaminationRequest())->messages(), [
            'child_nik.required' => 'NIK anak (child_nik) wajib diisi.',
            'child_nik.digits' => 'NIK anak harus berjumlah 16 digit angka.',
            'weight.min' => 'Berat badan minimal 1.5 kg.',
            'weight.max' => 'Berat badan maksimal 35 kg.',
            'height.min' => 'Tinggi badan minimal 40 cm.',
            'height.max' => 'Tinggi badan maksimal 130 cm.',
            'length.min' => 'Panjang badan minimal 40 cm.',
            'length.max' => 'Panjang badan maksimal 130 cm.',
            'head_circumference.min' => 'Lingkar kepala minimal 30 cm.',
            'head_circumference.max' => 'Lingkar kepala maksimal 60 cm.',
            'arm_circumference.min' => 'Lingkar lengan atas (LiLA) minimal 8 cm.',
            'arm_circumference.max' => 'Lingkar lengan atas (LiLA) maksimal 25 cm.',
        ]);
    }

    protected function validateDomain(array $data): array
    {
        $errors = [];

        $child = Child::where('nik', $data['child_nik'])
            ->where('posyandu_id', $this->posyandu->id)
            ->first();

        if (! $child) {
            return [[
                'column' => 'child_nik',
                'reason' => 'Data anak dengan NIK tersebut tidak ditemukan pada posyandu ini.',
            ]];
        }

        if (! empty($data['examination_date']) && $child->tanggal_lahir) {
            if (Carbon::parse($data['examination_date'])->lt(Carbon::parse($child->tanggal_lahir))) {
                $errors[] = [
                    'column' => 'examination_date',
                    'reason' => 'Tanggal pemeriksaan tidak boleh lebih awal dari tanggal lahir anak.',
                ];
            }
        }

        if ($this->resolveExaminerId() === null) {
            $errors[] = [
                'column' => 'examination_date',
                'reason' => 'Belum ada akun KADER/ADMIN untuk mengisi examiner_id. Jalankan ProductionDatabaseSeeder/import:kader terlebih dahulu.',
            ];
        }

        return $errors;
    }

    protected function persistRow(array $data): string
    {
        $child = Child::where('nik', $data['child_nik'])
            ->where('posyandu_id', $this->posyandu->id)
            ->firstOrFail();

        // Kunci idempotensi: (child_id, examination_date)
        $existing = Examination::where('child_id', $child->id)
            ->whereDate('examination_date', $data['examination_date'])
            ->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $examPayload = [
            'child_id' => $child->id,
            'posyandu_id' => $this->posyandu->id,
            'examination_date' => $data['examination_date'],
            'examiner_id' => $existing?->examiner_id ?? $this->resolveExaminerId(),
            'notes' => $data['notes'],
            'status' => $data['status'] ?: 'active',
        ];

        if ($existing) {
            $existing->update($examPayload);
            $exam = $existing;
            $result = 'updated';
        } else {
            $exam = Examination::create($examPayload);
            $result = 'inserted';
        }

        $exam->growthRecord()->updateOrCreate(
            ['examination_id' => $exam->id],
            [
                'weight' => $data['weight'],
                'height' => $data['height'],
                'length' => $data['length'],
                'head_circumference' => $data['head_circumference'],
                'arm_circumference' => $data['arm_circumference'],
            ]
        );

        // Hitung analisis pertumbuhan memakai GrowthAnalysisService jika growth_standards sudah terisi
        if ($this->hasGrowthStandards()) {
            $exam->load('growthRecord');
            app(GrowthAnalysisService::class)->analyze($child, $exam);
        } else {
            $this->skippedAnalysisCount++;
        }

        return $result;
    }

    private function hasGrowthStandards(): bool
    {
        if ($this->hasGrowthStandards === null) {
            $this->hasGrowthStandards = GrowthStandard::exists();
        }

        return $this->hasGrowthStandards;
    }

    private function resolveExaminerId(): ?int
    {
        if (auth()->id()) {
            return (int) auth()->id();
        }

        $kaderId = $this->posyandu->users()
            ->where('role', Role::KADER->value)
            ->value('users.id');
        if ($kaderId) {
            return (int) $kaderId;
        }

        $adminId = User::where('role', Role::ADMIN->value)->value('id');

        return $adminId ? (int) $adminId : null;
    }
}
