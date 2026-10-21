<?php

namespace App\Models\Inventory;

use App\Traits\BelongsToCompany;
// use App\Traits\HasAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class StockTransfer extends Model
{
    use BelongsToCompany /* , HasAudit */ , LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    //
    public $fillable = [
        'company_id',
        'from_warehouse_id',
        'to_warehouse_id',
        'status',
        'notes',
        'created_by',
        'shipped_at',
        'shipped_by',
        'received_at',
        'received_by',
    ];

    protected $casts = [
        'shipped_at' => 'datetime',
        'received_at' => 'datetime',
    ];

    protected $appends = ['days_in_transit'];

    /** Dias inteiros desde o envio, enquanto a transferência segue em trânsito; null nos outros estados. */
    public function getDaysInTransitAttribute(): ?int
    {
        if ($this->status !== 'in_transit' || ! $this->shipped_at) {
            return null;
        }

        return max(0, intdiv(now()->diffInSeconds($this->shipped_at, true), 86400));
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function fromWarehouse()
    {
        return $this->belongsTo(
            Warehouse::class,
            'from_warehouse_id'
        );
    }

    public function toWarehouse()
    {
        return $this->belongsTo(
            Warehouse::class,
            'to_warehouse_id'
        );
    }
}
