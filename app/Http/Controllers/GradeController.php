<?php

namespace App\Http\Controllers;

use App\Models\Grade;
use App\Models\Student;
use App\Services\GradeCalculationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GradeController extends Controller
{
    public function index(Request $request)
    {
        $query = Grade::query()->with(['student', 'subject', 'schoolClass', 'user']);
        
        $user = Auth::user();
        if (!$user->isAdmin()) {
            if ($request->filled('class_id') && $request->filled('subject_id')) {
                $teacher = \App\Models\Teacher::where('auth_user_id', $user->id)->first();
                $isWaliKelas = \App\Models\SchoolClass::where('id', $request->class_id)->where('user_id', $user->id)->exists();
                $isAssigned = $teacher && \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                    ->where('class_id', $request->class_id)
                    ->where('subject_id', $request->subject_id)
                    ->exists();

                if (!$isWaliKelas && !$isAssigned) {
                    return response()->json(['message' => 'Unauthorized'], 403);
                }
            } else {
                $query->where(function($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('schoolClass', function($sq) use ($user) {
                          $sq->where('user_id', $user->id);
                      });
                });
            }
        }

        if ($request->filled('class_id')) {
            $query->where('class_id', $request->class_id);
        }
        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }

        // filled() dipakai agar nilai kosong ('') tidak menjadi filter yang mengosongkan hasil.
        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }
        if ($request->filled('academic_year')) {
            $query->where('academic_year', $request->academic_year);
        }
        if ($request->filled('class_id')) {
            $query->where('class_id', $request->class_id);
        }
        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }
        if ($request->filled('date')) {
            $query->where('date', $request->date);
        }
        if ($request->has('date_start') && $request->has('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('topic')) {
            $query->where('topic', $request->topic);
        }
        // Support legacy filtering
        if ($request->has('className')) {
             $query->whereHas('schoolClass', function($q) use ($request) {
                 $q->where('rombel', $request->className);
             });
        }

        $grades = $query->orderBy('date', 'desc')->get();
        return response()->json(['data' => $grades]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'subject_id' => 'nullable|exists:subjects,id',
            'class_id' => 'nullable|exists:classes,id',
            'score' => 'required|numeric',
            'type' => 'required|string',
            'date' => 'required|date',
            'semester' => 'required|string',
            'academic_year' => 'required|string',
            'topic' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        // [SECURITY] Ensure non-admin teachers can only input grades for classes they teach
        $user = Auth::user();
        if (!$user->isAdmin()) {
            $teacher = \App\Models\Teacher::where('auth_user_id', $user->id)->first();
            if (!$teacher) {
                return response()->json([
                    'message' => 'Data guru tidak ditemukan. Hubungi admin untuk verifikasi.'
                ], 403);
            }

            // Check if teacher is assigned to this class and subject
            $isAssigned = \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                ->where('class_id', $request->class_id)
                ->where('subject_id', $request->subject_id)
                ->exists();

            if (!$isAssigned) {
                return response()->json([
                    'message' => 'Anda tidak memiliki akses untuk memasukkan nilai di kelas/mata pelajaran ini.'
                ], 403);
            }
        }

        $grade = Grade::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'student_id' => $request->student_id,
                'class_id' => $request->class_id,
                'subject_id' => $request->subject_id,
                'date' => $request->date,
                'type' => $request->type,
                'topic' => $request->topic, // Material unique identifier for that day/type
                'semester' => $request->semester,
                'academic_year' => $request->academic_year
            ],
            array_merge($validated, ['user_id' => Auth::id()])
        );

        // Push to student
        $subjectName = $grade->subject?->name ?? 'Pelajaran';
        $typeLabel = $request->type;
        $topicName = $request->topic ?? 'Evaluasi';
        \App\Services\PushNotificationService::sendToStudentParent(
            $grade->student_id,
            'Penilaian Baru',
            "Nilai {$topicName} pada mapel {$subjectName} ({$typeLabel}) baru dicatat.",
            '/siswa/nilai'
        );

        return response()->json($grade, 201);
    }

    public function storeBatch(Request $request)
    {
        $request->validate([
            'grades' => 'required|array',
            'grades.*.student_id' => 'required|exists:students,id',
            'grades.*.score' => 'required|numeric',
            'class_id' => 'required|exists:classes,id',
            'subject_id' => 'required|exists:subjects,id',
            'date' => 'required|date',
            'type' => 'required|string', // Assessment Type
            'topic' => 'required|string', // Material
            'semester' => 'required|string',
            'academic_year' => 'required|string',
        ]);

        // [SECURITY] Ensure non-admin teachers can only input grades for classes they teach
        $user = Auth::user();
        if (!$user->isAdmin()) {
            $teacher = \App\Models\Teacher::where('auth_user_id', $user->id)->first();
            if (!$teacher) {
                return response()->json([
                    'message' => 'Data guru tidak ditemukan. Hubungi admin untuk verifikasi.'
                ], 403);
            }

            // Check if teacher is assigned to this class and subject
            $isAssigned = \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                ->where('class_id', $request->class_id)
                ->where('subject_id', $request->subject_id)
                ->exists();

            if (!$isAssigned) {
                return response()->json([
                    'message' => 'Anda tidak memiliki akses untuk memasukkan nilai di kelas/mata pelajaran ini.'
                ], 403);
            }
        }
        
        try {
            DB::beginTransaction();
            
            $commonData = $request->only(['class_id', 'subject_id', 'date', 'type', 'topic', 'semester', 'academic_year']);
            $gradesData = $request->grades;
            $savedGrades = [];

            foreach ($gradesData as $g) {
                // Get old value if exists for auditing
                $existing = Grade::where([
                    'user_id' => Auth::id(),
                    'student_id' => $g['student_id'],
                    'class_id' => $commonData['class_id'],
                    'subject_id' => $commonData['subject_id'],
                    'date' => $commonData['date'],
                    'type' => $commonData['type'],
                    'topic' => $commonData['topic'],
                    'semester' => $commonData['semester'],
                    'academic_year' => $commonData['academic_year']
                ])->first();

                $oldScore = $existing ? $existing->score : null;

                // Update or Create
                 $grade = Grade::updateOrCreate(
                    [
                        'user_id' => Auth::id(),
                        'student_id' => $g['student_id'],
                        'class_id' => $commonData['class_id'],
                        'subject_id' => $commonData['subject_id'],
                        'date' => $commonData['date'],
                        'type' => $commonData['type'],
                        'topic' => $commonData['topic'],
                        'semester' => $commonData['semester'],
                        'academic_year' => $commonData['academic_year']
                    ],
                    [
                        'score' => $g['score'],
                        'notes' => $g['notes'] ?? null
                    ]
                );

                // Audit logging for changes
                if (!$existing) {
                    \App\Services\AuditService::log($grade, 'create', null, $grade->toArray());
                } elseif ($oldScore != $g['score']) {
                    \App\Services\AuditService::log($grade, 'update', ['score' => $oldScore], ['score' => $g['score']]);
                }

                $savedGrades[] = $grade;
            }

            DB::commit();

            // Send Push Notifications
            $subjectName = 'Pelajaran';
            if (!empty($commonData['subject_id'])) {
                $subject = \App\Models\Subject::find($commonData['subject_id']);
                if ($subject) {
                    $subjectName = $subject->name;
                }
            }
            $topic = $commonData['topic'] ?? 'Evaluasi Baru';
            foreach ($savedGrades as $grade) {
                \App\Services\PushNotificationService::sendToStudentParent(
                    $grade->student_id,
                    'Penilaian Baru',
                    "Informasi: Nilai materi {$topic} pada mata pelajaran {$subjectName} ananda baru saja diperbarui.",
                    '/siswa/nilai'
                );
            }

            return response()->json(['message' => 'Nilai berhasil disimpan', 'count' => count($savedGrades)]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Batch save error: " . $e->getMessage());
            return response()->json(['error' => 'Gagal menyimpan nilai batch'], 500);
        }
    }

    public function getMaterials(Request $request) 
    {
        // Get unique topics/materials based on filters
        $query = Grade::query();
        
        if (!Auth::user()->isAdmin()) {
            $query->where('user_id', Auth::id());
        }
        
        if ($request->filled('class_id')) $query->where('class_id', $request->class_id);
        if ($request->filled('subject_id')) $query->where('subject_id', $request->subject_id);
        if ($request->has('type')) $query->where('type', $request->type);
         if ($request->filled('semester')) $query->where('semester', $request->semester);
        
        $materials = $query->distinct()->pluck('topic');
        return response()->json($materials);
    }


    public function destroyBatch(Request $request)
    {
        $request->validate([
            'class_id' => 'required',
            'subject_id' => 'required',
            'date' => 'required|date',
            'type' => 'required',
            'topic' => 'nullable',
        ]);

        try {
            $user = Auth::user();

            // Auth check: match same logic as index()
            if (!$user->isAdmin()) {
                $teacher = \App\Models\Teacher::where('auth_user_id', $user->id)->first();
                $isWaliKelas = \App\Models\SchoolClass::where('id', $request->class_id)->where('user_id', $user->id)->exists();
                $isAssigned = $teacher && \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                    ->where('class_id', $request->class_id)
                    ->where('subject_id', $request->subject_id)
                    ->exists();

                if (!$isWaliKelas && !$isAssigned) {
                    return response()->json(['message' => 'Unauthorized'], 403);
                }
            }

            $query = Grade::where('class_id', $request->class_id)
                ->where('subject_id', $request->subject_id)
                ->where('date', Carbon::parse($request->date)->format('Y-m-d'))
                ->where('type', $request->type);

            // Handle topic: null, empty string, or actual value
            $topic = $request->input('topic');
            if (is_null($topic) || $topic === '') {
                $query->where(function($q) {
                    $q->whereNull('topic')->orWhere('topic', '');
                });
            } else {
                $query->where('topic', $topic);
            }

            $deleted = $query->delete();

            if ($deleted === 0) {
                return response()->json(['message' => 'Tidak ada data nilai yang cocok untuk dihapus'], 404);
            }

            return response()->json(['message' => "$deleted data nilai berhasil dihapus"]);
        } catch (\Exception $e) {
            Log::error("Error deleting grades batch: " . $e->getMessage());
            return response()->json(['error' => 'Gagal menghapus data nilai'], 500);
        }
    }

    public function update(Request $request, Grade $grade)
    {
        if (!Auth::user()->isAdmin() && $grade->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'student_id' => 'sometimes|required|exists:students,id',
            'subject_id' => 'nullable|exists:subjects,id',
            'class_id' => 'nullable|exists:classes,id',
            'score' => 'sometimes|required|numeric',
            'type' => 'sometimes|required|string',
            'date' => 'sometimes|required|date',
            'semester' => 'sometimes|required|string',
            'academic_year' => 'sometimes|required|string',
            'topic' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $grade->update($validated);

        // Push to student
        if ($request->has('score') || $request->has('notes')) {
            $subjectName = $grade->subject?->name ?? 'Pelajaran';
            $typeLabel = $grade->type;
            $topicName = $grade->topic ?? 'Evaluasi';
            \App\Services\PushNotificationService::sendToStudentParent(
                $grade->student_id,
                'Nilai Diperbarui',
                "Nilai {$topicName} pada mapel {$subjectName} ({$typeLabel}) diperbarui.",
                '/siswa/nilai'
            );
        }

        return response()->json($grade);
    }

    public function destroy(Grade $grade)
    {
        if (!Auth::user()->isAdmin() && $grade->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $grade->delete();
        return response()->json(null, 204);
    }

    /**
     * Get comprehensive grades summary for a student using GradeCalculationService
     * Used by Admin and Teachers to see the exact same computed score as the Parent/Student.
     */
    public function getSummary(Request $request, $student_id)
    {
        $student = Student::findOrFail($student_id);

        $query = Grade::query()->with(['subject', 'schoolClass'])
            ->where('student_id', $student_id);
        
        if (!Auth::user()->isAdmin()) {
            $isWali = $student->class && $student->class->user_id === Auth::id();
            if (!$isWali) {
                $query->where('user_id', Auth::id());
            }
        }

        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }
        if ($request->filled('academic_year')) {
            $query->where('academic_year', $request->academic_year);
        }
        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [$request->date_start, $request->date_end]);
        }

        $grades = $query->orderBy('date', 'desc')->get();

        // [SECURITY] Guru non-wali: batasi ringkasan kehadiran hanya pada mapel yang diampu
        $subjectIds = null;
        if (!Auth::user()->isAdmin()) {
            $isWali = $student->class && $student->class->user_id === Auth::id();
            if (!$isWali) {
                $teacher = \App\Models\Teacher::where('auth_user_id', Auth::id())->first();
                $subjectIds = $teacher
                    ? \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                        ->pluck('subject_id')
                        ->unique()
                        ->toArray()
                    : [];
            }
        }

        $gradeService = new GradeCalculationService();
        $calculatedData = $gradeService->calculateStudentGrades(
            $student, 
            $grades, 
            $request->semester, 
            $request->academic_year,
            $subjectIds,
            $request->input('date_start'),
            $request->input('date_end')
        );

        return response()->json([
            'student'            => ['name' => $student->name, 'class' => $student->class->rombel ?? ''],
            'by_subject'         => $calculatedData['by_subject'],
            'total_grades'       => $grades->count(),
            'weights'            => $calculatedData['weights'],
            'attendance_summary' => $calculatedData['attendance_summary'],
            'infraction_summary' => $calculatedData['infraction_summary'],
            'radar_data'         => $calculatedData['radar_data'],
            'warnings'           => $calculatedData['warnings'],
            'overall_nilai_akhir'=> $calculatedData['overall_nilai_akhir'],
        ]);
    }

    /**
     * Ringkasan nilai seluruh siswa dalam satu kelas (batch).
     *
     * Menggantikan pemanggilan /grades/summary/{id} per siswa pada halaman
     * Rekapitulasi, sehingga rekap kelas cukup satu request.
     */
    public function getClassSummary(Request $request)
    {
        $validated = $request->validate([
            'class_id' => 'required|exists:classes,id',
            'subject_id' => 'nullable|exists:subjects,id',
            'semester' => 'nullable|string',
            'academic_year' => 'nullable|string',
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date',
        ]);

        $user = Auth::user();
        $classId = $validated['class_id'];
        $isWali = \App\Models\SchoolClass::where('id', $classId)
            ->where('user_id', $user->id)
            ->exists();

        // Batasi nilai pada kelas yang direkap. Nilai lama tanpa class_id tetap
        // dihitung untuk siswa yang masih terdaftar di kelas ini.
        $gradeScope = Grade::query()->where(function ($query) use ($classId) {
            $query->where('class_id', $classId)->orWhereNull('class_id');
        });

        if ($request->filled('subject_id')) {
            $gradeScope->where('subject_id', $request->subject_id);
        }
        if ($request->filled('semester')) {
            $gradeScope->where('semester', $request->semester);
        }
        if ($request->filled('academic_year')) {
            $gradeScope->where('academic_year', $request->academic_year);
        }
        if ($request->filled('date_start') && $request->filled('date_end')) {
            $gradeScope->whereBetween('date', [$request->date_start, $request->date_end]);
        }

        // [SECURITY] Guru non-wali: hanya nilai yang ia input sendiri.
        if (!$user->isAdmin() && !$isWali) {
            $gradeScope->where('user_id', $user->id);
        }

        // Sertakan siswa yang sudah pindah rombel tetapi punya nilai pada
        // kelas/periode ini, agar rekap cetak tidak kehilangan baris.
        $studentIdsFromGrades = (clone $gradeScope)
            ->whereNotNull('class_id')
            ->distinct()
            ->pluck('student_id');

        $students = Student::where(function ($query) use ($classId, $studentIdsFromGrades) {
                $query->where('class_id', $classId)
                    ->orWhereIn('id', $studentIdsFromGrades);
            })
            ->orderBy('absen')
            ->get();

        if ($students->isEmpty()) {
            return response()->json(['summaries' => (object) []]);
        }

        $gradesByStudent = (clone $gradeScope)
            ->with(['subject'])
            ->whereIn('student_id', $students->pluck('id'))
            ->orderBy('date', 'desc')
            ->get()
            ->groupBy('student_id');

        // [SECURITY] Guru non-wali: batasi ringkasan kehadiran ke mapel yang diampu.
        $subjectIds = null;
        if (!$user->isAdmin() && !$isWali) {
            $teacher = \App\Models\Teacher::where('auth_user_id', $user->id)->first();
            $subjectIds = $teacher
                ? \App\Models\TeacherAssignment::where('teacher_id', $teacher->id)
                    ->pluck('subject_id')
                    ->unique()
                    ->toArray()
                : [];
        }

        $gradeService = new GradeCalculationService();
        $summaries = [];

        foreach ($students as $student) {
            $studentGrades = $gradesByStudent->get($student->id, collect());
            $calculatedData = $gradeService->calculateStudentGrades(
                $student,
                $studentGrades,
                $request->semester,
                $request->academic_year,
                $subjectIds,
                $request->input('date_start'),
                $request->input('date_end'),
                $classId
            );

            $summaries[$student->id] = [
                'student'            => [
                    'id'    => $student->id,
                    'absen' => $student->absen,
                    'nisn'  => $student->nisn,
                    'nis'   => $student->nis,
                    'name'  => $student->name,
                ],
                'by_subject'         => $calculatedData['by_subject'],
                'total_grades'       => $studentGrades->count(),
                'weights'            => $calculatedData['weights'],
                'attendance_summary' => $calculatedData['attendance_summary'],
                'infraction_summary' => $calculatedData['infraction_summary'],
                'radar_data'         => $calculatedData['radar_data'],
                'warnings'           => $calculatedData['warnings'],
                'overall_nilai_akhir'=> $calculatedData['overall_nilai_akhir'],
            ];
        }

        return response()->json([
            'summaries' => (object) $summaries,
        ]);
    }
}
