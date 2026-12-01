<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A student new to the school who joins Elementary, Middle or High School after its first
 * grade (1, 7, 10) is a transferee. Registrations of 2026/2027 that were stored as New in
 * grades 2-6, 8-9 and 11-12 are changed to Transferee, the same way the Data Quality
 * "Change to Transferee" button does it: the enrollment, a new form version (so the profile
 * and the print show it) and an audit log entry per student. ECP is not touched.
 */
return new class extends Migration
{
    private const SCHOOL_YEAR = '2026/2027';
    private const NOT_FIRST_GRADES = ['2', '3', '4', '5', '6', '8', '9', '11', '12'];

    public function up(): void
    {
        $rows = DB::table('enrollments as e')
            ->join('school_years as y', 'y.school_year_id', '=', 'e.school_year_id')
            ->join('classes as c', 'c.class_id', '=', 'e.class_id')
            ->join('application_forms as f', 'f.enrollment_id', '=', 'e.enrollment_id')
            ->join('students as s', 's.id', '=', 'e.id')
            ->where('y.year', self::SCHOOL_YEAR)
            ->where('e.student_status', 'New')
            ->where('f.status', 'Confirmed')
            ->whereIn('c.grade', self::NOT_FIRST_GRADES)
            ->select('e.enrollment_id', 'e.registration_id', 'f.application_id', 's.student_id', 'c.grade')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $now = now();

        DB::transaction(function () use ($rows, $now) {
            foreach ($rows as $row) {
                DB::table('enrollments')
                    ->where('enrollment_id', $row->enrollment_id)
                    ->update(['student_status' => 'Transferee']);

                $latest = DB::table('application_form_versions')
                    ->where('application_id', $row->application_id)
                    ->orderByDesc('version')
                    ->first();

                if ($latest) {
                    $snapshot = json_decode((string) $latest->data_snapshot, true) ?: [];
                    $snapshot['request_data']['student_status'] = 'Transferee';
                    $snapshot['timestamp'] = $now->toISOString();
                    $snapshot['action'] = 'Update';

                    DB::table('application_form_versions')->insert([
                        'application_id' => $row->application_id,
                        'version' => $latest->version + 1,
                        'updated_at' => $now,
                        'updated_by' => 'system',
                        'action' => 'update',
                        'data_snapshot' => json_encode($snapshot, JSON_PRETTY_PRINT),
                    ]);
                }

                DB::table('audit_logs')->insert([
                    'user_id' => null,
                    'action' => 'update_student',
                    'ip' => null,
                    'user_agent' => 'migration',
                    'metadata' => json_encode([
                        'student_id' => $row->student_id,
                        'changes' => [
                            'student_status' => 'New -> Transferee',
                            'registration_id' => $row->registration_id,
                            'grade' => $row->grade,
                            'source' => 'migration: transferee outside first grade',
                        ],
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        // New / Transferee counts are shown in Analytics.
        Cache::forget('analytics_full_v2_' . $now->format('Y-m-d'));
    }

    /**
     * Not reversed automatically. The changed registrations are listed in audit_logs
     * (user_agent "migration", changes.student_status "New -> Transferee").
     */
    public function down(): void
    {
    }
};
