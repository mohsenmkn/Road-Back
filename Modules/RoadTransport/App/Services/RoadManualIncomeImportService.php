<?php

namespace Modules\RoadTransport\App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Facades\Excel;
use Morilog\Jalali\Jalalian;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class RoadManualIncomeImportService
{
    public function preview(UploadedFile $file): array
    {
        return $this->parse($file);
    }

    public function import(UploadedFile $file, int $userId): array
    {
        $preview = $this->parse($file);
        $errors = array_values(array_filter(array_column($preview['invalid_rows'], 'error')));
        if ($errors) throw ValidationException::withMessages(['file' => array_slice($errors, 0, 20)]);
        if (!$preview['rows']) throw ValidationException::withMessages(['file' => ['فایل ردیف معتبری برای ثبت ندارد.']]);

        $now = now();
        $records = array_map(fn (array $row) => [
            'vehicle_code' => $row['vehicle_code'],
            'personnel_code' => $row['personnel_code'],
            'company_name' => 'درآمد ثبت‌شده از فایل اکسل',
            'from_at' => $row['income_date'].' 00:00:00',
            'to_at' => $row['income_date'].' 23:59:59',
            'working_hours' => 24,
            'revenue_rials' => $row['amount_rials'],
            'description' => $row['description'] !== '' ? $row['description'] : null,
            'entered_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $preview['rows']);

        DB::transaction(function () use ($records): void {
            foreach (array_chunk($records, 500) as $chunk) {
                DB::table('road_manual_incomes')->insert($chunk);
            }
        });

        return ['rows' => count($records), 'total_revenue_rials' => array_sum(array_column($records, 'revenue_rials'))];
    }

    private function parse(UploadedFile $file): array
    {
        $import = new class implements ToCollection {
            public array $rows = [];
            public function collection(Collection $rows): void { $this->rows = $rows->toArray(); }
        };
        Excel::import($import, $file);

        $parsed = [];
        foreach ($import->rows as $index => $row) {
            $cells = array_values($row instanceof Collection ? $row->all() : (array) $row);
            if (count(array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) === 0) continue;
            if ($index === 0 && $this->isHeader($cells)) continue;

            $previewRow = [
                'row_number' => $index + 1,
                'income_date' => null,
                'vehicle_code' => null,
                'plate' => null,
                'personnel_code' => null,
                'amount_rials' => null,
                'description' => trim((string) ($cells[4] ?? '')),
                'error' => null,
            ];

            try {
                if (count($cells) < 5) throw new \InvalidArgumentException('پنج ستون تاریخ درآمد، کد کامیون، کد پرسنلی، مبلغ و توضیحات لازم است.');
                $previewRow['income_date'] = $this->excelDate($cells[0]);
                $vehicleCode = $this->positiveInteger($cells[1], 'کد کامیون معتبر نیست.');
                $personnelCode = $this->positiveInteger($cells[2], 'کد پرسنلی معتبر نیست.');
                $amount = $this->amount($cells[3]);
                if (mb_strlen($previewRow['description']) > 2000) throw new \InvalidArgumentException('توضیحات درآمد نباید بیشتر از ۲۰۰۰ نویسه باشد.');
                $vehicle = DB::table('road_vehicles')->where('vehicle_code', $vehicleCode)->first(['vehicle_code', 'plate']);
                if (!$vehicle) throw new \InvalidArgumentException('کد کامیون در ناوگان ثبت نشده است.');
                $previewRow['vehicle_code'] = $vehicleCode;
                $previewRow['plate'] = $vehicle->plate;
                $previewRow['personnel_code'] = $personnelCode;
                $previewRow['amount_rials'] = $amount;
            } catch (\Throwable $exception) {
                $previewRow['error'] = 'ردیف '.($index + 1).': '.($exception instanceof \InvalidArgumentException ? $exception->getMessage() : 'اطلاعات ردیف معتبر نیست.');
            }
            $parsed[] = $previewRow;
        }

        $validRows = array_values(array_filter($parsed, fn (array $row) => $row['error'] === null));
        return [
            'rows' => $validRows,
            'row_count' => count($parsed),
            'valid_count' => count($validRows),
            'invalid_rows' => array_values(array_filter($parsed, fn (array $row) => $row['error'] !== null)),
            'vehicle_count' => count(array_unique(array_column($validRows, 'vehicle_code'))),
            'total_revenue_rials' => array_sum(array_column($validRows, 'amount_rials')),
        ];
    }

    private function isHeader(array $cells): bool
    {
        return preg_match('/date|تاریخ/u', mb_strtolower(trim((string) ($cells[0] ?? '')))) === 1;
    }

    private function positiveInteger(mixed $value, string $error): int
    {
        $value = str_replace([',', '٬', ' '], '', $this->normalizeDigits(trim((string) $value)));
        if (!preg_match('/^\d+$/', $value) || strlen($value) > 10 || (int) $value < 1 || (int) $value > 4294967295) throw new \InvalidArgumentException($error);
        return (int) $value;
    }

    private function amount(mixed $value): int
    {
        $value = str_replace([',', '٬', ' '], '', $this->normalizeDigits(trim((string) $value)));
        if (!preg_match('/^\d+$/', $value) || (int) $value < 0 || (int) $value > 999999999999) {
            throw new \InvalidArgumentException('مبلغ درآمد باید عدد صحیح و به ریال باشد.');
        }
        return (int) $value;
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
        throw new \InvalidArgumentException('تاریخ درآمد معتبر نیست.');
    }

    private function normalizeDigits(string $value): string
    {
        return strtr($value, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    }
}
