<?php

namespace Database\Seeders;

use App\Enums\Locale;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Creates the four accounts used to log in during development, plus six
 * ordinary members so lists and queues have more than one name in them.
 * Every account uses the UserFactory password, 'password'.
 */
class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::factory()->admin()->create([
            'name' => 'Admin',
            'email' => 'admin@library.test',
        ]);

        User::factory()->librarian()->create([
            'name' => 'Librarian',
            'email' => 'librarian@library.test',
        ]);

        User::factory()->create([
            'name' => 'Member',
            'email' => 'member@library.test',
            'locale' => Locale::En,
        ]);

        User::factory()->filipino()->create([
            'name' => 'Miguel',
            'email' => 'miguel@library.test',
        ]);

        User::factory()->count(6)->create();
    }
}
