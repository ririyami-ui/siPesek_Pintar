<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\ClassAgreement;
use App\Models\Infraction;
use App\Models\Student;
use App\Models\StudentActivityPoint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Service to calculate a student's weighted final score based on Class Agreement and Infractions.
 */
class GradeCalculationService
{
    /**
     * Cache kesepakatan kelas per instance agar rekap satu kelas tidak
     * mengulang query yang sama untuk setiap siswa.
     *
     * @var array<int|string, ClassAgreement|null>
     */
    protected array $agreementCache = [];

    /**
     * Calculate comprehensive grades for a student.
     * 
     * @param Student $student The student model.
     * @param Collection $grades The raw Grade records associated with the student (filtered by semester/year if needed).
     * @param string|null $semester Optional semester filter for infractions
     * @param string|null $academicYear Optional academic year filter for infractions
     * @param array|null $subjectIds Optional subject filter (null = semua mapel, [] = kosong/tanpa akses)
     * @param string|null $dateStart Optional start date (YYYY-MM-DD) for the recap period
     * @param string|null $dateEnd Optional end date (YYYY-MM-DD) for the recap period
     * @param int|null $classId Optional class being recapitulated (for historical students)
     * @return array
     */
    public function calculateStudentGrades(Student $student, Collection $grades, $semester = null, $academicYear = null, ?array $subjectIds = null, $dateStart = null, $dateEnd = null, $classId = null): array
    {
        // 1. Attendance Summary
        $attendanceQuery = Attendance::where('student_id', $student->id);
        // Note: attendances table does not have semester/academic_year columns currently.
        // It's Date based. We fetch all for the student for the summary or could filter by date if passed.

        if ($subjectIds !== null) {
            $attendanceQuery->whereIn('subject_id', $subjectIds);
        }

        // Filter attendance to the active semester date range so warnings match the selected period
        if ($semester && $academicYear) {
            $years = explode('/', $academicYear);
            $yearStart = (int) ($years[0] ?? date('Y'));
            $yearEnd = count($years) > 1 ? (int) $years[1] : $yearStart + 1;
            $startDate = $semester === 'Ganjil' ? "{$yearStart}-07-01" : "{$yearEnd}-01-01";
            $endDate = $semester === 'Ganjil' ? "{$yearStart}-12-31" : "{$yearEnd}-06-30";
            $attendanceQuery->whereBetween('date', [$startDate, $endDate]);
        }

        if ($dateStart && $dateEnd) {
            $attendanceQuery->whereBetween('date', [$dateStart, $dateEnd]);
        }

        $attendances = $attendanceQuery->get();
        $uniqueDates = $attendances->pluck('date')->unique();
        $numDays = $uniqueDates->count();

        $attendanceCounts = $attendances->groupBy('status')->map(function($group) {
            return $group->count();
        });

        $hadir = $attendanceCounts->get('hadir', 0);
        $sakit = $attendanceCounts->get('sakit', 0);
        $izin = $attendanceCounts->get('izin', 0);
        $alpa = $attendanceCounts->get('alpa', 0);
        $totalAttendance = $attendances->count();
        $attPct = $totalAttendance > 0 ? ($hadir / $totalAttendance) * 100 : 100;

        // 2. Infractions Summary
        $infractionsQuery = Infraction::where('student_id', $student->id);
        if ($semester) $infractionsQuery->where('semester', $semester);
        if ($academicYear) $infractionsQuery->where('academic_year', $academicYear);
        if ($dateStart && $dateEnd) {
            $infractionsQuery->whereBetween('date', [$dateStart, $dateEnd]);
        }

        $infractions = $infractionsQuery->orderBy('date', 'desc')->get();
        $totalInfractionPoints = $infractions->sum('points');
        $penalty = $totalInfractionPoints;
        $infPenalty = ($totalInfractionPoints / 100) * 10;

        // 3. Class Agreement (Weights)
        // Saat merekap kelas lama, bobot harus berasal dari kelas yang direkap,
        // bukan dari rombel baru siswa yang sudah pindah.
        $agreement = $this->resolveAgreement($classId ?? $student->class_id);
        $wk = ($agreement?->knowledge_weight ?? 40) / 100;
        $wp = ($agreement?->practice_weight ?? 60) / 100;
        $wa = ($agreement?->academic_weight ?? 50) / 100;
        $ws = ($agreement?->attitude_weight ?? 50) / 100;

        // ── Keaktifan Points ──
        // student_activity_points tidak punya kolom semester/academic_year, hanya 'date'.
        // Filter rentang tanggal semester agar poin semester lain tidak bocor.
        $keaktifanQuery = StudentActivityPoint::where('student_id', $student->id);
        if ($semester && $academicYear) {
            $years = explode('/', $academicYear);
            $yearStart = (int) ($years[0] ?? date('Y'));
            $yearEnd = count($years) > 1 ? (int) $years[1] : $yearStart + 1;
            $startDate = $semester === 'Ganjil' ? "{$yearStart}-07-01" : "{$yearEnd}-01-01";
            $endDate = $semester === 'Ganjil' ? "{$yearStart}-12-31" : "{$yearEnd}-06-30";
            $keaktifanQuery->whereBetween('date', [$startDate, $endDate]);
        }
        if ($dateStart && $dateEnd) {
            $keaktifanQuery->whereBetween('date', [$dateStart, $dateEnd]);
        }
        $totalKeaktifanPoints = $keaktifanQuery->sum('point');
        $maxKeaktifanPoints = 50; // 50 poin = 100% (dapat disesuaikan)
        $keaktifanPct = $maxKeaktifanPoints > 0 ? min(100, ($totalKeaktifanPoints / $maxKeaktifanPoints) * 100) : 0;

        // 4. Group by subject and calculate scores
        $bySubject = $grades->groupBy('subject_id')->map(function ($records, $subjectId) use ($penalty, $wk, $wp, $wa, $ws, $keaktifanPct, $totalKeaktifanPoints, $maxKeaktifanPoints) {
            $subject = $records->first()->subject;
            $avg     = round($records->avg('score'), 2);

            $practiceScores  = $records->filter(fn($g) => strtolower($g->type) === 'praktik');
            $attitudeScores  = $records->filter(fn($g) => strtolower($g->type) === 'sikap');
            $knowledgeScores = $records->filter(fn($g) => !in_array(strtolower($g->type), ['praktik', 'sikap']));

            $avg_knowledge = $knowledgeScores->count() > 0 ? $knowledgeScores->avg('score') : 0;
            $avg_practice  = $practiceScores->count()  > 0 ? $practiceScores->avg('score')  : 0;

            $actual_wk = $knowledgeScores->count() > 0 ? $wk : 0;
            $actual_wp = $practiceScores->count()  > 0 ? $wp : 0;
            $total_academic_weight_used = $actual_wk + $actual_wp;

            $nilai_akademik = $total_academic_weight_used > 0 
                ? (($avg_knowledge * $actual_wk) + ($avg_practice * $actual_wp)) / $total_academic_weight_used 
                : 0;

            $hasAttitude = $attitudeScores->count() > 0;
            $base_attitude = $hasAttitude ? $attitudeScores->avg('score') : 100;
            $nilai_sikap   = max(0, $base_attitude - $penalty);

            // Tanpa nilai sikap, komponen sikap tidak boleh menyumbang NA
            // (jangan memakai asumsi 100). Bobot akademik dinormalisasi ulang
            // agar total komponen yang tersedia tetap 100%.
            if ($hasAttitude) {
                $waComp = $wa;
                $wsComp = $ws;
            } else {
                // $wa/$ws sudah berupa fraksi dari total. Tanpa sikap, hanya
                // komponen akademik yang tersedia, sehingga memakai 100%.
                $waComp = 1;
                $wsComp = 0;
            }

            // Integrasi keaktifan: bobot 10% dari nilai akhir, hanya jika ada data keaktifan
            if ($totalKeaktifanPoints > 0) {
                $wk_act = 0.10;
                $wa_adj = $waComp * (1 - $wk_act);
                $ws_adj = $wsComp * (1 - $wk_act);
                $nilai_akhir   = round(($nilai_akademik * $wa_adj) + ($nilai_sikap * $ws_adj) + ($keaktifanPct * $wk_act), 2);
            } else {
                $wa_adj = $waComp;
                $ws_adj = $wsComp;
                $nilai_akhir   = round(($nilai_akademik * $wa_adj) + ($nilai_sikap * $ws_adj), 2);
            }

            $byType = $records->groupBy('type')->map(function ($typeRecords, $type) {
                return [
                    'type'     => $type,
                    'average'  => round($typeRecords->avg('score'), 2),
                    'count'    => $typeRecords->count(),
                    'records'  => $typeRecords->map(fn($g) => [
                        'id'    => $g->id,
                        'topic' => $g->topic,
                        'score' => (float)$g->score,
                        'date'  => $g->date ? \Carbon\Carbon::parse($g->date)->toDateString() : null,
                        'notes' => $g->notes,
                    ])->values(),
                ];
            })->values();

            // Trend Calculation
            $latestGrade = $records->sortByDesc('date')->first();
            $prevAvg     = $records->count() > 1 
                ? ($records->sum('score') - $latestGrade->score) / ($records->count() - 1)
                : $latestGrade->score;
            
            $trend = 'stable';
            if ($latestGrade->score > $prevAvg + 2) $trend = 'up';
            elseif ($latestGrade->score < $prevAvg - 2) $trend = 'down';

            return [
                'subject_id'      => $subjectId,
                'subject_name'    => $subject?->name ?? 'Tanpa Mapel',
                'avg_knowledge'   => round($avg_knowledge, 2),
                'avg_practice'    => round($avg_practice, 2),
                'nilai_akademik'  => round($nilai_akademik, 2),
                'nilai_sikap'     => round($nilai_sikap, 2),
                'nilai_akhir'     => $nilai_akhir,
                'trend'           => $trend,
                'total_input'     => $records->count(),
                'keaktifan'       => [
                    'total_points' => $totalKeaktifanPoints,
                    'max_points'   => $maxKeaktifanPoints,
                    'percentage'   => round($keaktifanPct, 2),
                    'weight'       => ($totalKeaktifanPoints > 0 ? $wk_act : 0) * 100,
                ],
                'by_type'         => $byType,
            ];
        })->values();

        // 5. Radar Mapping (Profil Pelajar Pancasila) - Consistent with RekapIndividuPage.jsx
        $academicAvg = $bySubject->count() > 0 ? $bySubject->avg('nilai_akademik') : 75;
        $knowledgeAvg = $bySubject->count() > 0 ? $bySubject->avg('avg_knowledge') : 75;
        $practiceAvg = $bySubject->count() > 0 ? $bySubject->avg('avg_practice') : 75;
        $attitudeAvg = $bySubject->count() > 0 ? $bySubject->avg('nilai_sikap') : (100 - $penalty);

        $radarData = [
            "Keimanan"         => round(min(100, max(50, 95 - $infPenalty)), 1),
            "Kewargaan"        => round(min(100, max(50, $attPct * 0.6 + (100 - $infPenalty) * 0.4)), 1),
            "Penalaran Kritis" => round($knowledgeAvg, 1),
            "Kreativitas"      => round($practiceAvg, 1),
            "Kolaborasi"       => round(min(100, ($knowledgeAvg * 0.3 + $practiceAvg * 0.7)), 1),
            "Kemandirian"      => round(min(100, max(40, $attPct * 0.4 + ($knowledgeAvg + $practiceAvg) / 2 * 0.6)), 1),
            "Kesehatan"        => round(min(100, max(30, 100 - ($sakit * 5))), 1),
            "Komunikasi"       => round($practiceAvg, 1)
        ];

        // 6. Early Warning Logic
        $warnings = [];
        $overallNilaiAkhir = $bySubject->count() > 0 ? round($bySubject->avg('nilai_akhir'), 2) : 0;
        
        if ($overallNilaiAkhir < 65 && $bySubject->count() > 0) {
            $warnings[] = "Rata-rata akademik rendah ($overallNilaiAkhir)";
        }
        if ($alpa >= 3) {
            $warnings[] = "$alpa kali Alpa (Tanpa Keterangan)";
        }
        if ($attitudeAvg < 70) {
            $warnings[] = "Skor sikap sangat kurang (" . round($attitudeAvg, 1) . ")";
        }

        return [
            'by_subject' => $bySubject,
            'weights' => [
                'knowledge' => ($agreement?->knowledge_weight ?? 40),
                'practice'  => ($agreement?->practice_weight ?? 60),
                'academic'  => ($agreement?->academic_weight ?? 50),
                'attitude'  => ($agreement?->attitude_weight ?? 50),
            ],
            'attendance_summary' => [
                'hadir' => $hadir,
                'sakit' => $sakit,
                'izin'  => $izin,
                'alpa'  => $alpa,
                'total' => $totalAttendance,
                'pct_hadir' => round($attPct, 1),
                'school_days' => $numDays
            ],
            'infraction_summary' => [
                'total_points' => $totalInfractionPoints,
                'penalty'      => $penalty,
                'count'        => $infractions->count(),
            ],
            'radar_data' => $radarData,
            'warnings'   => $warnings,
            'overall_nilai_akhir' => $overallNilaiAkhir
        ];
    }

    /**
     * Ambil kesepakatan kelas sekali per instance (dipakai ulang lintas siswa).
     */
    protected function resolveAgreement($classId)
    {
        if (!$classId) {
            return null;
        }

        if (!array_key_exists($classId, $this->agreementCache)) {
            $this->agreementCache[$classId] = ClassAgreement::resolveForClass($classId, Auth::id());
        }

        return $this->agreementCache[$classId];
    }
}
