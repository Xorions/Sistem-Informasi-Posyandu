<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Posyandu;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;

class IssueResetLinksCommand extends Command
{
    protected $signature = 'users:issue-reset-links
                            {--role= : Role target: ORANG_TUA atau KADER (wajib)}
                            {--posyandu= : Kode posyandu target (wajib)}
                            {--only-must-change : Hanya akun yang masih berstatus must_change_password=true}';

    protected $description = 'Terbitkan tautan reset password sekali pakai berkedaluwarsa untuk aktivasi akun hasil impor';

    public function handle(): int
    {
        $role = strtoupper(trim((string) $this->option('role')));
        $posyanduCode = strtoupper(trim((string) $this->option('posyandu')));
        $onlyMustChange = (bool) $this->option('only-must-change');

        if (! in_array($role, [Role::ORANG_TUA->value, Role::KADER->value], true)) {
            $this->error('Opsi --role wajib diisi dengan ORANG_TUA atau KADER.');

            return self::FAILURE;
        }

        if ($posyanduCode === '') {
            $this->error('Opsi --posyandu=KODE wajib diisi.');

            return self::FAILURE;
        }

        $posyandu = Posyandu::whereRaw('UPPER(kode_posyandu) = ?', [$posyanduCode])->first();
        if (! $posyandu) {
            $this->error("Posyandu dengan kode '{$posyanduCode}' tidak ditemukan.");

            return self::FAILURE;
        }

        $query = User::query()->where('role', $role)->where('is_active', true);
        if ($onlyMustChange) {
            $query->where('must_change_password', true);
        }

        if ($role === Role::KADER->value) {
            $query->where(function ($q) use ($posyandu) {
                $q->whereHas('posyandus', fn ($p) => $p->where('posyandu.id', $posyandu->id))
                    ->orWhereHas('kader', fn ($k) => $k->where('posyandu_id', $posyandu->id));
            });
        } else {
            $query->whereNotNull('parent_id')
                ->whereHas('parent.children', fn ($c) => $c->where('posyandu_id', $posyandu->id));
        }

        $users = $query->orderBy('email')->get();
        if ($users->isEmpty()) {
            $this->warn("Tidak ada akun {$role} yang cocok untuk Posyandu {$posyandu->kode_posyandu}.");

            return self::SUCCESS;
        }

        $frontendBase = rtrim((string) env('FRONTEND_URL', config('app.url', 'http://localhost')), '/');
        $expireMinutes = (int) config('auth.passwords.users.expire', 60);

        $rows = [];
        foreach ($users as $user) {
            $token = Password::broker()->createToken($user);
            $link = $frontendBase.'/reset-password?token='.urlencode($token).'&email='.urlencode($user->email);
            $rows[] = [$user->name, $user->email, $link];
        }

        $this->info("Tautan reset password sekali pakai (kedaluwarsa dalam {$expireMinutes} menit):");
        $this->table(['Nama', 'Email', 'Tautan Reset Password'], $rows);

        return self::SUCCESS;
    }
}
