<?php

namespace Database\Seeders;

use App\Models\Author;
use Illuminate\Database\Seeder;

class AuthorSeeder extends Seeder
{
    /**
     * Authors with a known place in the catalogue, seeded by name so the
     * book seeder can attach them deterministically.
     *
     * @var array<int, string>
     */
    private const AUTHORS = [
        'José Rizal',
        'Nick Joaquín',
        'F. Sionil José',
        'Lualhati Bautista',
        'Jessica Hagedorn',
        'Gina Apostol',
        'Ambeth Ocampo',
        'Carlos Bulosan',
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (self::AUTHORS as $name) {
            Author::firstOrCreate(['name' => $name]);
        }

        Author::factory()->count(12)->create();
    }
}
