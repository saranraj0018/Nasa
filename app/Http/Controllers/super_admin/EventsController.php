<?php

namespace App\Http\Controllers\super_admin;

use App\Helpers\ActivityLog;
use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\CreditPoint;
use App\Models\Event;
use App\Models\EventSchedule;
use App\Models\Faculty;
use App\Models\Programme;
use App\Models\StudentEventRegistration;
use App\Models\Tasks;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EventsController extends Controller
{

    public function index(Request $request)
    {
        $from  = $request->from_date;
        $to    = $request->to_date;
        $programmeId  = $request->programme_id;
        $today = now()->toDateString();
        $baseQuery = EventSchedule::query()->with([
            'event',
            'programme',
            'registrations.student.get_department'
        ])
            ->whereHas('event', function ($query) {
                $query->where('publish', 1)
                    ->where('is_active', 'y');
            });
        if ($from && $to) {
            $baseQuery->whereBetween('event_date', [$from, $to]);
        } elseif ($from) {
            $baseQuery->whereDate('event_date', '>=', $from);
        } elseif ($to) {
            $baseQuery->whereDate('event_date', '<=', $to);
        }

        /*
    |--------------------------------------------------------------------------
    | Programme Filter (NEW)
    |--------------------------------------------------------------------------
    */
        if ($programmeId) {
            $baseQuery->where('programme_id', $programmeId);
        }

        $this->data['upcomingEvents'] = (clone $baseQuery)
            ->whereDate('event_date', '>', $today)
            ->orderBy('event_date')
            ->get();
        $this->data['ongoingEvents'] = (clone $baseQuery)
            ->whereDate('event_date', '=', $today)
            ->get();
        $this->data['completedEvents'] = (clone $baseQuery)
            ->whereDate('event_date', '<', $today)
            ->orderByDesc('event_date')
            ->paginate(10)
            ->appends($request->query());
        $this->data['completedEvents']->getCollection()->transform(function ($schedule) {
            $departments = $schedule->registrations
                ->pluck('student.get_department.name')
                ->filter()
                ->unique()
                ->values();
            $schedule->departments = $departments;
            return $schedule;
        });

        $this->data['registeredEvents'] = EventSchedule::select(
            'event_schedules.id',
            'event_schedules.event_id',
            'event_schedules.event_date',
            'event_schedules.programme_id',
            'event_schedules.section',
            DB::raw('COUNT(DISTINCT student_event_registrations.student_id) as total_students')
        )
            ->join(
                'student_event_registrations',
                'event_schedules.id',
                '=',
                'student_event_registrations.event_schedule_id'
            )
            ->when($from || $to, function ($query) use ($from, $to) {
                if ($from && $to) {
                    $query->whereBetween('event_schedules.event_date', [$from, $to]);
                } elseif ($from) {
                    $query->whereDate('event_schedules.event_date', '>=', $from);
                } elseif ($to) {
                    $query->whereDate('event_schedules.event_date', '<=', $to);
                }
            })
            ->when($programmeId, function ($query) use ($programmeId) {
                $query->where('event_schedules.programme_id', $programmeId);
            })
            ->groupBy(
                'event_schedules.id',
                'event_schedules.event_id',
                'event_schedules.event_date',
                'event_schedules.programme_id',
                'event_schedules.section',
            )
            ->with('event', 'programme')
            ->whereHas('event', function ($query) {
                $query->where('publish', 1)
                    ->where('is_active', 'y');
            })
            ->orderByDesc('event_schedules.event_date')
            ->paginate(10)
            ->appends($request->query());
        $this->data['programmes'] = Programme::get();
        return view('super_admin.event_index', $this->data);
    }

    public function createEvent(Request $request)
    {
        $this->data['faculty'] = Faculty::get();
        $this->data['club'] = Club::get();
        $this->data['programmes'] = Programme::get();
        if ($request->event_id) {
            $eventId = decrypt($request->event_id);
            $this->data['edit_event'] = Event::where('id', $eventId)->first();
            $this->data['edit_faculty'] = Faculty::where('id', $this->data['edit_event']->faculty_id)->first();
        } else {
            $this->data['edit_event'] = null;
        }
        if ($request->ajax()) {
            if ($request->get_programme_officer) {
                $get_faculty = Club::with('get_faculty')->where('id', $request->clubId)->first();
                return response()->json([
                    'success' => true,
                    'faculty' => $get_faculty
                ]);
            }
        }
        return view('super_admin.create_event')->with($this->data);
    }

    public function eventlist(Request $request)
    {
        $adminId = Auth::guard('admin')->id();
        if (!empty(session()->get('super_admin'))) {
            $query = Event::with('get_faculty', 'schedules', 'get_task', 'schedules.registrations');
        } else {
            $query = Event::with('get_faculty', 'schedules', 'get_task', 'schedules.registrations')
                ->where('created_by', $adminId);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'LIKE', "%{$search}%")
                    ->orWhere('description', 'LIKE', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->status);
        }

        if ($request->filled('programme_officer')) {
            $query->where('faculty_id', $request->programme_officer);
        }
        $this->data['events'] = $query
            ->orderBy('id', 'desc')
            ->paginate(25)
            ->withQueryString();
        $this->data['programme_officer'] = Faculty::get();
        $this->data['tasks'] = Tasks::with('get_admin', 'get_task_images', 'get_event')->where('admin_id', $adminId)->get();
        return view('super_admin.event_list')->with($this->data);
    }

    public function saveEvent(Request $request)
    {
        try {
            $rules = [
                'event_title'   => 'required',
                'club_id'   => 'required',
                'programme_officer'   => 'required',
                'description'   => 'required',
                'start_time'   => 'required',
                'end_time'   => 'required',
                'location'   => 'required',
                'session'   => 'required',
                'eligibility'   => 'required',
                'registration_deadline'   => 'required',
                'contact_person'   => 'required',
                'contact_email'   => 'required',
                'event_type'   => 'required',
                'duration_months' => 'required',
                'departments' => 'required|array|min:1',
                'departments.*.scope' => 'required|in:all,specific',
                // Programme/Section/Semester are only mandatory for a "Specific Department"
                // row. Left blank together, a row means "All Departments" (a common/first-year
                // schedule) — see EventSchedule::isCommonFirstYearSchedule().
                'departments.*.programme_id' => Rule::forEach(function ($value, $attribute) use ($request) {
                    $index = explode('.', $attribute)[1];
                    $isSpecific = $request->input("departments.$index.scope") === 'specific';
                    return [$isSpecific ? 'required' : 'nullable', 'exists:programmes,id'];
                }),
                'departments.*.section' => Rule::forEach(function ($value, $attribute) use ($request) {
                    $index = explode('.', $attribute)[1];
                    $isSpecific = $request->input("departments.$index.scope") === 'specific';
                    return [$isSpecific ? 'required' : 'nullable', 'in:a,b,c,d,e,f,r'];
                }),
                'departments.*.event_date' => 'required|date_format:d/m/Y',
                'departments.*.is_reserve_date' => 'nullable|in:y,n',
                'departments.*.seat_count' => 'required|integer|min:1',
                'departments.*.batch' => [
                    'nullable',
                    'regex:/^\d{4}-\d{4}$/'
                ],
                'departments.*.semester' => Rule::forEach(function ($value, $attribute) use ($request) {
                    $index = explode('.', $attribute)[1];
                    $isSpecific = $request->input("departments.$index.scope") === 'specific';
                    return [$isSpecific ? 'required' : 'nullable', 'in:1,2,3,4,5,6,7,8'];
                }),
                'departments.*.credit_points' => 'nullable|numeric|min:0|max:4',
            ];

            if ($request['event_type'] == 'paid') {
                $rules['price'] = 'required';
            }

            if (empty($request['event_id']) && !$request->has('old_banner')) {
                $rules['banner_image'] = 'required|image|mimes:jpg,jpeg,png,webp|max:2048';
            } else if ($request->hasFile('banner_image')) {
                $rules['banner_image'] = 'image|mimes:jpg,jpeg,png,webp|max:2048';
            }

            $request->validate($rules);

            // Reject two schedule rows that target the same Programme + Section +
            // Batch + Semester + Reserve-Date setting on the same Event Date. Rows
            // for the same group on different dates are legitimate.
            $seenScheduleKeys = [];
            foreach ($request->departments as $schedule) {
                $isSpecific = ($schedule['scope'] ?? null) === 'specific';
                $isReserveDate = $schedule['is_reserve_date'] ?? 'n';
                $eventDate = trim($schedule['event_date'] ?? '');
                $key = $isSpecific
                    ? implode('|', [
                        'specific',
                        $schedule['programme_id'] ?? '',
                        $schedule['section'] ?? '',
                        $schedule['batch'] ?? '',
                        $schedule['semester'] ?? '',
                        $isReserveDate,
                        $eventDate,
                    ])
                    : implode('|', ['all', $isReserveDate, $eventDate]);

                if (isset($seenScheduleKeys[$key])) {
                    throw new Exception('Duplicate department schedule: two rows have the same Programme, Section, Batch, Semester, Reserve-Date setting and Event Date.');
                }
                $seenScheduleKeys[$key] = true;
            }

            // A semester's credits are capped (Credit Point Assign). Block rows that
            // would give a programme/section/batch more credit than the semester needs.
            $this->assertSemesterCreditLimit($request->departments, $request['event_id'] ?? null);
            $this->assertRegisteredSchedulesKeepClass($request->departments, $request['event_id'] ?? null);

            $isNewEvent = empty($request['event_id']);
            if (!$isNewEvent) {
                $event = Event::find($request['event_id']);
                $message = 'Event Updated successfully';
            } else {
                $event = new Event();
                $adminId = Auth::guard('admin')->id();
                $event->created_by =  $adminId ?? '';
                $message = 'Event saved successfully';
            }

            if (!empty($request['task_id'])) {
                $taskId = decrypt($request['task_id']);
            } else {
                $taskId = null;
            }

            if ($request->hasFile('banner_image')) {
                $file = $request->file('banner_image');
                $img_name = time() . '_' . $file->getClientOriginalName();
                $file->storeAs('event_banner', $img_name, 'public');
                $event->banner_image = 'event_banner/' . $img_name;
            } elseif ($request->has('old_banner')) {
                $event->banner_image = $request->old_banner;
            }

            $event->club_id  = $request['club_id'];
            $event->task_id = $taskId;
            $event->price = $request['price'] ?? 0;
            $event->faculty_id = $request['programme_officer'] ?? '';
            $event->title  = $request['event_title'] ?? '';
            $event->description = $request['description'] ?? '';
            $event->start_time  = $request['start_time'] ?? '';
            $event->end_time = $request['end_time']  ?? '';
            $event->reserve_start_time  = $request['reserve_start_time'] ?? null;
            $event->reserve_end_time = $request['reserve_end_time']  ?? null;
            $event->event_type = $request['event_type'] ?? '';
            $event->location  = $request['location'] ?? '';
            $event->session = $request['session']  ?? '';
            $event->eligibility_criteria = $request['eligibility']  ?? '';
            $event->end_registration = Carbon::createFromFormat('d/m/Y', $request['registration_deadline'])
                ->format('Y/m/d');
            $event->contact_person = $request['contact_person']  ?? '';
            $event->contact_email = $request['contact_email']  ?? '';
            $event->duration_months = $request['duration_months'];
            $event->is_technical_event = $request['is_technical_event'] ?? '';
            // "First year" is derived, not admin-set: any "All Departments" row
            // means a common first-year schedule (see EventSchedule::isCommonFirstYearSchedule()),
            // so the event as a whole is treated as a first-year event.
            $isFirstYearEvent = collect($request->departments)
                ->contains(fn($schedule) => ($schedule['scope'] ?? null) === 'all');
            $event->is_first_year = $isFirstYearEvent ? 'y' : 'n';
            $event->is_active = $request['is_active'] ?? 'y';
            $event->save();

            $submittedScheduleIds = collect($request->departments)
                ->pluck('schedule_id')
                ->filter()
                ->values();

            EventSchedule::where('event_id', $event->id)
                ->whereNotIn('id', $submittedScheduleIds)
                ->delete();

            foreach ($request->departments as $schedule) {
                $isSpecific = ($schedule['scope'] ?? null) === 'specific';
                $data = [
                    'event_id'        => $event->id,
                    // Force null for "All Departments" rows even if a stray value was
                    // submitted, so the common/first-year schedule matching in
                    // EventSchedule::isCommonFirstYearSchedule() stays reliable.
                    'programme_id'    => $isSpecific ? $schedule['programme_id'] : null,
                    'section'         => $isSpecific ? $schedule['section'] : null,
                    'event_date'      => Carbon::createFromFormat('d/m/Y', $schedule['event_date'])->format('Y-m-d'),
                    'is_reserve_date' => $schedule['is_reserve_date'] ?? 'n',
                    'seat_count'      => $schedule['seat_count'],
                    'batch'           => ($isSpecific && !empty($schedule['batch'])) ? $schedule['batch'] : null,
                    'semester'        => $isSpecific ? $schedule['semester'] : null,
                    'credit_points'   => is_numeric($schedule['credit_points'] ?? null) ? $schedule['credit_points'] : 0,
                ];

                if (!empty($schedule['schedule_id'])) {
                    EventSchedule::where('id', $schedule['schedule_id'])
                        ->where('event_id', $event->id)
                        ->update($data);
                } else {
                    EventSchedule::create($data);
                }
            }

            if ($event && !empty($taskId)) {
                $get_task = Tasks::where('id', $taskId)->first();
                if ($get_task) {
                    ActivityLog::add($get_task->title . ' - Task Completed', auth('admin')->user());
                    $update = Tasks::where('id', $taskId)->update([
                        'status' => 'completed'
                    ]);
                }
            }

            if (!empty($request['event_id'])) {
                ActivityLog::add($event->title . ' - Event Updated', auth('admin')->user());
            } else {
                ActivityLog::add($event->title . ' - New Event Created', auth('admin')->user());

            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'event' => $event,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Throws when a "specific" schedule row with credits would push its group
     * (programme + section + semester + batch) past the semester's required credits.
     *
     * - Credits are counted once per event (several date rows of one event for the
     *   same group are alternatives, a student earns the credit once).
     * - Other active events are counted; the event being edited is excluded.
     * - A row without a batch targets every batch of that programme/section, so
     *   it is checked against the batch that already has the most credits.
     * - No limit applies when the semester has no Credit Point Assign entry.
     */
    /**
     * Students' registrations, attendance and grades are tied to a schedule row.
     * Re-pointing a row that already has registrations at a different class (or
     * deleting it) would move those students' history under the wrong class, so
     * block it before anything is saved; the admin should add a new row instead.
     */
    private function assertRegisteredSchedulesKeepClass(array $rows, $eventId = null): void
    {
        if (empty($eventId)) {
            return;
        }

        $existing = EventSchedule::where('event_id', $eventId)->get()->keyBy('id');
        $registeredIds = StudentEventRegistration::whereIn('event_schedule_id', $existing->keys())
            ->where('status', '!=', '4')
            ->distinct()
            ->pluck('event_schedule_id')
            ->flip();

        $submitted = collect($rows)->keyBy(fn ($row) => (string) ($row['schedule_id'] ?? ''));

        foreach ($existing as $id => $schedule) {
            if (!$registeredIds->has($id)) {
                continue;
            }

            $date = Carbon::parse($schedule->event_date)->format('d M Y');
            $row = $submitted->get((string) $id);

            if (!$row) {
                throw new Exception("The schedule dated {$date} already has student registrations, so it cannot be removed.");
            }

            $isSpecific = ($row['scope'] ?? null) === 'specific';
            $newProgramme = $isSpecific ? ($row['programme_id'] ?? null) : null;
            $newSection = $isSpecific ? ($row['section'] ?? null) : null;
            $newBatch = ($isSpecific && !empty($row['batch'])) ? $row['batch'] : null;
            $newSemester = $isSpecific ? ($row['semester'] ?? null) : null;

            $classChanged = (string) $schedule->programme_id !== (string) $newProgramme
                || strtolower((string) $schedule->section) !== strtolower((string) $newSection)
                || (string) $schedule->batch !== (string) $newBatch
                || (string) $schedule->semester !== (string) $newSemester;

            if ($classChanged) {
                throw new Exception(
                    "The schedule dated {$date} already has student registrations, so its programme, section,"
                    . ' batch or semester cannot be changed. Add a new schedule row for the other class instead.'
                );
            }
        }
    }

    private function assertSemesterCreditLimit(array $rows, $eventId = null): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $credit = is_numeric($row['credit_points'] ?? null) ? (float) $row['credit_points'] : 0;
            if (($row['scope'] ?? null) !== 'specific' || $credit <= 0) {
                continue;
            }
            $batch = !empty($row['batch']) ? $row['batch'] : null;
            $key = implode('|', [$row['programme_id'], $row['section'], $row['semester'], $batch]);
            $groups[$key] = [
                'programme_id' => $row['programme_id'],
                'section'      => $row['section'],
                'semester'     => (string) $row['semester'],
                'batch'        => $batch,
                'credit'       => max($groups[$key]['credit'] ?? 0, $credit),
            ];
        }
        if (empty($groups)) {
            return;
        }

        $required = CreditPoint::whereIn('semester', array_unique(array_column($groups, 'semester')))
            ->pluck('credit_points', 'semester');
        $programmes = Programme::whereIn('id', array_unique(array_column($groups, 'programme_id')))->pluck('name', 'id');

        foreach ($groups as $group) {
            if (!isset($required[$group['semester']])) {
                continue;
            }
            $limit = (float) $required[$group['semester']];

            // Editing an existing event: only check when it raises the credit it already
            // gives this group, so old events can still be edited (or lowered).
            if ($eventId) {
                $current = (float) EventSchedule::where('event_id', $eventId)
                    ->where('programme_id', $group['programme_id'])
                    ->where('section', $group['section'])
                    ->where('semester', $group['semester'])
                    ->where(fn ($q) => $group['batch'] ? $q->where('batch', $group['batch']) : $q->whereNull('batch'))
                    ->max('credit_points');
                if ($group['credit'] <= $current) {
                    continue;
                }
            }

            // Per-event credit already given to this programme/section/semester by other active events.
            $existing = EventSchedule::query()
                ->join('events', 'events.id', '=', 'event_schedules.event_id')
                ->where('events.is_active', 'y')
                ->when($eventId, fn ($q) => $q->where('event_schedules.event_id', '!=', $eventId))
                ->where('event_schedules.programme_id', $group['programme_id'])
                ->where('event_schedules.section', $group['section'])
                ->where('event_schedules.semester', $group['semester'])
                ->where('event_schedules.credit_points', '>', 0)
                ->when($group['batch'], fn ($q) => $q->where(fn ($w) => $w
                    ->where('event_schedules.batch', $group['batch'])
                    ->orWhereNull('event_schedules.batch')))
                ->selectRaw('event_schedules.event_id, event_schedules.batch, MAX(event_schedules.credit_points) AS credit')
                ->groupBy('event_schedules.event_id', 'event_schedules.batch')
                ->get();

            $allBatches = $existing->whereNull('batch')->sum('credit');
            $perBatch = $existing->whereNotNull('batch')->groupBy('batch')->map->sum('credit');
            $used = $allBatches + ($perBatch->max() ?? 0);
            $remaining = max($limit - $used, 0);

            if ($used + $group['credit'] > $limit) {
                $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
                $who = ($programmes[$group['programme_id']] ?? 'Programme') . ' - Section ' . strtoupper($group['section'])
                    . ($group['batch'] ? ' (Batch ' . $group['batch'] . ')' : '');
                throw new Exception($remaining > 0
                    ? "Semester {$group['semester']} needs only {$fmt($limit)} credit(s) for {$who}; other events already give {$fmt($used)}, so this event can give at most {$fmt($remaining)}. Lower the credit points or leave them empty."
                    : "Semester {$group['semester']} credits are already closed for {$who}: required {$fmt($limit)}, other events already give {$fmt($used)}. Leave the credit points empty (or 0) for this event.");
            }
        }
    }

    public function destroy($id)
    {
        $event = Event::with('schedules.registrations')->findOrFail($id);
        foreach ($event->schedules as $schedule) {
            if ($schedule->registrations->isNotEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete. Students already registered.'
                ]);
            }
        }
        $delete_schedule = EventSchedule::where('event_id', $id)->delete();
        $event->delete();
        return response()->json([
            'success' => true,
            'message' => 'Event deleted successfully'
        ]);
    }

    public function publishEvent(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id'
        ]);

        $event = Event::findOrFail($request->event_id);
        $wasPublished = (bool) $event->publish;

        $event->publish = 1;
        $event->save();

        if (!$wasPublished) {
            $event->load('schedules');
            app(\App\Services\StudentNotificationService::class)->notify('event_published', ['event' => $event]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Event published successfully'
        ]);
    }

    public function togglePublish($id)
    {
        $event = Event::findOrFail($id);
        $wasPublished = (bool) $event->publish;
        $event->publish = $wasPublished ? 0 : 1;
        $event->save();

        if (!$wasPublished && $event->publish) {
            $event->load('schedules');
            app(\App\Services\StudentNotificationService::class)->notify('event_published', ['event' => $event]);
        }

        return response()->json([
            'success' => true,
            'publish' => $event->publish,
            'message' => $event->publish ? 'Event published successfully' : 'Event unpublished successfully'
        ]);
    }

    public function toggleStatus($id)
    {
        $event = Event::findOrFail($id);
        $event->is_active = $event->is_active === 'y' ? 'n' : 'y';
        $event->save();

        return response()->json([
            'success'   => true,
            'is_active' => $event->is_active,
            'message'   => $event->is_active === 'y' ? 'Event activated successfully' : 'Event deactivated successfully'
        ]);
    }
}
