<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Finds student data that is missing, a placeholder, inconsistent or duplicated, for the
 * active students of one school year. It only reads: fixes go through the normal student
 * update, and each finding disappears once the data is correct.
 *
 * Each finding has a rule code, a category (identity, academic, personal, duplicates),
 * a severity (error: certainly wrong or required; warning: needs a check, may be right),
 * a title, an explanation with how to fix it, and the value that was found.
 */
class DataQualityService
{
    public const CATEGORIES = ['identity', 'academic', 'personal', 'duplicates'];

    /** First grade of Elementary, Middle and High School: the only grades a New student joins. */
    private const FIRST_GRADES = ['1', '7', '10'];

    /** Usual age on 1 July of the school year, per grade. A difference of 2 years or more is reported. */
    private const USUAL_AGE = [
        'N' => 3, 'K1' => 4, 'K2' => 5,
        '1' => 6, '2' => 7, '3' => 8, '4' => 9, '5' => 10, '6' => 11,
        '7' => 12, '8' => 13, '9' => 14, '10' => 15, '11' => 16, '12' => 17,
    ];

    private const NO_MAJOR_ID = 1;

    /**
     * @return array{students: array, issues: array, ignored: array, summary: array}
     */
    public function scan(int $schoolYearId): array
    {
        $schoolYear = DB::table('school_years')->where('school_year_id', $schoolYearId)->value('year');
        $referenceDate = $this->referenceDate($schoolYear);

        $students = $this->activeStudents($schoolYearId);
        $nikOwners = $this->ownersBy('nik');
        $nisnOwners = $this->ownersBy('nisn');
        $twins = $this->sameNameAndBirthDate();

        $issues = [];
        foreach ($students as $student) {
            foreach ($this->check($student, $referenceDate, $nikOwners, $nisnOwners, $twins) as $issue) {
                $issues[] = $issue + ['student_id' => $student->id];
            }
        }

        // Findings a registrar marked as correct stay hidden while the value is unchanged.
        $ignores = DB::table('data_quality_ignores as i')
            ->leftJoin('users as u', 'u.user_id', '=', 'i.user_id')
            ->whereIn('i.student_id', $students->pluck('id'))
            ->select('i.id', 'i.student_id', 'i.rule', 'i.value', 'i.reason', 'i.created_at', 'u.username')
            ->get()
            ->keyBy(fn ($row) => "{$row->student_id}:{$row->rule}");

        $open = [];
        $ignored = [];
        foreach ($issues as $issue) {
            $ignore = $ignores->get("{$issue['student_id']}:{$issue['rule']}");
            if ($ignore && (string) $ignore->value === (string) $issue['value']) {
                $ignored[] = $issue + ['ignore' => [
                    'id' => $ignore->id,
                    'reason' => $ignore->reason,
                    'by' => $ignore->username,
                    'at' => $ignore->created_at,
                ]];
            } else {
                $open[] = $issue;
            }
        }

        $summary = [];
        foreach (self::CATEGORIES as $category) {
            $summary[$category] = ['error' => 0, 'warning' => 0, 'students' => 0];
        }
        foreach (collect($open)->groupBy('category') as $category => $items) {
            $summary[$category]['error'] = $items->where('severity', 'error')->count();
            $summary[$category]['warning'] = $items->where('severity', 'warning')->count();
            $summary[$category]['students'] = $items->pluck('student_id')->unique()->count();
        }

        $withIssues = collect($open)->merge($ignored)->pluck('student_id')->unique()->flip();

        return [
            'school_year' => $schoolYear,
            'total_students' => $students->count(),
            'students_with_issues' => collect($open)->pluck('student_id')->unique()->count(),
            'summary' => $summary,
            'students' => $students
                ->filter(fn ($s) => $withIssues->has($s->id))
                ->map(fn ($s) => $this->present($s))
                ->values(),
            'issues' => $open,
            'ignored' => $ignored,
        ];
    }

    /** Rule codes and their category, for validating an "Ignore". */
    public function ruleExists(string $rule): bool
    {
        return in_array($rule, [
            'nik_missing', 'nik_placeholder', 'nik_format', 'nik_duplicate', 'nik_birth_date', 'nik_gender',
            'nisn_missing', 'nisn_placeholder', 'nisn_format', 'nisn_duplicate', 'kitas_missing',
            'major_missing', 'major_grade', 'status_transferee', 'age_grade', 'birth_date_missing',
            'name_placeholder', 'name_case', 'name_digits', 'photo_missing', 'country_missing', 'country_mismatch',
            'possible_duplicate',
        ], true);
    }

    /** Findings of one student, used after a fix to tell what is left. */
    public function scanStudent(int $schoolYearId, int $studentDbId): array
    {
        $result = $this->scan($schoolYearId);

        return collect($result['issues'])->where('student_id', $studentDbId)->values()->all();
    }

    private function check(object $s, Carbon $referenceDate, array $nikOwners, array $nisnOwners, array $twins): array
    {
        $issues = [];
        $add = function (string $rule, string $category, string $severity, string $title, string $message, $value, array $fields, array $extra = []) use (&$issues) {
            $issues[] = [
                'key' => null,
                'rule' => $rule,
                'category' => $category,
                'severity' => $severity,
                'title' => $title,
                'message' => $message,
                'value' => $value === null ? '' : (string) $value,
                'fields' => $fields,
            ] + $extra;
        };

        $isEcp = $s->section_id == 1;
        $isIndonesian = $s->citizenship === 'Indonesia';
        $nik = $this->digits($s->nik);
        $nisn = trim((string) $s->nisn);

        // ---- Identity: NIK ----------------------------------------------------------
        if ($isIndonesian && $nik === '') {
            $add('nik_missing', 'identity', 'error', 'NIK is empty',
                'Indonesian students need a NIK. Copy it from the family card (KK).', '', ['nik']);
        } elseif ($nik !== '' && $this->isPlaceholder($nik)) {
            $add('nik_placeholder', 'identity', 'error', 'NIK is a placeholder',
                'The NIK is made of one repeated digit or a counting sequence, so it was typed only to pass the form. Copy the real NIK from the family card (KK).',
                $nik, ['nik']);
        } elseif ($nik !== '' && strlen($nik) !== 16) {
            $add('nik_format', 'identity', 'error', 'NIK does not have 16 digits',
                'A NIK has exactly 16 digits; this one has ' . strlen($nik) . '. Check it against the family card (KK).',
                $nik, ['nik']);
        } elseif ($nik !== '') {
            $others = array_values(array_filter($nikOwners[$nik] ?? [], fn ($o) => $o['id'] !== $s->id));
            if ($others) {
                $add('nik_duplicate', 'identity', 'error', 'NIK is used by another student',
                    'The same NIK is stored for ' . $this->names($others) . '. Every person has a different NIK; often the NIK of a sibling or a parent was copied. Check both students against their family card.',
                    $nik, ['nik'], ['related' => $others]);
            }

            // Digits 7-12 hold the birth date as DDMMYY; women have 40 added to the day.
            $day = (int) substr($nik, 6, 2);
            $month = (int) substr($nik, 8, 2);
            $year = substr($nik, 10, 2);
            $nikDay = $day > 40 ? $day - 40 : $day;
            $nikGender = $day > 40 ? 'FEMALE' : 'MALE';

            if ($s->date_of_birth) {
                $dob = Carbon::parse($s->date_of_birth);
                if ($nikDay !== $dob->day || $month !== $dob->month || $year !== $dob->format('y')) {
                    $add('nik_birth_date', 'identity', 'warning', 'Birth date does not match the NIK',
                        'Digits 7-12 of the NIK are the birth date (DD-MM-YY; 40 is added to the day for girls). Either the NIK or the birth date was mistyped. Check the family card or the birth certificate.',
                        sprintf('NIK: %02d-%02d-%s / Birth date: %s', $nikDay, $month, $year, $dob->format('d-m-y')),
                        ['nik', 'date_of_birth']);
                }
            }

            if ($s->gender && $nikDay >= 1 && $nikDay <= 31 && $nikGender !== $s->gender) {
                $add('nik_gender', 'identity', 'warning', 'Gender does not match the NIK',
                    'For girls, 40 is added to the day in digits 7-8 of the NIK. This NIK says ' . strtolower($nikGender) . ', the data says ' . strtolower($s->gender) . '. Either the gender or the NIK is wrong.',
                    "NIK: {$nikGender} / Data: {$s->gender}", ['gender', 'nik']);
            }
        }

        // ---- Identity: NISN (not used in ECP) -----------------------------------------
        if (!$isEcp) {
            $nisnDigits = $this->digits($nisn);
            if ($nisn === '' || $nisn === '-') {
                $add('nisn_missing', 'identity', 'error', 'NISN is empty',
                    'Elementary, Middle and High School students need a NISN. Ask the previous school or look it up in Dapodik.', $nisn, ['nisn']);
            } elseif ($this->isPlaceholder($nisnDigits)) {
                $add('nisn_placeholder', 'identity', 'error', 'NISN is a placeholder',
                    'The NISN is made of one repeated digit or a counting sequence, so it was typed only to pass the form. Ask the previous school for the real NISN or look it up in Dapodik.',
                    $nisn, ['nisn']);
            } elseif (!preg_match('/^\d{10}$/', $nisn)) {
                $add('nisn_format', 'identity', 'error', 'NISN does not have 10 digits',
                    'A NISN has exactly 10 digits and nothing else. Check it in Dapodik.', $nisn, ['nisn']);
            } else {
                $others = array_values(array_filter($nisnOwners[$nisn] ?? [], fn ($o) => $o['id'] !== $s->id));
                if ($others) {
                    $add('nisn_duplicate', 'identity', 'error', 'NISN is used by another student',
                        'The same NISN is stored for ' . $this->names($others) . '. Every student has a different NISN. Check both students in Dapodik.',
                        $nisn, ['nisn'], ['related' => $others]);
                }
            }
        }

        if (!$isIndonesian && trim((string) $s->kitas) === '') {
            $add('kitas_missing', 'identity', 'warning', 'KITAS is empty',
                'Non-Indonesian students usually have a KITAS. Fill it in from the residence permit.', '', ['kitas']);
        }

        // ---- Academic ---------------------------------------------------------------
        $grade = (string) $s->grade;
        $hasMajor = $s->major_id && (int) $s->major_id !== self::NO_MAJOR_ID;

        if ($s->section_id == 4 && !$hasMajor) {
            $add('major_missing', 'academic', 'error', 'High School student without a major',
                'Every High School student needs a major (Science or Social).', $s->major_name ?: 'NO MAJOR', ['major_id']);
        } elseif ($hasMajor && !in_array($grade, ['9', '10', '11', '12'], true)) {
            $add('major_grade', 'academic', 'warning', "Major in grade {$grade}",
                'Majors are used in grade 9 and High School. Check whether this student really has a major, or set it to NO MAJOR.',
                $s->major_name, ['major_id']);
        }

        if ($s->student_status === 'New' && ctype_digit($grade) && !in_array($grade, self::FIRST_GRADES, true)) {
            $add('status_transferee', 'academic', 'warning', 'New student outside the first grade',
                "A student new to the school who joins grade {$grade} comes from another school, so the status should be Transferee. Only grades 1, 7 and 10 take New students.",
                "New / grade {$grade}", [], ['action' => 'transferee']);
        }

        if (!$s->date_of_birth) {
            $add('birth_date_missing', 'academic', 'error', 'Birth date is empty',
                'Fill in the birth date from the birth certificate.', '', ['date_of_birth']);
        } elseif (isset(self::USUAL_AGE[$grade])) {
            $age = Carbon::parse($s->date_of_birth)->diffInYears($referenceDate);
            $age = (int) floor($age);
            if (abs($age - self::USUAL_AGE[$grade]) >= 2) {
                $add('age_grade', 'academic', 'warning', 'Unusual age for the grade',
                    "On 1 July this student was {$age}; most students in grade {$grade} are " . self::USUAL_AGE[$grade] . ' or ' . (self::USUAL_AGE[$grade] + 1) . '. The birth year may be mistyped.',
                    "Age {$age} / grade {$grade} / born " . Carbon::parse($s->date_of_birth)->format('d-m-Y'),
                    ['date_of_birth']);
            }
        }

        // ---- Personal -----------------------------------------------------------------
        $parts = ['first_name' => $s->first_name, 'middle_name' => $s->middle_name, 'last_name' => $s->last_name];
        $fullName = trim(implode(' ', array_filter(array_map('trim', $parts))));
        $placeholderParts = array_keys(array_filter($parts, fn ($p) => in_array(strtoupper(trim((string) $p)), ['-', '.', 'NULL', 'N/A', 'NA', '0'], true)));

        if ($placeholderParts) {
            $add('name_placeholder', 'personal', 'warning', 'Name contains a placeholder',
                'A part of the name holds "-" or a similar placeholder. Leave a name part empty when the student does not have it.',
                $fullName, $placeholderParts, ['suggestion' => array_fill_keys($placeholderParts, '')]);
        }

        $letters = preg_replace('/[^\p{L}]/u', '', $fullName);
        if (mb_strlen($letters) > 3 && ($letters === mb_strtoupper($letters) || $letters === mb_strtolower($letters))) {
            $suggestion = [];
            foreach ($parts as $field => $value) {
                if (trim((string) $value) !== '' && !in_array($field, $placeholderParts, true)) {
                    $suggestion[$field] = mb_convert_case(mb_strtolower(trim($value)), MB_CASE_TITLE);
                }
            }
            $add('name_case', 'personal', 'warning', 'Name is written in one case',
                'The whole name is in capitals or in small letters. Names are written with a capital first letter.',
                $fullName, array_keys($suggestion), ['suggestion' => $suggestion]);
        }

        if (preg_match('/\d/', $fullName)) {
            $add('name_digits', 'personal', 'warning', 'Name contains a number',
                'A name should not contain numbers. Check the spelling against the birth certificate.', $fullName,
                array_keys(array_filter($parts, fn ($p) => preg_match('/\d/', (string) $p))));
        }

        if (trim((string) $s->photo_path) === '') {
            $add('photo_missing', 'personal', 'warning', 'Photo is missing',
                'Upload a recent photo of the student.', '', ['photo']);
        }

        $country = trim((string) $s->country);
        if (!$isIndonesian && $country === '') {
            $add('country_missing', 'personal', 'error', 'Country is empty',
                'Non-Indonesian students need their country of citizenship.', '', ['country']);
        } elseif ($isIndonesian && $country !== '' && strcasecmp($country, 'Indonesia') !== 0) {
            $add('country_mismatch', 'personal', 'warning', 'Citizenship and country differ',
                "The citizenship is Indonesia but the country is {$country}. Either the citizenship or the country is wrong.",
                $country, ['citizenship', 'country']);
        }

        // ---- Duplicates ---------------------------------------------------------------
        $twinKey = $this->twinKey($s->first_name, $s->last_name, $s->date_of_birth);
        $others = array_values(array_filter($twins[$twinKey] ?? [], fn ($o) => $o['id'] !== $s->id));
        if ($twinKey && $others) {
            $add('possible_duplicate', 'duplicates', 'warning', 'Possibly registered twice',
                'Another student record has the same name and birth date: ' . $this->names($others) . '. If it is the same child, the records have to be merged by hand; if they are different children (for example twins), mark this as correct.',
                implode(', ', array_column($others, 'student_id')), [], ['related' => $others]);
        }

        foreach ($issues as &$issue) {
            $issue['key'] = "{$s->id}:{$issue['rule']}";
        }

        return $issues;
    }

    /** Active students with a confirmed registration in the school year, one row each. */
    private function activeStudents(int $schoolYearId): Collection
    {
        return DB::table('students as s')
            ->join('enrollments as e', 'e.id', '=', 's.id')
            ->join('application_forms as f', 'f.enrollment_id', '=', 'e.enrollment_id')
            ->leftJoin('classes as c', 'c.class_id', '=', 'e.class_id')
            ->leftJoin('sections as sec', 'sec.section_id', '=', 'e.section_id')
            ->leftJoin('majors as m', 'm.major_id', '=', 'e.major_id')
            ->where('s.active', 'YES')
            ->where('f.status', 'Confirmed')
            ->where('e.school_year_id', $schoolYearId)
            ->orderByDesc('e.enrollment_id')
            ->select(
                's.id', 's.student_id', 's.first_name', 's.middle_name', 's.last_name', 's.nik', 's.nisn', 's.kitas',
                's.citizenship', 's.country', 's.gender', 's.date_of_birth', 's.photo_path',
                'e.enrollment_id', 'e.student_status', 'e.section_id', 'e.class_id', 'e.major_id',
                'c.grade', 'sec.name as section_name', 'm.name as major_name'
            )
            ->get()
            ->unique('id')
            ->values();
    }

    /** Active students per NIK or NISN value. */
    private function ownersBy(string $column): array
    {
        $owners = [];
        DB::table('students')
            ->where('active', 'YES')
            ->whereNotNull($column)
            ->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', $column)
            ->orderBy('id')
            ->each(function ($row) use (&$owners, $column) {
                $value = $column === 'nik' ? $this->digits($row->$column) : trim((string) $row->$column);
                if ($value === '' || $this->isPlaceholder($this->digits($value))) {
                    return;
                }
                $owners[$value][] = $this->owner($row);
            });

        return array_filter($owners, fn ($list) => count($list) > 1);
    }

    /** All student records (active or not) per first name, last name and birth date. */
    private function sameNameAndBirthDate(): array
    {
        $groups = [];
        DB::table('students')
            ->whereNotNull('date_of_birth')
            ->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', 'date_of_birth', 'active')
            ->orderBy('id')
            ->each(function ($row) use (&$groups) {
                $key = $this->twinKey($row->first_name, $row->last_name, $row->date_of_birth);
                if ($key) {
                    $groups[$key][] = $this->owner($row) + ['active' => $row->active];
                }
            });

        return array_filter($groups, fn ($list) => count($list) > 1);
    }

    private function twinKey($first, $last, $dob): ?string
    {
        $first = mb_strtolower(trim((string) $first));
        if ($first === '' || !$dob) {
            return null;
        }

        return $first . '|' . mb_strtolower(trim((string) $last)) . '|' . substr((string) $dob, 0, 10);
    }

    private function owner(object $row): array
    {
        return [
            'id' => $row->id,
            'student_id' => $row->student_id,
            'name' => trim(implode(' ', array_filter([trim((string) $row->first_name), trim((string) $row->middle_name), trim((string) $row->last_name)], fn ($p) => $p !== '' && $p !== '-'))),
        ];
    }

    private function names(array $owners): string
    {
        return implode(', ', array_map(fn ($o) => "{$o['name']} ({$o['student_id']})", $owners));
    }

    private function digits($value): string
    {
        $value = trim((string) $value);

        return ($value === '' || $value === '0') ? '' : preg_replace('/\D/', '', $value);
    }

    /** One repeated digit (0000000000, 1111111111111111) or a counting sequence (1234567890). */
    private function isPlaceholder(string $digits): bool
    {
        if ($digits === '') {
            return false;
        }

        return preg_match('/^(\d)\1+$/', $digits)
            || str_starts_with('12345678901234567890', $digits)
            || str_starts_with('98765432109876543210', $digits);
    }

    /** Ages are compared on 1 July of the first year of the school year. */
    private function referenceDate(?string $schoolYear): Carbon
    {
        $startYear = $schoolYear && preg_match('/^(\d{4})/', $schoolYear, $m) ? (int) $m[1] : now()->year;

        return Carbon::create($startYear, 7, 1);
    }

    private function present(object $s): array
    {
        return [
            'id' => $s->id,
            'student_id' => $s->student_id,
            'name' => trim(implode(' ', array_filter([trim((string) $s->first_name), trim((string) $s->middle_name), trim((string) $s->last_name)], fn ($p) => $p !== ''))),
            'first_name' => $s->first_name,
            'middle_name' => $s->middle_name,
            'last_name' => $s->last_name,
            'nik' => $s->nik ? (string) $s->nik : '',
            'nisn' => $s->nisn,
            'kitas' => $s->kitas,
            'citizenship' => $s->citizenship,
            'country' => $s->country,
            'gender' => $s->gender,
            'date_of_birth' => $s->date_of_birth ? substr((string) $s->date_of_birth, 0, 10) : null,
            'photo_url' => $s->photo_path ? URL::to("api/storage-file/{$s->photo_path}") : null,
            'enrollment_id' => $s->enrollment_id,
            'student_status' => $s->student_status,
            'section_id' => $s->section_id,
            'section' => $s->section_name,
            'grade' => $s->grade,
            'major_id' => $s->major_id,
            'major' => $s->major_name,
        ];
    }
}
