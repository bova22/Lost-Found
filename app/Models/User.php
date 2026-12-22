<?php

namespace App\Models;

use App\Enums\ContactMethod;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = [
        'role' => 'user',
        'preferred_contact' => 'email',
    ];

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'telegram', 'preferred_contact',
    ];

    // Public nesting of a User must never expose contacts or authentication secrets.
    protected $hidden = [
        'email', 'phone', 'telegram', 'preferred_contact', 'email_verified_at',
        'password', 'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'preferred_contact' => ContactMethod::class,
            'email_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => strtolower(trim($value)));
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function isModerator(): bool
    {
        return in_array($this->role, [Role::Moderator, Role::Admin], true);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(ItemResponse::class, 'responder_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function moderationLogs(): HasMany
    {
        return $this->hasMany(ModerationLog::class, 'moderator_id');
    }
}
