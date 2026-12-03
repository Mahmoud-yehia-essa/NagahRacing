<?php

namespace App\Events;

use App\Models\SessionSpeedLog;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow; // لبث الموقع لحظياً بدون تأخير
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $log;
    public $recentLogs;
    public $sessionStats;
    public $heading;

    public $sessionId;

    /**
     * استقبال السجل الجديد المضاف للتو أو جلسة التدريب المحدثة
     */
    public function __construct($log = null, $heading = null, $session = null, $recentLogs = null, $reanchorStart = false)
    {
        if ($log && $heading !== null) {
            $log->setAttribute('heading', (float)$heading);
        }
        $this->log = $log;
        $this->recentLogs = $recentLogs;
        $this->heading = $heading !== null ? (float)$heading : ($log && isset($log->heading) ? (float)$log->heading : null);
        
        $resolvedSession = $session ?? ($log ? $log->session : null);
        if ($resolvedSession) {
            $this->sessionId = $resolvedSession->id;
            $exactDist = \Illuminate\Support\Facades\Cache::get('session_exact_dist_' . $resolvedSession->id);
            $distVal = $exactDist !== null ? (float)$exactDist : (float)($resolvedSession->round_distance_km ?? 0);
            $minValidLogId = \Illuminate\Support\Facades\Cache::get('session_min_valid_log_id_' . $resolvedSession->id);
            $this->sessionStats = [
                'current_speed' => number_format((float)($resolvedSession->speed ?? 0), 2, '.', ''),
                'average_speed' => number_format((float)($resolvedSession->average_speed ?? 0), 2, '.', ''),
                'distance' => number_format($distVal, 2, '.', ''),
                'exact_distance_km' => round($distVal, 4),
                'round_time' => $resolvedSession->round_time ?? '00:00:00',
                'round_status' => $resolvedSession->round_status,
                'reanchor_start' => (bool)$reanchorStart,
                'min_valid_log_id' => $minValidLogId !== null ? (int)$minValidLogId : null,
                'logs_count' => isset($resolvedSession->logs_count) ? (int)$resolvedSession->logs_count : null,
                'worker_online_status' => ($resolvedSession->relationLoaded('worker') && $resolvedSession->worker)
                    ? ($resolvedSession->worker->online_status ?? ($resolvedSession->worker->is_online ? 'online' : 'offline'))
                    : null,
                'worker_is_online' => ($resolvedSession->relationLoaded('worker') && $resolvedSession->worker)
                    ? (bool)$resolvedSession->worker->is_online
                    : null,
            ];
        } elseif ($log) {
            $this->sessionId = $log->training_session_id;
        }
    }

    /**
     * تحديد القناة التي سنبث عليها (قناة مخصصة لكل جلسة تدريب)
     */
    public function broadcastOn(): array
    {
        $targetId = $this->sessionId ?? ($this->log ? $this->log->training_session_id : 0);
        return [
            new Channel('tracking-session.' . $targetId),
        ];
    }

    /**
     * اسم الحدث الذي سنستمع إليه في الجافاسكربت
     */
    public function broadcastAs(): string
    {
        return 'location.updated';
    }
}
