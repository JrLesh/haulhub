<?php

namespace App\Support\Operations;

use Illuminate\Support\Facades\DB;

final class LocalOperations
{
    public static function allowed(): bool
    {
        return app()->environment('local') && DB::connection()->getDriverName() === 'pgsql'
            && DB::connection()->getDatabaseName() === 'haulhub_dev'
            && DB::selectOne('SELECT current_database() AS name')->name === 'haulhub_dev';
    }

    /** Only aggregate values; never query payloads, exceptions, document names or customer details. */
    public static function counts(): array
    {
        return [
            'quarantined_documents' => DB::table('haulhub.documents')->where('scan_state','quarantined')->count(),
            'quarantined_over_one_hour' => DB::table('haulhub.documents')->where('scan_state','quarantined')->where('created_at','<',now()->subHour())->count(),
            'rejected_documents' => DB::table('haulhub.documents')->where('scan_state','rejected')->count(),
            'outbox_pending' => DB::table('haulhub.outbox_events')->whereNull('processed_at')->whereNull('failed_at')->count(),
            'outbox_failed' => DB::table('haulhub.outbox_events')->whereNotNull('failed_at')->count(),
            'notification_deliveries_pending' => DB::table('haulhub.notification_deliveries')->where('status','pending')->count(),
            'notification_deliveries_failed' => DB::table('haulhub.notification_deliveries')->where('status','failed')->count(),
            'queue_jobs' => DB::table('jobs')->count(),
            'queue_failed_jobs' => DB::table('failed_jobs')->count(),
        ];
    }

    public static function needsAttention(array $counts): bool
    {
        foreach (['quarantined_over_one_hour','outbox_failed','notification_deliveries_failed','queue_failed_jobs'] as $key) {
            if (!isset($counts[$key]) || $counts[$key] > 0) return true;
        }
        return false;
    }
}
