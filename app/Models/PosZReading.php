<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PosZReadingStatus;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\PosZReadingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * One POS end-of-day Z-reading staged in the integration inbox (§14). Amounts are
 * minor units. Pushed by Apex POS; turned into a draft journal entry only when an
 * admin imports it — see App\Actions\Integration\ImportPosZReading.
 *
 * Sales classes, VAT, discounts and tenders are signed (a day of net refunds is
 * negative). A reference is in the inbox at most once: active_reference mirrors
 * it while the row is not dismissed, under a unique index.
 *
 * @property int $id
 * @property int $company_id
 * @property Carbon $business_date
 * @property string|null $reference
 * @property string|null $active_reference
 * @property int $vatable_sales
 * @property int $exempt_sales
 * @property int $zero_rated_sales
 * @property int $vat_amount
 * @property int $discounts
 * @property int $adjustment
 * @property array<string, int>|null $tenders
 * @property array<string, int>|null $collections
 * @property array<string, int>|null $advance_repayments
 * @property int|null $cash_counted
 * @property int|null $cash_expected
 * @property int|null $cash_variance
 * @property string|null $confirmed_by
 * @property array<string, mixed>|null $meta
 * @property PosZReadingStatus $status
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property int|null $imported_by
 * @property Carbon|null $imported_at
 * @property-read JournalEntry|null $journalEntry
 */
final class PosZReading extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PosZReadingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::saving(function (PosZReading $reading): void {
            $reading->active_reference = $reading->status === PosZReadingStatus::Dismissed ? null : $reading->reference;

            if ($reading->active_reference === null || ! $reading->isDirty('active_reference')) {
                return;
            }

            $twin = self::query()->withoutGlobalScopes()
                ->where('company_id', $reading->company_id)
                ->where('active_reference', $reading->active_reference)
                ->when($reading->exists, fn ($query) => $query->whereKeyNot($reading->getKey()))
                ->exists();
            if ($twin) {
                throw new RuntimeException("Z-reading {$reading->reference} is already in the inbox. Dismiss that one first.");
            }
        });
    }

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'vatable_sales' => 'integer',
            'exempt_sales' => 'integer',
            'zero_rated_sales' => 'integer',
            'vat_amount' => 'integer',
            'discounts' => 'integer',
            'adjustment' => 'integer',
            'tenders' => 'array',
            'collections' => 'array',
            'advance_repayments' => 'array',
            'cash_counted' => 'integer',
            'cash_expected' => 'integer',
            'cash_variance' => 'integer',
            'meta' => 'array',
            'status' => PosZReadingStatus::class,
            'imported_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === PosZReadingStatus::Pending;
    }

    /**
     * Total sales across VAT classes (excludes output VAT), in minor units.
     */
    public function totalSales(): int
    {
        return $this->vatable_sales + $this->exempt_sales + $this->zero_rated_sales;
    }

    /**
     * The payload shape consumed by PosSalesMapper when building journal lines.
     *
     * @return array<string, mixed>
     */
    public function toMapperPayload(): array
    {
        return [
            'vatable_sales' => $this->vatable_sales,
            'exempt_sales' => $this->exempt_sales,
            'zero_rated_sales' => $this->zero_rated_sales,
            'vat_amount' => $this->vat_amount,
            'discounts' => $this->discounts,
            'adjustment' => $this->adjustment ?? 0,
            'tenders' => $this->tenders ?? [],
            'collections' => $this->collections ?? [],
            'advance_repayments' => $this->advance_repayments ?? [],
            'cash_variance' => $this->cash_variance,
        ];
    }

    /**
     * A hash of everything that would post, so a second send can be told from
     * a corrected one. Zero amounts count as absent; meta and who confirmed
     * the count do not count.
     */
    public function figuresFingerprint(): string
    {
        $amounts = function (?array $block): array {
            $block = array_filter(array_map('intval', $block ?? []), fn (int $v): bool => $v !== 0);
            ksort($block);

            return $block;
        };

        return hash('sha256', (string) json_encode([
            $this->business_date->toDateString(),
            $this->vatable_sales, $this->exempt_sales, $this->zero_rated_sales, $this->vat_amount,
            $this->discounts, $this->adjustment ?? 0,
            $amounts($this->tenders), $amounts($this->collections), $amounts($this->advance_repayments),
            $this->cash_counted, $this->cash_expected, $this->cash_variance,
        ]));
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
