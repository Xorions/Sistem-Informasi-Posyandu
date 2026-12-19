<?php

namespace App\Imports;

use App\Http\Requests\StoreIbuHamilRequest;
use App\Models\IbuHamil;
use App\Models\ParentModel;
use Carbon\Carbon;

class IbuHamilImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'ibu-hamil';
    }

    public static function expectedTemplateColumns(): array
    {
        return [
            'parent_nik', 'hpht', 'tanggal_perkiraan_lahir', 'jarak_kehamilan',
            'jumlah_anak_lahir', 'tinggi_funds', 'berat_badan', 'golongan_darah',
            'riwayat_penyakit', 'status',
        ];
    }

    protected function idColumnsToCheck(): array
    {
        return ['parent_nik'];
    }

    protected function prepareRow(array $row): array
    {
        $golDarah = $this->cleanString($row['golongan_darah'] ?? null);

        return [
            'posyandu_id' => $this->posyandu->id,
            'parent_nik' => $this->cleanString($row['parent_nik'] ?? $row['nik'] ?? null),
            'hpht' => $this->normalizeDate($row['hpht'] ?? null),
            'tanggal_perkiraan_lahir' => $this->normalizeDate($row['tanggal_perkiraan_lahir'] ?? null),
            'jarak_kehamilan' => $this->cleanString($row['jarak_kehamilan'] ?? null),
            'jumlah_anak_lahir' => $this->cleanString($row['jumlah_anak_lahir'] ?? null),
            'tinggi_funds' => $this->cleanNumeric($row['tinggi_funds'] ?? null),
            'berat_badan' => $this->cleanNumeric($row['berat_badan'] ?? null),
            'golongan_darah' => $golDarah !== null ? strtoupper($golDarah) : null,
            'riwayat_penyakit' => $this->cleanString($row['riwayat_penyakit'] ?? null),
            'status' => strtolower($this->cleanString($row['status'] ?? null) ?? 'active'),
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreIbuHamilRequest())->rules();
        unset($baseRules['parent_id']);
        $baseRules['parent_nik'] = 'required|digits:16';

        return $baseRules;
    }

    protected function messages(): array
    {
        return array_merge((new StoreIbuHamilRequest())->messages(), [
            'parent_nik.required' => 'NIK ibu (parent_nik) wajib diisi.',
            'parent_nik.digits' => 'NIK ibu harus berjumlah 16 digit angka.',
        ]);
    }

    protected function validateDomain(array $data): array
    {
        $parentExists = ParentModel::where('nik', $data['parent_nik'])->exists();
        if (! $parentExists) {
            return [[
                'column' => 'parent_nik',
                'reason' => 'Data orang tua/ibu dengan NIK tersebut tidak ditemukan di tabel parents. Impor parents terlebih dahulu.',
            ]];
        }

        return [];
    }

    protected function persistRow(array $data): string
    {
        $parent = ParentModel::where('nik', $data['parent_nik'])->firstOrFail();

        $hpl = $data['tanggal_perkiraan_lahir'];
        if (empty($hpl) && ! empty($data['hpht'])) {
            $hpl = Carbon::parse($data['hpht'])->addDays(280)->format('Y-m-d');
        }

        $existing = IbuHamil::withTrashed()
            ->where('parent_id', $parent->id)
            ->where('posyandu_id', $this->posyandu->id)
            ->where('tanggal_perkiraan_lahir', $hpl)
            ->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'parent_id' => $parent->id,
            'posyandu_id' => $this->posyandu->id,
            'hpht' => $data['hpht'],
            'tanggal_perkiraan_lahir' => $hpl,
            'jarak_kehamilan' => $data['jarak_kehamilan'] !== null ? (int) $data['jarak_kehamilan'] : null,
            'jumlah_anak_lahir' => $data['jumlah_anak_lahir'] !== null ? (int) $data['jumlah_anak_lahir'] : null,
            'tinggi_funds' => $data['tinggi_funds'] !== null ? (float) $data['tinggi_funds'] : null,
            'berat_badan' => $data['berat_badan'] !== null ? (float) $data['berat_badan'] : null,
            'golongan_darah' => $data['golongan_darah'],
            'riwayat_penyakit' => $data['riwayat_penyakit'],
            'status' => $data['status'] ?: 'active',
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->update($payload);

            return 'updated';
        }

        IbuHamil::create($payload);

        return 'inserted';
    }
}
