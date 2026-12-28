<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Models\Account;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $token
 * @property array|null $data
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 */
class PendingRegistration extends Model
{
    use MassPrunable;

    protected $fillable = [
        'data',
        'expires_at',
    ];

    protected $hidden = [
        'token',
        'data',
    ];

    protected $casts = [
        'data' => 'encrypted:array',
        'expires_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    // Same scheme as account invitations: the link carries the plain token, the database only its sha256.
    public static function open(array $data, int $minutes): array
    {
        $plain = Str::random(64);
        $pending = new self(['data' => $data, 'expires_at' => now()->addMinutes($minutes)]);
        $pending->setAttribute('token', hash('sha256', $plain));
        $pending->save();

        return [$pending, $plain];
    }

    public static function findByPlainToken(string $plainToken): ?self
    {
        return static::where('token', hash('sha256', $plainToken))->first();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now());
    }
}
