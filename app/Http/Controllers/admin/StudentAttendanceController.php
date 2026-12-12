<?php

namespace App\Http\Controllers\admin;

use App\Exports\AttendanceExport;
use Illuminate\Http\Request;
use App\Models\StudentAttendance;
use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\Event;
use App\Models\EventSchedule;
use App\Models\Student;
use App\Models\StudentEventRegistration;
use App\Services\StudentNotificationService;
use App\Traits\ResolvesEventSchedule;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class StudentAttendanceController extends Controller
{
    use ResolvesEventSchedule;

    public function index(Request $request)
    {
        $adminId = Auth::guard('admin')->id();
        $query = Event::with('get_club')
            ->where([
                'publish' => 1,
                'is_active' => 'y'
            ]);

        if (empty(session()->get('super_admin'))) {
            $query->where('created_by', $adminId);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('contact_email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('club_id')) {
            $query->where('club_id', $request->club_id);
        }

        $this->data['events'] = $query->paginate(10)->appends($request->query());
        $this->data['clubs'] = Club::orderBy('name')->get();
        return view('admin.student_attendance_index')->with($this->data);
    }

    public function attendanceEntry(Request $request)
    {
        $eventId = $request->event_id;

        $event = Event::findOrFail($eventId);
        $this->data['event'] = $event;
        $this->data['registeredStudents'] = collect();
        $this->data['attendance_entry'] = collect();

        if ($event->is_first_year === 'y') {
            // First-year events have no programme/section/batch/semester to filter
            // by (their schedule is common to all first-years) — show everyone
            // registered for the event directly, no search step needed.
            $this->data['attendance_entry'] = StudentAttendance::where('event_id', $eventId)->get();

            $this->data['registeredStudents'] =
                StudentEventRegistration::with('student.get_department', 'student.get_programme')
                ->where('event_id', $eventId)
                ->get();
        } else {
            $this->data['get_schedule_event'] = EventSchedule::with('programme')
                ->where('event_id', $eventId)
                ->distinct('programme_id')
                ->get(['programme_id', 'event_id']);

            if ($request->filled('programme_id') && $request->filled('event_date')) {
                $schedule = $this->resolveSchedule(
                    $eventId,
                    $request->programme_id,
                    $request->event_date,
                    $request->section,
                    $request->batch,
                    $request->semester
                );

                if (!empty($schedule)) {
                    $this->data['attendance_entry'] = $this->onlyScheduleStudents(
                        StudentAttendance::where('event_id', $eventId)
                            ->where('event_schedule_id', $schedule->id),
                        $schedule
                    )->get();

                    $this->data['registeredStudents'] = $this->onlyScheduleStudents(
                        StudentEventRegistration::with('student.get_department', 'student.get_programme')
                            ->where('event_id', $eventId)
                            ->where('event_schedule_id', $schedule->id),
                        $schedule
                    )->get();
                }
            }
        }
        return view('admin.student_attendance_entry')->with($this->data);
    }

    public function download(Request $request)
    {
        $event_id = Event::where('id', $request->event_id)->first();
        $fileName = $event_id->title . '_' . 'student_attendance_' . date('Y-m-d') . '.xlsx';
        return Excel::download(new AttendanceExport($event_id->id), $fileName);
    }

    public function markAttendance(Request $request)
    {
        $request->validate([
            'event_id'   => 'required|exists:events,id',
            'attendance' => 'required|array'
        ]);
        DB::beginTransaction();
        try {
            $event = Event::findOrFail($request->event_id);

            // Non-first-year events are marked against a single schedule resolved
            // from the page's programme/section/batch/semester filter. First-year
            // events have no such filter — each student row already carries its
            // own schedule_id (the common schedule they registered under).
            $defaultSchedule = null;
            if ($event->is_first_year !== 'y') {
                $defaultSchedule = $this->resolveSchedule(
                    $request->event_id,
                    $request->programme_id,
                    $request->event_date,
                    $request->section,
                    $request->batch,
                    $request->semester
                );

                if (empty($defaultSchedule)) {
                    throw new Exception('Schedule not found');
                }
            }

            foreach ($request->attendance as $studentId => $data) {
                $scheduleId = $data['schedule_id'] ?? $defaultSchedule?->id;

                if (empty($scheduleId)) {
                    throw new Exception("Schedule missing for student ID: {$studentId}");
                }

                $attendance = StudentAttendance::firstOrNew([
                    'event_id' => $request->event_id,
                    'student_id' => $studentId,
                    'event_schedule_id' => $scheduleId
                ]);

                if ($data['entry'] == 1) {
                    if (!$attendance->entry_time) {
                        $attendance->entry_time = now();
                    }
                } else {
                    $attendance->entry_time = null;
                }

                if ($data['exit'] == 1) {
                    if (!$attendance->exit_time) {
                        $attendance->exit_time = now();
                    }
                } else {
                    $attendance->exit_time = null;
                }

                $attendanceChanged = $attendance->isDirty(['entry_time', 'exit_time']);
                $attendance->save();

                if ($attendanceChanged) {
                    $student = Student::find($studentId);
                    if ($student) {
                        app(StudentNotificationService::class)->notify('attendance_marked', ['student' => $student, 'event' => $event]);
                    }
                }

                StudentEventRegistration::where([
                    'event_id' => $request->event_id,
                    'student_id' => $studentId,
                    'event_schedule_id' => $scheduleId
                ])->update([
                    'status' => ($attendance->entry_time && $attendance->exit_time) ? 3 : 2
                ]);
            }
            DB::commit();
            return back()->with('success', 'Attendance saved successfully');
        } catch (\Throwable $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }
}
