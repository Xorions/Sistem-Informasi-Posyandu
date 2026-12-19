<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = ['name', 'email', 'password', 'role', 'phone', 'is_active', 'must_change_password', 'parent_id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    public function posyandus()
    {
        return $this->belongsToMany(Posyandu::class, 'user_posyandu')->withTimestamps();
    }

    public function getPosyanduIdAttribute(): ?int
    {
        if ($this->relationLoaded('kader') && $this->kader) {
            return $this->kader->posyandu_id;
        }

        if ($this->relationLoaded('posyandus') && $this->posyandus->isNotEmpty()) {
            return $this->posyandus->first()->id;
        }

        return $this->kader?->posyandu_id ?? $this->posyandus()->value('posyandu.id');
    }

    /** Data orang tua yang tertaut dengan akun ini. Hanya relevan untuk ORANG_TUA. */
    public function parent()
    {
        return $this->belongsTo(ParentModel::class, 'parent_id');
    }

    /** Profil kader yang tertaut dengan akun ini, bila ada. */
    public function kader()
    {
        return $this->hasOne(Kader::class);
    }

    public function examinations()
    {
        return $this->hasMany(Examination::class, 'examiner_id');
    }

    public function hasRole(string|array $roles): bool
    {
        $roles = is_array($roles) ? $roles : [$roles];

        return in_array($this->role, $roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::ADMIN->value || $this->role === Role::ADMIN;
    }

    public function isKader(): bool
    {
        return $this->role === Role::KADER->value || $this->role === Role::KADER;
    }

    public function isOrangTua(): bool
    {
        return $this->role === Role::ORANG_TUA->value || $this->role === Role::ORANG_TUA;
    }

    /**
     * Memeriksa apakah user adalah Admin Utama (memiliki akses semua posyandu).
     * Admin cabang hanya ditugaskan pada posyandu cabang tertentu.
     */
    public function isSuperAdmin(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        $assignedCount = $this->posyandus()->count();
        $totalPosyandu = Posyandu::count();

        return $assignedCount === 0 || $assignedCount >= $totalPosyandu;
    }

    /**
     * Daftar id posyandu yang boleh diakses pengguna ini.
     *
     * Admin Utama punya akses ke seluruh posyandu.
     * Admin Cabang & Kader terbatas pada posyandu yang ditugaskan di user_posyandu.
     * ORANG_TUA mendapat akses ke posyandu tempat anaknya terdaftar.
     */
    public function posyanduIds(): array
    {
        if ($this->isSuperAdmin()) {
            return Posyandu::pluck('id')->toArray();
        }

        if ($this->isAdmin() || $this->isKader()) {
            return $this->posyandus()->pluck('posyandu.id')->toArray();
        }

        if ($this->isOrangTua()) {
            if (! $this->parent_id) {
                return [];
            }

            return Child::whereHas('parents', fn ($q) => $q->where('parents.id', $this->parent_id))
                ->distinct()
                ->pluck('posyandu_id')
                ->toArray();
        }

        return $this->posyandus()->pluck('posyandu.id')->toArray();
    }

    public function canAccessPosyandu(?int $posyanduId): bool
    {
        if (! $posyanduId) {
            return true;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($posyanduId, $this->posyanduIds(), true);
    }

    /** Apakah anak ini milik pengguna ini? Dipakai policy untuk ORANG_TUA. */
    public function ownsChild(Child $child): bool
    {
        if (! $this->isOrangTua() || ! $this->parent_id) {
            return false;
        }

        return $child->parents()->where('parents.id', $this->parent_id)->exists();
    }
}
