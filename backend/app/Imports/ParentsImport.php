<?php

namespace App\Imports;

use App\Enums\Role;
use App\Http\Requests\StoreParentRequest;
use App\Models\ParentModel;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ParentsImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'parents';
    }

    public static function expectedTemplateColumns(): array
    {
        return ['nik', 'nama_lengkap', 'tempat_lahir', 'tanggal_lahir', 'jenis_kelamin', 'alamat', 'nomor_telepon', 'pekerjaan', 'email'];
    }

    protected function idColumnsToCheck(): array
    {
        return ['nik'];
    }

    protected function prepareRow(array $row): array
    {
        $rawPhone = $this->cleanString($row['nomor_telepon'] ?? $row['no_hp'] ?? null);
        $gender = $this->cleanString($row['jenis_kelamin'] ?? null);
        $email = $this->cleanString($row['email'] ?? null);

        return [
            'nik' => $this->cleanString($row['nik'] ?? null),
            'nama_lengkap' => $this->cleanString($row['nama_lengkap'] ?? null),
            'tempat_lahir' => $this->cleanString($row['tempat_lahir'] ?? null),
            'tanggal_lahir' => $this->normalizeDate($row['tanggal_lahir'] ?? null),
            'jenis_kelamin' => $gender !== null ? strtoupper($gender) : null,
            'alamat' => $this->cleanString($row['alamat'] ?? null),
            'nomor_telepon' => PhoneNormalizer::normalize($rawPhone),
            'pekerjaan' => $this->cleanString($row['pekerjaan'] ?? null),
            'email' => $email !== null ? strtolower($email) : null,
        ];
    }

    protected function rules(array $data): array
    {
        $baseRules = (new StoreParentRequest())->rules();
        // Unik NIK ditangani idempotent di persistRow (skip / update-existing)
        $baseRules['nik'] = 'nullable|digits:16';
        $baseRules['email'] = 'nullable|email|max:255';

        return $baseRules;
    }

    protected function messages(): array
    {
        return (new StoreParentRequest())->messages();
    }

    protected function persistRow(array $data): string
    {
        $existing = null;
        if (! empty($data['nik'])) {
            $existing = ParentModel::withTrashed()->where('nik', $data['nik'])->first();
        }

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'nik' => $data['nik'],
            'nama_lengkap' => $data['nama_lengkap'],
            'tempat_lahir' => $data['tempat_lahir'],
            'tanggal_lahir' => $data['tanggal_lahir'],
            'jenis_kelamin' => $data['jenis_kelamin'],
            'alamat' => $data['alamat'],
            'nomor_telepon' => $data['nomor_telepon'],
            'pekerjaan' => $data['pekerjaan'],
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->update($payload);
            $parent = $existing;
            $status = 'updated';
        } else {
            $parent = ParentModel::create($payload);
            $status = 'inserted';
        }

        // Opsional: buat akun ORANG_TUA tertaut ke parent_id jika kolom email diisi
        if (! empty($data['email'])) {
            $user = User::where('email', $data['email'])->first();
            if (! $user) {
                $randomPassword = Str::password(24, letters: true, numbers: true, symbols: true);
                $user = User::create([
                    'name' => $parent->nama_lengkap,
                    'email' => $data['email'],
                    'password' => Hash::make($randomPassword),
                    'role' => Role::ORANG_TUA->value,
                    'phone' => $parent->nomor_telepon,
                    'parent_id' => $parent->id,
                    'must_change_password' => true,
                ]);
                $this->generatedCredentials[] = [
                    'email' => $user->email,
                    'role' => Role::ORANG_TUA->value,
                    'password' => $randomPassword,
                ];
            } elseif ($user->role === Role::ORANG_TUA->value && $user->parent_id === null) {
                $user->update(['parent_id' => $parent->id]);
            }
        }

        return $status;
    }
}
