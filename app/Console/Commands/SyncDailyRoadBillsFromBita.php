<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Morilog\Jalali\Jalalian;
use Modules\RoadTransport\App\Models\RoadBitaSyncRun;
use Throwable;

class SyncDailyRoadBillsFromBita extends Command
{
    protected $signature = 'road-transport:sync-bills-daily';

    protected $description = 'Fetch and store today’s registered fleet bills from Bita';

    public function handle(): int
    {
        $timezone = new \DateTimeZone('Asia/Tehran');
        $today = Jalalian::now($timezone);
        $jalaliDate = sprintf('%04d/%02d/%02d', $today->getYear(), $today->getMonth(), $today->getDay());
        $run = RoadBitaSyncRun::create([
            'status' => 'running',
            'started_at' => now($timezone),
        ]);

        try {
            $exitCode = Artisan::call('road-transport:sync-bills', [
                'mode' => 'pilisan',
                '--from' => $jalaliDate,
                '--to' => $jalaliDate,
                '--run-id' => $run->id,
            ]);
            $output = trim(Artisan::output());
            $run->refresh();
            $run->update([
                'status' => $exitCode === self::SUCCESS ? 'success' : 'failed',
                'finished_at' => now($timezone),
                'output' => mb_substr("واکشی خودکار روزانه | تاریخ شمسی: {$jalaliDate}\n{$output}", 0, 12000),
                'error' => $exitCode === self::SUCCESS ? null : ($run->error ?: 'فرمان واکشی روزانه با خطا پایان یافت.'),
            ]);

            return $exitCode;
        } catch (Throwable $exception) {
            report($exception);
            $run->update([
                'status' => 'failed',
                'finished_at' => now($timezone),
                'output' => "واکشی خودکار روزانه | تاریخ شمسی: {$jalaliDate}",
                'error' => mb_substr($exception->getMessage(), 0, 4000),
            ]);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
