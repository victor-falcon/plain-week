<?php

use App\Agents\AgentAccess;
use App\Enums\TaskColor;
use App\Models\User;
use App\Support\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Tests\Support\Mcp\ServerWithPlannerTool;

uses(RefreshDatabase::class);

beforeEach(function () {
    usePassportKeys();
});

test('a personal token authenticates the MCP server', function () {
    $user = User::factory()->create();

    mcp(personalToken($user), 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'test', 'version' => '1.0'],
    ])
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Plain Week')
        ->assertJsonPath('result.serverInfo.version', AppVersion::current())
        ->assertJsonPath('result.instructions', fn (string $text) => str_contains($text, '<series id>:<YYYY-MM-DD>'));
});

test('the server lists get_profile as a read-only tool', function () {
    $user = User::factory()->create();

    $tools = collect(mcp(personalToken($user), 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools)->toHaveKey('get_profile')
        ->and($tools['get_profile']['annotations']['readOnlyHint'])->toBeTrue();
});

test('get_profile returns the user, their time zone and today there', function () {
    Date::setTestNow('2026-11-20 23:30:00'); // UTC: already Saturday in Madrid
    $user = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'timezone' => 'Europe/Madrid']);

    mcp(personalToken($user), 'tools/call', ['name' => 'get_profile'])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent', [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'timezone' => 'Europe/Madrid',
            'today' => '2026-11-21',
            'weekday' => 'Saturday',
            'app_version' => AppVersion::current(),
            'sync_access' => true,
            'labels' => [
                ['color' => 'pink', 'name' => 'Pink', 'custom' => false],
                ['color' => 'yellow', 'name' => 'Yellow', 'custom' => false],
                ['color' => 'black', 'name' => 'Black', 'custom' => false],
                ['color' => 'grey', 'name' => 'Grey', 'custom' => false],
                ['color' => 'cornflower', 'name' => 'Cornflower', 'custom' => false],
                ['color' => 'mango', 'name' => 'Mango', 'custom' => false],
                ['color' => 'green', 'name' => 'Green', 'custom' => false],
                ['color' => 'lilac', 'name' => 'Lilac', 'custom' => false],
            ],
            'plans_url' => null,
        ]);
});

test('get_profile returns the label names the user gave their colors', function () {
    $user = User::factory()->create();
    // An empty name is the default one.
    nameLabels($user, ['cornflower' => 'Personal', 'mango' => '  Deep   work ', 'pink' => '']);
    nameLabels(User::factory()->create(), ['green' => 'Not mine']);

    $labels = collect(mcp(personalToken($user), 'tools/call', ['name' => 'get_profile'])
        ->assertOk()
        ->json('result.structuredContent.labels'))->keyBy('color');

    expect($labels->keys()->all())->toBe(['pink', 'yellow', 'black', 'grey', 'cornflower', 'mango', 'green', 'lilac'])
        ->and($labels['cornflower'])->toBe(['color' => 'cornflower', 'name' => 'Personal', 'custom' => true])
        ->and($labels['mango'])->toBe(['color' => 'mango', 'name' => 'Deep work', 'custom' => true])
        ->and($labels['pink'])->toBe(['color' => 'pink', 'name' => 'Pink', 'custom' => false])
        ->and($labels['green'])->toBe(['color' => 'green', 'name' => 'Green', 'custom' => false]);
});

test('the default label names match the client\'s English color names', function () {
    $strings = file_get_contents(resource_path('js/lang/en/planner.ts'));

    foreach (TaskColor::cases() as $color) {
        expect($strings)->toContain("'planner.color".ucfirst($color->value)."': '{$color->defaultName()}'");
    }
});

test('get_profile and the color parameter point the agent at the label names', function () {
    $tools = collect(mcp(personalToken(User::factory()->create()), 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools['get_profile']['description'])->toContain('`labels`')->toContain('"Personal"');

    foreach (['create_tasks' => 'properties.tasks.items.properties.color', 'update_task' => 'properties.color', 'search_tasks' => 'properties.color'] as $tool => $path) {
        $color = data_get($tools[$tool]['inputSchema'], $path);

        expect($color['description'])->toContain('label names')->toContain('`get_profile`')
            ->and($color['enum'])->toContain('cornflower')->not->toContain('Personal');
    }
});

test('get_profile falls back to the app time zone before the first sync', function () {
    $user = User::factory()->create(['timezone' => null]);

    mcp(personalToken($user), 'tools/call', ['name' => 'get_profile'])
        ->assertJsonPath('result.structuredContent.timezone', config('app.timezone'));
});

test('a revoked personal token stops working', function () {
    $user = User::factory()->create();
    $token = personalToken($user);
    $id = $user->tokens()->sole()->getKey();

    app(AgentAccess::class)->revokePersonalToken($user, $id);

    mcp($token, 'tools/list')->assertUnauthorized();
});

test('a rejected bearer token answers 401 without reporting an error', function (Closure $rejectedToken) {
    Exceptions::fake();

    mcp($rejectedToken(User::factory()->create()), 'tools/list')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

    Exceptions::assertNothingReported();
})->with([
    'revoked' => fn (User $user) => tap(personalToken($user), fn () => app(AgentAccess::class)->revokePersonalToken($user, $user->tokens()->sole()->getKey())),
    // The token's `exp` is checked against the system clock, so the token is issued already expired.
    'expired' => function (User $user) {
        Passport::personalAccessTokensExpireIn(Date::now()->subMinute());

        return personalToken($user);
    },
]);

test('a token signed with another key is still reported', function () {
    Exceptions::fake();
    $token = personalToken(User::factory()->create());

    // As after a restore that lost `storage/oauth-*.key`: the server now verifies with a new key pair.
    $other = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]));
    config(['passport.public_key' => $other['key']]);
    app()->forgetInstance(ResourceServer::class);

    mcp($token, 'tools/list')->assertUnauthorized();

    Exceptions::assertReported(OAuthServerException::class);
});

test('OAuth server errors other than a denied token are still reported', function () {
    Exceptions::fake();

    report(OAuthServerException::serverError('Key mismatch'));

    Exceptions::assertReported(OAuthServerException::class);
});

test('a session cookie does not authenticate the MCP server', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2025-06-18'])
        ->assertUnauthorized();
});

test('the MCP server allows 120 requests a minute per user', function () {
    $token = personalToken(User::factory()->create());

    for ($i = 0; $i < 120; $i++) {
        mcp($token, 'ping')->assertOk();
    }

    mcp($token, 'ping')->assertTooManyRequests();
});

describe('in SaaS mode', function () {
    beforeEach(function () {
        enableSaas();
    });

    test('an account without a plan can connect but tool calls say a plan is needed', function () {
        $user = User::factory()->create();
        $token = personalToken($user);

        mcp($token, 'tools/list')->assertOk();

        // get_profile still answers, so the agent can tell the user why.
        mcp($token, 'tools/call', ['name' => 'get_profile'])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.sync_access', false)
            ->assertJsonPath('result.structuredContent.plans_url', route('billing.plans'));
    });

    test('every other tool answers with the paywall error and the plans link', function () {
        Mcp::web('/mcp-test', ServerWithPlannerTool::class)->middleware('auth:api');
        $token = personalToken(User::factory()->create());

        app('auth')->forgetGuards();
        $this->postJson('/mcp-test', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'planner_tool']], [
            'Authorization' => 'Bearer '.$token,
            'MCP-Protocol-Version' => '2025-06-18',
        ])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'Plain Week needs a paid plan to use your planner from an AI agent. Choose a plan at '.route('billing.plans').' and try again.');
    });

    test('a subscriber calls the other tools', function () {
        Mcp::web('/mcp-test', ServerWithPlannerTool::class)->middleware('auth:api');
        $token = personalToken(weeklySubscriber());

        app('auth')->forgetGuards();
        $this->postJson('/mcp-test', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'planner_tool']], [
            'Authorization' => 'Bearer '.$token,
            'MCP-Protocol-Version' => '2025-06-18',
        ])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.content.0.text', 'Planner data.');
    });

    test('a lifetime account uses the tools', function () {
        $user = User::factory()->create(['lifetime_purchased_at' => now()]);

        mcp(personalToken($user), 'tools/call', ['name' => 'get_profile'])
            ->assertJsonPath('result.structuredContent.sync_access', true)
            ->assertJsonPath('result.structuredContent.plans_url', null);
    });
});
