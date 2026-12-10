<?php

namespace App\Services;

use App\Models\User;

class NotificationPreferences
{
    public const DEFAULTS = [
        'activity' => true,
        'mentions' => true,
        'follow_up' => true,
        'news' => true,
    ];

    public static function for(User $user): array
    {
        $stored = is_array($user->notification_preferences) ? $user->notification_preferences : [];
        $preferences = self::DEFAULTS;
        foreach ($preferences as $key => $default) {
            if (array_key_exists($key, $stored) && is_bool($stored[$key])) {
                $preferences[$key] = $stored[$key];
            }
        }

        return $preferences;
    }

    public static function allowsAlert(array $preferences, array $alert): bool
    {
        $id = is_string($alert['id'] ?? null) ? $alert['id'] : '';
        $module = is_string($alert['module'] ?? null) ? $alert['module'] : '';

        if (str_starts_with($id, 'file-share-')) {
            return $preferences['mentions'];
        }
        if (str_starts_with($id, 'weather-monitor-')) {
            return $preferences['news'];
        }
        if (in_array($module, ['weather', 'firepage'], true)) {
            return $preferences['follow_up'];
        }

        return $preferences['activity'];
    }

    public static function allowsCoverage(array $preferences, array $coverage): bool
    {
        return match ($coverage['source'] ?? null) {
            'file_shares' => $preferences['mentions'],
            'fire', 'weather', 'states' => $preferences['follow_up'],
            'weather_monitor' => $preferences['news'],
            default => $preferences['activity'],
        };
    }
}
