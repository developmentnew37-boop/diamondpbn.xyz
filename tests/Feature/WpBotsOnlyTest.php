<?php

namespace Tests\Feature;

use App\Jobs\SyncWpBotsOnlyJob;
use App\Jobs\ToggleWpBotsOnlyJob;
use App\Models\User;
use App\Models\WpSite;
use App\Services\WpApiService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WpBotsOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('wp_sites');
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

        Schema::create('wp_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->unsignedBigInteger('wp_site_import_id')->nullable();
            $table->unsignedBigInteger('wp_site_category_id')->nullable();
            $table->string('domain');
            $table->string('domain_normalized')->index();
            $table->string('api_url', 500);
            $table->string('api_key')->nullable();
            $table->string('status', 20)->default('inactive');
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_health_error')->nullable();
            $table->boolean('block_inspect')->nullable();
            $table->timestamp('block_inspect_synced_at')->nullable();
            $table->boolean('block_inspect_supported')->default(true);
            $table->boolean('bots_only')->nullable();
            $table->boolean('bots_only_desired')->nullable();
            $table->timestamp('bots_only_synced_at')->nullable();
            $table->boolean('bots_only_supported')->default(true);
            $table->text('bots_only_last_error')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function test_bot_settings_page_lists_owned_sites(): void
    {
        Queue::fake();
        Http::fake();

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'alpha.example');

        $this->actingAs($user)
            ->get('/wp-sites/bot-settings')
            ->assertOk()
            ->assertSee('Bot Settings')
            ->assertSee('How site status works')
            ->assertSee($site->domain)
            ->assertSee('Unknown');
    }

    public function test_toggle_saves_desired_state_and_queues_job(): void
    {
        Queue::fake();

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'beta.example');

        $this->actingAs($user)
            ->post('/wp-sites/'.$site->id.'/toggle-bots-only', ['bots_only' => 1])
            ->assertRedirect('/wp-sites/bot-settings');

        $site->refresh();
        $this->assertTrue((bool) $site->bots_only_desired);
        $this->assertTrue($site->botsOnlyPending());

        Queue::assertPushed(ToggleWpBotsOnlyJob::class, fn (ToggleWpBotsOnlyJob $job) => $job->site->id === $site->id);
    }

    public function test_job_stores_remote_bots_only_value(): void
    {
        Http::fake([
            '*/settings/bots-only' => Http::response([
                'status' => true,
                'bots_only' => true,
                'message' => 'Bots-only setting enabled.',
            ], 200),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'gamma.example', ['bots_only_desired' => true]);

        (new ToggleWpBotsOnlyJob($site))->handle(app(WpApiService::class));

        $site->refresh();
        $this->assertTrue((bool) $site->bots_only);
        $this->assertNull($site->bots_only_desired);
        $this->assertTrue((bool) $site->bots_only_supported);
        $this->assertNull($site->bots_only_last_error);
    }

    public function test_job_marks_unsupported_only_for_missing_rest_route(): void
    {
        Http::fake([
            '*/settings/bots-only' => Http::response([
                'code' => 'rest_no_route',
                'message' => 'No route was found matching the URL and request method.',
            ], 404),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'delta.example', ['bots_only_desired' => true]);

        (new ToggleWpBotsOnlyJob($site))->handle(app(WpApiService::class));

        $site->refresh();
        $this->assertFalse((bool) $site->bots_only_supported);
        $this->assertNull($site->bots_only_desired);
        $this->assertNotNull($site->bots_only_last_error);
    }

    public function test_html_404_stays_retryable_unknown(): void
    {
        Http::fake([
            '*/settings/bots-only' => Http::response('<html>Not Found</html>', 404),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'epsilon.example', ['bots_only_desired' => true]);

        try {
            (new ToggleWpBotsOnlyJob($site))->handle(app(WpApiService::class));
            $this->fail('Expected the job to throw on HTML 404.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('404', $e->getMessage());
        }

        $site->refresh();
        $this->assertTrue((bool) $site->bots_only_supported);
        $this->assertNull($site->bots_only);
        $this->assertTrue((bool) $site->bots_only_desired);
        $this->assertNotNull($site->bots_only_last_error);
    }

    public function test_status_false_is_treated_as_failure(): void
    {
        Http::fake([
            '*/settings/bots-only' => Http::response([
                'status' => false,
                'message' => 'Unable to update bots-only.',
            ], 200),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'zeta.example', ['bots_only_desired' => false]);

        try {
            (new ToggleWpBotsOnlyJob($site))->handle(app(WpApiService::class));
            $this->fail('Expected the job to throw when status is false.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to update bots-only.', $e->getMessage());
        }

        $site->refresh();
        $this->assertNull($site->bots_only);
        $this->assertFalse((bool) $site->bots_only_desired);
    }

    public function test_sync_updates_when_status_includes_bots_only(): void
    {
        Http::fake([
            '*/status' => Http::response([
                'status' => true,
                'message' => 'API is operational.',
                'bots_only' => true,
            ], 200),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'eta.example');

        (new SyncWpBotsOnlyJob($site))->handle(app(WpApiService::class));

        $site->refresh();
        $this->assertTrue((bool) $site->bots_only);
        $this->assertNotNull($site->bots_only_synced_at);
        $this->assertTrue((bool) $site->bots_only_supported);
    }

    public function test_sync_keeps_last_toggle_when_status_omits_bots_only(): void
    {
        Http::fake([
            '*/status' => Http::response([
                'status' => true,
                'message' => 'API is operational.',
            ], 200),
        ]);

        $user = $this->makeUser();
        $site = $this->makeSite($user, 'theta.example', [
            'bots_only' => false,
            'bots_only_synced_at' => now()->subHour(),
        ]);

        (new SyncWpBotsOnlyJob($site))->handle(app(WpApiService::class));

        $site->refresh();
        $this->assertFalse((bool) $site->bots_only);
        $this->assertTrue((bool) $site->bots_only_supported);
    }

    public function test_enable_all_includes_unsupported_active_sites(): void
    {
        Queue::fake();

        $user = $this->makeUser();
        $unsupported = $this->makeSite($user, 'iota.example', [
            'bots_only_supported' => false,
        ]);
        $this->makeSite($user, 'kappa.example', ['status' => 'inactive']);

        $this->actingAs($user)
            ->post('/wp-sites/bot-settings/toggle-all', ['bots_only' => 1])
            ->assertRedirect('/wp-sites/bot-settings');

        $unsupported->refresh();
        $this->assertTrue((bool) $unsupported->bots_only_desired);
        Queue::assertPushed(ToggleWpBotsOnlyJob::class, 1);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'role' => 'superadmin',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeSite(User $user, string $domain, array $overrides = []): WpSite
    {
        return WpSite::create(array_merge([
            'user_id' => $user->id,
            'domain' => $domain,
            'domain_normalized' => WpSite::normalizeDomain($domain),
            'api_url' => 'https://'.$domain.'/wp-json/pbn-hidden-link-manager/v1',
            'api_key' => 'test-key',
            'status' => 'active',
        ], $overrides));
    }
}
