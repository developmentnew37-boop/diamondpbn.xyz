<?php

namespace App\Models;

use App\Support\PbnSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class InboundWebhook extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'token_encrypted',
        'token_prefix',
        'is_active',
        'secret_rotated_at',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'secret_rotated_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function generatePlainSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }

    public static function hashSecret(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * @return array{0: self, 1: string} model and plaintext secret
     */
    public static function createWithSecret(int $userId, string $name): array
    {
        $plain = self::generatePlainSecret();
        $webhook = self::query()->create([
            'user_id' => $userId,
            'name' => $name,
            'token_hash' => self::hashSecret($plain),
            'token_encrypted' => Crypt::encryptString($plain),
            'token_prefix' => substr($plain, 0, 12),
            'is_active' => true,
            'secret_rotated_at' => now(),
        ]);

        return [$webhook, $plain];
    }

    public function plainSecret(): string
    {
        return Crypt::decryptString($this->token_encrypted);
    }

    public function rotateSecret(): string
    {
        $plain = self::generatePlainSecret();
        $this->update([
            'token_hash' => self::hashSecret($plain),
            'token_encrypted' => Crypt::encryptString($plain),
            'token_prefix' => substr($plain, 0, 12),
            'secret_rotated_at' => now(),
        ]);

        return $plain;
    }

    public function matchesSecret(string $plain): bool
    {
        return hash_equals($this->token_hash, self::hashSecret($plain));
    }

    public static function findActiveBySecret(string $plain): ?self
    {
        if ($plain === '') {
            return null;
        }

        $webhook = self::query()
            ->where('token_hash', self::hashSecret($plain))
            ->where('is_active', true)
            ->first();

        return $webhook instanceof self ? $webhook : null;
    }

    public function needsRotation(?int $hours = null): bool
    {
        $hours = $hours ?? PbnSettings::getWebhookSecretRotationHours();
        if ($hours <= 0) {
            return false;
        }

        $rotatedAt = $this->secret_rotated_at;
        if ($rotatedAt === null) {
            return true;
        }

        return $rotatedAt->copy()->addHours($hours)->lte(now());
    }

    public function nextRotationAt(?int $hours = null): ?\Carbon\CarbonInterface
    {
        $hours = $hours ?? PbnSettings::getWebhookSecretRotationHours();
        if ($hours <= 0 || $this->secret_rotated_at === null) {
            return null;
        }

        return $this->secret_rotated_at->copy()->addHours($hours);
    }

    public function endpointUrl(): string
    {
        return url('/api/webhooks/domains');
    }
}
