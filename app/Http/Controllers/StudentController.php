<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Models\Student;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    /**
     * Endpoint ini melayani dua pemakai dengan hak yang berbeda jauh, lewat satu
     * rute yang sengaja dibiarkan publik supaya siswa bisa meminjam tanpa login.
     *
     * Tanpa login, yang keluar hanya secukupnya untuk mengisi combobox peminjaman:
     * satu kelas sekali jalan, hanya siswa aktif, dan hanya `id`, `name`,
     * `class_id`. NIS TIDAK ikut. Ini bukan kehati-hatian teoretis — isi tabel ini
     * adalah buku induk siswa asli yang ditarik dari aplikasi pusat, dan sebelum
     * pembatasan ini `GET /api/students` tanpa parameter mengembalikan seluruh
     * roster berikut NIS-nya kepada siapa pun yang bisa menjangkau servernya.
     *
     * Aplikasi ini memang tidak dipublikasikan ke internet, jadi "siapa pun" di
     * sini berarti siapa pun di jaringan sekolah — termasuk siswa yang memakai
     * wifi yang sama. Itu justru populasi yang paling mungkin mencobanya.
     *
     * Dengan login, perilakunya persis seperti sebelumnya: seluruh kolom, relasi
     * kelas ikut dimuat, dan `?include_inactive=1` membuka siswa non-aktif
     * (pusat sengaja tetap mengirim mereka supaya statusnya diketahui, bukan
     * supaya mereka masih bisa meminjam).
     */
    public function index(Request $request)
    {
        // Rute ini di luar middleware `auth:sanctum`, jadi guard-nya dipanggil
        // sendiri: yang membawa token dapat pandangan admin, sisanya tidak.
        $admin = $request->user('sanctum') !== null;

        if (! $admin) {
            if (! $request->filled('class_id')) {
                return response()->json([
                    'message' => 'Pilih kelas lebih dulu — daftar siswa hanya bisa dibaca per kelas.',
                ], 422);
            }

            $students = Student::query()
                ->where('class_id', $request->integer('class_id'))
                ->active()
                ->orderBy('name')
                ->get(['id', 'name', 'class_id']);

            return response()->json($students);
        }

        $students = Student::with('class')
            ->when($request->class_id, fn ($q) => $q->where('class_id', $request->class_id))
            ->unless($request->boolean('include_inactive'), fn ($q) => $q->active())
            ->get();

        return response()->json($students);
    }

    public function store(StoreStudentRequest $request)
    {
        $student = Student::create($request->validated());

        return response()->json($student->load('class'), 201);
    }

    public function show(Student $student)
    {
        return response()->json($student->load('class'));
    }

    public function update(UpdateStudentRequest $request, Student $student)
    {
        $student->update($request->validated());

        return response()->json($student->fresh()->load('class'));
    }

    public function destroy(Student $student)
    {
        $student->delete();

        return response()->json(['message' => 'Siswa berhasil dihapus']);
    }
}
