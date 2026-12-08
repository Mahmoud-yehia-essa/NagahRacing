<?php

namespace App\Services;

use App\Models\AppVersion;
use App\Models\NotificationForApp;
use App\Models\SessionSpeedLog;
use App\Models\TrainingSession;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class StaleSessionCloserService
{
    /**
     * Automatically close abandoned/stale sessions (e.g. worker phone battery died or OS killed app)
     * whose last activity is older than the configured timeout threshold.
     *
     * Runs safely on a 15-minute cache throttle when invoked from API traffic, or unconditionally
     * when invoked by the Laravel scheduler (`sessions:auto-close-stale`).
     */
    public function closeStaleSessions(bool $force = false): int
    {
        $throttleKey = 'stale_sessions_auto_close_last_run';
        if (!$force && Cache::has($throttleKey)) {
            return 0;
        }
        Cache::put($throttleKey, now()->timestamp, 900); // 15 minutes

        $safety = AppVersion::getTrainingSafetySettings();
        $timeoutHours = (int)($safety['stale_session_timeout_hours'] ?? 6);
        $cutoff = now()->subHours($timeoutHours);

        $candidates = TrainingSession::with('worker.owner')
            ->whereIn('round_status', ['working', 'pending', 'stop'])
            ->where('updated_at', '<', $cutoff)
            ->get();

        if ($candidates->isEmpty()) {
            return 0;
        }

        $closedCount = 0;
        foreach ($candidates as $session) {
            try {
                $latestLog = SessionSpeedLog::where('training_session_id', $session->id)
                    ->orderBy('id', 'desc')
                    ->first(['id', 'latitude', 'longitude', 'created_at', 'updated_at']);

                $lastActivity = $session->updated_at ? Carbon::parse($session->updated_at) : now();
                if ($latestLog && $latestLog->updated_at) {
                    $logUpdated = Carbon::parse($latestLog->updated_at);
                    if ($logUpdated->greaterThan($lastActivity)) {
                        $lastActivity = $logUpdated;
                    }
                }

                // If a recent log exists after cutoff, skip closing
                if ($lastActivity->greaterThanOrEqualTo($cutoff)) {
                    continue;
                }

                $updatePayload = [
                    'round_status'     => 'end',
                    'speed'            => 0.00,
                    'session_ended_at' => $lastActivity,
                ];
                if ($latestLog && $latestLog->latitude && $latestLog->longitude) {
                    $updatePayload['latitude'] = $latestLog->latitude;
                    $updatePayload['longitude'] = $latestLog->longitude;
                }

                $session->update($updatePayload);
                Cache::forget("session_compact_route_v5_{$session->id}");
                $closedCount++;

                try {
                    broadcast(new \App\Events\LocationUpdated($latestLog, null, $session));
                    broadcast(new \App\Events\TrainingSessionEnded($session));
                } catch (\Throwable $e) {
                    // Non-fatal if Reverb is offline
                }

                $worker = $session->worker;
                $owner = $worker ? $worker->owner : null;
                if ($owner) {
                    try {
                        Carbon::setLocale('ar');
                        $workerName = $worker->full_name ?? 'العامل';
                        $dist = number_format((float)($session->round_distance_km ?? 0.0), 2);
                        $duration = $session->round_time ?? '00:00:00';
                        $notifTitle = 'إغلاق جلسة تدريب تلقائياً 🏁';
                        $notifBody = "تم إغلاق جلسة العامل {$workerName} تلقائياً لانقطاع الاتصال لمدة تتجاوز {$timeoutHours} ساعات (المدة: {$duration}، المسافة: {$dist} كم).";

                        NotificationForApp::create([
                            'user_id'    => $owner->id,
                            'title'      => $notifTitle,
                            'des'        => $notifBody,
                            'date'       => now()->format('Y-m-d'),
                            'user_view'  => 'no',
                            'created_at' => now(),
                        ]);

                        $deviceToken = $owner->token ?: ($owner->firebase_token ?? null);
                        if (!empty($deviceToken)) {
                            $firebaseService = new FirebaseNotificationService();
                            $unreadCount = NotificationForApp::where('user_id', $owner->id)
                                ->where('user_view', 'no')
                                ->count();

                            $firebaseService->sendNotification(
                                $deviceToken,
                                $notifTitle,
                                $notifBody,
                                (string)$session->id,
                                'training_ended',
                                $unreadCount,
                                [
                                    'round_status'      => 'end',
                                    'auto_end_reason'   => 'stale_timeout',
                                    'round_time'        => (string)$duration,
                                    'round_distance_km' => (string)$dist,
                                    'average_speed'     => number_format((float)($session->average_speed ?? 0.0), 2, '.', ''),
                                    'worker_id'         => (string)($session->camel_worker_id ?? ''),
                                ]
                            );
                        }
                    } catch (\Throwable $e) {
                        Log::warning("StaleSessionCloserService owner notification failed for session {$session->id}: " . $e->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("StaleSessionCloserService failed for session {$session->id}: " . $e->getMessage());
            }
        }

        if ($closedCount > 0) {
            Log::info("StaleSessionCloserService auto-closed {$closedCount} abandoned training session(s) (threshold={$timeoutHours}h).");
        }

        return $closedCount;
    }
}
