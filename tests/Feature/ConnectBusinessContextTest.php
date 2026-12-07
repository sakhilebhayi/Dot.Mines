<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\LinkUserFromInfoDot;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamRoleProvisioner;
use App\Sso\MinesProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Http\Middleware\ReportBusinessChoice;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Tests\Support\FakeHub;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\TestCase;

/**
 * R-81: Dot Connect on Dot.Mines, in its narrowest form. Mines stays the authority on who may work in which mine team.
 *
 * Off (the default): nothing is read, written or asked. On: a central sign-in opens the Mines team linked to the InfoDot
 * company the person is working in, and only when they already belong to it; InfoDot's events are recorded and acted
 * on by nothing; no request follows InfoDot during a session. Nobody is ever added to or removed from a team, no role
 * or permission changes, and the invitation rule for new accounts is exactly what it was.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** Who may work where, and as what. */
    private const AUTHORITY_TABLES = ['teams', 'team_user', 'team_invitations', 'roles', 'role_user', 'permissions', 'permission_role'];

    private FakeHub $hub;

    private FakeIdp $idp;

    /** A viewer in the Pit team (where they are working) who is linked to InfoDot. */
    private User $user;

    private Team $pit;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();

        $this->hub = (new FakeHub)->install();
        $this->idp = (new FakeIdp)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        config([
            'dotsso.provisioner' => MinesProvisioner::class,
            'dotsso.enabled' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'mines',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->pit = $this->team('Pit');
        $this->user = User::factory()->create(['email' => 'thandi@example.test', 'email_verified_at' => now()]);
        $this->user->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $this->join($this->pit, $this->user);
        $this->user->forceFill(['current_team_id' => $this->pit->id])->save();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function off(): void
    {
        config(['dotconnect.enabled' => false]);
    }

    private function team(string $name, ?string $infodotCompany = null): Team
    {
        $team = Team::factory()->create(['user_id' => User::factory()->create()->id, 'personal_team' => false, 'name' => $name]);
        $team->forceFill(['infodot_team_uuid' => $infodotCompany])->save();

        return $team;
    }

    private function join(Team $team, User $user, string $role = 'viewer'): void
    {
        $team->users()->attach($user, ['role' => $role]);
        TeamRoleProvisioner::assignRole($user, $team, $role);
    }

    /**
     * What InfoDot answers about the person: the company they are working in and the companies they are in there.
     *
     * @param  list<string>  $companies
     */
    private function infodotSays(?string $active, array $companies = [self::ACME, self::GLOBEX], string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Thandi Test'],
            'active_company_uuid' => $status === 'active' ? $active : null,
            'companies' => $status === 'active' ? array_map(fn (string $uuid): array => [
                'uuid' => $uuid, 'name' => 'Company '.$uuid, 'role' => 'admin', 'infodot_role' => 'owner', 'access' => ['allowed' => true, 'reason' => null],
            ], $companies) : [],
        ];
    }

    private function afterSignIn(?User $user = null): void
    {
        $user ??= $this->user->fresh();

        app(MinesProvisioner::class)->afterSignIn($user, ['sub' => (string) $user->infodot_user_uuid]);
    }

    /** A whole central sign-in, from this app to InfoDot and back, as a browser makes it. */
    private function signInVia(string $email = 'thandi@example.test', string $uuid = self::PERSON): TestResponse
    {
        config(['dotsso.enabled' => true]);

        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $this->idp->approve($authorize, ['sub' => $uuid, 'email' => $email, 'name' => 'Thandi Test']);

        return $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]));
    }

    /**
     * One hash per table. Rows are put in order here, by their own content: not every table has an id column, and
     * nothing here depends on the database's own order.
     *
     * @param  list<string>|null  $tables  null: every table but the package's own record of events
     * @return array<string, string>
     */
    private function ledger(?array $tables = null): array
    {
        $tables ??= array_values(array_filter(
            array_map(fn (array $table): string => (string) $table['name'], Schema::getTables()),
            fn (string $name): bool => $name !== 'dotconnect_events',
        ));
        $state = [];

        foreach ($tables as $name) {
            $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$name] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        ksort($state);

        return $state;
    }

    /**
     * Every account as it stands, less the one thing opening a team may touch on the person it is about (their current
     * team, and when the row was last saved). Everyone else's row is whole.
     *
     * @return list<string>
     */
    private function accounts(User $about): array
    {
        return DB::table('users')->get()->map(function (object $row) use ($about): string {
            $row = (array) $row;

            if ((int) $row['id'] === (int) $about->id) {
                unset($row['current_team_id'], $row['updated_at']);
            }

            return (string) json_encode($row);
        })->sort()->values()->all();
    }

    /**
     * Every Dot Connect cache key read or written while $work ran.
     *
     * @return list<string>
     */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        });
        $work();

        return $keys;
    }

    /** @return list<string> every statement that changed the database while $work ran */
    private function writesDuring(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return $this->writes;
    }

    /** @return list<string> the "Dot Connect" warnings logged while $work ran */
    private function connectWarnings(callable $work): array
    {
        $warnings = [];
        Log::listen(function ($logged) use (&$warnings): void {
            if ($logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect:')) {
                $warnings[] = $logged->message;
            }
        });
        $work();

        return $warnings;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = []): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'mines']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** A signed-in page, a Livewire request, an API request and a guest page. */
    private function ordinaryRequests(): void
    {
        $this->actingAs($this->user->fresh())->get('/dashboard')->assertOk();
        $this->actingAs($this->user->fresh())->post('/livewire/update', ['components' => []]);
        Sanctum::actingAs($this->user->fresh(), ['*']);
        $this->getJson('/api/machines')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get('/')->assertOk();
    }

    // ---- the switch -------------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_mines_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require config_path('dotconnect.php');
        $package = require base_path('packages/dot-connect/config/dotconnect.php');

        $this->assertSame(['platform', 'secret'], array_keys($shipped), 'Mines sets its name and its secret and nothing else.');
        $this->assertSame('mines', $shipped['platform']);
        $this->assertFalse($package['enabled']);
        $this->assertStringContainsString("env('DOTCONNECT_PLATFORM', env('INFODOT_PLATFORM_KEY', 'mines'))", (string) file_get_contents(config_path('dotconnect.php')));
        $this->assertStringContainsString("env('DOTCONNECT_SECRET', env('INFODOT_SERVICE_SECRET'))", (string) file_get_contents(config_path('dotconnect.php')));
        $this->assertMatchesRegularExpression('/^DOTCONNECT_ENABLED=false$/m', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_no_request_reads_a_connect_key_or_asks_infodot(): void
    {
        $this->off();
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $before = $this->ledger();

        $keys = $this->connectCacheKeys(fn () => $this->ordinaryRequests());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame($before['team_user'], $this->ledger()['team_user']);

        foreach (['events' => 'post', 'health' => 'get', 'summary' => 'get', 'records' => 'get', 'open' => 'get'] as $path => $verb) {
            $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'mines'])])->json($verb, '/api/connect/v1/'.$path)->assertNotFound();
        }

        $this->assertSame([], $this->hub->requests, 'a refused Connect route asks InfoDot for nothing, not even its keys');
        $this->assertSame(0, DB::table('dotconnect_events')->count());
    }

    public function test_with_connect_off_a_central_sign_in_reads_no_context_and_opens_no_team(): void
    {
        $this->off();
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $authority = $this->ledger(self::AUTHORITY_TABLES);

        $keys = $this->connectCacheKeys(function (): void {
            $writes = $this->writesDuring(fn () => $this->afterSignIn());
            $this->assertSame([], $writes);
            $this->signInVia()->assertRedirect('/dashboard');
        });

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame($authority, $this->ledger(self::AUTHORITY_TABLES));
    }

    public function test_with_connect_off_a_team_switch_is_not_reported_to_infodot(): void
    {
        $this->off();
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::GLOBEX);

        $this->actingAs($this->user->fresh())->put('/current-team', ['team_id' => $linked->id])->assertRedirect();

        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame([], $this->hub->chosen);
    }

    // ---- where it runs, and where it never does ---------------------------------------------------

    public function test_no_request_middleware_follows_and_no_route_or_group_carries_one(): void
    {
        foreach (['FollowBusinessContext', 'FollowInfoDotContext'] as $name) {
            $this->assertFalse(class_exists('App\\Http\\Middleware\\'.$name), 'Dot.Mines has no in-session follow.');
        }
        $this->assertFalse(class_exists('App\\Actions\\Ecosystem\\SyncTeamsFromInfoDot'), 'Dot.Mines never takes a membership from InfoDot.');
        $this->assertFalse(class_exists('App\\Actions\\Ecosystem\\FollowInfoDotContext'));

        // The package adds one thing to the web group, its own report of the team chosen in the switcher. This app adds nothing.
        $isConnect = fn (mixed $m): bool => is_string($m) && (str_contains($m, 'Dot\\Connect') || str_contains($m, 'dotconnect') || str_contains($m, 'Follow'));

        foreach (Route::getMiddlewareGroups() as $group => $stack) {
            $this->assertSame($group === 'web' ? [ReportBusinessChoice::class] : [], array_values(array_filter($stack, $isConnect)), $group);
        }

        // Every route's real, resolved stack: the package's own server-to-server routes carry the pass check; nothing else
        // carries anything of Connect's but the web group's report, and no route anywhere carries a follow.
        $routes = collect(Route::getRoutes()->getRoutes());
        $this->assertGreaterThan(100, $routes->count());

        foreach ($routes as $route) {
            /** @var RoutingRoute $route */
            $connect = array_values(array_filter(Route::gatherRouteMiddleware($route), $isConnect));
            $own = str_starts_with((string) $route->getName(), 'dotconnect.');

            foreach ($connect as $middleware) {
                $this->assertStringNotContainsString('Follow', $middleware, $route->uri());

                if ($own) {
                    $this->assertTrue(str_ends_with($middleware, 'ThrottleRequests:dotconnect') || str_starts_with($middleware, RequirePass::class), $route->uri().' '.$middleware);
                } else {
                    $this->assertSame(ReportBusinessChoice::class, $middleware, $route->uri());
                }
            }

            if ($own) {
                $this->assertNotEmpty(array_filter($connect, fn (string $m): bool => str_starts_with($m, RequirePass::class)), $route->uri().' must need a pass InfoDot signed');
            }
        }

        // Livewire carries nothing of Connect's from request to request.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertSame([], array_values(array_filter($persistent, $isConnect)));

        // No middleware priority was added for it either.
        $this->assertSame([], array_values(array_filter($this->app['router']->middlewarePriority, $isConnect)));

        // The only routes that speak Connect are the package's own.
        $own = $routes->filter(fn (RoutingRoute $r): bool => str_starts_with((string) $r->getName(), 'dotconnect.') || str_starts_with($r->uri(), 'api/connect'))
            ->map(fn (RoutingRoute $r): string => $r->uri())->sort()->values()->all();
        $this->assertSame(['api/connect/v1/events', 'api/connect/v1/health', 'api/connect/v1/open', 'api/connect/v1/records', 'api/connect/v1/summary'], $own);
    }

    public function test_with_connect_on_no_page_livewire_or_api_request_does_any_connect_work(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        // Even for someone InfoDot would send elsewhere, or has suspended: a person on shift is never moved under them.
        $this->infodotSays(self::ACME, status: 'suspended');
        $before = $this->ledger();

        $keys = $this->connectCacheKeys(fn () => $this->ordinaryRequests());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame($before['team_user'], $this->ledger()['team_user']);
        $this->assertSame($before['role_user'], $this->ledger()['role_user']);
    }

    // ---- sign-in ----------------------------------------------------------------------------------

    public function test_sign_in_opens_the_linked_team_the_person_already_belongs_to_and_touches_nothing_else(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $before = $this->ledger();
        $accounts = $this->accounts($this->user);

        $writes = $this->writesDuring(fn () => $this->afterSignIn());

        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);
        $this->assertCount(1, $writes, 'one statement: the person\'s own current team');
        $this->assertMatchesRegularExpression('/^update "users" set "current_team_id" = \?, "updated_at" = \? where "id" = \?$/', $writes[0]);

        $after = $this->ledger();
        unset($before['users'], $after['users']);
        $this->assertSame($before, $after, 'no membership, role, permission, team or any other row changed');
        $this->assertSame($accounts, $this->accounts($this->user));
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_a_whole_central_sign_in_opens_the_linked_team_once_the_person_is_signed_in(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $authority = $this->ledger(self::AUTHORITY_TABLES);

        $this->signInVia()->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);
        $this->assertSame($authority, $this->ledger(self::AUTHORITY_TABLES));
    }

    public function test_it_is_the_older_sign_ins_own_rule_and_code_not_a_second_version(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $seen = [];

        $this->app->bind(LinkUserFromInfoDot::class, function () use (&$seen): LinkUserFromInfoDot {
            return new class($seen) extends LinkUserFromInfoDot
            {
                /** @param  list<array<string, mixed>>  $seen */
                public function __construct(private array &$seen) {}

                #[\Override]
                public function selectTeam(User $user, array $identity): void
                {
                    $this->seen[] = $identity;
                    parent::selectTeam($user, $identity);
                }
            };
        });

        $this->afterSignIn();

        $this->assertSame([['current_team_uuid' => self::ACME]], $seen, 'only the company the person is working in is handed over: no companies, no roles');
        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);

        $source = (string) file_get_contents(app_path('Sso/MinesProvisioner.php'));
        foreach (['switchTeam', 'attach(', 'detach(', 'sync(', 'assignRole', "['companies']", 'infodot_role', 'team_user', 'current_team_id'] as $never) {
            $this->assertStringNotContainsString($never, $source, 'MinesProvisioner must not hold its own version: '.$never);
        }
    }

    public function test_a_linked_team_the_person_does_not_belong_to_is_never_opened_or_joined(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->infodotSays(self::ACME);
        $before = $this->ledger();

        $writes = $this->writesDuring(fn () => $this->afterSignIn());

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->ledger());
        $this->assertFalse($this->user->fresh()->belongsToTeam($linked), 'InfoDot calls them an owner of that company; Mines decides who works in the team');
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_an_unlinked_company_or_no_active_company_changes_nothing(): void
    {
        $other = $this->team('North Shaft');
        $this->join($other, $this->user);
        $before = $this->ledger();

        foreach ([self::GLOBEX, null, 'not-a-uuid'] as $active) {
            Cache::flush();
            $this->infodotSays($active);

            $writes = $this->writesDuring(fn () => $this->afterSignIn());

            $this->assertSame([], $writes, (string) $active);
            $this->assertSame($before, $this->ledger(), (string) $active);
        }

        $this->assertSame(3, $this->hub->hits['context']);
    }

    public function test_the_team_already_open_is_not_written_again(): void
    {
        $this->pit->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $this->infodotSays(self::ACME);
        $before = $this->ledger();

        $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()));
        $this->assertSame($before, $this->ledger());
    }

    public function test_someone_infodot_has_suspended_or_does_not_know_is_left_exactly_as_they_are(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $before = $this->ledger();

        foreach (['suspended', 'unverified'] as $status) {
            Cache::flush();
            $this->infodotSays(self::ACME, status: $status);
            // Even an answer that still named a company would not be followed.
            $this->hub->people[self::PERSON]['active_company_uuid'] = self::ACME;

            $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()), $status);
            $this->assertSame($before, $this->ledger(), $status);
        }

        Cache::flush();
        $this->hub->people = [];
        $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()));
        $this->assertSame($before, $this->ledger());
        $this->assertSame(3, $this->hub->hits['context']);

        // And a whole sign-in by a suspended person completes here as it does today (InfoDot's own sign-in is what refuses them).
        Cache::flush();
        $this->infodotSays(self::ACME, status: 'suspended');
        $this->signInVia()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->user);
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame($before['team_user'], $this->ledger()['team_user']);
    }

    public function test_sign_in_still_completes_with_one_warning_when_infodot_cannot_be_asked(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $this->infodotSays(self::ACME);
        $this->hub->down = true;
        $authority = $this->ledger(self::AUTHORITY_TABLES);

        $warnings = $this->connectWarnings(function (): void {
            $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()));
        });
        $this->assertSame(['Dot Connect: the business context could not be read at sign-in.'], $warnings);

        // The same with no secret on the host: InfoDot is not asked at all.
        $this->hub->down = false;
        config(['dotconnect.secret' => null]);
        $asked = count($this->hub->requests);
        $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()));
        $this->assertCount($asked, $this->hub->requests);

        // And the whole sign-in, with InfoDot's Connect side down, lands exactly where it does with the switch off.
        config(['dotconnect.secret' => Str::random(40)]);
        $this->hub->down = true;
        $this->signInVia()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->user);
        $this->assertSame($this->pit->id, $this->user->fresh()->current_team_id);
        $this->assertSame($authority, $this->ledger(self::AUTHORITY_TABLES));
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone_and_infodot_is_not_asked(): void
    {
        $this->user->forceFill(['infodot_user_uuid' => null])->save();
        $before = $this->ledger();

        $keys = $this->connectCacheKeys(fn () => $this->afterSignIn());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame($before, $this->ledger());
    }

    public function test_nothing_about_the_person_but_their_infodot_id_is_sent_to_infodot(): void
    {
        $this->infodotSays(self::ACME);

        $this->afterSignIn();

        $this->assertCount(1, $this->hub->requests);
        $request = $this->hub->requests[0];
        $this->assertSame('GET', $request->method());
        $this->assertSame(FakeHub::URL.'/api/connect/v1/people/'.self::PERSON.'/context', $request->url());
        $this->assertSame(['mines'], $request->header('X-Dot-Platform'));
        $this->assertStringNotContainsString('thandi', $request->url().$request->body());
    }

    // ---- the invitation rule ----------------------------------------------------------------------

    public function test_an_invited_person_is_admitted_exactly_as_before_and_the_invitation_alone_adds_them(): void
    {
        $newcomer = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $linked = $this->team('North Shaft', self::ACME);
        $linked->teamInvitations()->create(['email' => 'new.hire@example.test', 'role' => 'viewer']);
        // InfoDot says the newcomer owns the company this team is linked to, and is working in it.
        $this->infodotSays(self::ACME, person: $newcomer);
        $teams = Team::count();

        $this->signInVia('new.hire@example.test', $newcomer)->assertRedirect();

        $user = User::where('email', 'new.hire@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($newcomer, $user->infodot_user_uuid);
        $this->assertNull($user->current_team_id, 'sign-in never picks a team the person is not in');
        $this->assertFalse($user->belongsToTeam($linked), 'the invitation itself adds the person, not the sign-in and not InfoDot');
        $this->assertSame(0, DB::table('team_user')->where('user_id', $user->id)->count());
        $this->assertSame(0, $user->roles()->count());
        $this->assertSame($teams, Team::count());
    }

    public function test_an_uninvited_person_is_still_refused_and_infodot_is_not_asked_about_their_companies(): void
    {
        $stranger = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $this->team('North Shaft', self::ACME);
        $this->infodotSays(self::ACME, person: $stranger);
        $before = $this->ledger();

        $keys = $this->connectCacheKeys(function () use ($stranger): void {
            $this->signInVia('stranger@example.test', $stranger)->assertStatus(403);
        });

        $this->assertGuest();
        $this->assertSame([], $keys);
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, User::where('email', 'stranger@example.test')->count());
        $this->assertSame($before, $this->ledger());
    }

    public function test_the_invitation_door_closed_stays_closed_with_connect_on(): void
    {
        config(['dotsso.accept_invited' => false]);
        $newcomer = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $linked = $this->team('North Shaft', self::ACME);
        $linked->teamInvitations()->create(['email' => 'new.hire@example.test', 'role' => 'viewer']);
        $this->infodotSays(self::ACME, person: $newcomer);

        $this->signInVia('new.hire@example.test', $newcomer)->assertStatus(403);

        $this->assertGuest();
        $this->assertSame(0, User::where('email', 'new.hire@example.test')->count());
        $this->assertSame(0, $this->hub->hits['context']);
    }

    // ---- events -----------------------------------------------------------------------------------

    public function test_every_kind_of_event_is_recorded_and_changes_nothing_at_all(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user, 'admin');
        $elsewhere = $this->team('South Pit', self::GLOBEX);
        // InfoDot's side says the opposite of everything Mines holds: not in ACME any more, working in GLOBEX.
        $this->infodotSays(self::GLOBEX, [self::GLOBEX]);
        $before = $this->ledger();

        $events = [
            [ConnectEventReceived::MEMBER_ADDED, self::GLOBEX, self::PERSON, ['role' => 'admin']],
            [ConnectEventReceived::MEMBER_REMOVED, self::ACME, self::PERSON, []],
            [ConnectEventReceived::MEMBER_ROLE_CHANGED, self::ACME, self::PERSON, ['role' => 'viewer', 'infodot_role' => 'member']],
            [ConnectEventReceived::COMPANY_CREATED, '33333333-3333-4333-8333-333333333333', null, ['name' => 'Initech']],
            [ConnectEventReceived::COMPANY_UPDATED, self::ACME, null, ['name' => 'Renamed in InfoDot']],
            [ConnectEventReceived::COMPANY_CLOSED, self::ACME, null, []],
            [ConnectEventReceived::ACTIVE_BUSINESS_CHANGED, self::GLOBEX, self::PERSON, []],
            ['something.new', self::ACME, self::PERSON, ['anything' => true]],
        ];

        $constants = array_values((new \ReflectionClass(ConnectEventReceived::class))->getConstants());
        $this->assertSame([], array_values(array_diff($constants, array_column($events, 0))), 'every event type the package names is delivered here');

        $writes = $this->writesDuring(function () use ($events, $before): void {
            foreach ($events as $at => [$type, $company, $person, $data]) {
                $this->deliverEvent($type, $company, $person, $data)->assertOk()->assertJson(['status' => 'accepted']);

                $this->assertSame($before, $this->ledger(), $type);
                $this->assertSame($at + 1, DB::table('dotconnect_events')->where('applied', true)->count(), $type);
            }
        });

        $this->assertCount(count($events), $writes);
        foreach ($writes as $sql) {
            $this->assertStringStartsWith('insert into "dotconnect_events"', $sql);
        }

        $person = $this->user->fresh();
        $this->assertSame($this->pit->id, $person->current_team_id, 'nobody is switched under themselves: an operator may be on shift');
        $this->assertTrue($person->belongsToTeam($linked));
        $this->assertFalse($person->belongsToTeam($elsewhere));
        $this->assertSame('admin', DB::table('team_user')->where('team_id', $linked->id)->where('user_id', $person->id)->value('role'));
        $this->assertSame('North Shaft', $linked->fresh()->name);
        $this->assertSame(0, $this->hub->hits['context'], 'an event is not even a prompt to ask InfoDot');
    }

    public function test_no_listener_acts_on_a_connect_event(): void
    {
        $this->assertSame([], Event::getListeners(ConnectEventReceived::class), 'the package records the event itself; Mines acts on none of them');

        foreach (glob(app_path('Listeners/*.php')) ?: [] as $file) {
            $this->assertStringNotContainsString('ConnectEventReceived', (string) file_get_contents($file), basename($file));
        }
        $this->assertStringNotContainsString('ConnectEventReceived', (string) file_get_contents(app_path('Providers/AppServiceProvider.php')));
    }

    public function test_an_event_is_recorded_once_and_a_repeat_is_acknowledged(): void
    {
        $body = [
            'id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 5,
            'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String(),
        ];
        $send = fn (): TestResponse => $this->flushHeaders()
            ->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'mines']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', $body);

        $send()->assertOk()->assertJson(['status' => 'accepted']);
        $send()->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, DB::table('dotconnect_events')->count());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $before = $this->ledger();
        $body = ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()];

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'mines', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', $body)->assertForbidden();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'pulse']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', $body)->assertUnauthorized();
        $this->flushHeaders()->postJson('/api/connect/v1/events', $body)->assertUnauthorized();
        // A Mines session or API token is not a pass.
        Sanctum::actingAs($this->user->fresh(), ['*']);
        $this->flushHeaders()->postJson('/api/connect/v1/events', $body)->assertUnauthorized();

        $this->assertSame(0, DB::table('dotconnect_events')->count());
        $this->assertSame($before, $this->ledger());
    }

    // ---- the package's own report of a team switch ------------------------------------------------

    public function test_with_connect_on_a_team_switch_made_here_is_reported_and_stands_whatever_infodot_answers(): void
    {
        $linked = $this->team('North Shaft', self::ACME);
        $this->join($linked, $this->user);
        $unlinked = $this->team('Workshop');
        $this->join($unlinked, $this->user);
        $this->infodotSays(self::GLOBEX);
        $authority = $this->ledger(['team_user', 'team_invitations', 'roles', 'role_user', 'permissions', 'permission_role']);

        // A linked team: InfoDot is told, after the answer has been sent.
        $this->actingAs($this->user->fresh())->put('/current-team', ['team_id' => $linked->id])->assertRedirect();
        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);
        $this->assertSame([['person' => self::PERSON, 'company' => self::ACME]], $this->hub->chosen);

        // A team with no InfoDot company: nothing is sent.
        $asked = count($this->hub->requests);
        $this->actingAs($this->user->fresh())->put('/current-team', ['team_id' => $unlinked->id])->assertRedirect();
        $this->assertSame($unlinked->id, $this->user->fresh()->current_team_id);
        $this->assertCount($asked, $this->hub->requests);

        // InfoDot down: the switch here stands.
        $this->hub->down = true;
        $this->actingAs($this->user->fresh())->put('/current-team', ['team_id' => $linked->id])->assertRedirect();
        $this->assertSame($linked->id, $this->user->fresh()->current_team_id);

        // A team the person is not in is refused by Mines as always, and nothing is reported.
        $asked = count($this->hub->requests);
        $foreign = $this->team('South Pit', self::GLOBEX);
        $this->actingAs($this->user->fresh())->put('/current-team', ['team_id' => $foreign->id])->assertForbidden();
        $this->assertCount($asked, $this->hub->requests);

        $this->assertSame($authority, $this->ledger(['team_user', 'team_invitations', 'roles', 'role_user', 'permissions', 'permission_role']));
    }
}
