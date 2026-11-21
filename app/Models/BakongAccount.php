<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class BakongAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'bakong_account_id',
        'registered_email',
        'merchant_name',
        'merchant_city',
        'merchant_category_code',
        'encrypted_token',
        'token_expires_at',
        'connection_status',
        'last_checked_at',
    ];

    protected $hidden = [
        'encrypted_token',
    ];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function setToken(string $token): void
    {
        $this->encrypted_token = Crypt::encryptString($token);
    }

    public function getDecryptedToken(): ?string
    {
        if (empty($this->encrypted_token)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->encrypted_token);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
