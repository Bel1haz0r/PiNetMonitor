<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Access token for a client that is not a browser on the home network —
 * the phone app. Only a SHA-256 of the token is stored: the tokens are long
 * random strings, so a fast hash is enough and a leaked database does not
 * leak working credentials.
 */
class ApiToken extends Model
{
    protected $table = 'api_tokens';

    protected $guarded = [];

    public $timestamps = false;

    protected $hidden = ['token_hash'];

    protected $casts = ['created_at' => 'datetime', 'last_used_at' => 'datetime'];

    /** @return array{0: self, 1: string} the stored row and the token, which is shown once */
    public static function issue(string $name): array
    {
        $plain = 'pnm_'.bin2hex(random_bytes(24));
        $row = static::query()->create([
            'name' => $name, 'token_hash' => hash('sha256', $plain), 'hint' => substr($plain, 0, 8), 'created_at' => Carbon::now(),
        ]);

        return [$row, $plain];
    }

    public static function findByPlain(string $plain): ?self
    {
        if (! str_starts_with($plain, 'pnm_') || strlen($plain) > 100) {
            return null;
        }

        return static::query()->where('token_hash', hash('sha256', $plain))->first();
    }

    public function markUsed(): void
    {
        // At most one write a minute: the app polls, and the SD card should not pay for it.
        if ($this->last_used_at === null || $this->last_used_at->lt(Carbon::now()->subMinute())) {
            $this->forceFill(['last_used_at' => Carbon::now()])->save();
        }
    }
}
