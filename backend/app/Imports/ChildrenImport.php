<?php

namespace App\Imports;

use App\Enums\Role;
use App\Http\Requests\StoreChildRequest;
use App\Models\Child;
use App\Models\Examination;
use App\Models\ParentModel;
use App\Models\User;

class ChildrenImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'children';
    }

    public static function expectedTemplateColumns(): array
    {
        return [
            'nik', 'nama_lengkap', 'nama_panggilan', 'tempat_lahir', 'tanggal_lahir',
            'jenis_kelamin', 'alamat', 'nomor_kk', 'status', 'parent_nik', 'relationship',
            'is_primary_contact', 'examination_date', 'weight', 'height', 'length',
            'head_circumference', 'arm_circumference',
        ];
    }

    protected function idColumnsToCheck(): array
    {
        return ['nik', 'nomor_kk', 'parent_nik'];
    }

    protected function prepareRow(array $row): array
    {
        $gender = $this->cleanString($row['jenis_kelamin'] ?? null);
        $relationship = $this->cleanString($row['relationship'] ?? null);
        $primaryRaw = $this->cleanString($row['is_primary_contact'] ?? null);

        $isPrimary = false;
        if ($primaryRaw !== null) {
            $isPrimary = in_array(strtolower($primaryRaw), ['1', 'true', 'ya', 'yes'], true);
        }

        return [
            'posyandu_id' => $this->posyandu->id,
            'nik' => $this->cleanString($row['nik'] ?? null),
            'nama_lengkap' => $this->cleanString(strip_tags((string) ($row['nama_lengkap'] ?? ''))),
            'nama_panggilan' => $this->cleanString(strip_tags((string) ($row['nama_panggilan'] ?? ''))),
            'tempat_lahir' => $this->cleanString($row['tempat_lahir'] ?? null),
            'tanggal_lahir' => $this->normalizeDate($row['tanggal_lahir'] ?? null),
            'jenis_kelamin' => $gender !== null ? strtoupper($gender) : null,
            'alamat' => $this->cleanString($row['alamat'] ?? null),
            'nomor_kk' => $this->cleanString($row['nomor_kk'] ?? null),
            'status' => strtolower($this->cleanString($row['status'] ?? null) ?? 'active'),
            'parent_nik' => $this->cleanString($row['parent_nik'] ?? null),
            'relationship' => $relationship !== null ? ucfirst(strtolower($relationship)) : 'Ibu',
            'is_primary_contact' => $isPrimary,
            // Opsional: pemeriksaan antropometri awal bila disertakan di CSV
            'examination_date' => $this->normalizeDate($row['examination_date'] ?? null),
            'weight' => $this->cleanNumeric($row['weight'] ?? null),
            'height' => $this->cleanNumeric($row['height'] ?? null),
            'length' => $this->cleanNumeric($row['length'] ?? null),
            'head_circumference' => $this->cleanNumeric($row['head_circumference'] ?? null),
            'arm_circumference' => $this->cleanNumeric($row['arm_circumference'] ?? null),
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreChildRequest())->rules();
        // Hapus nested parents array rules karena CSV memakai kolom flat parent_nik
        foreach (array_keys($baseRules) as $key) {
            if ($key === 'parents' || str_starts_with($key, 'parents.')) {
                unset($baseRules[$key]);
            }
        }

        // posyandu_id sudah diverifikasi dari model Posyandu di BaseImportCommand (hindari query exists per baris)
        $baseRules['posyandu_id'] = 'required|integer';
        // Unik NIK ditangani idempotent di persistRow (skip / update-existing)
        $baseRules['nik'] = 'nullable|digits:16';
        $baseRules['parent_nik'] = 'nullable|digits:16';
        $baseRules['relationship'] = 'nullable|in:Ayah,Ibu,Wali';
        $baseRules['is_primary_contact'] = 'nullable|boolean';

        // Batas medis antropometri ketat (sesuai spesifikasi sistem)
        $hasAnthropometry = $this->hasAnthropometryData($data);
        $baseRules['examination_date'] = $hasAnthropometry ? 'required|date|before_or_equal:today' : 'nullable|date|before_or_equal:today';
        $baseRules['weight'] = 'nullable|numeric|min:1.5|max:35';
        $baseRules['height'] = 'nullable|numeric|min:40|max:130';
        $baseRules['length'] = 'nullable|numeric|min:40|max:130';
        $baseRules['head_circumference'] = 'nullable|numeric|min:30|max:60';
        $baseRules['arm_circumference'] = $hasAnthropometry
            ? 'required|numeric|min:8|max:25'
            : 'nullable|numeric|min:8|max:25';

        return $baseRules;
    }

    protected function messages(): array
    {
        return array_merge((new StoreChildRequest())->messages(), [
            'parent_nik.digits' => 'NIK orang tua harus berjumlah 16 digit angka.',
            'weight.min' => 'Berat badan minimal 1.5 kg.',
            'weight.max' => 'Berat badan maksimal 35 kg.',
            'height.min' => 'Tinggi badan minimal 40 cm.',
            'height.max' => 'Tinggi badan maksimal 130 cm.',
            'length.min' => 'Panjang badan minimal 40 cm.',
            'length.max' => 'Panjang badan maksimal 130 cm.',
            'head_circumference.min' => 'Lingkar kepala minimal 30 cm.',
            'head_circumference.max' => 'Lingkar kepala maksimal 60 cm.',
            'arm_circumference.required' => 'Lingkar lengan atas (LiLA) wajib diisi jika menyertakan data pemeriksaan.',
            'arm_circumference.min' => 'Lingkar lengan atas (LiLA) minimal 8 cm.',
            'arm_circumference.max' => 'Lingkar lengan atas (LiLA) maksimal 25 cm.',
        ]);
    }

    protected function validateDomain(array $data): array
    {
        $errors = [];

        if (! empty($data['parent_nik'])) {
            $parentExists = ParentModel::where('nik', $data['parent_nik'])->exists();
            if (! $parentExists) {
                $errors[] = [
                    'column' => 'parent_nik',
                    'reason' => 'Data orang tua dengan NIK tersebut belum ditemukan di tabel parents. Impor parents terlebih dahulu.',
                ];
            }
        }

        if ($this->hasAnthropometryData($data) && $this->resolveExaminerId() === null) {
            $errors[] = [
                'column' => 'examination_date',
                'reason' => 'Belum ada akun KADER/ADMIN di tabel users untuk mencatat examiner_id pemeriksaan awal. Jalankan ProductionDatabaseSeeder atau import:kader terlebih dahulu.',
            ];
        }

        return $errors;
    }

    protected function persistChunk(array $validRows): void
    {
        // Pre-fetch existing NIK dalam satu query untuk menghindari N+1 per baris
        $niks = array_values(array_unique(array_filter(
            array_map(fn ($item) => $item['data']['nik'] ?? null, $validRows)
        )));

        $existingMap = [];
        if (count($niks) > 0) {
            $existingMap = Child::withTrashed()
                ->whereIn('nik', $niks)
                ->pluck('id', 'nik')
                ->all();
        }

        $bulkInsertRows = [];
        $now = now()->toDateTimeString();

        foreach ($validRows as $item) {
            $data = $item['data'];
            $nik = $data['nik'] ?? null;
            $hasExisting = $nik !== null && isset($existingMap[$nik]);

            // Gunakan bulk insert cepat untuk baris baru tanpa relasi parent_nik & tanpa pemeriksaan awal
            if (! $hasExisting && empty($data['parent_nik']) && ! $this->hasAnthropometryData($data)) {
                if ($nik !== null) {
                    $existingMap[$nik] = true; // Cegah duplikat dalam chunk yang sama
                }
                $bulkInsertRows[] = [
                    'posyandu_id' => $this->posyandu->id,
                    'nik' => $nik,
                    'nama_lengkap' => $data['nama_lengkap'],
                    'nama_panggilan' => $data['nama_panggilan'],
                    'tempat_lahir' => $data['tempat_lahir'],
                    'tanggal_lahir' => $data['tanggal_lahir'],
                    'jenis_kelamin' => $data['jenis_kelamin'],
                    'alamat' => $data['alamat'],
                    'nomor_kk' => $data['nomor_kk'],
                    'status' => $data['status'] ?: 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            $result = $this->persistRow($data);
            match ($result) {
                'inserted' => $this->insertedCount++,
                'updated' => $this->updatedCount++,
                'skipped' => $this->skippedCount++,
                default => null,
            };
        }

        if (count($bulkInsertRows) > 0) {
            Child::insert($bulkInsertRows);
            $this->insertedCount += count($bulkInsertRows);
        }
    }

    protected function persistRow(array $data): string
    {
        $existing = null;
        if (! empty($data['nik'])) {
            $existing = Child::withTrashed()->where('nik', $data['nik'])->first();
        }

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'posyandu_id' => $this->posyandu->id,
            'nik' => $data['nik'],
            'nama_lengkap' => $data['nama_lengkap'],
            'nama_panggilan' => $data['nama_panggilan'],
            'tempat_lahir' => $data['tempat_lahir'],
            'tanggal_lahir' => $data['tanggal_lahir'],
            'jenis_kelamin' => $data['jenis_kelamin'],
            'alamat' => $data['alamat'],
            'nomor_kk' => $data['nomor_kk'],
            'status' => $data['status'] ?: 'active',
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->update($payload);
            $child = $existing;
            $status = 'updated';
        } else {
            $child = Child::create($payload);
            $status = 'inserted';
        }

        // Tautkan pivot child_parent jika parent_nik diberikan
        if (! empty($data['parent_nik'])) {
            $parent = ParentModel::where('nik', $data['parent_nik'])->first();
            if ($parent) {
                $child->parents()->syncWithoutDetaching([
                    $parent->id => [
                        'relationship' => $data['relationship'] ?: 'Ibu',
                        'is_primary_contact' => (bool) $data['is_primary_contact'],
                    ],
                ]);
            }
        }

        // Opsional: simpan pemeriksaan awal jika kolom antropometri diisi
        if ($this->hasAnthropometryData($data)) {
            $exam = Examination::firstOrCreate(
                [
                    'child_id' => $child->id,
                    'posyandu_id' => $this->posyandu->id,
                    'examination_date' => $data['examination_date'],
                ],
                [
                    'examiner_id' => $this->resolveExaminerId(),
                    'notes' => 'Data pemeriksaan awal (hasil impor)',
                    'status' => 'active',
                ]
            );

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
        }

        return $status;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasAnthropometryData(array $data): bool
    {
        return $data['weight'] !== null
            || $data['height'] !== null
            || $data['length'] !== null
            || $data['head_circumference'] !== null
            || $data['arm_circumference'] !== null
            || $data['examination_date'] !== null;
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
