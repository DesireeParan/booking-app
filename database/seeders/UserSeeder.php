<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Creates one known account per role so each permission level can be
     * logged into during development, then a pool of ordinary members.
     * Every account uses the UserFactory's default password.
     */
    public function run(): void
    {
        $this->firstOrCreateByEmail('admin@example.com', 'Admin User', Role::Admin);
        $this->firstOrCreateByEmail('librarian@example.com', 'Librarian User', Role::Librarian);
        $this->firstOrCreateByEmail('member@example.com', 'Member User', Role::Member);

        User::factory()->count(20)->create();
    }

    /**
     * Create the named account for a role, or leave it alone if it already exists.
     */
    private function firstOrCreateByEmail(string $email, string $name, Role $role): void
    {
        if (User::where('email', $email)->exists()) {
            return;
        }

        User::factory()->create([
            'name' => $name,
            'email' => $email,
            'role' => $role,
        ]);
    }
}
