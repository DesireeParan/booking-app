<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Order matters: each seeder below needs the rows created above it.
     */
    public function run(): void
    {
        $this->call([
            // The people: known login accounts plus a handful of members.
            UserSeeder::class,
            // The shelves: categories, authors, books and their physical copies.
            CatalogueSeeder::class,
            // The activity: loans, fines and reservations across every state.
            CirculationSeeder::class,
        ]);
    }
}
