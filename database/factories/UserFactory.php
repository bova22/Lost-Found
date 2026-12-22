<?php

namespace Database\Factories;

use App\Enums\ContactMethod;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => strtolower(fake()->unique()->safeEmail()),
            'email_verified_at' => now(),
            // This is a test fixture only. Demo seed never uses this password.
            'password' => static::$password ??= Hash::make('password'),
            'role' => Role::User,
            'phone' => null,
            'telegram' => null,
            'preferred_contact' => ContactMethod::Email,
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    public function moderator(): static
    {
        return $this->state(fn () => ['role' => Role::Moderator]);
    }

    public function admin(): static
    {
        return $this->state(fn () => ['role' => Role::Admin]);
    }

    public function withPhone(): static
    {
        return $this->state(fn () => ['phone' => '+375 29 123-45-67', 'preferred_contact' => ContactMethod::Phone]);
    }

    public function withTelegram(): static
    {
        return $this->state(fn () => ['telegram' => 'demo_user_'.fake()->numerify('#####'), 'preferred_contact' => ContactMethod::Telegram]);
    }
}
