<?php

namespace Database\Factories;

use App\Models\Classes;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Classes>
 */
class ClassesFactory extends Factory
{
    protected $model = Classes::class;

    public function definition(): array
    {
        $majors = [
            'PPLG'         => [10, 11, 12],
            'Farmasi'      => [10, 11, 12],
            'Analis Kimia' => [10, 11, 12, 13],
        ];

        $major = $this->faker->randomElement(array_keys($majors));
        $grade = $this->faker->randomElement($majors[$major]);

        return [
            'grade' => $grade,
            'major' => $major,

            // Nomor rombel diundi UNIK, bukan dari 1–2.
            //
            // Tabel `classes` punya unique index pada (grade, major, rombel),
            // sementara versi sebelumnya mengundi ketiganya bebas dari ruang
            // yang cuma ~20 kombinasi. Membuat tiga kelas sekaligus karena itu
            // punya peluang nyata melanggar constraint — dan test yang gagal
            // adalah test yang sedang menguji hal lain sama sekali, dengan
            // pesan galat SQL yang tidak menunjuk ke sini.
            'rombel' => $this->faker->unique()->numberBetween(1, 200),
        ];
    }
}
