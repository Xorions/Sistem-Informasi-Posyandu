<?php

namespace App\Imports;

use App\Enums\Role;
use App\Http\Requests\StoreKaderRequest;
use App\Models\Kader;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class KaderImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'kader';
    }

    public static function expectedTemplateColumns(): array
    {
        return ['nama_kader', 'nik_kader', 'no_hp', 'jabatan', 'pendidikan', 'alamat', 'tanggal_mulai_tugas', 'status', 'email'];
    }

    protected function idColumnsToCheck(): array
    {
        return ['nik_kader'];
    }

    protected function prepareRow(array $row): array
    {
        $nik = $this->cleanString($row['nik_kader'] ?? $row['nik'] ?? null);
        $rawPhone = $this->cleanString($row['no_hp'] ?? $row['nomor_telepon'] ?? null);
        $email = $this->cleanString($row['email'] ?? null);

        return [
            'posyandu_id' => $this->posyandu->id,
            'nama_kader' => $this->cleanString($row['nama_kader'] ?? null),
            'nik_kader' => $nik,
            'no_hp' => PhoneNormalizer::normalize($rawPhone),
            'jabatan' => $this->cleanString($row['jabatan'] ?? null),
            'pendidikan' => $this->cleanString($row['pendidikan'] ?? null),
            'alamat' => $this->cleanString($row['alamat'] ?? null),
            'tanggal_mulai_tugas' => $this->normalizeDate($row['tanggal_mulai_tugas'] ?? null),
            'status' => strtolower($this->cleanString($row['status'] ?? null) ?? 'active'),
            'email' => $email !== null ? strtolower($email) : null,
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreKaderRequest())->rules();
        unset($baseRules['nik'], $baseRules['user_id']);
        // Unik NIK ditangani idempotent di persistRow (skip / update-existing)
        $baseRules['nik_kader'] = 'nullable|digits:16';
        $baseRules['email'] = 'nullable|email|max:255';

        return $baseRules;
    }

    protected function messages(): array
    {
        return (new StoreKaderRequest())->messages();
    }

    protected function persistRow(array $data): string
    {
        $existing = null;
        if (! empty($data['nik_kader'])) {
            $existing = Kader::withTrashed()->where('nik_kader', $data['nik_kader'])->first();
        }

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $userId = $existing?->user_id;
        if (! empty($data['email'])) {
            $user = User::where('email', $data['email'])->first();
            if (! $user) {
                $randomPassword = Str::password(24, letters: true, numbers: true, symbols: true);
                $user = User::create([
                    'name' => $data['nama_kader'],
                    'email' => $data['email'],
                    'password' => Hash::make($randomPassword),
                    'role' => Role::KADER->value,
                    'phone' => $data['no_hp'],
                    'must_change_password' => true,
                ]);
                $this->generatedCredentials[] = [
                    'email' => $user->email,
                    'role' => Role::KADER->value,
                    'password' => $randomPassword,
                ];
            }
            $user->posyandus()->syncWithoutDetaching([$this->posyandu->id]);
            $userId = $user->id;
        }

        $payload = [
            'posyandu_id' => $this->posyandu->id,
            'user_id' => $userId,
            'nama_kader' => $data['nama_kader'],
            'nik_kader' => $data['nik_kader'],
            'no_hp' => $data['no_hp'],
            'jabatan' => $data['jabatan'],
            'pendidikan' => $data['pendidikan'],
            'alamat' => $data['alamat'],
            'tanggal_mulai_tugas' => $data['tanggal_mulai_tugas'],
            'status' => $data['status'] ?: 'active',
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->update($payload);

            return 'updated';
        }

        Kader::create($payload);

        return 'inserted';
    }
}
