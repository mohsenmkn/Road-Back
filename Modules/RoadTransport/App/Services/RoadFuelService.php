<?php

namespace Modules\RoadTransport\App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Collection;
use Morilog\Jalali\Jalalian;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class RoadFuelService
{
    public function rates(): array
    {
        return DB::table('road_fuel_rates')->orderByDesc('from_date')->get()->map(fn ($row) => [
            'id' => $row->id,
            'from_date' => $this->toJalali($row->from_date),
            'to_date' => $this->toJalali($row->to_date),
            'rate_per_liter_rials' => (int) $row->rate_per_liter_rials,
        ])->all();
    }

    public function addRate(string $from, string $to, int $rate, int $userId): object
    {
        $fromDate = $this->fromJalali($from);
        $toDate = $this->fromJalali($to);
        if ($fromDate > $toDate) {
            throw ValidationException::withMessages(['to_date' => ['تاریخ پایان باید بعد از تاریخ شروع باشد.']]);
        }
        $overlap = DB::table('road_fuel_rates')
            ->where('from_date', '<=', $toDate)->where('to_date', '>=', $fromDate)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['from_date' => ['بازهٔ نرخ با یک بازهٔ ثبت‌شده هم‌پوشانی دارد.']]);
        }
        $id = DB::table('road_fuel_rates')->insertGetId([
            'from_date' => $fromDate, 'to_date' => $toDate,
            'rate_per_liter_rials' => $rate, 'entered_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return DB::table('road_fuel_rates')->find($id);
    }

    public function updateRate(int $id, string $from, string $to, int $rate): object
    {
        $fromDate = $this->fromJalali($from);
        $toDate = $this->fromJalali($to);
        if ($fromDate > $toDate) {
            throw ValidationException::withMessages(['to_date' => ['تاریخ پایان باید بعد از تاریخ شروع باشد.']]);
        }
        $query = DB::table('road_fuel_rates')->where('from_date', '<=', $toDate)->where('to_date', '>=', $fromDate)->where('id', '<>', $id);
        if (!DB::table('road_fuel_rates')->where('id', $id)->exists()) {
            throw ValidationException::withMessages(['rate' => ['نرخ سوخت پیدا نشد.']]);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['from_date' => ['بازهٔ نرخ با یک بازهٔ ثبت‌شده هم‌پوشانی دارد.']]);
        }
        DB::table('road_fuel_rates')->where('id', $id)->update([
            'from_date' => $fromDate, 'to_date' => $toDate, 'rate_per_liter_rials' => $rate, 'updated_at' => now(),
        ]);
        return DB::table('road_fuel_rates')->find($id);
    }

    public function deleteRate(int $id): void
    {
        $deleted = DB::table('road_fuel_rates')->where('id', $id)->delete();
        if (!$deleted) {
            throw ValidationException::withMessages(['rate' => ['نرخ سوخت پیدا نشد.']]);
        }
    }

    public function importUsage(UploadedFile $file, int $userId, bool $preview = false): array
    {
        $import = new class implements ToCollection {
            public array $rows = [];
            public function collection(Collection $rows): void { $this->rows = $rows->toArray(); }
        };
        Excel::import($import, $file);
        $rows = collect($import->rows);
        $usage = [];
        $errors = [];
        foreach ($rows as $index => $row) {
            $cells = array_values($row instanceof \Illuminate\Support\Collection ? $row->all() : (array) $row);
            if (count(array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) === 0) continue;
            if ($index === 0 && $this->isHeader($cells)) continue;
            if (count($cells) < 3) {
                $errors[] = 'ردیف '.($index + 1).' باید شامل تاریخ، کد کامیون و لیتر باشد.';
                continue;
            }
            try {
                $date = $this->excelDate($cells[0]);
                $codeValue = $this->normalizeDigits(trim((string) $cells[1]));
                $litersValue = str_replace([',', '٬', ' '], '', $this->normalizeDigits(trim((string) $cells[2])));
                if (!preg_match('/^\d+$/', $codeValue) || (int) $codeValue <= 0 || !is_numeric($litersValue) || (float) $litersValue < 0) {
                    throw new \InvalidArgumentException();
                }
                $code = (int) $codeValue;
                $liters = (float) $litersValue;
                if (!DB::table('road_vehicles')->where('vehicle_code', $code)->exists()) throw new \InvalidArgumentException();
                if ($liters === 0.0) continue;
                $key = $code.'|'.$date;
                $usage[$key] ??= ['vehicle_code' => $code, 'used_at' => $date, 'liters' => 0];
                $usage[$key]['liters'] += $liters;
            } catch (\Throwable) {
                $errors[] = 'ردیف '.($index + 1).' معتبر نیست یا کد کامیون در ناوگان ثبت نشده است.';
            }
        }
        if ($errors) throw ValidationException::withMessages(['file' => array_slice($errors, 0, 20)]);
        if (!$usage) throw ValidationException::withMessages(['file' => ['فایل ردیف معتبر برای ثبت ندارد.']]);

        if ($preview) {
            $rates = DB::table('road_fuel_rates')->orderBy('from_date')->get();
            $vehicles = DB::table('road_vehicles')->whereIn('vehicle_code', array_unique(array_column($usage, 'vehicle_code')))
                ->get(['vehicle_code', 'plate'])->keyBy('vehicle_code');
            $byVehicle = [];
            foreach ($usage as $row) {
                $code = $row['vehicle_code'];
                $rate = $rates->first(fn ($item) => $row['used_at'] >= $item->from_date && $row['used_at'] <= $item->to_date);
                $byVehicle[$code] ??= ['vehicle_code' => $code, 'plate' => $vehicles[$code]->plate ?? null, 'total_liters' => 0, 'total_rials' => 0, 'unpriced_liters' => 0, 'days' => 0];
                $liters = (float) $row['liters'];
                $byVehicle[$code]['total_liters'] += $liters;
                $byVehicle[$code]['days']++;
                if ($rate) $byVehicle[$code]['total_rials'] += (int) round($liters * (int) $rate->rate_per_liter_rials);
                else $byVehicle[$code]['unpriced_liters'] += $liters;
            }
            return ['rows' => count($usage), 'vehicle_count' => count($byVehicle), 'total_liters' => array_sum(array_column($usage, 'liters')), 'total_rials' => array_sum(array_column($byVehicle, 'total_rials')), 'vehicles' => array_values($byVehicle)];
        }

        $now = now();
        DB::transaction(function () use ($usage, $userId, $now): void {
            foreach (array_chunk(array_map(fn ($row) => [...$row, 'entered_by' => $userId, 'created_at' => $now, 'updated_at' => $now], array_values($usage)), 500) as $chunk) {
                DB::table('road_fuel_usages')->upsert($chunk, ['vehicle_code', 'used_at'], ['liters', 'entered_by', 'updated_at']);
            }
        });
        return ['rows' => count($usage), 'liters' => array_sum(array_column($usage, 'liters'))];
    }

    public function previewUsage(UploadedFile $file): array
    {
        return $this->importUsage($file, 0, true);
    }

    public function monthly(int $vehicleCode, string $from, string $to): array
    {
        $usages = DB::table('road_fuel_usages')->where('vehicle_code', $vehicleCode)
            ->where('used_at', '>=', $from)->where('used_at', '<', $to)->orderBy('used_at')->get();
        $rates = DB::table('road_fuel_rates')->where('from_date', '<', $to)->where('to_date', '>=', $from)->get();
        $details = $usages->map(function ($usage) use ($rates) {
            $rate = $rates->first(fn ($item) => $usage->used_at >= $item->from_date && $usage->used_at <= $item->to_date);
            $amount = $rate ? (int) round((float) $usage->liters * (int) $rate->rate_per_liter_rials) : 0;
            return [
                'used_at' => $this->toJalali($usage->used_at), 'liters' => (float) $usage->liters,
                'rate_per_liter_rials' => $rate ? (int) $rate->rate_per_liter_rials : null,
                'amount_rials' => $amount,
            ];
        });
        return ['total_liters' => (float) $details->sum('liters'), 'total_rials' => (int) $details->sum('amount_rials'), 'unpriced_days' => $details->whereNull('rate_per_liter_rials')->count(), 'details' => $details->values()->all()];
    }

    private function isHeader(array $cells): bool
    {
        $text = mb_strtolower(implode(' ', array_map('strval', $cells)));
        return preg_match('/تاریخ|date/i', $text) && preg_match('/کد|code/i', $text);
    }

    private function excelDate(mixed $value): string
    {
        if (is_numeric($value) && preg_match('/^1[34]\d{6}$/', (string) (int) $value)) {
            $date = (string) (int) $value;
            return (new Jalalian((int) substr($date, 0, 4), (int) substr($date, 4, 2), (int) substr($date, 6, 2)))->toCarbon()->toDateString();
        }
        if (is_numeric($value) && (float) $value > 20000) return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
        $value = $this->normalizeDigits(trim((string) $value));
        if (preg_match('/^\d{4}[\/-]\d{1,2}[\/-]\d{1,2}$/', $value)) {
            $parts = preg_split('/[\/-]/', $value);
            return (new Jalalian((int) $parts[0], (int) $parts[1], (int) $parts[2]))->toCarbon()->toDateString();
        }
        throw new \InvalidArgumentException();
    }

    private function fromJalali(string $value): string
    {
        try {
            return (new Jalalian(...array_map('intval', explode('/', $this->normalizeDigits($value)))))->toCarbon()->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['from_date' => ['تاریخ شمسی واردشده معتبر نیست.']]);
        }
    }

    private function toJalali(string $value): string
    {
        return Jalalian::fromCarbon(\Carbon\Carbon::parse($value))->format('Y/m/d');
    }

    private function normalizeDigits(string $value): string
    {
        return strtr($value, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    }
}
