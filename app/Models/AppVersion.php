<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stop_owner_registration'       => 'boolean',
            'ios_update_enabled'            => 'boolean',
            'android_update_enabled'        => 'boolean',
            'max_training_duration_minutes' => 'integer',
            'idle_warning_minutes'          => 'integer',
            'idle_auto_end_minutes'         => 'integer',
            'stale_session_timeout_hours'   => 'integer',
        ];
    }

    public static function getSettings(): self
    {
        return self::firstOrCreate(
            ['id' => 1],
            [
                'version'                 => '1.0.0',
                'ios_version'             => '1.0.0',
                'android_version'         => '1.0.0',
                'des'                     => 'Nagah Racing',
                'ios_des'                 => 'يتوفر إصدار جديد من التطبيق يتضمن تحسينات وإصلاحات مهمة.',
                'android_des'             => 'يتوفر إصدار جديد من التطبيق يتضمن تحسينات وإصلاحات مهمة.',
                'android'                 => '',
                'ios'                     => '',
                'app_type'                => 'user',
                'update_required'         => 'no',
                'ios_update_enabled'      => true,
                'android_update_enabled'  => true,
                'ios_update_required'     => 'no',
                'android_update_required' => 'no',
                'stop_owner_registration' => false,
                'whatsapp_contact'        => '+96551673464',
                'inactive_owner_message'  => 'حسابك غير مفعل حالياً، الرجاء التواصل مع الإدارة عبر الواتساب لتفعيل الحساب.',
            ]
        );
    }

    public static function isOwnerRegistrationStopped(): bool
    {
        try {
            $settings = self::getSettings();
            return (bool) ($settings->stop_owner_registration ?? false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function getOwnerInactivePayload(): array
    {
        $whatsapp = '+96551673464';
        $message = 'حسابك غير مفعل حالياً، الرجاء التواصل مع الإدارة عبر الواتساب لتفعيل الحساب.';

        try {
            $settings = self::getSettings();
            $configuredWhatsapp = trim((string) ($settings->whatsapp_contact ?? ''));
            if ($configuredWhatsapp !== '') {
                $whatsapp = $configuredWhatsapp;
            }
            $configuredMessage = trim((string) ($settings->inactive_owner_message ?? ''));
            if ($configuredMessage !== '') {
                $message = $configuredMessage;
            }
        } catch (\Throwable $e) {
            // Fall back to safe defaults
        }

        $digits = preg_replace('/[^0-9]/', '', $whatsapp);
        $contactUrl = $digits !== '' ? 'https://wa.me/' . $digits : 'https://wa.me/96551673464';

        return [
            'account_inactive' => true,
            'whatsapp_contact' => $whatsapp,
            'contact'          => $contactUrl,
            'inactive_message' => $message,
        ];
    }

    /**
     * Returns admin-configurable training duration & idle auto-end limits
     * with safe defaults (3 hours max training duration, 15m idle warning, 30m idle auto-end, 6h server stale close).
     */
    public static function getTrainingSafetySettings(?self $settings = null): array
    {
        $maxDurationMin = 180; // 3 hours default
        $idleWarnMin = 15;
        $idleAutoEndMin = 30;
        $staleHours = 6;

        try {
            $row = $settings ?? self::getSettings();
            if ($row) {
                $attrs = $row->getAttributes();
                if (isset($attrs['max_training_duration_minutes']) && (int) $attrs['max_training_duration_minutes'] > 0) {
                    $maxDurationMin = max(30, min(1440, (int) $attrs['max_training_duration_minutes']));
                }
                if (isset($attrs['idle_warning_minutes']) && (int) $attrs['idle_warning_minutes'] > 0) {
                    $idleWarnMin = max(5, min(120, (int) $attrs['idle_warning_minutes']));
                }
                if (isset($attrs['idle_auto_end_minutes']) && (int) $attrs['idle_auto_end_minutes'] > 0) {
                    $idleAutoEndMin = max($idleWarnMin + 5, min(240, (int) $attrs['idle_auto_end_minutes']));
                } elseif ($idleAutoEndMin <= $idleWarnMin) {
                    $idleAutoEndMin = $idleWarnMin + 15;
                }
                if (isset($attrs['stale_session_timeout_hours']) && (int) $attrs['stale_session_timeout_hours'] > 0) {
                    $staleHours = max(2, min(48, (int) $attrs['stale_session_timeout_hours']));
                }
            }
        } catch (\Throwable $e) {
            // Fall back to safe defaults
        }

        // Never let server stale timeout be shorter than max training duration + 1h safety buffer
        $minStaleHours = max(2, (int) ceil($maxDurationMin / 60) + 1);
        if ($staleHours < $minStaleHours) {
            $staleHours = $minStaleHours;
        }

        return [
            'max_training_duration_minutes' => $maxDurationMin,
            'idle_warning_minutes'          => $idleWarnMin,
            'idle_auto_end_minutes'         => $idleAutoEndMin,
            'stale_session_timeout_hours'   => $staleHours,
        ];
    }
}
