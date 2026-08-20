<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Models\Student;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    /**
     * Endpoint ini melayani dua pemakai: form peminjaman siswa (publik) dan
     * halaman admin. Defaultnya hanya siswa aktif — siswa yang sudah lulus atau
     * keluar tetap dikirim aplikasi pusat supaya statusnya diketahui, bukan
     * supaya ia masih bisa meminjam. Admin meminta daftar utuh lewat
     * `?include_inactive=1` untuk melihat status itu.
     */
    public function index(Request $request)
    {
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
