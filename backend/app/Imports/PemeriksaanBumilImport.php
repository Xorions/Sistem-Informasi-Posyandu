<?php

namespace App\Imports;

use App\Http\Requests\StorePemeriksaanBumilRequest;
use App\Models\IbuHamil;
use App\Models\ParentModel;
use App\Models\PemeriksaanBumil;

class PemeriksaanBumilImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'pemeriksaan-bumil';
    }

    public static function expectedTemplateColumns(): array
    {
        return [
            'ibu_nik', 'tanggal_periksa', 'usia_kehamilan', 'berat_badan', 'tinggi_badan',
            'tekanan_darah', 'lingkar_lengan_atas', 'tinggi_funds', 'denyut_jantung_janin',
            'posisi_janin', 'keluhan', 'catatan', 'status',
        ];
    }

    protected function idColumnsToCheck(): array
    {
        return ['ibu_nik'];
    }

    protected function prepareRow(array $row): array
    {
        $status = $this->cleanString($row['status'] ?? null);

        return [
            'ibu_nik' => $this->cleanString($row['ibu_nik'] ?? $row['parent_nik'] ?? null),
            'tanggal_periksa' => $this->normalizeDate($row['tanggal_periksa'] ?? null),
            'usia_kehamilan' => $this->cleanString($row['usia_kehamilan'] ?? null),
            'berat_badan' => $this->cleanNumeric($row['berat_badan'] ?? null),
            'tinggi_badan' => $this->cleanNumeric($row['tinggi_badan'] ?? null),
            'tekanan_darah' => $this->cleanString($row['tekanan_darah'] ?? null),
            'lingkar_lengan_atas' => $this->cleanNumeric($row['lingkar_lengan_atas'] ?? null),
            'tinggi_funds' => $this->cleanNumeric($row['tinggi_funds'] ?? null),
            'denyut_jantung_janin' => $this->cleanString($row['denyut_jantung_janin'] ?? null),
            'posisi_janin' => $this->cleanString($row['posisi_janin'] ?? null),
            'keluhan' => $this->cleanString($row['keluhan'] ?? null),
            'catatan' => $this->cleanString($row['catatan'] ?? null),
            'status' => $status !== null ? strtolower($status) : 'normal',
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StorePemeriksaanBumilRequest())->rules();
        unset($baseRules['ibu_hamil_id']);
        $baseRules['ibu_nik'] = 'required|digits:16';

        return $baseRules;
    }

    protected function messages(): array
    {
        return array_merge((new StorePemeriksaanBumilRequest())->messages(), [
            'ibu_nik.required' => 'NIK ibu hamil (ibu_nik) wajib diisi.',
            'ibu_nik.digits' => 'NIK ibu hamil harus berjumlah 16 digit angka.',
        ]);
    }

    protected function validateDomain(array $data): array
    {
        $ibuHamil = $this->findIbuHamilByNik((string) $data['ibu_nik']);
        if (! $ibuHamil) {
            return [[
                'column' => 'ibu_nik',
                'reason' => 'Data ibu hamil dengan NIK tersebut tidak ditemukan pada posyandu ini. Impor ibu-hamil terlebih dahulu.',
            ]];
        }

        return [];
    }

    protected function persistRow(array $data): string
    {
        $ibuHamil = $this->findIbuHamilByNik((string) $data['ibu_nik']);

        // Kunci idempotensi: (ibu_hamil_id, tanggal_periksa)
        $existing = PemeriksaanBumil::where('ibu_hamil_id', $ibuHamil->id)
            ->whereDate('tanggal_periksa', $data['tanggal_periksa'])
            ->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'ibu_hamil_id' => $ibuHamil->id,
            'examiner_id' => auth()->id(),
            'tanggal_periksa' => $data['tanggal_periksa'],
            'usia_kehamilan' => (int) $data['usia_kehamilan'],
            'berat_badan' => $data['berat_badan'] !== null ? (float) $data['berat_badan'] : null,
            'tinggi_badan' => $data['tinggi_badan'] !== null ? (float) $data['tinggi_badan'] : null,
            'tekanan_darah' => $data['tekanan_darah'],
            'lingkar_lengan_atas' => $data['lingkar_lengan_atas'] !== null ? (float) $data['lingkar_lengan_atas'] : null,
            'tinggi_funds' => $data['tinggi_funds'] !== null ? (float) $data['tinggi_funds'] : null,
            'denyut_jantung_janin' => $data['denyut_jantung_janin'] !== null ? (int) $data['denyut_jantung_janin'] : null,
            'posisi_janin' => $data['posisi_janin'],
            'keluhan' => $data['keluhan'],
            'catatan' => $data['catatan'],
            'status' => $data['status'] ?: 'normal',
        ];

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        PemeriksaanBumil::create($payload);

        return 'inserted';
    }

    private function findIbuHamilByNik(string $nik): ?IbuHamil
    {
        $parent = ParentModel::where('nik', $nik)->first();
        if (! $parent) {
            return null;
        }

        return IbuHamil::where('parent_id', $parent->id)
            ->where('posyandu_id', $this->posyandu->id)
            ->latest('id')
            ->first();
    }
}
