<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * حصة موظف من عمولة فاتورة: نسبته من مبلغ العمولة، ومبلغه بالدينار وقت الاعتماد.
 * تُكتب في معاملة الاعتماد وحدها (InvoiceCommissionService::apply).
 */
class InvoiceCommission extends Model
{
    protected $fillable = ['invoice_id', 'employee_id', 'share_percent', 'amount_jod'];

    protected $casts = [
        'share_percent' => 'decimal:2',
        'amount_jod' => 'decimal:3',
    ];

    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
}
