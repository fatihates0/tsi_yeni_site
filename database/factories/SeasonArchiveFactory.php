<?php

namespace Database\Factories;

use App\Models\SeasonArchive;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SeasonArchive> */
class SeasonArchiveFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'imdb_id' => 'tt1234567',
            'season' => 1,
            'track_ids' => [],
            'archive_name' => Str::lower(Str::random(10)).'_S01_TR_Pack.zip',
            'status' => 'queued',
            'progress' => 0,
            'stage' => 'Kuyrukta bekliyor',
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'ready',
            'progress' => 100,
            'stage' => 'İndirmeye hazır',
            'destination_key' => SeasonArchive::destinationPath($attributes['imdb_id'], $attributes['archive_name']),
            'file_path' => SeasonArchive::destinationPath($attributes['imdb_id'], $attributes['archive_name']),
            'expires_at' => now()->addDays(3),
        ]);
    }
}
