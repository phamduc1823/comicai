<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorBankAccount extends Model
{
    use HasFactory;

    protected $table = 'creator_bank_accounts';

    protected $hidden = [
        'account_number_encrypted',
    ];

    protected $fillable = [
        'user_id',
        'bank_name',
        'bank_code',
        'account_holder_name',
        'account_number_encrypted',
        'account_number_last4',
        'branch',
        'qr_image_path',
        'is_default',
        'default_slot',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'account_number_encrypted' => 'encrypted',
            'is_default' => 'boolean',
            'default_slot' => 'integer',
        ];
    }

    public function getMaskedAccountNumber(): string
    {
        return '******' . ($this->account_number_last4 ?: '****');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function withdrawalRequests(): HasMany
    {
        return $this->hasMany(CreatorWithdrawalRequest::class, 'bank_account_id');
    }
}
