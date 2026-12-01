<?php

namespace App\Http\Controllers;

use App\Helpers\SchoolYearHelper;
use App\Models\ApplicationFormVersion;
use App\Models\Enrollment;
use App\Services\AuditTrailService;
use App\Services\DataQualityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Data Quality menu: lists student data that needs fixing. Fixes of student data go
 * through StudentController@updateStudent (same validation, audit and form version as the
 * profile). This controller only adds "Ignore" and the change of New to Transferee, which
 * the profile cannot do.
 */
class DataQualityController extends Controller
{
    public function __construct(
        private DataQualityService $dataQuality,
        private AuditTrailService $auditTrail,
    ) {
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'school_year_id' => 'nullable|integer|exists:school_years,school_year_id',
        ]);

        $schoolYearId = $validated['school_year_id'] ?? SchoolYearHelper::current()?->school_year_id;
        if (!$schoolYearId) {
            return response()->json(['success' => false, 'message' => 'No current school year.'], 404);
        }

        try {
            $result = $this->dataQuality->scan((int) $schoolYearId);

            return response()->json([
                'success' => true,
                'data' => ['school_year_id' => (int) $schoolYearId] + $result,
                'school_years' => DB::table('school_years')->orderByDesc('school_year_id')->get(['school_year_id', 'year']),
            ]);
        } catch (\Throwable $e) {
            Log::error('Data quality scan failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to check the data.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Marks a finding as correct while its value stays the same. */
    public function ignore(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'rule' => 'required|string|max:50',
            'value' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:255',
        ]);

        if (!$this->dataQuality->ruleExists($validated['rule'])) {
            return response()->json(['success' => false, 'message' => 'Unknown rule.'], 422);
        }

        DB::table('data_quality_ignores')->updateOrInsert(
            ['student_id' => $validated['student_id'], 'rule' => $validated['rule']],
            [
                'value' => $validated['value'] ?? '',
                'reason' => $validated['reason'] ?? null,
                'user_id' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $this->auditTrail->log('data_quality_ignore', [
            'student_db_id' => $validated['student_id'],
            'rule' => $validated['rule'],
            'reason' => $validated['reason'] ?? null,
        ]);

        return response()->json(['success' => true, 'message' => 'Marked as correct.']);
    }

    public function unignore($id)
    {
        $row = DB::table('data_quality_ignores')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Not found.'], 404);
        }

        DB::table('data_quality_ignores')->where('id', $id)->delete();

        $this->auditTrail->log('data_quality_unignore', [
            'student_db_id' => $row->student_id,
            'rule' => $row->rule,
        ]);

        return response()->json(['success' => true, 'message' => 'The finding is shown again.']);
    }

    /**
     * Changes a New registration outside the first grade (1, 7, 10) to Transferee: the
     * enrollment, and a new form version so the profile and the print show it too.
     */
    public function changeToTransferee(Request $request, $enrollmentId)
    {
        $enrollment = Enrollment::with(['student', 'schoolClass'])->find($enrollmentId);
        if (!$enrollment) {
            return response()->json(['success' => false, 'message' => 'Registration not found.'], 404);
        }

        $grade = (string) $enrollment->schoolClass?->grade;
        if ($enrollment->student_status !== 'New' || !ctype_digit($grade) || in_array($grade, ['1', '7', '10'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only a New registration outside grades 1, 7 and 10 can be changed to Transferee.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $enrollment->student_status = 'Transferee';
            $enrollment->save();

            $form = DB::table('application_forms')->where('enrollment_id', $enrollment->enrollment_id)->first();
            $latest = $form
                ? ApplicationFormVersion::where('application_id', $form->application_id)->orderByDesc('version')->first()
                : null;

            if ($latest) {
                $snapshot = is_array($latest->data_snapshot)
                    ? $latest->data_snapshot
                    : (json_decode((string) $latest->data_snapshot, true) ?: []);
                $snapshot['request_data']['student_status'] = 'Transferee';
                $snapshot['timestamp'] = now();
                $snapshot['action'] = 'Update';

                ApplicationFormVersion::create([
                    'application_id' => $form->application_id,
                    'version' => $latest->version + 1,
                    'updated_by' => auth()->user()->username ?? 'system',
                    'action' => 'update',
                    'data_snapshot' => json_encode($snapshot, JSON_PRETTY_PRINT),
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Change to Transferee failed: ' . $e->getMessage(), ['enrollment_id' => $enrollmentId]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to change the status.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }

        // New / Transferee counts are shown in Analytics.
        Cache::forget('analytics_full_v2_' . now()->format('Y-m-d'));

        $this->auditTrail->log('update_student', [
            'student_id' => $enrollment->student?->student_id,
            'changes' => [
                'student_status' => 'New -> Transferee',
                'registration_id' => $enrollment->registration_id,
                'source' => 'data_quality',
            ],
        ]);

        return response()->json(['success' => true, 'message' => 'Status changed to Transferee.']);
    }
}
