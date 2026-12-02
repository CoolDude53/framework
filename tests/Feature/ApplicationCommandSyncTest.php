<?php

use Discord\Discord;
use Discord\Http\DriverInterface;
use Discord\Http\Http;
use Discord\Http\Request;
use Discord\Parts\Application\Application;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Interactions\Command\Command as DiscordCommand;
use Illuminate\Support\Collection;
use Laracord\Commands\ContextMenu;
use Laracord\Commands\SlashCommand;
use Laracord\Laracord;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use React\Dns\Config\Config as DnsConfig;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

class ApplicationCommandTestDiscord extends Discord
{
    private bool $offlineDriverInstalled = false;

    protected function resolveOptions(array $options = []): array
    {
        $options += ['dnsConfig' => new DnsConfig];
        $options['socket_options'] = ['dns' => false] + ($options['socket_options'] ?? []);

        return parent::resolveOptions($options);
    }

    public function getHttpClient(): Http
    {
        $http = parent::getHttpClient();

        if (! $this->offlineDriverInstalled) {
            $http->setDriver(new ApplicationCommandTestHttpDriver(
                static fn (string $method, string $url) => throw new LogicException("Unexpected offline HTTP request: {$method} {$url}"),
                ['/gateway/bot', '/applications/@me'],
            ));
            $this->offlineDriverInstalled = true;
        }

        return $http;
    }

    public function connectWs(): void
    {
        $this->getHttpClient();
    }
}

class ApplicationCommandTestHttpDriver implements DriverInterface
{
    /** @var array<int, array{method: string, url: string, content: mixed}> */
    public array $requests = [];

    public function __construct(private $respond, private array $pendingPaths = []) {}

    public function runRequest(Request $request): PromiseInterface
    {
        foreach ($this->pendingPaths as $path) {
            if (str_ends_with($request->getUrl(), $path)) {
                return (new Deferred)->promise();
            }
        }

        $method = strtoupper($request->getMethod());
        $content = json_decode($request->getContent() ?: 'null', true);
        $this->requests[] = compact('method', 'content') + ['url' => $request->getUrl()];

        try {
            $body = ($this->respond)($method, $request->getUrl(), $content);
        } catch (Throwable $exception) {
            return reject($exception);
        }

        if ($body instanceof PromiseInterface) {
            return $body;
        }

        if ($body instanceof ResponseInterface) {
            return resolve($body);
        }

        return resolve($body === null
            ? new Response(204)
            : new Response(200, ['Content-Type' => 'application/json'], json_encode($body)));
    }
}

class ApplicationCommandTestBot extends Laracord
{
    public function synchronize(Collection $commands): void
    {
        $this->synchronizeApplicationCommands($commands);
    }

    public function synchronizationIsDegraded(): bool
    {
        return $this->hasApplicationCommandSyncFailures();
    }

    public function synchronizationFailures(): array
    {
        return $this->applicationCommandSyncFailures;
    }
}

class ApplicationCommandTestSlash extends SlashCommand
{
    public function __construct(string $name = 'ping', ?string $guild = null)
    {
        $this->name = $name;
        $this->description = 'Pong';
        $this->guild = $guild;
    }

    public function handle(): void
    {
        // Not exercised by synchronization tests.
    }
}

class ApplicationCommandTestContextMenu extends ContextMenu
{
    public function __construct(string $name = 'ping', string $type = 'user', ?string $guild = null)
    {
        $this->name = $name;
        $this->type = $type;
        $this->guild = $guild;
    }

    public function handle(): void
    {
        // Not exercised by synchronization tests.
    }
}

function applicationCommandTestHarness(callable $respond, array $guildIds = []): array
{
    $discord = new ApplicationCommandTestDiscord(['token' => '', 'logger' => new NullLogger]);
    $driver = new ApplicationCommandTestHttpDriver($respond);
    $discord->getHttpClient()->setDriver($driver);
    $discord->application = $discord->getFactory()->part(Application::class, ['id' => '7'], true);

    foreach ($guildIds as $guildId) {
        $guild = $discord->getFactory()->part(Guild::class, [
            'id' => $guildId,
            'name' => "Guild {$guildId}",
            'owner_id' => '1',
        ], true);
        $discord->guilds->pushItem($guild);
    }

    $bot = new ApplicationCommandTestBot(app());
    $bot->discord = $discord;
    $bot->logger = app('log');

    app()->instance('bot', $bot);
    app()->instance(Laracord::class, $bot);

    return [$bot, $driver];
}

function applicationCommandTestResponse(array $payload): array
{
    return array_map(
        fn (array $command, int $index) => [
            'id' => (string) ($index + 100),
            'application_id' => '7',
            ...$command,
        ],
        $payload,
        array_keys($payload),
    );
}

it('bulk overwrites changed global commands and preserves false values', function () {
    [$bot, $driver] = applicationCommandTestHarness(
        fn (string $method, string $url, ?array $content) => $method === 'GET'
            ? []
            : applicationCommandTestResponse($content ?? []),
    );

    $bot->synchronize(collect([new ApplicationCommandTestSlash]));

    $write = collect($driver->requests)->firstWhere('method', 'PUT');

    expect($write)->not->toBeNull()
        ->and($write['url'])->toEndWith('/applications/7/commands')
        ->and($write['content'])->toHaveCount(1)
        ->and($write['content'][0]['name'])->toBe('ping')
        ->and($write['content'][0]['dm_permission'])->toBeFalse()
        ->and($write['content'][0]['nsfw'])->toBeFalse()
        ->and($bot->synchronizationIsDegraded())->toBeFalse();
});

it('waits for a pending bulk overwrite before synchronization returns', function () {
    $write = new Deferred;
    $writeResolved = false;

    [$bot] = applicationCommandTestHarness(function (string $method, string $url, ?array $content) use ($write, &$writeResolved) {
        if ($method === 'GET') {
            return [];
        }

        Loop::futureTick(function () use ($write, $content, &$writeResolved) {
            $writeResolved = true;
            $write->resolve(new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(applicationCommandTestResponse($content ?? [])),
            ));
        });

        return $write->promise();
    });

    $bot->synchronize(collect([new ApplicationCommandTestSlash]));

    expect($writeResolved)->toBeTrue()
        ->and($bot->synchronizationIsDegraded())->toBeFalse();
});

it('does not write an unchanged command scope', function () {
    $existing = [[
        'id' => '100',
        'application_id' => '7',
        'name' => 'ping',
        'description' => 'Pong',
        'type' => DiscordCommand::CHAT_INPUT,
        'options' => [],
        'dm_permission' => false,
        'nsfw' => false,
    ]];

    [$bot, $driver] = applicationCommandTestHarness(fn () => $existing);

    $bot->synchronize(collect([new ApplicationCommandTestSlash]));

    expect(collect($driver->requests)->where('method', 'PUT'))->toBeEmpty()
        ->and($bot->synchronizationIsDegraded())->toBeFalse();
});

it('separates command identity by type and Discord scope', function () {
    [$bot, $driver] = applicationCommandTestHarness(
        fn (string $method, string $url, ?array $content) => $method === 'GET'
            ? []
            : applicationCommandTestResponse($content ?? []),
        ['10'],
    );

    $bot->synchronize(collect([
        new ApplicationCommandTestSlash('shared'),
        new ApplicationCommandTestContextMenu('shared'),
        new ApplicationCommandTestSlash('shared', '10'),
    ]));

    $writes = collect($driver->requests)->where('method', 'PUT')->values();
    $global = $writes->first(fn (array $request) => ! str_contains($request['url'], '/guilds/'));
    $guild = $writes->first(fn (array $request) => str_contains($request['url'], '/guilds/10/'));

    expect($writes)->toHaveCount(2)
        ->and(array_column($global['content'], 'type'))->toBe([
            DiscordCommand::CHAT_INPUT,
            DiscordCommand::USER,
        ])
        ->and($guild['content'])->toHaveCount(1)
        ->and($guild['content'][0]['type'])->toBe(DiscordCommand::CHAT_INPUT);
});

it('uses an empty overwrite to remove stale commands', function () {
    [$bot, $driver] = applicationCommandTestHarness(function (string $method, string $url, ?array $content) {
        if ($method === 'GET') {
            return applicationCommandTestResponse([[
                'name' => 'stale',
                'description' => 'Old command',
                'type' => DiscordCommand::CHAT_INPUT,
            ]]);
        }

        return applicationCommandTestResponse($content ?? []);
    });

    $bot->synchronize(collect());

    $write = collect($driver->requests)->firstWhere('method', 'PUT');

    expect($write['content'])->toBe([])
        ->and($bot->synchronizationIsDegraded())->toBeFalse();
});

it('continues synchronizing other scopes after a read failure', function () {
    [$bot, $driver] = applicationCommandTestHarness(function (string $method, string $url, ?array $content) {
        if ($method === 'GET' && ! str_contains($url, '/guilds/')) {
            throw new RuntimeException('Global read failed');
        }

        return $method === 'GET' ? [] : applicationCommandTestResponse($content ?? []);
    }, ['10']);

    $bot->synchronize(collect([
        new ApplicationCommandTestSlash('global'),
        new ApplicationCommandTestSlash('guild', '10'),
    ]));

    $guildWrite = collect($driver->requests)->first(
        fn (array $request) => $request['method'] === 'PUT' && str_contains($request['url'], '/guilds/10/'),
    );

    expect($guildWrite)->not->toBeNull()
        ->and($bot->synchronizationIsDegraded())->toBeTrue()
        ->and($bot->synchronizationFailures())->toHaveCount(1)
        ->and($bot->synchronizationFailures()[0]['scope'])->toBe('global');
});

it('records a rejected overwrite and returns in a degraded state', function () {
    [$bot, $driver] = applicationCommandTestHarness(function (string $method) {
        if ($method === 'PUT') {
            throw new RuntimeException('Discord rejected the payload');
        }

        return [];
    });

    $bot->synchronize(collect([new ApplicationCommandTestSlash]));

    expect(collect($driver->requests)->where('method', 'PUT'))->toHaveCount(1)
        ->and($bot->synchronizationIsDegraded())->toBeTrue()
        ->and($bot->synchronizationFailures())->toHaveCount(1)
        ->and($bot->synchronizationFailures()[0]['scope'])->toBe('global')
        ->and($bot->synchronizationFailures()[0]['exception']->getMessage())->toBe('Discord rejected the payload');
});

it('marks a command for an unavailable guild as degraded', function () {
    [$bot, $driver] = applicationCommandTestHarness(fn () => []);

    $bot->synchronize(collect([new ApplicationCommandTestSlash('guild', '404')]));

    expect($bot->synchronizationIsDegraded())->toBeTrue()
        ->and($bot->synchronizationFailures()[0]['scope'])->toBe('guild 404')
        ->and(collect($driver->requests)->where('method', 'PUT'))->toBeEmpty();
});

it('rejects duplicate command identities without overwriting the scope', function () {
    [$bot, $driver] = applicationCommandTestHarness(fn () => []);

    $bot->synchronize(collect([
        new ApplicationCommandTestSlash('duplicate'),
        new ApplicationCommandTestSlash('duplicate'),
    ]));

    expect($bot->synchronizationIsDegraded())->toBeTrue()
        ->and($bot->synchronizationFailures()[0]['exception'])->toBeInstanceOf(RuntimeException::class)
        ->and(collect($driver->requests)->where('method', 'PUT'))->toBeEmpty();
});
