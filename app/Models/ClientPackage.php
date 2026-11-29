<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientPackage extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'client_id',
        'package_id',
        'starts_at',
        'ends_at',
        'status',
        'created_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * Canonical active subscription filter matching DEC-007 / FR-DST-002:
     * subscription is active, package is active, and within [starts_at, ends_at).
     */
    public function scopeCurrentlyActive(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $now = $at ?? now();

        return $this->applyDateAndStatusBounds($query, $now)
            ->whereHas('package', fn (Builder $p) => $p->where('status', 'active'));
    }

    /**
     * Join-backed canonical active subscription filter (1 SQL query for resolvers/quotas/billing).
     */
    public function scopeCurrentlyActiveJoined(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $now = $at ?? now();

        return $this->applyDateAndStatusBounds($query->join('packages', 'packages.id', '=', 'client_packages.package_id'), $now)
            ->where('packages.status', 'active');
    }

    private function applyDateAndStatusBounds(Builder $query, CarbonInterface $now): Builder
    {
        return $query->where('client_packages.status', 'active')
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('client_packages.starts_at')->orWhere('client_packages.starts_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('client_packages.ends_at')->orWhere('client_packages.ends_at', '>', $now);
            });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }
}
