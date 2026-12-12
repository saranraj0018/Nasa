<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\CreditPoint;
use App\Models\Event;
use App\Models\Notification;
use App\Models\StudentEventRegistration;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StudentHomeController extends Controller
{
    public function index()
    {
        $now = Carbon::now();
        $student = auth('student-api')->user();
        $totalEvents = Event::where([
            'publish' => 1,
            'is_active' => 'y'
        ])->count();
        $registeredCount = StudentEventRegistration::where('student_id', $student->id)
            ->count();
        $completedCount = StudentEventRegistration::where('student_id', $student->id)
            ->where('status', 3)
            ->count();
        $certificateEarned = StudentEventRegistration::where('student_id', $student->id)
            ->whereNotNull('grade')
            ->count();
        $today = Carbon::today()->toDateString();
        $configCredit = CreditPoint::where('semester', $student->semester)->first();
        $studentRegistrations = StudentEventRegistration::where('student_id', $student->id)
            ->with('event')
            ->whereHas('event', fn($q) => $q->where('publish', 1)->where('is_active', 'y'))
            ->get();
        $paidRegisteredDates = StudentEventRegistration::where('student_id', $student->id)
                ->where('student_event_registrations.status', '!=', '4') // cancelled ones don't block the date
            ->whereHas('event', function ($q) {
                $q->where('event_type', 'paid');
            })
            ->join('event_schedules', 'student_event_registrations.event_schedule_id', '=', 'event_schedules.id')
            ->pluck('event_schedules.event_date')
            ->filter()
            ->map(fn($date) => \Carbon\Carbon::parse($date)->toDateString())
            ->unique()
            ->values()
            ->toArray();
        $upcomingEvents = Event::whereHas('get_dep_events', function ($q) use ($student) {
            $q->matchesStudent($student)
                ->where('event_date', '>=', Carbon::now()->toDateString());
        })
            ->with(['get_dep_events' => function ($q) use ($student) {
                $q->matchesStudent($student)
                    ->where('event_date', '>=', Carbon::now()->toDateString())
                    ->orderBy('event_date', 'asc');
            }, 'get_dep_events.registrations'])
            ->where([
                'publish'   => 1,
                'is_active' => 'y',
            ])
            ->get();

        $upcomingEventData = [];

        foreach ($upcomingEvents as $event) {

            foreach ($event->get_dep_events as $dept) {

                $eventDate = Carbon::parse($dept->event_date)->toDateString();

                $registeredCount = $dept->registeredSeatsFor($student);
                $availableSeats = max(0, $dept->seat_count - $registeredCount);

                if ($dept->is_reserve_date == 'y') {

                    $start_time = $event->reserve_start_time;
                    $end_time   = $event->reserve_end_time;
                } else {

                    $start_time = $event->start_time;
                    $end_time   = $event->end_time;
                }

                $deadline = Carbon::parse($event->end_registration);

                // Ignore cancelled registrations (status 4); note if the student is
                // registered for THIS date, so they see "already registered", not a cooldown.
                $myRegistrations = $event->registrations
                    ->where('student_id', $student->id)
                    ->where('event_id', $dept->event_id)
                    ->where('status', '!=', '4');
                $registeredForThisDate = $myRegistrations->firstWhere('event_schedule_id', $dept->id);
                $lastRegistration = $myRegistrations->sortByDesc('registered_at')->first();

                $cooldownActive = false;
                $permanentBlock = false;
                $nextAllowedDate = null;

                if ($lastRegistration) {

                    if (empty($event->duration_months) || $event->duration_months == 0) {

                        $permanentBlock = true;
                    }

                    if (!$permanentBlock && $event->duration_months) {

                        $nextAllowedDate = Carbon::parse($lastRegistration->registered_at)
                            ->addMonths($event->duration_months);

                        if ($now->lt($nextAllowedDate)) {
                            $cooldownActive = true;
                        }
                    }
                }
                $eventDate = \Carbon\Carbon::parse($dept->event_date)->toDateString();
                $paidEventConflict = in_array($eventDate, $paidRegisteredDates);
                if ($registeredForThisDate) {
                    $permanentBlock = true;
                    $cooldownActive = false;
                }
                $canRegister =
                    !$permanentBlock &&
                    !$cooldownActive &&
                    $availableSeats > 0 &&
                    !$deadline->endOfDay()->isPast() &&
                    !$paidEventConflict;
                $text = '';
                $eventRegister = true;
                if ($permanentBlock) {
                    $eventRegister = false;
                    $text = 'You have already registered for this event and cannot register again.';
                } elseif ($cooldownActive) {
                    $eventRegister = false;
                    $text = 'You can register again after ' . $nextAllowedDate->format('F j, Y');
                } elseif ($availableSeats <= 0) {
                    $text = 'No available seats for this event.';
                } elseif ($deadline->endOfDay()->isPast()) {
                    $text = 'Registration deadline has passed.';
                } elseif ($paidEventConflict) {
                    $text = 'You have already registered for a paid event on this date.';
                }

                $upcomingEventData[] = [
                    'event_id'          => $event->id,
                    'schedule_id'       => $dept->id,
                    'event_image'       => $event->banner_image ? asset('storage/' . $event->banner_image) : null,
                    'event_name'        => $event->title,
                    'event_description' => $event->description,
                    'event_start_time'  => $start_time ? Carbon::parse($start_time)->format('g:i A') : null,
                    'event_end_time'    => $end_time ? Carbon::parse($end_time)->format('g:i A') : null,
                    'available_seats'       => $availableSeats,
                    'event_location'    => $event->location,
                    'event_date'        => Carbon::parse($dept->event_date)->format('F j, Y'),
                    'event_premium'     => $event->event_type == 'paid' ? 'paid' : 'free',
                    'event_register'    => $eventRegister,
                    'student_name'      => $student->name,
                    'student_id'        => $student->id,
                    'student_email'     => $student->email,
                    'student_number'    => $student->mobile_number,
                    'message'           => $text,
                    'end_registration'  => $event->end_registration,
                    'event_amount'      => $event->price
                ];
            }
        }


        $ongoingEvents = Event::whereHas('get_dep_events', function ($q) use ($student) {
            $q->matchesStudent($student)
                ->where('event_date', Carbon::now()->toDateString());
        })
            ->with(['get_dep_events' => function ($q) use ($student) {
                $q->matchesStudent($student)
                    ->where('event_date', Carbon::now()->toDateString());
            }, 'get_dep_events.registrations'])
            ->where([
                'publish' => 1,
                'is_active' => 'y'
            ])
            ->get();

        // Build ongoing event data
        $eventData = [];

        foreach ($ongoingEvents as $event) {
            foreach ($event->get_dep_events as $dept) {

                $eventDate = Carbon::parse($dept->event_date)->toDateString();

                $registeredCount = $dept->registeredSeatsFor($student);
                $availableSeats  = max(0, $dept->seat_count - $registeredCount);

                // Time
                if ($dept->is_reserve_date == 'y') {
                    $start_time = $event->reserve_start_time;
                    $end_time   = $event->reserve_end_time;
                } else {
                    $start_time = $event->start_time;
                    $end_time   = $event->end_time;
                }

                // Registration eligibility
                $deadline         = Carbon::parse($event->end_registration);
                // Ignore cancelled registrations (status 4); note if the student is
                // registered for THIS date, so they see "already registered", not a cooldown.
                $myRegistrations = $event->registrations
                    ->where('student_id', $student->id)
                    ->where('event_id', $dept->event_id)
                    ->where('status', '!=', '4');
                $registeredForThisDate = $myRegistrations->firstWhere('event_schedule_id', $dept->id);
                $lastRegistration = $myRegistrations->sortByDesc('registered_at')->first();

                $cooldownActive  = false;
                $permanentBlock  = false;
                $nextAllowedDate = null;

                if ($lastRegistration) {
                    if (empty($event->duration_months) || $event->duration_months == 0) {
                        $permanentBlock = true;
                    }
                    if (!$permanentBlock && $event->duration_months) {
                        $nextAllowedDate = Carbon::parse($lastRegistration->registered_at)
                            ->addMonths($event->duration_months);
                        if ($now->lt($nextAllowedDate)) {
                            $cooldownActive = true;
                        }
                    }
                }
                $eventDate = \Carbon\Carbon::parse($dept->event_date)->toDateString();
                $paidEventConflict = in_array($eventDate, $paidRegisteredDates);
                if ($registeredForThisDate) {
                    $permanentBlock = true;
                    $cooldownActive = false;
                }
                $canRegister =
                    !$permanentBlock &&
                    !$cooldownActive &&
                    $availableSeats > 0 &&
                    !$deadline->endOfDay()->isPast() &&
                    !$paidEventConflict;
                $text = '';
                $eventRegister = true;
                if ($permanentBlock) {
                    $eventRegister = false;
                    $text = 'You have already registered for this event and cannot register again.';
                } elseif ($cooldownActive) {
                    $eventRegister = false;
                    $text = 'You can register again after ' . $nextAllowedDate->format('F j, Y');
                } elseif ($availableSeats <= 0) {
                    $text = 'No available seats for this event.';
                } elseif ($deadline->endOfDay()->isPast()) {
                    $text = 'Registration deadline has passed.';
                } elseif ($paidEventConflict) {
                    $text = 'You have already registered for a paid event on this date.';
                }
                $eventData[] = [
                    'event_id'          => $event->id,
                    'schedule_id'          => $dept->id,
                    'event_image'       => $event->banner_image ? asset('storage/' . $event->banner_image) : null,
                    'event_name'        => $event->title,
                    'event_description' => $event->description ?? null,
                    'event_start_time'  => $start_time ? Carbon::parse($start_time)->format('g:i A') : null,
                    'event_end_time'    => $end_time ? Carbon::parse($end_time)->format('g:i A') : null,
                    'available_seats'       => $availableSeats,
                    'event_location'    => $event->location,
                    'event_date'        => Carbon::parse($dept->event_date)->format('F j, Y'),
                    'event_premium'     => $event->event_type === 'paid' ? 'paid' : 'free',
                    'event_register'    => $eventRegister,
                    'student_name'      => $student->name,
                    'student_id'        => $student->id,
                    'student_email'     => $student->email,
                    'student_number'    => $student->mobile_number ?? null,
                    'message'           => $text,
                    'end_registration'  => $event->end_registration,
                    'event_amount'      => $event->price
                ];
            }
        }
        $registeredEvents = StudentEventRegistration::with([
            'event',
            'get_event_schedule'
        ])
            ->where('student_id', $student->id)
            ->whereHas('event', function ($query) {
                $query->where('publish', 1)
                    ->where('is_active', 'y');
            })
            ->get()
            ->map(function ($registration) use ($student) {
                $event = $registration->event;
                $schedule = $registration->get_event_schedule;

                if (!$event || !$schedule) {
                    return null;
                }

                $registeredSeats = $this->registeredSeatsForSchedule($schedule, $student);
                $availableSeats = max(0, $schedule->seat_count - $registeredSeats);
                [$startTime, $endTime] = $this->eventTimesForSchedule($event, $schedule);

                return [
                    'event_id' => $event->id,
                    'schedule_id' => $schedule->id,
                    'registration_id' => $registration->id,
                    'event_image' => $event->banner_image
                        ? asset('storage/' . $event->banner_image)
                        : null,
                    'event_name' => $event->title ?? '',
                    'event_start_time' => $startTime ? Carbon::parse($startTime)->format('h:i A') : null,
                    'event_end_time' => $endTime ? Carbon::parse($endTime)->format('h:i A') : null,
                    'event_location' => $event->location,
                    'event_date' => Carbon::parse($schedule->event_date)->format('F d, Y'),

                    'total_seats' => $schedule->seat_count,
                    'registered_seats' => $registeredSeats,
                    'available_seats' => $availableSeats,

                    'event_premium' => $event->event_type == 'paid' ? 'paid' : 'free',
                    'event_amount' => $event->price,
                    'event_register' => false,
                    'registration_status' => $registration->status,
                    'grade' => $registration->grade,
                    'registered_at' => $registration->registered_at
                        ? Carbon::parse($registration->registered_at)->format('Y-m-d H:i:s')
                        : null,

                    'student_name' => $student->name,
                    'student_id' => $student->id,
                    'student_email' => $student->email,
                    'student_number' => $student->mobile_number,
                ];
            })
            ->filter()
            ->values();
        // Same numbers as the web dashboard: scheduled vs. graded credits.
        $credits = \App\Services\StudentCreditService::summary($student);
        $earned = $credits['earned'];
        $pending = $credits['pending'];
        $readStatus = Notification::where([
            'student_id' => $student->id,
            'role' => 2,
            'status' => 0
        ])->exists();
        $registered_count = StudentEventRegistration::with('event')
            ->whereHas('event', function ($query) {
                $query->where('publish', 1)
                    ->where('is_active', 'y');
            })->where('student_id', $student->id)->get();
        return response()->json([
            'status' => 200,
            'msg' => 'Home data fetched Successful',
            'user_image' => $student->profile_pic
                ? asset('storage/' . $student->profile_pic)
                : null,
            'user_name' => $student->name,
            'notification' => $readStatus,
            'total_events' => $totalEvents,
            'register_events' => count($registered_count),
            'completed' => $completedCount,
            'certification_earned' => $certificateEarned,
            'credit' => $credits['scheduled'],                 // total credits of scheduled events
            'required_credit' => $configCredit?->credit_points ?? 0, // semester requirement (Credit Point Assign)
            'earned' => $earned,
            'pending' => $pending,
            'data' => [
                'upcoming_event' =>  $upcomingEventData,
                'ongoing_event' => $eventData,
                'registered_event' => $registeredEvents,
            ]
        ]);
    }

    private function applyStudentScheduleFilter($q, $student, $isFirstYearStudent)
    {
        $q->where(function ($subQ) use ($student, $isFirstYearStudent) {
            $subQ->where(function ($normalQ) use ($student) {
                $normalQ->where('programme_id', $student->programme_id)
                    ->where('section', $student->section)
                    ->where('batch', $student->batch)
                    ->where('semester', $student->semester);
            });
            if ($isFirstYearStudent) {
                $subQ->orWhere(function ($firstYearQ) use ($student) {
                    $firstYearQ->whereNull('programme_id')
                        ->whereNull('section')
                        ->whereNull('semester')
                        ->where(function ($batchQ) use ($student) {
                            $batchQ->whereNull('batch')
                                ->orWhere('batch', $student->batch);
                        });
                });
            }
        });
    }

    private function registeredSeatsForSchedule($schedule, $student)
    {
        return $schedule->registeredSeatsFor($student);
    }

    private function isCommonFirstYearSchedule($schedule, $student)
    {
        return is_null($schedule->programme_id)
            && is_null($schedule->section)
            && is_null($schedule->semester)
            && (is_null($schedule->batch) || $schedule->batch == $student->batch);
    }

    private function eventTimesForSchedule($event, $schedule)
    {

        if ($schedule->is_reserve_date == 'y') {
            return [$event->reserve_start_time, $event->reserve_end_time];
        }

        return [$event->start_time, $event->end_time];
    }
}
