<?php

namespace Tests\Feature;

use App\Jobs\RotateInboundWebhookSecretsJob;
use App\Models\Domain;
use App\Models\InboundWebhook;
use App\Models\User;
use App\Services\InboundDomainWebhookService;
use App\Support\PbnSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InboundDomainWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('domains');
        Schema::dropIfExists('inbound_webhooks');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('inbound_webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->string('token_prefix', 16);
            $table->boolean('is_active')->default(true);
            $table->timestamp('secret_rotated_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->unsignedBigInteger('domain_import_id')->nullable();
            $table->string('domain');
            $table->string('domain_normalized')->nullable();
            $table->string('api_url', 500);
            $table->string('api_key')->nullable();
            $table->string('api_secret')->nullable();
            $table->string('status', 20)->default('inactive');
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_health_error')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function test_webhook_registers_domain_and_calls_status_with_registered(): void
    {
        $user = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
        [$webhook, $secret] = InboundWebhook::createWithSecret($user->id, 'Test hook');

        Http::fake([
            'https://bendcase.com/api/status*' => Http::response(['status' => true], 200),
        ]);

        $response = $this->postJson('/api/webhooks/domains', [
            'domain' => 'bendcase.com',
            'domain_type' => 1,
            'api_key' => 'site-key-1',
        ], [
            'X-Webhook-Secret' => $secret,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.domain', 'bendcase.com')
            ->assertJsonPath('data.domain_type', '1')
            ->assertJsonPath('data.api_url', 'https://bendcase.com/api')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.registered', true);

        $this->assertDatabaseHas('domains', [
            'user_id' => $user->id,
            'domain_normalized' => 'bendcase.com',
            'api_key' => 'site-key-1',
            'status' => 'active',
        ]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'https://bendcase.com/api/status')
                && str_contains($request->url(), 'registered=1');
        });

        $webhook->refresh();
        $this->assertNotNull($webhook->last_used_at);
    }

    public function test_invalid_secret_returns_401(): void
    {
        $user = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin2@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
        InboundWebhook::createWithSecret($user->id, 'Test hook');

        $response = $this->postJson('/api/webhooks/domains', [
            'domain' => 'bendcase.com',
            'domain_type' => 1,
            'api_key' => 'site-key-1',
        ], [
            'X-Webhook-Secret' => 'whsec_wrong',
        ]);

        $response->assertUnauthorized();
        $this->assertSame(0, Domain::query()->count());
    }

    public function test_rotation_job_replaces_secret(): void
    {
        $user = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin3@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
        [$webhook, $oldSecret] = InboundWebhook::createWithSecret($user->id, 'Rotate me');
        $webhook->update(['secret_rotated_at' => now()->subHours(9)]);
        PbnSettings::set([
            'api_timeout_seconds' => 30,
            'delete_timeout_seconds' => 900,
            'link_delay_seconds' => 5,
            'webhook_secret_rotation_hours' => 8,
        ]);

        (new RotateInboundWebhookSecretsJob)->handle();

        $webhook->refresh();
        $this->assertFalse($webhook->matchesSecret($oldSecret));
        $this->assertNotSame($oldSecret, $webhook->plainSecret());
    }

    public function test_service_marks_inactive_when_status_fails(): void
    {
        $user = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin4@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
        [$webhook] = InboundWebhook::createWithSecret($user->id, 'Fail ping');

        Http::fake([
            'https://down.example/api/status*' => Http::response(['message' => 'down'], 503),
        ]);

        $result = app(InboundDomainWebhookService::class)->register($webhook, [
            'domain' => 'down.example',
            'domain_type' => 1,
            'api_key' => 'k',
        ]);

        $this->assertFalse($result['registered']);
        $this->assertSame('inactive', $result['status']);
    }

    public function test_second_webhook_call_updates_existing_without_duplicate(): void
    {
        $user = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin5@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
        [$webhook, $secret] = InboundWebhook::createWithSecret($user->id, 'Upsert hook');

        Http::fake([
            'https://bendcase.com/api/status*' => Http::response(['status' => true], 200),
        ]);

        $first = $this->postJson('/api/webhooks/domains', [
            'domain' => 'bendcase.com',
            'domain_type' => 1,
            'api_key' => 'site-key-1',
            'notes' => 'keep-me',
        ], [
            'X-Webhook-Secret' => $secret,
        ]);

        $first->assertCreated()
            ->assertJsonPath('message', 'Site registered.')
            ->assertJsonPath('data.created', true);

        $second = $this->postJson('/api/webhooks/domains', [
            'domain' => 'bendcase.com',
            'domain_type' => '1',
            'api_key' => 'site-key-2',
        ], [
            'X-Webhook-Secret' => $secret,
        ]);

        $second->assertOk()
            ->assertJsonPath('message', 'Site already exists; updated.')
            ->assertJsonPath('data.created', false)
            ->assertJsonPath('data.registered', true);

        $this->assertSame(1, Domain::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('domains', [
            'user_id' => $user->id,
            'domain_normalized' => 'bendcase.com',
            'api_key' => 'site-key-2',
            'notes' => 'keep-me',
            'status' => 'active',
        ]);
    }
}
