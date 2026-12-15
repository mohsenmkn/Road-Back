<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Morilog\Jalali\Jalalian;
use Modules\RoadTransport\App\Models\RoadVehicle;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Throwable;

class ImportRoadBillsFromExcel extends Command
{
    protected $signature = 'road-transport:import-bita-excel {files* : Excel files exported from Bita} {--commit : Write imported bills and base fares to the database}';

    protected $description = 'Preview or import registered fleet bills and base fares from Bita Excel exports';

    private const IMPORT_COMPANY_CODE = 'EXCEL';
    private const IMPORT_OFFICE_CODE = 'EXCEL';

    public function handle(): int
    {
        $files = $this->argument('files');
        if (!$files) {
            $this->error('At least one Excel file is required.');
            return self::FAILURE;
        }

        $vehicles = DB::table('road_vehicles')
            ->get(['vehicle_code', 'plate', 'normalized_plate'])
            ->keyBy('normalized_plate');
        if ($vehicles->isEmpty()) {
            $this->error('No registered company vehicles were found. Import was not started.');
            return self::FAILURE;
        }

        $stats = [];
        $records = [];
        try {
            foreach ($files as $file) {
                if (!is_file($file) || !is_readable($file)) {
                    throw new RuntimeException("Excel file is missing or unreadable: {$file}");
                }

                [$fileStats, $fileRecords] = $this->readFile($file, $vehicles);
                $stats[] = $fileStats;
                foreach ($fileRecords as $key => $record) {
                    if (isset($records[$key])) {
                        $stats[array_key_last($stats)]['duplicate_in_input']++;
                        continue;
                    }
                    $records[$key] = $record;
                }
            }

            $this->printSummary($stats, $records);
            if (!$this->option('commit')) {
                $this->newLine();
                $this->info('Preview only. No database records were changed. Add --commit to import.');
                return self::SUCCESS;
            }

            $written = $this->persist($records);
            $this->info("Imported or updated {$written} fleet bills and their base-fare revenues.");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }

    /** @return array{0: array<string, int|string>, 1: array<string, array<string, mixed>>} */
    private function readFile(string $file, $vehicles): array
    {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file);
        try {
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        if (!$rows) throw new RuntimeException('Excel sheet is empty: '.$file);
        $headers = array_map(fn ($value) => $this->normalizeText($value), array_shift($rows));
        $columns = [];
        foreach ($headers as $index => $header) {
            if ($header !== '') $columns[$header] = $index;
        }
        foreach (['تاریخ', 'شماره بارنامه', 'سریال بارنامه', 'سریال پلاک', 'شماره پلاک', 'نام راننده اول', 'مبدا', 'مقصد', 'کرایه پایه'] as $required) {
            if (!array_key_exists($required, $columns)) {
                throw new RuntimeException("Required column '{$required}' is missing in {$file}");
            }
        }

        $stats = [
            'file' => basename($file), 'rows' => 0, 'fleet' => 0, 'excluded_plate' => 0,
            'invalid' => 0, 'duplicate_in_input' => 0, 'fare_total_rials' => 0,
        ];
        $records = [];
        foreach ($rows as $row) {
            $number = $this->cell($row, $columns, 'شماره بارنامه');
            if ($number === '') continue;
            $stats['rows']++;

            $plate = $this->cell($row, $columns, 'شماره پلاک');
            $plateSerial = $this->cell($row, $columns, 'سریال پلاک');
            $registeredVehicle = null;
            foreach ([$plate, $plateSerial.'ایران'.$plate] as $candidate) {
                $normalizedPlate = RoadVehicle::normalizePlate($candidate);
                if ($normalizedPlate !== '' && $vehicles->has($normalizedPlate)) {
                    $registeredVehicle = $vehicles->get($normalizedPlate);
                    break;
                }
            }
            if ($registeredVehicle === null) {
                $stats['excluded_plate']++;
                continue;
            }

            try {
                $issueDate = $this->issueDate(
                    $this->cell($row, $columns, 'تاریخ'),
                    $this->cell($row, $columns, 'ساعت')
                );
                $fare = $this->amount($this->cell($row, $columns, 'کرایه پایه'));
                $number = $this->digits($number);
                $serial = $this->cell($row, $columns, 'سریال بارنامه');
                if ($number === '' || $fare === null) throw new RuntimeException('Invalid bill number or base fare.');
            } catch (Throwable) {
                $stats['invalid']++;
                continue;
            }

            $vehicleCode = (int) $registeredVehicle->vehicle_code;
            $registeredPlate = (string) $registeredVehicle->plate;
            $driver = $this->cell($row, $columns, 'نام راننده اول');
            $origin = $this->cell($row, $columns, 'مبدا');
            $destination = $this->cell($row, $columns, 'مقصد');
            $mobile = $this->cell($row, $columns, 'موبایل راننده اول');
            $identity = $number.'|'.$serial;
            $isDuplicate = isset($records[$identity]);
            if ($isDuplicate) {
                $stats['duplicate_in_input']++;
                $stats['fare_total_rials'] -= $records[$identity]['fare'];
            } else {
                $stats['fleet']++;
            }
            $snapshot = [
                'companyCode' => self::IMPORT_COMPANY_CODE,
                'officeCode' => self::IMPORT_OFFICE_CODE,
                'bolNr' => $number,
                'serialNr' => $serial,
                'plauqeNr' => $registeredPlate,
                'driverName' => $driver,
                'driverMobileNr' => $mobile,
                'senderCityName' => $origin,
                'receiverCityName' => $destination,
                'issueDateTime' => $issueDate->format('Y-m-d H:i:s'),
                'billCanceled' => false,
                // The financial service reads this exact field for bill revenue.
                'fare' => $fare,
                'fareSource' => 'Excel: کرایه پایه',
            ];
            $records[$identity] = [
                'company_code' => self::IMPORT_COMPANY_CODE,
                'office_code' => self::IMPORT_OFFICE_CODE,
                'bill_number' => $number,
                'bill_serial' => $serial,
                'driver_mobile' => $mobile !== '' ? $mobile : null,
                'driver_name' => $driver !== '' ? $driver : null,
                'vehicle_plate' => $registeredPlate,
                'vehicle_code' => $vehicleCode,
                'origin' => $origin !== '' ? $origin : null,
                'destination' => $destination !== '' ? $destination : null,
                'bill_issued_at' => $issueDate->format('Y-m-d H:i:s'),
                'bill_canceled' => false,
                'bill_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'fare' => $fare,
            ];
            $stats['fare_total_rials'] += $fare;
        }

        return [$stats, $records];
    }

    private function persist(array $records): int
    {
        $now = now();
        $written = 0;
        DB::transaction(function () use ($records, $now, &$written) {
            foreach (array_chunk($records, 400, true) as $chunk) {
                $billRows = [];
                foreach ($chunk as $record) {
                    unset($record['fare']);
                    $billRows[] = [
                        ...$record,
                        'synced_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('road_bills')->upsert(
                    $billRows,
                    ['company_code', 'office_code', 'bill_number', 'bill_serial'],
                    ['driver_mobile', 'driver_name', 'vehicle_plate', 'vehicle_code', 'origin', 'destination', 'bill_issued_at', 'bill_canceled', 'bill_snapshot', 'synced_at', 'updated_at']
                );

                $numbers = array_values(array_unique(array_column($billRows, 'bill_number')));
                $bills = DB::table('road_bills')
                    ->where('company_code', self::IMPORT_COMPANY_CODE)
                    ->where('office_code', self::IMPORT_OFFICE_CODE)
                    ->whereIn('bill_number', $numbers)
                    ->get(['id', 'bill_number', 'bill_serial', 'vehicle_code', 'vehicle_plate', 'bill_issued_at']);
                $financialRows = [];
                foreach ($bills as $bill) {
                    $key = $bill->bill_number.'|'.$bill->bill_serial;
                    if (!isset($chunk[$key])) continue;
                    $financialRows[] = [
                        'road_bill_id' => $bill->id,
                        'vehicle_code' => $bill->vehicle_code,
                        'vehicle_plate' => $bill->vehicle_plate,
                        'bill_number' => $bill->bill_number,
                        'bill_serial' => $bill->bill_serial,
                        'bill_issued_at' => $bill->bill_issued_at,
                        'revenue_rials' => $chunk[$key]['fare'],
                        'expense_rials' => null,
                        'financial_details' => json_encode(['source' => 'excel_import', 'revenue_column' => 'کرایه پایه'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        'synced_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('road_bill_financials')->upsert(
                    $financialRows,
                    ['road_bill_id'],
                    ['vehicle_code', 'vehicle_plate', 'bill_number', 'bill_serial', 'bill_issued_at', 'revenue_rials', 'financial_details', 'synced_at', 'updated_at']
                );
                $written += count($financialRows);
            }
        });

        return $written;
    }

    private function printSummary(array $stats, array $records): void
    {
        $rows = [];
        foreach ($stats as $file) {
            $rows[] = [
                $file['file'], $file['rows'], $file['fleet'], $file['excluded_plate'],
                $file['invalid'], $file['duplicate_in_input'], number_format($file['fare_total_rials']),
            ];
        }
        $this->table(['File', 'Bills', 'Fleet plates', 'Excluded plates', 'Invalid', 'Duplicate', 'Base fare (Rial)'], $rows);
        $totalFare = array_sum(array_column($records, 'fare'));
        $this->line('Unique eligible bills: '.count($records));
        $this->line('Unique eligible base fare total (Rial): '.number_format($totalFare));
    }

    private function issueDate(string $date, string $time): \Carbon\Carbon
    {
        $date = $this->digits($date);
        $time = $this->digits($time);
        if (!preg_match('/^\d{4}\/\d{1,2}\/\d{1,2}$/', $date)) throw new RuntimeException('Invalid Jalali bill date.');
        if ($time === '') $time = '00:00';
        if (!preg_match('/^\d{1,2}:\d{2}$/', $time)) throw new RuntimeException('Invalid bill time.');

        return Jalalian::fromFormat('Y/m/d H:i', $date.' '.$time, new \DateTimeZone('Asia/Tehran'))->toCarbon();
    }

    private function amount(string $value): ?int
    {
        $value = str_replace([',', '٬', ' '], '', $this->digits($value));
        if ($value === '' || !preg_match('/^\d+(?:\.\d+)?$/', $value)) return null;
        return max(0, (int) round((float) $value));
    }

    private function cell(array $row, array $columns, string $name): string
    {
        $index = $columns[$name] ?? null;
        return $index === null ? '' : $this->normalizeText($row[$index] ?? '');
    }

    private function normalizeText(mixed $value): string
    {
        return trim(str_replace(["\u{00A0}", "\u{200c}"], [' ', ' '], (string) ($value ?? '')));
    }

    private function digits(string $value): string
    {
        return strtr($value, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ]);
    }
}
