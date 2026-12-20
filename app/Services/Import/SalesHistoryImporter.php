<?php

namespace App\Services\Import;

use App\Enums\ImportDateFormat;
use App\Enums\ImportStatus;
use App\Enums\InventoryTransactionType;
use App\Models\ImportError;
use App\Models\ImportRun;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SalesHistoryImporter
{
    private const CHUNK_SIZE = 500;

    /** @var array<string, int> */
    private array $productCache = [];

    /** @var array<string, int> */
    private array $warehouseCache = [];

    private ?int $defaultWarehouseId = null;

    /**
     * Keys of what the database already holds, loaded once per product and warehouse.
     *
     * @var array<string, array<string, true>>
     */
    private array $known = [];

    /**
     * References already accepted from this file, so a repeated line is caught.
     *
     * @var array<string, true>
     */
    private array $seenInFile = [];

    private ImportDateFormat $dateFormat = ImportDateFormat::Iso;

    public function __construct(
        private readonly InventoryLedger $ledger,
    ) {}

    public function import(ImportRun $run): void
    {
        $run->update([
            'status' => ImportStatus::Processing,
            'started_at' => now(),
        ]);

        try {
            $this->process($run);
        } catch (Throwable $e) {
            $run->update([
                'status' => ImportStatus::Failed,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            throw $e;
        }
    }

    private function process(ImportRun $run): void
    {
        $reader = new CsvReader(Storage::disk('local')->path($run->stored_path));

        $this->primeCaches($run->organization_id);
        $this->known = [];
        $this->seenInFile = [];
        $this->dateFormat = ImportDateFormat::tryFrom((string) $run->date_format) ?? ImportDateFormat::Iso;

        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $total = 0;

        $pending = [];
        $touchedPairs = [];

        foreach ($reader->rows() as $rowNumber => $row) {
            $total++;

            try {
                $parsed = $this->parseRow($run, $rowNumber, $row);
            } catch (RowException $e) {
                $failed++;
                $this->recordError($run, $rowNumber, $e->column, $e->getMessage(), $row);

                continue;
            }

            if ($this->isDuplicate($parsed)) {
                $skipped++;

                continue;
            }

            $pending[] = $parsed;
            $touchedPairs[$parsed['product_id'].':'.$parsed['warehouse_id']] = [
                $parsed['product_id'],
                $parsed['warehouse_id'],
            ];

            if (count($pending) >= self::CHUNK_SIZE) {
                $imported += $this->flush($pending);
                $pending = [];
            }
        }

        if ($pending !== []) {
            $imported += $this->flush($pending);
        }

        $this->rebuildBalances($run, $touchedPairs);

        $run->update([
            'status' => $failed > 0 ? ImportStatus::CompletedWithErrors : ImportStatus::Completed,
            'total_rows' => $total,
            'imported_rows' => $imported,
            'skipped_rows' => $skipped,
            'failed_rows' => $failed,
            'completed_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseRow(ImportRun $run, int $rowNumber, array $row): array
    {
        $sku = $row['sku'] ?? '';

        if ($sku === '') {
            throw new RowException('SKU is missing.', 'sku');
        }

        $productId = $this->productCache[strtolower($sku)] ?? null;

        if ($productId === null) {
            throw new RowException("No product found with SKU \"{$sku}\".", 'sku');
        }

        $warehouseId = $this->resolveWarehouse($row['warehouse_code'] ?? null);

        $occurredAt = $this->parseDate($row['date'] ?? '');

        $quantity = $this->parseQuantity($row['quantity'] ?? '');
        // A negative quantity is a customer return: stock comes back and demand is netted down.
        $isReturn = $quantity < 0;

        return [
            'organization_id' => $run->organization_id,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'type' => ($isReturn ? InventoryTransactionType::Return : InventoryTransactionType::Sale)->value,
            'quantity_change' => $isReturn ? abs($quantity) : -abs($quantity),
            'unit_cost' => $this->parseOptionalDecimal($row['unit_price'] ?? null),
            'occurred_at' => $occurredAt,
            'reference_type' => 'import',
            'reference_id' => $run->id,
            'batch_reference' => $run->batch_reference,
            'notes' => $row['reference'] ?? null,
            'created_by' => $run->user_id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function parseDate(string $value): CarbonImmutable
    {
        $value = trim($value);

        if ($value === '') {
            throw new RowException('Date is missing.', 'date');
        }

        if (! preg_match($this->dateFormat->pattern(), $value, $parts)) {
            throw new RowException(
                "Could not read the date \"{$value}\". This import expects dates like {$this->dateFormat->example()}.",
                'date',
            );
        }

        $year = (int) $parts['y'];
        $month = (int) $parts['m'];
        $day = (int) $parts['d'];

        if (! checkdate($month, $day, $year)) {
            throw new RowException("\"{$value}\" is not a real date.", 'date');
        }

        $date = CarbonImmutable::create($year, $month, $day, 0, 0, 0);

        if ($date->isFuture()) {
            throw new RowException("Date \"{$value}\" is in the future.", 'date');
        }

        return $date;
    }

    private function parseQuantity(string $value): float
    {
        if ($value === '') {
            throw new RowException('Quantity is missing.', 'quantity');
        }

        $clean = str_replace([',', ' '], '', $value);

        if (! is_numeric($clean)) {
            throw new RowException("Quantity \"{$value}\" is not a number.", 'quantity');
        }

        $quantity = (float) $clean;

        if ($quantity == 0.0) {
            throw new RowException('Quantity is zero.', 'quantity');
        }

        return $quantity;
    }

    private function parseOptionalDecimal(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $clean = str_replace([',', ' '], '', $value);

        return is_numeric($clean) ? $clean : null;
    }

    private function resolveWarehouse(?string $code): int
    {
        if ($code === null || $code === '') {
            if ($this->defaultWarehouseId === null) {
                throw new RowException(
                    'No warehouse given and no default warehouse is set.',
                    'warehouse_code',
                );
            }

            return $this->defaultWarehouseId;
        }

        $id = $this->warehouseCache[strtolower($code)] ?? null;

        if ($id === null) {
            throw new RowException("No warehouse found with code \"{$code}\".", 'warehouse_code');
        }

        return $id;
    }

    private function isDuplicate(array $parsed): bool
    {
        $pair = $parsed['product_id'].':'.$parsed['warehouse_id'];

        $this->known[$pair] ??= $this->loadKnown($parsed['product_id'], $parsed['warehouse_id']);

        $day = $parsed['occurred_at']->format('Y-m-d');
        $hasReference = $parsed['notes'] !== null && $parsed['notes'] !== '';

        $key = $hasReference
            ? "{$parsed['type']}|{$day}|n:{$parsed['notes']}"
            : "{$parsed['type']}|{$day}|q:".$this->quantityKey($parsed['quantity_change']);

        if (isset($this->known[$pair][$key])) {
            return true;
        }

        // Without a reference, identical rows may be real repeat sales, so only a reference can repeat within a file.
        if ($hasReference) {
            if (isset($this->seenInFile[$pair.'|'.$key])) {
                return true;
            }

            $this->seenInFile[$pair.'|'.$key] = true;
        }

        return false;
    }

    /**
     * Everything already recorded for one product in one warehouse, as lookup keys.
     * Taken before this file's rows are inserted, so a file never matches itself by quantity.
     *
     * @return array<string, true>
     */
    private function loadKnown(int $productId, int $warehouseId): array
    {
        $known = [];

        DB::table('inventory_transactions')
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('type', [InventoryTransactionType::Sale->value, InventoryTransactionType::Return->value])
            ->get(['type', 'occurred_at', 'notes', 'quantity_change'])
            ->each(function ($row) use (&$known) {
                $day = substr((string) $row->occurred_at, 0, 10);

                $known["{$row->type}|{$day}|q:".$this->quantityKey($row->quantity_change)] = true;

                if ($row->notes !== null && $row->notes !== '') {
                    $known["{$row->type}|{$day}|n:{$row->notes}"] = true;
                }
            });

        return $known;
    }

    private function quantityKey(float|int|string $quantity): string
    {
        return number_format((float) $quantity, 3, '.', '');
    }

    private function flush(array $rows): int
    {
        DB::table('inventory_transactions')->insert($rows);

        return count($rows);
    }

    private function rebuildBalances(ImportRun $run, array $pairs): void
    {
        foreach ($pairs as [$productId, $warehouseId]) {
            $this->ledger->recalculate($productId, $warehouseId, $run->organization_id);
        }
    }

    private function primeCaches(int $organizationId): void
    {
        $this->productCache = Product::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->pluck('id', 'sku')
            ->mapWithKeys(fn ($id, $sku) => [strtolower($sku) => $id])
            ->all();

        $warehouses = Warehouse::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get(['id', 'code', 'is_default']);

        $this->warehouseCache = $warehouses
            ->mapWithKeys(fn ($w) => [strtolower($w->code) => $w->id])
            ->all();

        $this->defaultWarehouseId = $warehouses->firstWhere('is_default', true)?->id
            ?? $warehouses->first()?->id;
    }

    private function recordError(
        ImportRun $run,
        int $rowNumber,
        ?string $column,
        string $message,
        array $row,
    ): void {
        $error = new ImportError([
            'row_number' => $rowNumber,
            'column' => $column,
            'message' => $message,
            'row_data' => $row,
        ]);

        $error->import_run_id = $run->id;
        $error->save();
    }
}
