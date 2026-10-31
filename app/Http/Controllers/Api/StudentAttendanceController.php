<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\SchoolSection;
use App\Models\Teacher;
use App\Services\AbsenteeNotificationService;
use App\Jobs\SendAbsenteeWhatsAppBatchJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Exception;

class StudentAttendanceController extends Controller
{
    protected $authorizedRoles = ['hr', 'principal', 'office_admin', 'super_admin', 'admin'];

    /**
     * Authorize access.
     */
    protected function authorizeAccess(Request $request)
    {
        $role = $request->user()?->role;
        if (!in_array($role, $this->authorizedRoles)) {
            abort(403, 'Unauthorized access to Student Attendance.');
        }
    }

    /**
     * Get class roster with attendance status for a specific date.
     */
    public function classSheet(Request $request)
    {
        $this->authorizeAccess($request);

        $date = $request->input('date', Carbon::today('Asia/Karachi')->format('Y-m-d'));
        $session = $request->input('session', '2026-2027') ?: '2026-2027';
        $class = $request->input('class', 'ECE/Nur');
        $section = $request->input('section', 'A') ?: 'A';

        // Fetch students in this class and section with only required columns
        $students = Student::where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->select([
                'id',
                'registration_no',
                'student_name',
                'father_name',
                'b_form_no',
                'class',
                'section',
                'gender',
                'mobile_no',
                'photo_path',
            ])
            ->orderBy('student_name', 'asc')
            ->get();

        // Fetch attendance records for this date
        $attendances = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->select(['id', 'student_id', 'status', 'teacher_name', 'remarks', 'marked_at'])
            ->get()
            ->keyBy('student_id');

        $isMarked = $attendances->isNotEmpty();
        $firstMarked = $attendances->first();
        $teacherName = $firstMarked?->teacher_name;
        $markedAt = $firstMarked?->marked_at;

        $presentCount = 0;
        $absentCount = 0;
        $lateCount = 0;
        $leaveCount = 0;

        $roster = $students->map(function ($student) use ($attendances, &$presentCount, &$absentCount, &$lateCount, &$leaveCount) {
            $att = $attendances->get($student->id);
            // Students remain absent until a machine punch maps them.
            $status = $att ? $att->status : 'absent';
            $remarks = $att ? $att->remarks : '';

            if ($status === 'present') $presentCount++;
            elseif ($status === 'absent') $absentCount++;
            elseif ($status === 'late') $lateCount++;
            elseif ($status === 'leave') $leaveCount++;

            return [
                'id'              => $student->id,
                'registration_no' => $student->registration_no,
                'student_name'    => $student->student_name,
                'father_name'     => $student->father_name,
                'b_form_no'       => $student->b_form_no,
                'class'           => $student->class,
                'section'         => $student->section,
                'gender'          => $student->gender,
                'mobile_no'       => $student->mobile_no,
                'photo_url'       => $student->photo_url,
                'attendance_status' => $status,
                'remarks'         => $remarks,
            ];
        });

        // Overview of all sections for this class on this date
        $allSections = SchoolSection::where('session', $session)
            ->where('class', $class)
            ->pluck('name')
            ->toArray();

        if (empty($allSections)) {
            $allSections = ['A'];
        }

        // Bulk aggregate student counts per section (1 query)
        $sectionStudentCounts = Student::where('session', $session)
            ->where('class', $class)
            ->selectRaw('section, count(*) as total')
            ->groupBy('section')
            ->pluck('total', 'section');

        // Count explicit statuses for current roster members, including unsaved absences.
        $sectionAttStats = Student::leftJoin('student_attendances as attendance', function ($join) use ($date, $session, $class) {
                $join->on('attendance.student_id', '=', 'students.id')
                    ->on('attendance.section', '=', 'students.section')
                    ->where('attendance.date', '=', $date)
                    ->where('attendance.session', '=', $session)
                    ->where('attendance.class', '=', $class);
            })
            ->where('students.session', $session)
            ->where('students.class', $class)
            ->selectRaw('students.section, count(attendance.id) as total_att, sum(case when attendance.status = "present" then 1 else 0 end) as present_count, sum(case when coalesce(attendance.status, "absent") = "absent" then 1 else 0 end) as absent_count, sum(case when attendance.status = "late" then 1 else 0 end) as late_count, sum(case when attendance.status = "leave" then 1 else 0 end) as leave_count, min(attendance.teacher_name) as teacher_name, max(attendance.marked_at) as marked_at')
            ->groupBy('students.section')
            ->get()
            ->keyBy('section');

        $classProgress = [];
        foreach ($allSections as $secName) {
            $total = (int) ($sectionStudentCounts[$secName] ?? 0);
            $att = $sectionAttStats->get($secName);
            $isSecMarked = $att && $att->total_att > 0;
            $secAbsent = $att ? (int) $att->absent_count : $total;
            $secPresent = $att ? (int) $att->present_count : 0;
            $markedAtTime = $att && $att->marked_at ? Carbon::parse($att->marked_at)->format('h:i A') : null;

            $classProgress[] = [
                'section'      => $secName,
                'total'        => $total,
                'is_marked'    => $isSecMarked,
                'present'      => $secPresent,
                'absent'       => $secAbsent,
                'late'         => $att ? (int) $att->late_count : 0,
                'leave'        => $att ? (int) $att->leave_count : 0,
                'teacher_name' => $att?->teacher_name,
                'marked_at'    => $markedAtTime,
            ];
        }

        return response()->json([
            'date'           => $date,
            'session'        => $session,
            'class'          => $class,
            'section'        => $section,
            'is_marked'      => $isMarked,
            'teacher_name'   => $teacherName,
            'marked_at'      => $markedAt ? $markedAt->format('h:i A') : null,
            'total_students' => $students->count(),
            'present_count'  => $presentCount,
            'absent_count'   => $absentCount,
            'late_count'     => $lateCount,
            'leave_count'    => $leaveCount,
            'roster'         => $roster,
            'class_progress' => $classProgress,
        ]);
    }

    /**
     * Submit attendance for a single class & section.
     */
    public function submitClass(Request $request)
    {
        $this->authorizeAccess($request);

        $request->validate([
            'date'           => 'required|date_format:Y-m-d',
            'session'        => 'required|string|max:50',
            'class'          => 'required|string|max:100',
            'section'        => 'required|string|max:50',
            'teacher_name'   => 'nullable|string|max:150',
            'teacher_id'     => 'nullable|integer',
            'attendances'    => 'required|array|min:1',
            'attendances.*.student_id' => 'required|integer|exists:students,id',
            'attendances.*.status'     => 'required|in:present,absent,late,leave',
            'attendances.*.remarks'    => 'nullable|string|max:255',
        ]);

        $date = $request->date;
        $session = $request->session;
        $class = $request->class;
        $section = $request->section;
        $teacherName = trim($request->teacher_name ?? '');
        $teacherId = $request->teacher_id;
        $userId = $request->user()?->id;
        $now = Carbon::now();

        $studentIds = collect($request->attendances)->pluck('student_id')->unique()->values();
        $rosterIds = Student::where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->whereIn('id', $studentIds)
            ->pluck('id');

        if ($rosterIds->count() !== $studentIds->count()) {
            return response()->json(['message' => 'Students must belong to the selected class, section and session.'], 422);
        }

        $firstPunches = DB::table('bio_device_users as enrollment')
            ->join('bio_punches as punch', function ($join) {
                $join->on('punch.machine_sn', '=', 'enrollment.machine_sn')
                    ->on('punch.bio_user_id', '=', 'enrollment.device_user_id');
            })
            ->whereIn('enrollment.student_id', $rosterIds)
            ->whereDate('punch.punch_time', $date)
            ->selectRaw('enrollment.student_id, min(punch.punch_time) as first_punch')
            ->groupBy('enrollment.student_id')
            ->pluck('first_punch', 'student_id');
        $lateCutoff = Carbon::parse(config('attendance.late_cutoff', '08:00'))->format('H:i:s');
        $existingAttendances = StudentAttendance::where('date', $date)
            ->whereIn('student_id', $rosterIds)
            ->get(['student_id', 'marked_by', 'marked_at'])
            ->keyBy('student_id');

        $rows = [];
        $present = 0;
        $absent = 0;
        $late = 0;
        $leave = 0;

        foreach ($request->attendances as $item) {
            $status = $item['status'];
            $existingAttendance = $existingAttendances->get($item['student_id']);
            $firstPunch = $firstPunches->get($item['student_id']);
            if ($firstPunch) {
                $status = Carbon::parse($firstPunch)->format('H:i:s') > $lateCutoff ? 'late' : 'present';
            } elseif (in_array($status, ['present', 'late'], true)) {
                return response()->json(['message' => 'Present or late attendance requires a linked machine punch for the selected date.'], 422);
            }

            if ($status === 'present') $present++;
            elseif ($status === 'absent') $absent++;
            elseif ($status === 'late') $late++;
            elseif ($status === 'leave') $leave++;

            $rows[] = [
                'student_id'   => $item['student_id'],
                'date'         => $date,
                'session'      => $session,
                'class'        => $class,
                'section'      => $section,
                'status'       => $status,
                'teacher_name' => $teacherName ?: null,
                'teacher_id'   => $teacherId ?: null,
                'remarks'      => $item['remarks'] ?? null,
                'marked_by'    => $existingAttendance ? $existingAttendance->marked_by : $userId,
                'marked_at'    => $existingAttendance ? $existingAttendance->marked_at : $now,
                'created_at'   => $now,
                'updated_at'   => $now,
            ];
        }

        DB::transaction(function () use ($rows) {
            StudentAttendance::upsert(
                $rows,
                ['student_id', 'date'],
                ['status', 'session', 'class', 'section', 'teacher_name', 'teacher_id', 'remarks', 'marked_by', 'marked_at', 'updated_at']
            );
        });

        return response()->json([
            'status'  => 'success',
            'message' => "Attendance for {$class} (Sec {$section}) saved successfully!",
            'summary' => [
                'total'        => count($rows),
                'present'      => $present,
                'absent'       => $absent,
                'late'         => $late,
                'leave'        => $leave,
                'teacher_name' => $teacherName,
                'marked_at'    => $now->format('h:i A'),
            ],
        ]);
    }

    /**
     * Daily School-wide Attendance Monitor & Absentee List.
     */
    /**
     * Branded daily attendance report (PDF) for one class sheet.
     */
    public function dailyReportPdf(Request $request)
    {
        $this->authorizeAccess($request);

        $date = $request->input('date', Carbon::today('Asia/Karachi')->format('Y-m-d'));
        $session = $request->input('session', '2026-2027') ?: '2026-2027';
        $class = $request->input('class', 'ECE/Nur');
        $section = $request->input('section', 'A') ?: 'A';

        $students = Student::where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->orderBy('student_name')
            ->get(['id', 'registration_no', 'student_name', 'father_name', 'photo_path', 'class', 'section']);

        $attendances = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->get(['student_id', 'status', 'teacher_name', 'remarks', 'marked_at'])
            ->keyBy('student_id');

        $counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
        foreach ($students as $student) {
            $att = $attendances->get($student->id);
            $status = $att?->status ?? 'absent';
            if (isset($counts[$status])) $counts[$status]++;
        }

        $teacherNote = $attendances->first()?->teacher_name;

        $statusMeta = function ($status) {
            $map = [
                'present' => ['Present', 'E7F7EE', '0B6B43'],
                'late'    => ['Late', 'FBF1DF', '8A5A0B'],
                'absent'  => ['Absent', 'FCEAEA', 'A01B1B'],
                'leave'   => ['Leave', 'E9F0FE', '1D4ED8'],
            ];
            return $map[$status] ?? ['Not Marked', 'F1F5F9', '475569'];
        };

        $photoCell = function ($student) {
            if ($student->photo_path) {
                $uri = $this->fileDataUri(storage_path('app/public/' . $student->photo_path), 64, 76, true);
                if ($uri) {
                    return '<img src="' . $uri . '" width="27" height="32" style="border-radius:1.5mm;" />';
                }
            }
            return '<div style="width:27px;height:32px;background-color:#EEF2F0;border-radius:1.5mm;color:#A3AFA9;text-align:center;line-height:32px;font-size:7pt;">—</div>';
        };

        $statusPill = function ($status) use ($statusMeta) {
            [$label, $bg, $fg] = $statusMeta($status);
            return '<table width="100%" style="border-collapse:collapse;"><tr><td style="background-color:#' . $bg .
                ';color:#' . $fg . ';font-size:6.4pt;font-weight:bold;text-align:center;padding:1mm 0;border-radius:1.8mm;">' .
                $label . '</td></tr></table>';
        };

        $rows = '';
        $n = 0;
        foreach ($students as $student) {
            $n++;
            $att = $attendances->get($student->id);
            $status = $att?->status ?? 'absent';
            $markedAt = $att?->marked_at ? Carbon::parse($att->marked_at)->format('H:i') : '';
            $rows .= '<tr>
                <td class="c muted">' . $n . '</td>
                <td class="c">' . $photoCell($student) . '</td>
                <td class="reg">' . e($student->registration_no) . '</td>
                <td class="nm">' . e($student->student_name) . '</td>
                <td class="muted">' . e($student->father_name ?: '—') . '</td>
                <td class="c muted">' . ($markedAt ?: '—') . '</td>
                <td class="c">' . $statusPill($status) . '</td>
            </tr>';
        }

        $dateHuman = Carbon::parse($date)->format('l, d F Y');
        $generatedAt = Carbon::now()->format('d M Y, g:ia');
        $teacherNoteDisplay = $teacherNote ?: '—';
        $studentCount = $students->count();
        $studentCountLabel = $studentCount . ' ' . ($studentCount === 1 ? 'student' : 'students');

        // Build dynamic HTML pieces outside heredoc to avoid base64 text leakage
        $logoB64 = $this->circularLogoDataUri();
        $logoHtml = $logoB64 ? '<img src="' . $logoB64 . '" width="54" height="54" />' : '';

        $bannerUri = $this->bannerDataUri();
        $bannerHtml = $bannerUri
            ? '<img src="' . $bannerUri . '" style="width:184mm;height:21mm;" />'
            : '';

        $html = <<<HTML
<style>
    @page { margin: 9mm 13mm 15mm 13mm; }
    body { font-family: dejavusans, sans-serif; font-size:8pt; color:#22302A; }
    .band { width:100%; background-color:#0B462C; }
    .band td { vertical-align:middle; }
    .school { font-size:12.5pt; font-weight:bold; color:#FFFFFF; letter-spacing:0.2pt; }
    .campus { font-size:6.4pt; color:#C5A059; letter-spacing:1.1pt; text-transform:uppercase; margin-top:0.8mm; }
    .doc-kind { font-size:6.4pt; color:#C5A059; letter-spacing:1.2pt; font-weight:bold; text-align:right; text-transform:uppercase; }
    .doc-date { font-size:9pt; color:#FFFFFF; font-weight:bold; text-align:right; margin-top:0.8mm; }
    .gap { height:5mm; }
    .meta { width:100%; border-collapse:collapse; background-color:#F6FAF7; border-left:1mm solid #C5A059; }
    .meta td { padding:2.6mm 3mm; vertical-align:top; }
    .meta-label { font-size:5.8pt; letter-spacing:0.8pt; color:#7C8A83; text-transform:uppercase; }
    .meta-value { font-size:8pt; color:#0F231A; font-weight:bold; margin-top:0.7mm; }
    .cards { width:100%; border-collapse:separate; border-spacing:2.5mm 0; }
    .cards td { background-color:#FFFFFF; border:0.4px solid #E3E9E6; border-radius:2mm; padding:3.2mm 2mm; text-align:center; }
    .card-bar { height:1.2mm; border-radius:1mm; margin-bottom:2.2mm; }
    .card-num { font-size:15pt; font-weight:bold; line-height:1.05; }
    .card-label { font-size:5.8pt; letter-spacing:0.9pt; text-transform:uppercase; color:#7C8A83; margin-top:1mm; }
    .h2 { border-left:1.2mm solid #C5A059; padding-left:2.2mm; font-size:8.2pt; font-weight:bold; color:#062618; text-transform:uppercase; letter-spacing:0.8pt; }
    .roster { width:100%; border-collapse:collapse; }
    .roster thead { display:table-header-group; }
    .roster th { background-color:#062618; color:#FFFFFF; font-size:6.2pt; font-weight:bold; letter-spacing:0.7pt; padding:2.2mm 2mm; text-align:left; }
    .roster th.c { text-align:center; }
    .roster td { border-bottom:0.4px solid #E8EEEA; padding:1.9mm 2mm; vertical-align:middle; font-size:7.6pt; }
    .roster tr:nth-child(even) td { background-color:#F7FAF8; }
    .roster tr { page-break-inside:avoid; }
    .c { text-align:center; }
    .reg { font-size:7pt; color:#4B5A53; }
    .nm { font-weight:bold; color:#0F231A; }
    .muted { color:#78867F; font-size:7.2pt; }
</style>

<table class="band" width="100%">
    <tr>
        <td width="22mm" style="padding:5mm 0 5mm 4.5mm;">{$logoHtml}</td>
        <td style="padding:5mm 3mm;">
            <div class="school">NAWAZ SHARIF SCHOOL OF EMINENCE</div>
            <div class="campus">Chunian Campus &nbsp;·&nbsp; Official Attendance Register</div>
        </td>
        <td width="54mm" style="padding:5mm 4.5mm 5mm 0;">
            <div class="doc-kind">Daily Attendance Report</div>
            <div class="doc-date">{$dateHuman}</div>
        </td>
    </tr>
</table>
{$bannerHtml}

<div class="gap"></div>

<table class="meta" width="100%">
    <tr>
        <td width="24%"><div class="meta-label">Class &amp; Section</div><div class="meta-value">{$class} — {$section}</div></td>
        <td width="22%"><div class="meta-label">Session</div><div class="meta-value">{$session}</div></td>
        <td width="30%"><div class="meta-label">Marked By</div><div class="meta-value">{$teacherNoteDisplay}</div></td>
        <td width="24%"><div class="meta-label">Enrolled</div><div class="meta-value">{$studentCountLabel}</div></td>
    </tr>
</table>

<div class="gap"></div>

<table class="cards" width="100%">
    <tr>
        <td width="25%"><div class="card-bar" style="background-color:#0B6B43;"></div><div class="card-num" style="color:#0B6B43;">{$counts['present']}</div><div class="card-label">Present</div></td>
        <td width="25%"><div class="card-bar" style="background-color:#C5A059;"></div><div class="card-num" style="color:#9A7420;">{$counts['late']}</div><div class="card-label">Late</div></td>
        <td width="25%"><div class="card-bar" style="background-color:#B02727;"></div><div class="card-num" style="color:#A01B1B;">{$counts['absent']}</div><div class="card-label">Absent</div></td>
        <td width="25%"><div class="card-bar" style="background-color:#2B5FBF;"></div><div class="card-num" style="color:#1D4ED8;">{$counts['leave']}</div><div class="card-label">Leave</div></td>
    </tr>
</table>

<div class="gap"></div>

<div class="h2">Attendance Register &nbsp;·&nbsp; {$studentCountLabel}</div>
<div style="height:2.5mm;"></div>

<table class="roster" width="100%">
<thead>
<tr>
    <th class="c" width="8mm">#</th>
    <th class="c" width="14mm">Photo</th>
    <th width="25mm">Reg. No</th>
    <th>Student Name</th>
    <th width="40mm">Father Name</th>
    <th class="c" width="16mm">Punch</th>
    <th class="c" width="24mm">Status</th>
</tr>
</thead>
<tbody>
{$rows}
</tbody>
</table>
HTML;

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 13,
            'margin_right' => 13,
            'margin_top' => 9,
            'margin_bottom' => 15,
            'margin_header' => 0,
            'margin_footer' => 6,
            'tempDir' => sys_get_temp_dir(),
        ]);

        $mpdf->SetHTMLFooter('<table width="100%" style="border-top:0.5px solid #D8E3DC; font-size:6.2pt; color:#7C8A83; padding-top:2mm;">
            <tr>
                <td width="40%">NSSE Portal · Bio Attendance System</td>
                <td width="30%" align="center">Generated ' . $generatedAt . '</td>
                <td width="30%" align="right">Page {PAGENO} of {nbpg}</td>
            </tr>
        </table>');
        $mpdf->WriteHTML($html);

        $fileName = 'attendance_' . str_replace(['(', ')', ' '], '_', $class) . '_' . $section . '_' . $date . '.pdf';
        return response($mpdf->Output($fileName, 'S'), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
    }

    /**
     * School crest with the square white background masked into a clean circle.
     */
    private function circularLogoDataUri(): ?string
    {
        $source = resource_path('assets/nsse_logo.png');
        $cacheDir = storage_path('app/public/brand');
        $cache = $cacheDir . '/logo-circle.png';

        if (!is_file($cache) && is_file($source) && function_exists('imagecreatefrompng')) {
            $img = @imagecreatefrompng($source);
            if ($img !== false) {
                $w = imagesx($img);
                $h = imagesy($img);
                $radius = min($w, $h) / 2;
                $cx = $w / 2;
                $cy = $h / 2;
                imagealphablending($img, false);
                for ($x = 0; $x < $w; $x++) {
                    for ($y = 0; $y < $h; $y++) {
                        $dx = $x - $cx;
                        $dy = $y - $cy;
                        if (($dx * $dx + $dy * $dy) > ($radius * $radius)) {
                            imagesetpixel($img, $x, $y, imagecolorallocatealpha($img, 255, 255, 255, 127));
                        }
                    }
                }
                imagesavealpha($img, true);
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0775, true);
                }
                @imagepng($img, $cache, 9);
                imagedestroy($img);
            }
        }

        return is_file($cache) ? $this->fileDataUri($cache, 120, 120) : null;
    }

    /**
     * Themed wave banner strip (deep green body fading into two waves).
     */
    private function bannerDataUri(): ?string
    {
        if (!function_exists('imagecreatetruecolor')) return null;

        $w = 1400;
        $h = 160;
        $img = imagecreatetruecolor($w, $h);
        if ($img === false) return null;
        imagealphablending($img, true);

        $deep  = imagecolorallocate($img, 11, 70, 44);    // #0B462C
        $mid   = imagecolorallocate($img, 18, 96, 60);    // #12603C
        $gold  = imagecolorallocate($img, 197, 160, 89);  // #C5A059
        $white = imagecolorallocate($img, 255, 255, 255);

        imagefilledrectangle($img, 0, 0, $w, $h, $deep);

        // Soft lighter-green swell behind the waves.
        for ($x = 0; $x < $w; $x++) {
            $y = (int) round(76 + 20 * sin(($x / $w) * 2 * M_PI * 1.35 + 0.6));
            imagefilledrectangle($img, $x, $y, $x, $y + 26, $mid);
        }

        // Gold crest riding on the white wave that closes the header.
        for ($x = 0; $x < $w; $x++) {
            $y = (int) round(122 + 12 * sin(($x / $w) * 2 * M_PI * 1.15 + 2.4));
            imagefilledrectangle($img, $x, $y - 5, $x, $y - 1, $gold);
            imagefilledrectangle($img, $x, $y, $x, $h, $white);
        }

        ob_start();
        $encoded = imagepng($img, null, 7);
        $data = ob_get_clean();
        imagedestroy($img);

        if (!$encoded || $data === false || $data === '') return null;

        return 'data:image/png;base64,' . base64_encode($data);
    }

    private function fileDataUri(string $path, int $maxWidth = 144, int $maxHeight = 144, bool $jpeg = false): ?string
    {
        if (!is_file($path)) return null;
        $content = @file_get_contents($path);
        if ($content === false) return null;
        $mime = @mime_content_type($path) ?: 'image/png';

        // Embed report-sized images instead of full-resolution originals.
        // Keep the original file untouched and preserve PNG logo transparency.
        if (function_exists('imagecreatefromstring')) {
            $source = @imagecreatefromstring($content);
            if ($source !== false) {
                $width = imagesx($source);
                $height = imagesy($source);
                $scale = min(1, $maxWidth / $width, $maxHeight / $height);
                $targetWidth = max(1, (int) round($width * $scale));
                $targetHeight = max(1, (int) round($height * $scale));
                $target = imagecreatetruecolor($targetWidth, $targetHeight);
                if ($jpeg) {
                    imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
                } else {
                    imagealphablending($target, false);
                    imagesavealpha($target, true);
                    imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
                }
                imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
                ob_start();
                $encoded = $jpeg ? imagejpeg($target, null, 80) : imagepng($target, null, 9);
                $optimized = ob_get_clean();
                imagedestroy($target);
                imagedestroy($source);
                if ($encoded && $optimized !== false) {
                    $content = $optimized;
                    $mime = $jpeg ? 'image/jpeg' : 'image/png';
                }
            }
        }

        return 'data:' . $mime . ';base64,' . base64_encode($content);
    }

    public function dailySummary(Request $request)
    {        $this->authorizeAccess($request);

        $date = $request->input('date', Carbon::today('Asia/Karachi')->format('Y-m-d'));
        $session = $request->input('session', '2026-2027') ?: '2026-2027';

        $totalEnrolled = Student::where('session', $session)->count();

        $stats = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $totalMarked = $stats->sum();
        $present = $stats['present'] ?? 0;
        $absent = $stats['absent'] ?? 0;
        $late = $stats['late'] ?? 0;
        $leave = $stats['leave'] ?? 0;
        $attendanceRate = $totalMarked > 0 ? round(($present / $totalMarked) * 100, 1) : 0;

        // Class-by-class submission progress
        $classBreakdown = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->selectRaw('class, section, teacher_name, max(marked_at) as last_marked_at, sum(case when status="present" then 1 else 0 end) as present, sum(case when status="absent" then 1 else 0 end) as absent, count(*) as total')
            ->groupBy('class', 'section', 'teacher_name')
            ->get();

        // Today's absentees with parent contact numbers and follow-up tracking
        $absentees = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->where('status', 'absent')
            ->with([
                'student:id,student_name,father_name,mobile_no,b_form_no,photo_path,class,section,registration_no',
                'followedUpByUser:id,name'
            ])
            ->get()
            ->map(function ($att) {
                return [
                    'id'                  => $att->id,
                    'student_id'          => $att->student_id,
                    'student_name'        => $att->student?->student_name,
                    'father_name'         => $att->student?->father_name,
                    'registration_no'     => $att->student?->registration_no,
                    'mobile_no'           => $att->student?->mobile_no,
                    'photo_url'           => $att->student?->photo_url,
                    'class'               => $att->class,
                    'section'             => $att->section,
                    'teacher_name'        => $att->teacher_name,
                    'remarks'             => $att->remarks,
                    'follow_up_status'    => $att->follow_up_status ?: 'pending',
                    'follow_up_reason'    => $att->follow_up_reason,
                    'follow_up_notes'     => $att->follow_up_notes,
                    'followed_up_by'      => $att->followed_up_by,
                    'followed_up_by_name' => $att->followedUpByUser?->name,
                    'followed_up_at'      => $att->followed_up_at ? $att->followed_up_at->format('h:i A') : null,
                    'whatsapp_status'     => $att->whatsapp_status ?: 'pending',
                    'whatsapp_msg_id'     => $att->whatsapp_msg_id,
                    'whatsapp_sent_at'    => $att->whatsapp_sent_at ? $att->whatsapp_sent_at->format('h:i A') : null,
                    'whatsapp_error'      => $att->whatsapp_error,
                ];
            });

        $followUpSummary = [
            'total_absent' => $absent,
            'contacted'    => $absentees->where('follow_up_status', 'contacted')->count(),
            'pending'      => $absentees->where('follow_up_status', 'pending')->count(),
            'unreachable'  => $absentees->where('follow_up_status', 'unreachable')->count(),
        ];

        $whatsappSummary = [
            'total_absent' => $absent,
            'sent'         => $absentees->where('whatsapp_status', 'sent')->count(),
            'queued'       => $absentees->where('whatsapp_status', 'queued')->count(),
            'failed'       => $absentees->where('whatsapp_status', 'failed')->count(),
            'skipped'      => $absentees->where('whatsapp_status', 'skipped')->count(),
            'pending'      => $absentees->filter(fn($a) => in_array($a['whatsapp_status'], ['pending', null]))->count(),
        ];

        return response()->json([
            'date'              => $date,
            'session'           => $session,
            'total_enrolled'    => $totalEnrolled,
            'total_marked'      => $totalMarked,
            'present'           => $present,
            'absent'            => $absent,
            'late'              => $late,
            'leave'             => $leave,
            'attendance_rate'   => $attendanceRate,
            'classes_summary'   => $classBreakdown,
            'follow_up_summary' => $followUpSummary,
            'whatsapp_summary'  => $whatsappSummary,
            'absentees'         => $absentees,
        ]);
    }

    /**
     * Save parent follow-up discussion & outcome for an absent student.
     */
    public function saveFollowUp(Request $request, $id)
    {
        $this->authorizeAccess($request);

        $request->validate([
            'follow_up_status' => 'required|string|in:pending,contacted,unreachable,not_required',
            'follow_up_reason' => 'nullable|string|max:100',
            'follow_up_notes'  => 'nullable|string|max:1000',
        ]);

        $attendance = StudentAttendance::findOrFail($id);
        $user = $request->user();

        $attendance->update([
            'follow_up_status' => $request->follow_up_status,
            'follow_up_reason' => $request->follow_up_reason,
            'follow_up_notes'  => $request->follow_up_notes,
            'followed_up_by'   => $user?->id,
            'followed_up_at'   => Carbon::now(),
        ]);

        $attendance->load('followedUpByUser:id,name', 'student');

        return response()->json([
            'status'  => 'success',
            'message' => 'Parent follow-up discussion saved successfully!',
            'data'    => [
                'id'                  => $attendance->id,
                'student_id'          => $attendance->student_id,
                'student_name'        => $attendance->student?->student_name,
                'follow_up_status'    => $attendance->follow_up_status,
                'follow_up_reason'    => $attendance->follow_up_reason,
                'follow_up_notes'     => $attendance->follow_up_notes,
                'followed_up_by'      => $attendance->followed_up_by,
                'followed_up_by_name' => $attendance->followedUpByUser?->name,
                'followed_up_at'      => $attendance->followed_up_at ? $attendance->followed_up_at->format('h:i A') : null,
            ]
        ]);
    }

    /**
     * Get list of teacher names for dropdown.
     */
    public function teachersList(Request $request)
    {
        $this->authorizeAccess($request);

        // Fetch from Teacher model if any, and also recent attendances
        $teachers = Teacher::orderBy('name', 'asc')->pluck('name')->toArray();

        $recentAttendanceTeachers = StudentAttendance::distinct()
            ->whereNotNull('teacher_name')
            ->pluck('teacher_name')
            ->toArray();

        $all = array_values(array_unique(array_filter(array_merge($teachers, $recentAttendanceTeachers))));

        if (empty($all)) {
            $all = [
                'Sir Tariq',
                'Madam Ayesha',
                'Sir Usman',
                'Madam Fatima',
                'Sir Muhammad Ali',
                'Madam Sana',
                'Sir Hamza',
                'Madam Zainab',
            ];
        }

        return response()->json($all);
    }

    /**
     * Get default WhatsApp message template and sample preview.
     */
    public function getWhatsAppTemplate(Request $request, AbsenteeNotificationService $notificationService, \App\Services\WhatsAppService $whatsappService)
    {
        $this->authorizeAccess($request);

        $defaultTemplate = $notificationService->getDefaultTemplate();
        
        // Render sample preview using first absentee of today if available, or dummy sample
        $date = $request->input('date', Carbon::today()->format('Y-m-d'));
        $session = $request->input('session', '2026-2027') ?: '2026-2027';

        $sampleAtt = StudentAttendance::where('date', $date)
            ->where('session', $session)
            ->where('status', 'absent')
            ->with('student')
            ->first();

        $preview = $sampleAtt 
            ? $notificationService->renderMessage($sampleAtt, $defaultTemplate)
            : str_replace(
                ['{student_name}', '{father_name}', '{class}', '{section}', '{date}', '{school_name}'],
                ['Muhammad Ali', 'Tariq Mehmood', 'Prep', 'A', Carbon::parse($date)->format('d-M-Y'), 'Nawaz Shareef School of Excellence'],
                $defaultTemplate
            );

        return response()->json([
            'default_template' => $defaultTemplate,
            'preview'          => $preview,
            'anti_ban_info'    => $whatsappService->getAntiBanConfig(),
        ]);
    }

    /**
     * Broadcast WhatsApp alerts to absent students with anti-ban background queuing.
     */
    public function broadcastAbsenteeWhatsApp(Request $request, AbsenteeNotificationService $notificationService)
    {
        $this->authorizeAccess($request);

        $date = $request->input('date', Carbon::today()->format('Y-m-d'));
        $session = $request->input('session', '2026-2027') ?: '2026-2027';
        $class = $request->input('class');
        $attendanceIds = $request->input('attendance_ids', []);
        $customTemplate = $request->input('custom_template');
        $user = $request->user();

        // If specific IDs not provided, fetch unnotified absentees for this date & session
        if (empty($attendanceIds)) {
            $query = StudentAttendance::where('date', $date)
                ->where('session', $session)
                ->where('status', 'absent');

            if ($class && $class !== 'all') {
                $query->where('class', $class);
            }

            // Target pending / unnotified absentees or all absentees
            $attendanceIds = $query->pluck('id')->toArray();
        }

        if (empty($attendanceIds)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'No absent students found matching the selected criteria.',
            ], 422);
        }

        // Mark attendance records as 'queued'
        StudentAttendance::whereIn('id', $attendanceIds)->update([
            'whatsapp_status' => 'queued',
            'whatsapp_error'  => null,
        ]);

        // Dispatch background job with anti-ban safeguards (12-22s random delay + 5 min rest after 100)
        SendAbsenteeWhatsAppBatchJob::dispatch($attendanceIds, $customTemplate, $user?->id);

        $count = count($attendanceIds);
        $estMinutes = round(($count * 17) / 60, 1);

        return response()->json([
            'status'        => 'success',
            'message'       => "Successfully queued {$count} WhatsApp absentee alert" . ($count > 1 ? 's' : '') . " for dispatch in background.",
            'queued_count'  => $count,
            'estimated_min' => $estMinutes,
            'anti_ban_active' => true,
        ]);
    }

    /**
     * Send instant single WhatsApp alert for a specific absentee.
     */
    public function sendSingleAbsenteeWhatsApp(Request $request, $id, AbsenteeNotificationService $notificationService)
    {
        $this->authorizeAccess($request);

        $attendance = StudentAttendance::with('student')->findOrFail($id);
        $customTemplate = $request->input('custom_template');
        $user = $request->user();

        $result = $notificationService->sendSingle($attendance, $customTemplate, $user?->id);

        if ($result['success']) {
            return response()->json([
                'status'          => 'success',
                'message'         => 'WhatsApp message delivered to parent successfully!',
                'whatsapp_msg_id' => $result['whatsapp_msg_id'] ?? null,
                'data'            => [
                    'id'               => $attendance->id,
                    'whatsapp_status'  => 'sent',
                    'whatsapp_msg_id'  => $result['whatsapp_msg_id'] ?? null,
                    'whatsapp_sent_at' => Carbon::now()->format('h:i A'),
                ]
            ]);
        }

        return response()->json([
            'status'  => 'error',
            'message' => $result['error'] ?? 'Failed to send WhatsApp message.',
        ], 400);
    }

    /**
     * Get section-wise monthly attendance register for all students of that section.
     */
    public function monthlyRegister(Request $request)
    {
        $this->authorizeAccess($request);

        $monthStr = $request->input('month', Carbon::today()->format('Y-m')); // e.g. "2026-09"
        $session = $request->input('session', '2026-2027') ?: '2026-2027';
        $class = $request->input('class', 'ECE/Nur');
        $section = $request->input('section', 'A') ?: 'A';

        try {
            $parsedDate = Carbon::parse($monthStr . '-01');
        } catch (Exception $e) {
            $parsedDate = Carbon::today()->startOfMonth();
        }

        $startOfMonth = $parsedDate->copy()->startOfMonth();
        $endOfMonth = $parsedDate->copy()->endOfMonth();
        $daysInMonth = $startOfMonth->daysInMonth;
        $today = Carbon::today();

        // Build list of all calendar days in this month
        $days = [];
        $workingDaysCount = 0;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $currentDay = Carbon::create($startOfMonth->year, $startOfMonth->month, $d);
            $isSunday = $currentDay->isSunday();
            $isFuture = $currentDay->gt($today);
            
            if (!$isSunday && !$isFuture) {
                $workingDaysCount++;
            }

            $days[] = [
                'day'        => $d,
                'date'       => $currentDay->format('Y-m-d'),
                'day_name'   => $currentDay->format('D'),
                'is_sunday'  => $isSunday,
                'is_weekend' => $isSunday,
                'is_future'  => $isFuture,
                'is_today'   => $currentDay->isToday(),
            ];
        }

        // Fetch students of this class and section
        $students = Student::where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->select([
                'id',
                'registration_no',
                'student_name',
                'father_name',
                'b_form_no',
                'class',
                'section',
                'gender',
                'mobile_no',
                'photo_path',
            ])
            ->orderBy('student_name', 'asc')
            ->get();

        // Fetch all attendance records for this month and section in ONE fast query
        $attendances = StudentAttendance::whereBetween('date', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
            ->where('session', $session)
            ->where('class', $class)
            ->where('section', $section)
            ->select(['id', 'student_id', 'date', 'status', 'teacher_name', 'remarks'])
            ->get();

        // Group attendances by student_id and date
        $attendanceMap = [];
        $dailyTotals = [];
        foreach ($days as $dayObj) {
            $dailyTotals[$dayObj['date']] = [
                'present'  => 0,
                'absent'   => 0,
                'late'     => 0,
                'leave'    => 0,
                'unmarked' => 0,
                'total'    => 0,
            ];
        }

        foreach ($attendances as $att) {
            $d = $att->date instanceof Carbon ? $att->date->format('Y-m-d') : substr((string) $att->date, 0, 10);
            $sId = $att->student_id;
            if (!isset($attendanceMap[$sId])) {
                $attendanceMap[$sId] = [];
            }
            $attendanceMap[$sId][$d] = [
                'id'       => $att->id,
                'status'   => $att->status,
                'remarks'  => $att->remarks,
            ];

        }

        $totalPresentOverall = 0;
        $totalAbsentOverall = 0;
        $totalLateOverall = 0;
        $totalLeaveOverall = 0;
        $totalStudents = $students->count();

        // Build student rows with day-by-day matrix
        $studentRows = $students->map(function ($student) use ($days, $attendanceMap, &$dailyTotals, &$totalPresentOverall, &$totalAbsentOverall, &$totalLateOverall, &$totalLeaveOverall) {
            $studentAttMap = $attendanceMap[$student->id] ?? [];
            $records = [];
            $pCount = 0;
            $aCount = 0;
            $lCount = 0;
            $lvCount = 0;
            $markedDays = 0;

            foreach ($days as $dayObj) {
                $dateKey = $dayObj['date'];
                $att = $studentAttMap[$dateKey] ?? null;

                if ($att) {
                    $status = $att['status'];
                    $remarks = $att['remarks'];
                    $markedDays++;

                    if ($status === 'present') { $pCount++; $totalPresentOverall++; }
                    elseif ($status === 'absent') { $aCount++; $totalAbsentOverall++; }
                    elseif ($status === 'late') { $lCount++; $totalLateOverall++; }
                    elseif ($status === 'leave') { $lvCount++; $totalLeaveOverall++; }

                    $records[$dateKey] = [
                        'status'  => $status,
                        'code'    => match($status) { 'present' => 'P', 'absent' => 'A', 'late' => 'L', 'leave' => 'Lv', default => '—' },
                        'remarks' => $remarks,
                    ];
                } else {
                    if ($dayObj['is_sunday']) {
                        $records[$dateKey] = [
                            'status'  => 'sunday',
                            'code'    => 'Sun',
                            'remarks' => null,
                        ];
                    } elseif ($dayObj['is_future']) {
                        $records[$dateKey] = [
                            'status'  => 'future',
                            'code'    => '—',
                            'remarks' => null,
                        ];
                    } else {
                        $aCount++;
                        $totalAbsentOverall++;
                        $markedDays++;
                        $records[$dateKey] = [
                            'status'  => 'absent',
                            'code'    => 'A',
                            'remarks' => null,
                        ];
                    }
                }

                $status = $records[$dateKey]['status'];
                if (in_array($status, ['present', 'absent', 'late', 'leave'], true)) {
                    $dailyTotals[$dateKey][$status]++;
                    $dailyTotals[$dateKey]['total']++;
                }
            }

            $effectivePresent = $pCount + ($lCount * 0.5);
            $attendancePercentage = $markedDays > 0 ? round(($effectivePresent / $markedDays) * 100, 1) : 0;

            return [
                'id'                    => $student->id,
                'registration_no'       => $student->registration_no,
                'student_name'          => $student->student_name,
                'father_name'           => $student->father_name,
                'b_form_no'             => $student->b_form_no,
                'class'                 => $student->class,
                'section'               => $student->section,
                'gender'                => $student->gender,
                'mobile_no'             => $student->mobile_no,
                'photo_url'             => $student->photo_path ? asset('storage/' . $student->photo_path) : null,
                'days'                  => $records,
                'present_count'         => $pCount,
                'absent_count'          => $aCount,
                'late_count'            => $lCount,
                'leave_count'           => $lvCount,
                'marked_days'           => $markedDays,
                'attendance_percentage' => $attendancePercentage,
            ];
        });

        $sectionAvgPercentage = $totalStudents > 0 && $studentRows->isNotEmpty()
            ? round($studentRows->avg('attendance_percentage'), 1)
            : 0;

        return response()->json([
            'session'         => $session,
            'class'           => $class,
            'section'         => $section,
            'month'           => $startOfMonth->format('Y-m'),
            'month_name'      => $startOfMonth->format('F Y'),
            'days_in_month'   => $daysInMonth,
            'days'            => $days,
            'working_days'    => $workingDaysCount,
            'summary'         => [
                'total_students'           => $totalStudents,
                'avg_attendance_rate'      => $sectionAvgPercentage,
                'total_present_instances'  => $totalPresentOverall,
                'total_absent_instances'   => $totalAbsentOverall,
                'total_late_instances'     => $totalLateOverall,
                'total_leave_instances'    => $totalLeaveOverall,
            ],
            'daily_totals'    => $dailyTotals,
            'students'        => $studentRows,
        ]);
    }
}
