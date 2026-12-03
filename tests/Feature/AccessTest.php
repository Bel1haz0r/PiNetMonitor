<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    private const REMOTE = ['REMOTE_ADDR' => '203.0.113.7'];

    private const LAN = ['REMOTE_ADDR' => '192.168.1.20'];

    public function test_home_network_is_open_without_a_password(): void
    {
        $this->withServerVariables(self::LAN)->getJson('/api/v1/health')
            ->assertOk()->assertJsonPath('app', 'PiNetMonitor')->assertJsonPath('via', 'local');
    }

    public function test_remote_over_plain_http_is_refused_even_with_a_valid_token(): void
    {
        [, $plain] = ApiToken::issue('phone');
        $this->withServerVariables(self::REMOTE)->withToken($plain)->getJson('/api/v1/health')->assertStatus(403);
    }

    public function test_remote_over_https_needs_a_credential(): void
    {
        $this->withServerVariables(self::REMOTE)->getJson('https://localhost/api/v1/health')->assertStatus(401);
        $this->withServerVariables(self::REMOTE)->get('https://localhost/')->assertStatus(401);
    }

    public function test_remote_with_a_token_gets_in_and_a_revoked_token_does_not(): void
    {
        [$row, $plain] = ApiToken::issue('phone');
        $first = $this->withServerVariables(self::REMOTE)->withToken($plain)->getJson('https://localhost/api/v1/health')
            ->assertOk()->assertJsonPath('via', 'remote');
        $this->assertNotNull($row->fresh()->last_used_at);

        // Same installation id on every call: that is how a client matches its two addresses.
        $again = $this->withServerVariables(self::LAN)->getJson('/api/v1/health');
        $this->assertSame($first->json('instance_id'), $again->json('instance_id'));

        $row->delete();
        $this->withServerVariables(self::REMOTE)->withToken($plain)->getJson('https://localhost/api/v1/health')->assertStatus(401);
    }

    public function test_a_forwarding_header_cannot_make_a_remote_caller_local(): void
    {
        $this->withServerVariables(self::REMOTE)->withHeader('X-Forwarded-For', '192.168.1.5')
            ->getJson('https://localhost/api/v1/health')->assertStatus(401);
    }

    public function test_repeated_wrong_tokens_are_locked_out(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(self::REMOTE)->withToken('pnm_wrong'.$i)->getJson('https://localhost/api/v1/health')->assertStatus(401);
        }
        [, $plain] = ApiToken::issue('phone');
        $this->withServerVariables(self::REMOTE)->withToken($plain)->getJson('https://localhost/api/v1/health')->assertStatus(429);
    }

    public function test_password_applies_on_the_home_network_too_and_a_token_is_an_alternative(): void
    {
        config(['monitor.password' => 'secret-pass']);
        $this->withServerVariables(self::LAN)->getJson('/api/v1/health')->assertStatus(401)->assertHeader('WWW-Authenticate');
        $this->withServerVariables(self::LAN)->withBasicAuth('x', 'secret-pass')->getJson('/api/v1/health')->assertOk();
        [, $plain] = ApiToken::issue('phone');
        $this->withServerVariables(self::LAN)->withToken($plain)->getJson('/api/v1/health')->assertOk();
    }

    public function test_tokens_are_issued_once_listed_without_secret_and_revoked(): void
    {
        $created = $this->withServerVariables(self::LAN)->postJson('/api/v1/access/tokens', ['name' => 'My phone'])->assertOk();
        $plain = $created->json('token');
        $this->assertStringStartsWith('pnm_', $plain);

        $list = $this->withServerVariables(self::LAN)->getJson('/api/v1/access')->assertOk();
        $this->assertCount(1, $list->json('tokens'));
        $this->assertStringNotContainsString($plain, $list->getContent());
        $this->assertArrayNotHasKey('token_hash', $list->json('tokens.0'));

        $this->withServerVariables(self::LAN)->deleteJson('/api/v1/access/tokens/'.$created->json('id'))->assertOk();
        $this->assertSame(0, ApiToken::query()->count());
    }

    public function test_the_unversioned_api_path_is_gone(): void
    {
        $this->withServerVariables(self::LAN)->getJson('/api/status')->assertStatus(404);
    }
}
