<?php

namespace App\Console\Commands;

use App\Models\DailyReportSetting;
use App\Services\DailyReportDispatcher;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendDailySalesReports extends Command
{
    protected $signature = 'reports:send-daily
                            {--store= : Only this store id}
                            {--date= : Send the report of this date (YYYY-MM-DD) right now, ignoring the closing time}';

    protected $description = 'Send the daily sales report on WhatsApp to stores whose closing time has come';

    public function handle(DailyReportDispatcher $dispatcher): int
    {
        $storeId = $this->option('store') ? (int) $this->option('store') : null;

        // Manual run for one date (testing / re-sending a missed day)
        if ($date = $this->option('date')) {
            if (! $storeId) {
                $this->error('Use --store=ID together with --date.');

                return self::FAILURE;
            }

            $setting = DailyReportSetting::where('store_id', $storeId)->first();
            if (! $setting) {
                $this->error('This store has no daily report settings.');

                return self::FAILURE;
            }

            $result = $dispatcher->sendForStore($setting, Carbon::parse($date), 'manual');
            $this->info("sent {$result['sent']}, failed {$result['failed']}, skipped {$result['skipped']}");

            return self::SUCCESS;
        }

        $stats = $dispatcher->runDue(null, $storeId);

        if ($stats['stores'] > 0) {
            $this->info("stores {$stats['stores']}: sent {$stats['sent']}, failed {$stats['failed']}, skipped {$stats['skipped']}");
        }

        return self::SUCCESS;
    }
}