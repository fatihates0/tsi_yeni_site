<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (User $user): void {
            if ($user->role === 'admin') {
                $attributes = $user->getAttributes();

                if (! array_key_exists('is_super_admin', $attributes)) {
                    $user->is_super_admin = true;
                }

                if (! array_key_exists('admin_status', $attributes)) {
                    $user->admin_status = 'active';
                }

                if (! array_key_exists('hierarchy_level', $attributes)) {
                    $user->hierarchy_level = $user->is_super_admin ? 100 : 10;
                }
            }
        });
    }

    /**
     * Indicate that the user is an admin (Super Admin by default).
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
            'hierarchy_level' => 100,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
