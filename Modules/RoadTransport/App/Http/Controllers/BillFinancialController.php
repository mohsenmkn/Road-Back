<?php

namespace Modules\RoadTransport\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\RoadTransport\App\Models\RoadVehicle;
use Modules\RoadTransport\App\Models\RoadManualIncome;
use Modules\RoadTransport\App\Models\RoadManualExpense;
use Modules\RoadTransport\App\Services\BillFinancialService;
use Modules\RoadTransport\App\Services\RoadEquipmentCostService;
use Modules\RoadTransport\App\Services\RoadFuelService;
use Modules\RoadTransport\App\Services\RoadManualExpenseImportService;
use Modules\RoadTransport\App\Services\RoadManualIncomeImportService;
use Morilog\Jalali\Jalalian;

class BillFinancialController extends Controller
{
    public function storeManualIncome(Request $request)
    {
        $data = $request->validate([
            'vehicle_code' => ['required', 'integer', Rule::exists('road_vehicles', 'vehicle_code')],
            'company_name' => ['required', 'string', 'max:150'],
            'from_at' => ['required', 'date'],
            'to_at' => ['required', 'date', 'after:from_at'],
            'working_hours' => ['required', 'numeric', 'gt:0', 'max:99999.99'],
            'revenue_rials' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);
        $data['entered_by'] = $request->user()->id;
        $income = RoadManualIncome::create($data);
        return response()->json(['data' => $income], 201);
    }

    public function updateManualIncome(Request $request, int $income)
    {
        $record = RoadManualIncome::query()->findOrFail($income);
        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:150'],
            'from_at' => ['required', 'date'],
            'to_at' => ['required', 'date', 'after:from_at'],
            'working_hours' => ['required', 'numeric', 'gt:0', 'max:99999.99'],
            'revenue_rials' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);
        $record->update($data);
        return response()->json(['data' => $record->fresh()]);
    }

    public function deleteManualIncome(int $income)
    {
        RoadManualIncome::query()->findOrFail($income)->delete();
        return response()->json(['message' => 'درآمد حذف شد.']);
    }

    public function storeManualExpense(Request $request)
    {
        $data = $request->validate([
            'vehicle_code' => ['required', 'integer', Rule::exists('road_vehicles', 'vehicle_code')],
            'subject' => ['required', 'string', 'max:150'],
            'spent_at' => ['required', 'date'],
            'amount_rials' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['entered_by'] = $request->user()->id;
        $expense = RoadManualExpense::create($data);

        return response()->json(['data' => $expense], 201);
    }

    public function updateManualExpense(Request $request, int $expense)
    {
        $record = RoadManualExpense::query()->findOrFail($expense);
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'spent_at' => ['required', 'date'],
            'amount_rials' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $record->update($data);
        return response()->json(['data' => $record->fresh()]);
    }

    public function deleteManualExpense(int $expense)
    {
        RoadManualExpense::query()->findOrFail($expense)->delete();
        return response()->json(['message' => 'هزینه حذف شد.']);
    }

    public function vehicles()
    {
        return RoadVehicle::query()->orderBy('vehicle_code')->get(['vehicle_code', 'plate']);
    }

    public function manualEntries(Request $request, BillFinancialService $financials)
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:1300', 'max:1500'],
            'month' => ['required', 'integer', 'between:1,12'],
        ]);
        return response()->json(['data' => $financials->manualEntriesForMonth((int) $data['year'], (int) $data['month'])]);
    }

    public function fuelRates(RoadFuelService $fuel)
    {
        return response()->json(['data' => $fuel->rates()]);
    }

    public function storeFuelRate(Request $request, RoadFuelService $fuel)
    {
        $data = $request->validate([
            'from_date' => ['required', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'to_date' => ['required', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'rate_per_liter_rials' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);
        return response()->json(['data' => $fuel->addRate($data['from_date'], $data['to_date'], (int) $data['rate_per_liter_rials'], (int) $request->user()->id)], 201);
    }

    public function updateFuelRate(Request $request, int $rate, RoadFuelService $fuel)
    {
        $data = $request->validate([
            'from_date' => ['required', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'to_date' => ['required', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'rate_per_liter_rials' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);
        return response()->json(['data' => $fuel->updateRate($rate, $data['from_date'], $data['to_date'], (int) $data['rate_per_liter_rials'])]);
    }

    public function deleteFuelRate(int $rate, RoadFuelService $fuel)
    {
        $fuel->deleteRate($rate);
        return response()->json(['message' => 'نرخ سوخت حذف شد.']);
    }

    public function importFuelUsage(Request $request, RoadFuelService $fuel)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $fuel->importUsage($data['file'], (int) $request->user()->id)]);
    }

    public function previewFuelUsage(Request $request, RoadFuelService $fuel)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $fuel->previewUsage($data['file'])]);
    }

    public function previewManualExpenses(Request $request, RoadManualExpenseImportService $expenses)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $expenses->preview($data['file'])]);
    }

    public function importManualExpenses(Request $request, RoadManualExpenseImportService $expenses)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $expenses->import($data['file'], (int) $request->user()->id)]);
    }

    public function previewManualIncomes(Request $request, RoadManualIncomeImportService $incomes)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $incomes->preview($data['file'])]);
    }

    public function importManualIncomes(Request $request, RoadManualIncomeImportService $incomes)
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:20480']]);
        return response()->json(['data' => $incomes->import($data['file'], (int) $request->user()->id)]);
    }

    public function monthly(Request $request, BillFinancialService $financials, RoadEquipmentCostService $equipmentCosts, RoadFuelService $fuel)
    {
        $now = Jalalian::now(new \DateTimeZone('Asia/Tehran'));
        $data = $request->validate([
            'vehicle_code' => ['sometimes', 'required', 'integer', Rule::exists('road_vehicles', 'vehicle_code')],
            'year' => ['sometimes', 'required', 'integer', 'min:1300', 'max:1500'],
            'month' => ['sometimes', 'required', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($data['year'] ?? $now->getYear());
        $month = (int) ($data['month'] ?? $now->getMonth());

        $financials->backfillRegisteredBills();
        if (!isset($data['vehicle_code'])) {
            return response()->json(['data' => $financials->fleetReport($year, $month, $equipmentCosts, $fuel)]);
        }

        return response()->json(['data' => $financials->report((int) $data['vehicle_code'], $year, $month, $equipmentCosts, $fuel)]);
    }
}
